<?php

namespace RoosterLMS\Consent;

use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class ConsentService {

	public const BLANK_SQL = 'notify_offers = IF( notify_offers = 2, 2, 0 ), notify_offers_at = NULL, notify_offers_src = 0, notify_service = 0';

	public function of( int $user_id ): array {
		$row = $user_id > 0 ? Db::row( 'SELECT /* outside-tx */ notify_offers, notify_offers_at, notify_offers_src, notify_service FROM %i WHERE user_id = %d', Db::table( 'people' ), $user_id ) : null;
		return array(
			'offers'      => OffersConsent::tryFrom( (int) ( $row['notify_offers'] ?? 0 ) ) ?? OffersConsent::NOT_ASKED,
			'at'          => null === ( $row['notify_offers_at'] ?? null ) ? null : (string) $row['notify_offers_at'],
			'source'      => ConsentSource::tryFrom( (int) ( $row['notify_offers_src'] ?? 0 ) ) ?? ConsentSource::NONE,
			'service_off' => (int) ( $row['notify_service'] ?? 0 ),
		);
	}

	public function set_offers( int $user_id, bool $yes, ConsentSource $source, Actor $actor ): bool {
		$this->authorize( $user_id, $actor );
		$value   = $yes ? OffersConsent::YES : OffersConsent::NO;
		$changed = (bool) Transaction::run(
			static function () use ( $user_id, $value, $source, $actor ): bool {
			Services::people()->lock( $user_id );
				$old = (int) Db::value( 'SELECT notify_offers FROM %i WHERE user_id = %d FOR UPDATE', Db::table( 'people' ), $user_id );
				if ( $old === $value->value ) {
					return false;
				}
				Db::query( 'UPDATE %i SET notify_offers = %d, notify_offers_at = %s, notify_offers_src = %d WHERE user_id = %d', Db::table( 'people' ), $value->value, Transaction::now(), $source->value, $user_id );
				( new EventWriter() )->record( new Event( Verb::CONSENT_CHANGED, $actor, $user_id, 0, 0, 0, 0, (float) $value->value, $source->value ) );
				return true;
			}
		);
		if ( $yes ) {
			$user = get_userdata( $user_id );
			if ( $user instanceof \WP_User ) {
				Suppressions::remove( (string) $user->user_email );
			}
		}
		if ( $changed ) {
			$state = $value->slug();
			$from  = $source->slug();
			Transaction::after_commit(
				static function () use ( $user_id, $state, $from ): void {
					do_action( 'rooster_lms_offers_consent_changed', $user_id, $state, $from );
				}
			);
		}
		return $changed;
	}

	public function set_soft_optin( int $user_id, ConsentSource $source, Actor $actor ): bool {
		$this->authorize( $user_id, $actor );
		$changed = (bool) Transaction::run(
			static function () use ( $user_id, $source, $actor ): bool {
			Services::people()->lock( $user_id );
				$old = (int) Db::value( 'SELECT notify_offers FROM %i WHERE user_id = %d FOR UPDATE', Db::table( 'people' ), $user_id );
				if ( OffersConsent::NOT_ASKED->value !== $old ) {
					return false;
				}
				Db::query( 'UPDATE %i SET notify_offers = %d, notify_offers_at = %s, notify_offers_src = %d WHERE user_id = %d', Db::table( 'people' ), OffersConsent::SOFT->value, Transaction::now(), $source->value, $user_id );
				( new EventWriter() )->record( new Event( Verb::CONSENT_CHANGED, $actor, $user_id, 0, 0, 0, 0, (float) OffersConsent::SOFT->value, $source->value ) );
				return true;
			}
		);
		if ( $changed ) {
			$from = $source->slug();
			Transaction::after_commit(
				static function () use ( $user_id, $from ): void {
					do_action( 'rooster_lms_offers_consent_changed', $user_id, OffersConsent::SOFT->slug(), $from );
				}
			);
		}
		return $changed;
	}

	public function set_service( int $user_id, ServiceNotice $notice, bool $on, Actor $actor ): bool {
		$this->authorize( $user_id, $actor );
		return (bool) Transaction::run(
			static function () use ( $user_id, $notice, $on, $actor ): bool {
			Services::people()->lock( $user_id );
				$old = (int) Db::value( 'SELECT notify_service FROM %i WHERE user_id = %d FOR UPDATE', Db::table( 'people' ), $user_id );
				$new = $on ? ( $old & ~$notice->value ) : ( $old | $notice->value );
				if ( $new === $old ) {
					return false;
				}
				Db::query( 'UPDATE %i SET notify_service = %d WHERE user_id = %d', Db::table( 'people' ), $new, $user_id );
				( new EventWriter() )->record( new Event( Verb::CONSENT_CHANGED, $actor, $user_id, 0, 0, 0, 0, (float) $new, 100 + $notice->value ) );
				return true;
			}
		);
	}

	public function service_allowed( int $user_id, ServiceNotice $notice ): bool {
		return 0 === ( $this->of( $user_id )['service_off'] & $notice->value );
	}

	public function may_send_offer( int $user_id, bool $buyer ): bool {
		$offers = $this->of( $user_id )['offers'];
		return OffersConsent::YES === $offers || ( self::soft_optin() && ( OffersConsent::SOFT === $offers || ( OffersConsent::NOT_ASKED === $offers && $buyer ) ) );
	}

	public function consenting( array $user_ids, array $buyers = array() ): array {
		$user_ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $user_ids ) {
			return array();
		}
		$states = array();
		foreach ( Db::rows( 'SELECT /* outside-tx */ user_id, notify_offers FROM %i WHERE user_id IN (' . implode( ',', array_fill( 0, count( $user_ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'people' ) ), $user_ids ) ) as $row ) {
			$states[ (int) $row['user_id'] ] = (int) $row['notify_offers'];
		}
		$buyers = array_flip( array_map( 'intval', $buyers ) );
		$soft   = self::soft_optin();
		$out    = array();
		foreach ( $user_ids as $id ) {
			$state = $states[ $id ] ?? OffersConsent::NOT_ASKED->value;
			if ( OffersConsent::YES->value === $state || ( $soft && ( OffersConsent::SOFT->value === $state || ( OffersConsent::NOT_ASKED->value === $state && isset( $buyers[ $id ] ) ) ) ) ) {
				$out[] = $id;
			}
		}
		sort( $out );
		return $out;
	}

	public static function soft_optin(): bool {
		return true === Settings::get( 'offers_soft_optin' );
	}

	public static function unsubscribe_token( int $user_id ): string {
		return $user_id . '.' . substr( hash_hmac( 'sha256', 'unsubscribe|' . $user_id, wp_salt( 'auth' ) ), 0, 32 );
	}

	public static function user_of_token( string $token ): int {
		if ( 1 !== preg_match( '/^(\d{1,20})\.([0-9a-f]{32})$/', $token, $m ) ) {
			return 0;
		}
		$user_id = (int) $m[1];
		return $user_id > 0 && hash_equals( self::unsubscribe_token( $user_id ), $token ) && null !== Users::get( $user_id ) ? $user_id : 0;
	}

	public function unsubscribe( string $token ): int {
		$user_id = self::user_of_token( $token );
		if ( $user_id > 0 ) {
			$this->set_offers( $user_id, false, ConsentSource::UNSUBSCRIBE, Actor::system() );
		}
		return $user_id;
	}

	private function authorize( int $user_id, Actor $actor ): void {
		if ( $user_id <= 0 || null === Users::get( $user_id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( $actor->is_trusted() || ( $actor->user_id === $user_id && $actor->user_id > 0 ) || $actor->is_site_admin() ) {
			return;
		}
		DomainError::raise( ErrorCode::FORBIDDEN );
	}
}
