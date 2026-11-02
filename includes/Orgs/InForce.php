<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlName;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class InForce {

	public const SCHEDULED = 1;

	public const IN_FORCE = 2;

	public const ENDED = 3;

	public static function day_in( string $timezone ): string {
		$zone = wp_timezone();
		if ( '' !== $timezone ) {
			try {
				$zone = new \DateTimeZone( $timezone );
			} catch ( \Exception $e ) {
				unset( $e );
			}
		}
		return wp_date( 'Y-m-d', Clock::timestamp(), $zone );
	}

	public static function day( int $org_id ): string {
		return Clock::org_today( $org_id );
	}

	public static function holds( ?string $starts_on, ?string $ends_on, string $day ): bool {
		$starts_on = null === $starts_on || '' === $starts_on ? null : substr( $starts_on, 0, 10 );
		$ends_on   = null === $ends_on || '' === $ends_on ? null : substr( $ends_on, 0, 10 );
		return ( null === $starts_on || $starts_on <= $day ) && ( null === $ends_on || $ends_on >= $day );
	}

	public static function row( array $row, string $day ): bool {
		if ( array_key_exists( 'open_slot', $row ) && 1 !== (int) $row['open_slot'] ) {
			return false;
		}
		return self::holds( isset( $row['starts_on'] ) ? (string) $row['starts_on'] : null, isset( $row['ends_on'] ) ? (string) $row['ends_on'] : null, $day );
	}

	public static function state( ?string $starts_on, ?string $ends_on, string $day ): int {
		if ( null !== $starts_on && '' !== $starts_on && substr( $starts_on, 0, 10 ) > $day ) {
			return self::SCHEDULED;
		}
		return self::holds( null, $ends_on, $day ) ? self::IN_FORCE : self::ENDED;
	}

	public static function sql( string $alias, string $day ): SqlPart {
		global $wpdb;
		$a = SqlName::alias( $alias );
		return SqlPart::of( ' AND ( ' . $a . '.starts_on IS NULL OR ' . $a )->add( SqlPart::of( '.starts_on <= %s ) AND ( ', $day ) )->add( $a . '.ends_on IS NULL OR ' . $a )->add( SqlPart::of( '.ends_on >= %s )', $day ) );
	}

	public static function not_ended_sql( string $alias, string $day ): SqlPart {
		global $wpdb;
		$a = SqlName::alias( $alias );
		return SqlPart::of( ' AND ( ' . $a . '.ends_on IS NULL OR ' . $a )->add( SqlPart::of( '.ends_on >= %s )', $day ) );
	}

	public static function where( string $alias, string $day ): SqlPart {
		return SqlPart::of( ' AND ' . $alias . '.open_slot = 1' )->add( self::sql( $alias, $day ) );
	}

	public static function join( string $alias ): SqlPart {
		global $wpdb;
		$a = SqlName::alias( $alias );
		return SqlPart::of( ' JOIN %i ', Db::table( 'org_units' ) )->add( $a . '_u ON ' . $a . '_u.id = ' . $a . '.unit_id AND ' . $a . '_u.org_id = ' . $a . '.org_id AND ' . $a )->add( SqlPart::of( '_u.state = %d JOIN %i ', OrgUnit::ACTIVE, Db::table( 'org_members' ) ) )->add( $a . '_m ON ' . $a . '_m.org_id = ' . $a . '.org_id AND ' . $a . '_m.user_id = ' . $a . '.user_id AND ' . $a . '_m.left_at IS NULL' );
	}

	public static function org_active( int $org_id, bool $pending = false ): bool {
		if ( $org_id <= 0 ) {
			return false;
		}
		$org = Services::org_repo()->get( $org_id );
		if ( null === $org ) {
			return false;
		}
		return OrgStatus::ACTIVE === $org->status || ( $pending && OrgStatus::PENDING === $org->status );
	}
}
