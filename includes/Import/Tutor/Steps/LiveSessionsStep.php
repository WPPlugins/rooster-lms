<?php

namespace RoosterLMS\Import\Tutor\Steps;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ERoom\Mapper;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\TimeRules;
use RoosterLMS\Import\Tutor\Reader;
use RoosterLMS\Import\Tutor\Schema;
use RoosterLMS\Live\Placement;
use RoosterLMS\Live\ProviderKey;
use RoosterLMS\Live\Providers\LinkProvider;

defined( 'ABSPATH' ) || exit;

final class LiveSessionsStep extends TutorStep {

	private const META = array( Schema::M_ZOOM_DATA, Schema::M_ZOOM_START, Schema::M_ZOOM_DURATION, Schema::M_ZOOM_UNIT, Schema::M_MEET_START, Schema::M_MEET_END, Schema::M_MEET_URL, Schema::M_MEET_EVENT, Schema::M_MEET_LINK_ALT, Schema::M_MEET_START_ALT, Schema::M_MEET_END_ALT, Schema::M_MEET_EVENT_ALT );

	public function key(): string {
		return 'live_sessions';
	}

	protected function source_type(): string {
		return 'live';
	}

	protected function object_type(): ImportObject {
		return ImportObject::LIVE_SESSION;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		global $wpdb;
		$homes = array();
		foreach ( Reader::unit_groups( $c->options ) as $home => $row ) {
			if ( in_array( $row['kind'], array( 'zoom', 'meet' ), true ) && $home > self::after_id( $after ) ) {
				$homes[ $home ] = $row['kind'];
			}
			if ( count( $homes ) >= $limit ) {
				break;
			}
		}
		if ( array() === $homes ) {
			return array();
		}
		$ids    = array_keys( $homes );
		$meta   = RawReader::post_meta( $ids, self::META );
		$titles = array();
		foreach ( Db::rows( 'SELECT ID, post_title FROM %i WHERE ID IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $wpdb->posts ), $ids ) ) as $row ) {
			$titles[ (int) $row['ID'] ] = (string) $row['post_title'];
		}
		$out = array();
		foreach ( $homes as $home => $kind ) {
			$out[ $home ] = array(
				'kind'  => $kind,
				'title' => $titles[ $home ] ?? '',
				'meta'  => $meta[ $home ] ?? array(),
			);
		}
		return $out;
	}

	public static function plan( string $kind, string $title, array $m ): ?array {
		$input = array(
			'title'        => '' !== trim( $title ) ? mb_substr( trim( $title ), 0, 190 ) : __( 'Live session', 'rooster-lms' ),
			'duration_min' => 60,
			'rrule'        => '',
		);
		if ( 'zoom' === $kind ) {
			$data                  = json_decode( RawReader::str( $m[ Schema::M_ZOOM_DATA ] ?? '' ), true );
			$data                  = is_array( $data ) ? $data : ( is_array( $m[ Schema::M_ZOOM_DATA ] ?? null ) ? $m[ Schema::M_ZOOM_DATA ] : array() );
			$zone                  = self::zone( RawReader::str( $data['timezone'] ?? '' ) );
			$input['timezone']     = $zone;
			$input['starts_local'] = self::zoom_start( RawReader::str( $data['start_time'] ?? '' ), RawReader::str( $m[ Schema::M_ZOOM_START ] ?? '' ), $zone );
			$minutes               = RawReader::int( $m[ Schema::M_ZOOM_DURATION ] ?? 0 ) * ( str_starts_with( strtolower( RawReader::str( $m[ Schema::M_ZOOM_UNIT ] ?? 'min' ) ), 'h' ) ? 60 : 1 );
			$minutes               = $minutes > 0 ? $minutes : RawReader::int( $data['duration'] ?? 0 );
			$input['duration_min'] = $minutes >= 1 && $minutes <= 1440 ? $minutes : 60;
			$input['password']     = mb_substr( RawReader::str( $data['password'] ?? '' ), 0, 64 );
			$join                  = LinkProvider::clean_url( RawReader::str( $data['join_url'] ?? '' ) );
			$id                    = RawReader::str( $data['id'] ?? '' );
			if ( '' === $id ) {
				if ( '' === $join ) {
					return null;
				}
				$input['provider']       = ProviderKey::LINK->slug();
				$input['provider_input'] = array( 'join_url' => $join );
				return array(
					'mode'  => 'link',
					'input' => $input,
				);
			}
			$input['provider']       = ProviderKey::ZOOM->slug();
			$input['provider_input'] = array(
				'existing' => array(
					'id'          => $id,
					'join_url'    => $join,
					'start_url'   => '',
					'occurrences' => array(),
				),
			);
			return array(
				'mode'  => 'zoom',
				'input' => $input,
			);
		}
		$event = json_decode( self::first( $m[ Schema::M_MEET_EVENT_ALT ] ?? '', $m[ Schema::M_MEET_EVENT ] ?? '' ), true );
		$event = is_array( $event ) ? $event : array();
		$link  = self::first( $m[ Schema::M_MEET_LINK_ALT ] ?? '', $m[ Schema::M_MEET_URL ] ?? '' );
		$link  = '' !== $link ? $link : RawReader::str( $event['meet_link'] ?? ( $event['hangoutLink'] ?? '' ) );
		$link  = LinkProvider::clean_url( $link );
		if ( '' === $link ) {
			return null;
		}
		$zone                  = self::zone( RawReader::str( $event['timezone'] ?? '' ) );
		$start                 = self::first( $m[ Schema::M_MEET_START_ALT ] ?? '', $m[ Schema::M_MEET_START ] ?? '', $event['start_datetime'] ?? '' );
		$end                   = self::first( $m[ Schema::M_MEET_END_ALT ] ?? '', $m[ Schema::M_MEET_END ] ?? '', $event['end_datetime'] ?? '' );
		$from                  = TimeRules::from_zone( $start, $zone );
		$to                    = TimeRules::from_zone( $end, $zone );
		$minutes               = null !== $from && null !== $to ? (int) round( ( strtotime( $to . ' UTC' ) - strtotime( $from . ' UTC' ) ) / 60 ) : 0;
		$input['timezone']     = $zone;
		$input['starts_local'] = null === $from ? '' : str_replace( 'T', ' ', substr( $start, 0, 19 ) );
		$input['duration_min'] = $minutes >= 1 && $minutes <= 1440 ? $minutes : 60;
		$id                    = RawReader::str( $event['id'] ?? '' );
		if ( '' !== $id && Mapper::adopts( ProviderKey::MEET->slug(), 0 ) ) {
			$input['provider']       = ProviderKey::MEET->slug();
			$input['provider_input'] = array(
				ProviderKey::MEET->slug() => array(
					'existing' => array(
						'id'       => $id,
						'join_url' => $link,
					),
				),
			);
			return array(
				'mode'  => 'meet',
				'input' => $input,
			);
		}
		$input['provider']       = ProviderKey::LINK->slug();
		$input['provider_input'] = array( 'join_url' => $link );
		return array(
			'mode'  => 'link',
			'input' => $input,
		);
	}

	private static function first( ...$values ): string {
		foreach ( $values as $value ) {
			$value = RawReader::str( $value );
			if ( '' !== $value ) {
				return $value;
			}
		}
		return '';
	}

	private static function zone( string $name ): string {
		if ( null !== TimeRules::zone( $name ) ) {
			return $name;
		}
		$site = TimeRules::site_zone_name();
		return null !== TimeRules::zone( $site ) ? $site : 'UTC';
	}

	private static function zoom_start( string $api, string $local, string $zone ): string {
		if ( '' !== $api && 1 === preg_match( '/(Z|[+\-]\d{2}:?\d{2})$/', $api ) ) {
			try {
				return ( new \DateTimeImmutable( $api ) )->setTimezone( new \DateTimeZone( $zone ) )->format( 'Y-m-d H:i:s' );
			} catch ( \Exception $e ) {
				unset( $e );
			}
		}
		$local = str_replace( 'T', ' ', trim( $local ) );
		return null !== TimeRules::from_zone( strlen( $local ) === 16 ? $local . ':00' : $local, $zone ) ? ( strlen( $local ) === 16 ? $local . ':00' : $local ) : '';
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$unit = (int) ( Reader::objects( ObjectType::UNIT, array( (int) $key ) )[ (int) $key ] ?? 0 );
		if ( $unit <= 0 ) {
			$this->finding( $c, 'meeting_not_imported', ImportObject::POST, (int) $key );
			return null;
		}
		$plan = self::plan( (string) $data['kind'], (string) $data['title'], (array) $data['meta'] );
		if ( null === $plan ) {
			$this->finding( $c, 'meeting_without_link', ImportObject::UNIT, $unit, array( 'kind' => $data['kind'] ) );
			return null;
		}
		if ( 'link' === $plan['mode'] ) {
			$this->finding( $c, 'meeting_as_link', ImportObject::UNIT, $unit, array( 'kind' => $data['kind'] ) );
		}
		if ( '' === (string) ( $plan['input']['starts_local'] ?? '' ) ) {
			$this->finding( $c, 'meeting_without_start', ImportObject::UNIT, $unit );
		}
		$old = (int) Db::value( 'SELECT unit_type FROM %i WHERE id = %d FOR UPDATE', Db::table( 'units' ), $unit );
		if ( UnitType::LIVE->value !== $old ) {
			Db::query( 'UPDATE %i SET unit_type = %d, updated_at = %s WHERE id = %d', Db::table( 'units' ), UnitType::LIVE->value, Transaction::now(), $unit );
			Services::unit_repo()->forget( array( $unit ) );
		}
		$prev    = $entry?->prev ?? array( 'unit_type' => $old );
		$input   = $plan['input'] + array(
			'placement' => Placement::LESSON->slug(),
			'unit_id'   => $unit,
		);
		$service = Services::live_sessions();
		$session = null !== $entry && null !== Services::live_session_repo()->get( $entry->object_id )
			? $service->update( $entry->object_id, $input, $c->actor )
			: $service->create( $input, $c->actor );
		Services::unit_repo()->forget( array( $unit ) );
		$prev['unit_id'] = $unit;
		return new LmsWrite( ImportObject::LIVE_SESSION, $session->id, LedgerMode::COPIED, $prev );
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		return null !== Services::live_session_repo()->get( $entry->object_id );
	}

	protected function unwrite( ImportContext $c, array $entries ): array {
		$ids = self::object_ids( $entries );
		if ( array() !== $ids ) {
			foreach ( array( 'live_occurrences', 'live_session_orgs' ) as $table ) {
				Db::query( 'DELETE FROM %i WHERE session_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( $table ) ), $ids ) );
			}
			self::delete_ids( 'live_sessions', $ids );
			Services::strings()->delete_objects( \RoosterLMS\I18n\TextObject::LIVE_SESSION, $ids );
		}
		foreach ( $entries as $entry ) {
			$unit = (int) ( $entry->prev['unit_id'] ?? 0 );
			if ( $unit > 0 ) {
				Db::query( 'UPDATE %i SET unit_type = %d, settings = NULL WHERE id = %d AND unit_type = %d', Db::table( 'units' ), max( 1, (int) ( $entry->prev['unit_type'] ?? UnitType::LESSON->value ) ), $unit, UnitType::LIVE->value );
			}
		}
		Services::live_session_repo()->forget();
		Services::unit_repo()->forget();
		unset( $c );
		return $ids;
	}
}
