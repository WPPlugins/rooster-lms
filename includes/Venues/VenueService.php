<?php

namespace RoosterLMS\Venues;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Uses;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class VenueService {

	public const FIELDS = array( 'name', 'address', 'city', 'country', 'map_url', 'capacity', 'timezone', 'org_location_id', 'store_id' );

	public function create( array $data, Actor $actor ): Venue {
		Authorize::site_admin( $actor );
		$v  = self::clean( $data, null );
		$id = (int) Transaction::run(
			static function () use ( $v ): int {
			$now = Transaction::now();
				Db::query( 'INSERT INTO %i (name, address, city, country, map_url, capacity, timezone, state, created_at, updated_at, store_id) VALUES (%s, %s, %s, %s, %s, %d, %s, %d, %s, %s, %d)', Db::table( 'venues' ), $v['name'], $v['address'], $v['city'], $v['country'], $v['map_url'], $v['capacity'], $v['timezone'], Venue::ACTIVE, $now, $now, $v['store_id'] );
				$id = Db::insert_id();
				if ( $v['org_location_id'] > 0 ) {
					Db::query( 'UPDATE %i SET org_location_id = %d WHERE id = %d', Db::table( 'venues' ), $v['org_location_id'], $id );
				}
				return $id;
			}
		);
		Services::venue_repo()->forget();
		Stores::forget();
		Services::strings()->register( TextObject::VENUE, $id, $v['name'], 'name' );
		Services::strings()->register( TextObject::VENUE, $id, $v['address'], 'address' );
		return Services::venue_repo()->get( $id );
	}

	public function update( int $id, array $data, Actor $actor ): Venue {
		Authorize::site_admin( $actor );
		$old = Services::venue_repo()->get( $id );
		if ( null === $old ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$v = self::clean( $data, $old );
		Transaction::run(
			static function () use ( $id, $v ): void {
			if ( null === Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'venues' ), $id ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				Db::query( 'UPDATE %i SET name = %s, address = %s, city = %s, country = %s, map_url = %s, capacity = %d, timezone = %s, store_id = %d, updated_at = %s WHERE id = %d', Db::table( 'venues' ), $v['name'], $v['address'], $v['city'], $v['country'], $v['map_url'], $v['capacity'], $v['timezone'], $v['store_id'], Transaction::now(), $id );
				if ( $v['org_location_id'] > 0 ) {
					Db::query( 'UPDATE %i SET org_location_id = %d WHERE id = %d', Db::table( 'venues' ), $v['org_location_id'], $id );
				} else {
					Db::query( 'UPDATE %i SET org_location_id = NULL WHERE id = %d', Db::table( 'venues' ), $id );
				}
			}
		);
		Services::venue_repo()->forget();
		Stores::forget();
		Services::strings()->register( TextObject::VENUE, $id, $v['name'], 'name', $old->name );
		Services::strings()->register( TextObject::VENUE, $id, $v['address'], 'address', $old->address );
		return Services::venue_repo()->get( $id );
	}

	public function set_archived( int $id, bool $archived, Actor $actor ): Venue {
		Authorize::site_admin( $actor );
		Transaction::run(
			static function () use ( $id, $archived ): void {
			if ( null === Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'venues' ), $id ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				Db::query( 'UPDATE %i SET state = %d, updated_at = %s WHERE id = %d', Db::table( 'venues' ), $archived ? Venue::ARCHIVED : Venue::ACTIVE, Transaction::now(), $id );
			}
		);
		Services::venue_repo()->forget();
		Stores::forget();
		return Services::venue_repo()->get( $id );
	}

	public function archive( int $id, Actor $actor ): Venue {
		return $this->set_archived( $id, true, $actor );
	}

	public function restore( int $id, Actor $actor ): Venue {
		return $this->set_archived( $id, false, $actor );
	}

	public function uses( int $id ): array {
		$courses  = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE venue_id = %d', Db::table( 'courses' ), $id );
		$sessions = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE venue_id = %d', Db::table( 'live_sessions' ), $id );
		return Uses::of(
			Uses::VENUE,
			$id,
			array(
				/* translators: %s: number of courses. */
				Uses::line( sprintf( _n( 'used by %s course', 'used by %s courses', $courses, 'rooster-lms' ), number_format_i18n( $courses ) ), $courses ),
				/* translators: %s: number of live sessions. */
				Uses::line( sprintf( _n( 'used by %s live session', 'used by %s live sessions', $sessions, 'rooster-lms' ), number_format_i18n( $sessions ) ), $sessions ),
			)
		);
	}

	public function delete( int $id, Actor $actor ): void {
		Authorize::site_admin( $actor );
		if ( $id <= 0 ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		Transaction::run(
			function () use ( $id ): void {
			$row = Db::row( 'SELECT id, name FROM %i WHERE id = %d FOR UPDATE', Db::table( 'venues' ), $id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				Uses::refuse( (string) $row['name'], $this->uses( $id ) );
				Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( 'venues' ), $id );
				Uses::deleted( Uses::VENUE, $id );
			}
		);
		Services::venue_repo()->forget();
		Stores::forget();
	}

	public static function hold( int $id ): bool {
		return $id > 0 && null !== Db::row( 'SELECT id FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'venues' ), $id );
	}

	private static function clean( array $data, ?Venue $old ): array {
		$v = array(
			'name'            => trim( sanitize_text_field( (string) ( $data['name'] ?? $old?->name ?? '' ) ) ),
			'address'         => trim( sanitize_text_field( (string) ( $data['address'] ?? $old?->address ?? '' ) ) ),
			'city'            => trim( sanitize_text_field( (string) ( $data['city'] ?? $old?->city ?? '' ) ) ),
			'country'         => strtoupper( trim( (string) ( $data['country'] ?? $old?->country ?? '' ) ) ),
			'map_url'         => trim( (string) ( $data['map_url'] ?? $old?->map_url ?? '' ) ),
			'capacity'        => (int) ( $data['capacity'] ?? $old?->capacity ?? 0 ),
			'timezone'        => trim( (string) ( $data['timezone'] ?? $old?->timezone ?? '' ) ),
			'org_location_id' => (int) ( $data['org_location_id'] ?? $old?->org_location_id ?? 0 ),
			'store_id'        => (int) ( $data['store_id'] ?? $old?->store_id ?? 0 ),
		);
		if ( '' === $v['name'] || mb_strlen( $v['name'] ) > 190 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'name' ) );
		}
		$v['address'] = mb_substr( $v['address'], 0, 255 );
		$v['city']    = mb_substr( $v['city'], 0, 100 );
		if ( '' !== $v['country'] && 1 !== preg_match( '/^[A-Z]{2}$/', $v['country'] ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'country' ) );
		}
		if ( '' !== $v['map_url'] ) {
			$url = esc_url_raw( $v['map_url'], array( 'http', 'https' ) );
			if ( '' === $url || strlen( $url ) > 500 ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'map_url' ) );
			}
			$v['map_url'] = $url;
		}
		if ( $v['capacity'] < 0 || $v['capacity'] > 1000000 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'capacity' ) );
		}
		if ( '' !== $v['timezone'] && ! in_array( $v['timezone'], timezone_identifiers_list(), true ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'timezone' ) );
		}
		if ( $v['org_location_id'] < 0 || ( $v['org_location_id'] > 0 && null === Services::location_repo()->get( $v['org_location_id'] ) ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'location' ) );
		}
		if ( $v['store_id'] < 0 || ( $v['store_id'] > 0 && $v['store_id'] !== ( $old?->store_id ?? 0 ) && null === Stores::get( $v['store_id'] ) ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'store' ) );
		}
		$v['store_id'] = $v['store_id'] > 0 && $v['store_id'] !== ( $old?->store_id ?? 0 ) ? Stores::canonical( $v['store_id'] ) : $v['store_id'];
		return $v;
	}
}
