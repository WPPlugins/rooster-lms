<?php

namespace RoosterLMS\Registration;

use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Uses;
use RoosterLMS\Live\Crypto;

defined( 'ABSPATH' ) || exit;

final class PendingService {

	public const TTL_HOURS = 48;

	public function create( string $email, array $payload, RegistrationForm|int $form, int $flow_id = 0 ): string {
		$form_id = $form instanceof RegistrationForm ? $form->id : $form;
		$hold    = $form_id > 0 && ! ( $form instanceof RegistrationForm && $form->is_default );
		$email   = strtolower( trim( $email ) );
		if ( ! is_email( $email ) || strlen( $email ) > 100 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'email' ) );
		}
		$token  = bin2hex( random_bytes( 32 ) );
		$sealed = Crypto::seal( (string) wp_json_encode( $payload ) );
		Transaction::run(
			static function () use ( $email, $token, $sealed, $form_id, $flow_id, $hold ): void {
				if ( $hold && null === Db::row( 'SELECT id FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'registration_forms' ), $form_id ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND, array( 'reason' => 'form' ) );
				}
				if ( ! Uses::hold_reference( Uses::REF_FLOW, $flow_id ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND, array( 'reason' => 'flow' ) );
				}
				$now = Clock::timestamp();
				Db::query( 'DELETE FROM %i WHERE email = %s', Db::table( 'registration_pending' ), $email );
				Db::query( 'INSERT INTO %i (token_hash, email, payload, form_id, flow_id, created_at, expires_at) VALUES (%s, %s, %s, %d, %d, %s, %s)', Db::table( 'registration_pending' ), hash( 'sha256', $token ), $email, $sealed, max( 0, $form_id ), max( 0, $flow_id ), gmdate( 'Y-m-d H:i:s', $now ), gmdate( 'Y-m-d H:i:s', $now + self::TTL_HOURS * HOUR_IN_SECONDS ) );
			}
		);
		return $token;
	}

	public function find( string $token ): ?array {
		if ( 1 !== preg_match( '/^[0-9a-f]{64}$/', $token ) ) {
			return null;
		}
		$row = Db::row( 'SELECT * FROM %i WHERE token_hash = %s AND expires_at > %s', Db::table( 'registration_pending' ), hash( 'sha256', $token ), Clock::now() );
		return null === $row ? null : self::open( $row );
	}

	public function consume( string $token ): ?array {
		if ( 1 !== preg_match( '/^[0-9a-f]{64}$/', $token ) ) {
			return null;
		}
		return Transaction::run(
			static function () use ( $token ): ?array {
			$row = Db::row( 'SELECT * FROM %i WHERE token_hash = %s FOR UPDATE', Db::table( 'registration_pending' ), hash( 'sha256', $token ) );
				if ( null === $row ) {
					return null;
				}
				Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( 'registration_pending' ), (int) $row['id'] );
				return (string) $row['expires_at'] > Clock::now() ? self::open( $row ) : null;
			}
		);
	}

	public function renew( string $email ): ?array {
		$email = strtolower( trim( $email ) );
		if ( '' === $email ) {
			return null;
		}
		return Transaction::run(
			static function () use ( $email ): ?array {
			$row = Db::row( 'SELECT * FROM %i WHERE email = %s ORDER BY id DESC LIMIT 1 FOR UPDATE', Db::table( 'registration_pending' ), $email );
				if ( null === $row ) {
					return null;
				}
				$token   = bin2hex( random_bytes( 32 ) );
				$expires = gmdate( 'Y-m-d H:i:s', Clock::timestamp() + self::TTL_HOURS * HOUR_IN_SECONDS );
				Db::query( 'UPDATE %i SET token_hash = %s, expires_at = %s WHERE id = %d', Db::table( 'registration_pending' ), hash( 'sha256', $token ), $expires, (int) $row['id'] );
				$row['expires_at'] = $expires;
				return array( 'token' => $token ) + self::open( $row );
			}
		);
	}

	public function expired( string $token ): bool {
		if ( 1 !== preg_match( '/^[0-9a-f]{64}$/', $token ) ) {
			return false;
		}
		$expires = Db::value( 'SELECT expires_at FROM %i WHERE token_hash = %s', Db::table( 'registration_pending' ), hash( 'sha256', $token ) );
		return null !== $expires && (string) $expires <= Clock::now();
	}

	public function cleanup( int $limit = 1000 ): int {
		return (int) Transaction::run(
			static function () use ( $limit ): int {
			return Db::query( 'DELETE FROM %i WHERE expires_at <= %s ORDER BY expires_at LIMIT %d', Db::table( 'registration_pending' ), Clock::now(), max( 1, $limit ) );
			}
		);
	}

	public function for_email( string $email ): array {
		$out = array();
		foreach ( Db::rows( 'SELECT * FROM %i WHERE email = %s ORDER BY id', Db::table( 'registration_pending' ), strtolower( trim( $email ) ) ) as $row ) {
			$details = self::open( $row )['payload'];
			unset( $details['password_hash'] );
			$out[] = array(
				'email'      => (string) $row['email'],
				'created_at' => (string) $row['created_at'],
				'expires_at' => (string) $row['expires_at'],
				'details'    => $details,
			);
		}
		return $out;
	}

	public function erase_email( string $email ): int {
		return (int) Transaction::run(
			static function () use ( $email ): int {
			return Db::query( 'DELETE FROM %i WHERE email = %s', Db::table( 'registration_pending' ), strtolower( trim( $email ) ) );
			}
		);
	}

	private static function open( array $row ): array {
		$payload = json_decode( Crypto::open( (string) $row['payload'] ), true );
		return array(
			'id'         => (int) $row['id'],
			'email'      => (string) $row['email'],
			'payload'    => is_array( $payload ) ? $payload : array(),
			'form_id'    => (int) $row['form_id'],
			'flow_id'    => (int) $row['flow_id'],
			'created_at' => (string) $row['created_at'],
			'expires_at' => (string) $row['expires_at'],
		);
	}
}
