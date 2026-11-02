<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Data\SqlPart;
use RoosterLMS\I18n\Fold;

defined( 'ABSPATH' ) || exit;

final class StaffStatus {

	public const ACTIVE = 'active';

	public const GRADUATED = 'graduated';

	public const INACTIVE = 'inactive';

	public const EXPIRED = 'expired';

	public const ALL = array( self::ACTIVE, self::GRADUATED, self::INACTIVE, self::EXPIRED );

	private const ALIASES = array(
		'active'    => array( 'active', 'ενεργοσ', 'ενεργη', 'ενεργο' ),
		'graduated' => array( 'graduated', 'graduate', 'αποφοιτησε', 'αποφοιτοσ', 'αποφοιτη', 'αποφοιτηση' ),
		'inactive'  => array( 'inactive', 'ανενεργοσ', 'ανενεργη', 'ανενεργο' ),
	);

	private const MONTHS = array(
		'ιαν'  => 1,
		'φεβ'  => 2,
		'μαρ'  => 3,
		'απρ'  => 4,
		'μαι'  => 5,
		'μαη'  => 5,
		'ιουν' => 6,
		'ιουλ' => 7,
		'αυγ'  => 8,
		'σεπ'  => 9,
		'οκτ'  => 10,
		'νοε'  => 11,
		'νοεμ' => 11,
		'δεκ'  => 12,
		'jan'  => 1,
		'feb'  => 2,
		'mar'  => 3,
		'apr'  => 4,
		'may'  => 5,
		'jun'  => 6,
		'jul'  => 7,
		'aug'  => 8,
		'sep'  => 9,
		'oct'  => 10,
		'nov'  => 11,
		'dec'  => 12,
	);

	public static function effective( Membership $m, string $org_today ): string {
		if ( MemberStatus::ACTIVE !== $m->status ) {
			return $m->status->slug();
		}
		return null !== $m->active_until && $org_today > $m->active_until ? self::EXPIRED : self::ACTIVE;
	}

	public static function parse_status( string $raw ): MemberStatus|false|null {
		$key = self::normalize( $raw );
		if ( '' === $key ) {
			return null;
		}
		$labels = array(
			'active'    => self::normalize( _x( 'Active', 'staff status', 'rooster-lms' ) ),
			'graduated' => self::normalize( _x( 'Graduated', 'staff status', 'rooster-lms' ) ),
			'inactive'  => self::normalize( _x( 'Inactive', 'staff status', 'rooster-lms' ) ),
		);
		foreach ( self::ALIASES as $slug => $aliases ) {
			if ( in_array( $key, $aliases, true ) || $labels[ $slug ] === $key ) {
				return MemberStatus::from_slug( $slug );
			}
		}
		return false;
	}

	public static function parse_date( string $raw ): string|false|null {
		$s = trim( $raw );
		if ( '' === $s ) {
			return null;
		}
		if ( 1 === preg_match( '/^(\d{4})-(\d{1,2})-(\d{1,2})(?:[ T].*)?$/', $s, $m ) ) {
			return self::ymd( (int) $m[1], (int) $m[2], (int) $m[3] );
		}
		if ( 1 === preg_match( '/^(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{2}|\d{4})$/', $s, $m ) ) {
			return self::ymd( self::year( $m[3] ), (int) $m[2], (int) $m[1] );
		}
		$tokens = explode( ' ', Fold::fold( $s ) );
		if ( 3 !== count( $tokens ) ) {
			return false;
		}
		if ( ctype_digit( $tokens[0] ) && ctype_digit( $tokens[2] ) ) {
			$month = self::month( $tokens[1] );
			return null === $month ? false : self::ymd( self::year( $tokens[2] ), $month, (int) $tokens[0] );
		}
		if ( ctype_digit( $tokens[1] ) && ctype_digit( $tokens[2] ) ) {
			$month = self::month( $tokens[0] );
			return null === $month ? false : self::ymd( self::year( $tokens[2] ), $month, (int) $tokens[1] );
		}
		return false;
	}

	public static function normalize( string $s ): string {
		return str_replace( ' ', '', Fold::fold( $s ) );
	}

	public static function label( string $status ): string {
		return match ( $status ) {
			self::GRADUATED => _x( 'Graduated', 'staff status', 'rooster-lms' ),
			self::INACTIVE => _x( 'Inactive', 'staff status', 'rooster-lms' ),
			self::EXPIRED => _x( 'Expired', 'staff status', 'rooster-lms' ),
			default => _x( 'Active', 'staff status', 'rooster-lms' ),
		};
	}

	public static function where( string $alias, string $status, string $today ): SqlPart {
		global $wpdb;
		return match ( $status ) {
			self::ACTIVE => SqlPart::of( ' AND %i.status = %d AND ( %i.active_until IS NULL OR %i.active_until >= %s )', $alias, MemberStatus::ACTIVE->value, $alias, $alias, $today ),
			self::EXPIRED => SqlPart::of( ' AND %i.status = %d AND %i.active_until < %s', $alias, MemberStatus::ACTIVE->value, $alias, $today ),
			self::GRADUATED => SqlPart::of( ' AND %i.status = %d', $alias, MemberStatus::GRADUATED->value ),
			self::INACTIVE => SqlPart::of( ' AND %i.status = %d', $alias, MemberStatus::INACTIVE->value ),
			default => SqlPart::of( '' ),
		};
	}

	public static function where_any( string $alias, array $statuses, string $today ): SqlPart {
		$parts = array();
		foreach ( array_values( array_intersect( self::ALL, $statuses ) ) as $status ) {
			$parts[] = self::where( $alias, $status, $today )->strip_prefix( ' AND ' );
		}
		if ( count( $parts ) <= 1 ) {
			return array() === $parts ? SqlPart::of( '' ) : SqlPart::of( ' AND ' )->add( $parts[0] );
		}
		return SqlPart::of( ' AND ( ( ' )->add( SqlPart::join( ' ) OR ( ', $parts ) )->add( ' ) )' );
	}

	public static function is_ymd( string $date ): bool {
		return 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	public static function to_dmy( string $ymd ): string {
		return self::is_ymd( $ymd ) ? implode( '/', array_reverse( explode( '-', $ymd ) ) ) : '';
	}

	private static function ymd( int $y, int $m, int $d ): string|false {
		if ( $y < 2000 || $y > 2100 || ! checkdate( $m, $d, $y ) ) {
			return false;
		}
		return sprintf( '%04d-%02d-%02d', $y, $m, $d );
	}

	private static function year( string $digits ): int {
		return 2 === strlen( $digits ) ? 2000 + (int) $digits : (int) $digits;
	}

	private static function month( string $word ): ?int {
		$best = null;
		$len  = 0;
		foreach ( self::MONTHS as $prefix => $month ) {
			$size = mb_strlen( $prefix );
			if ( $size > $len && mb_substr( $word, 0, $size ) === $prefix ) {
				$best = $month;
				$len  = $size;
			}
		}
		return $best;
	}
}
