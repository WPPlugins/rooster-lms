<?php

namespace RoosterLMS\Content;

use RoosterLMS\Commerce\OfferState;
use RoosterLMS\Commerce\OfferTarget;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Live\SessionState;
use RoosterLMS\S1b\Catalogue;
use RoosterLMS\Venues\Venue;

defined( 'ABSPATH' ) || exit;

final class CatalogueGroups {

	public const SLUGS = array( 'format', 'date', 'location', 'price', 'rating', 'instructor', 'badge', 'language', 'duration' );

	public const LENGTHS = array(
		'short'  => array( 1, 179 ),
		'medium' => array( 180, 480 ),
		'long'   => array( 481, 4294967295 ),
	);

	public const PRICES = array( 'paid', 'free', 'members' );

	public const UP_TO = 'upto-';

	public const RATINGS = array( 4, 3, 2, 1 );

	public static function where( CatalogueQuery $q, string $now ): array {
		return array(
			'format'     => self::format_sql( $q->deliveries() ),
			'date'       => self::date_sql( $q->months() ),
			'location'   => self::location_sql( $q->cities() ),
			'price'      => self::price_sql( $q->prices ),
			'rating'     => self::rating_sql( $q->rating ),
			'instructor' => self::instructor_sql( $q->instructors ),
			'badge'      => self::badge_sql( $q->badges, $now ),
			'language'   => self::language_sql( self::languages( $q->languages ) ),
			'duration'   => self::duration_sql( self::lengths( $q->lengths ) ),
		);
	}

	public static function chosen( CatalogueQuery $q ): bool {
		return array() !== $q->deliveries() || array() !== $q->months() || array() !== $q->cities() || array() !== self::prices( $q->prices ) || $q->rating > 0 || array() !== self::ids( $q->instructors ) || array() !== self::ids( $q->badges ) || array() !== self::languages( $q->languages ) || array() !== self::lengths( $q->lengths );
	}

	public static function counts( array $slugs, SqlPart $from, string $now ): array {
		global $wpdb;
		$slugs = array_values( array_intersect( self::SLUGS, $slugs ) );
		$out   = array_fill_keys( $slugs, array() );
		$sums  = array();
		$keys  = array();
		foreach ( $slugs as $slug ) {
			switch ( $slug ) {
				case 'format':
					foreach ( Delivery::cases() as $case ) {
						$keys[] = array( $slug, $case->slug() );
						$sums[] = SqlPart::of( 'SUM( c.delivery = %d )', $case->value );
					}
					break;
				case 'date':
					foreach ( self::months() as $month ) {
						$keys[] = array( $slug, $month );
						$sums[] = SqlPart::of( 'SUM( ' )->add( self::occurs_sql( array( $month ) ) )->add( ' )' );
					}
					break;
				case 'price':
					$keys[] = array( $slug, 'paid' );
					$keys[] = array( $slug, 'free' );
					$keys[] = array( $slug, 'members' );
					$sums[] = SqlPart::of( 'SUM( ' )->add( self::sold_sql() )->add( ' )' );
					$sums[] = SqlPart::of( 'SUM( NOT ' )->add( self::sold_sql() )->add( SqlPart::of( ' AND c.enrol_policy = %d )', EnrolPolicy::OPEN->value ) );
					$sums[] = SqlPart::of( 'SUM( NOT ' )->add( self::sold_sql() )->add( SqlPart::of( ' AND c.enrol_policy = %d )', EnrolPolicy::GRANTED->value ) );
					break;
				case 'rating':
					foreach ( self::RATINGS as $stars ) {
						$keys[] = array( $slug, $stars );
						$sums[] = SqlPart::of( 'SUM( COALESCE( cs.rating_avg, 0 ) >= %d )', $stars );
					}
					break;
				case 'duration':
					foreach ( self::LENGTHS as $band => $range ) {
						$keys[] = array( $slug, $band );
						$sums[] = SqlPart::of( 'SUM( c.length_minutes BETWEEN %d AND %d )', $range[0], $range[1] );
					}
					break;
			}
		}
		$badge = in_array( 'badge', $slugs, true );
		$parts = array();
		$key   = static fn( string $expr ): string => 'CONVERT( ' . $expr . ' USING utf8mb4 ) COLLATE utf8mb4_bin';
		$zeros = '';
		foreach ( array_keys( $sums ) as $i ) {
			$zeros .= ', 0 AS s' . (int) $i;
		}
		$names  = $badge ? ', ' . $key( "''" ) . ' AS bs, ' . $key( "''" ) . ' AS bl' : '';
		$zeros .= $names;
		if ( array() !== $sums || $badge ) {
			$shown  = $badge ? SqlPart::of( 'IF( cb.id IS NOT NULL AND ( c.badge_from IS NULL OR c.badge_from <= %s ) AND ( c.badge_until IS NULL OR c.badge_until > %s ), cb.id, 0 )', $now, $now ) : SqlPart::of( '0' );
			$select = SqlPart::of( "SELECT 'a' AS kind, " )->add( SqlPart::of( 'CONVERT( ' )->add( $shown )->add( ' USING utf8mb4 ) COLLATE utf8mb4_bin AS k, COUNT(*) AS n' ) );
			foreach ( $sums as $i => $sum ) {
				$select = $select->add( ', ' )->add( $sum )->add( ' AS s' . (int) $i );
			}
			if ( $badge ) {
				$select = $select->add( ', ' . $key( 'MAX( cb.slug )' ) . ' AS bs, ' . $key( 'MAX( cb.label )' ) . ' AS bl' );
			}
			$parts[] = $select->add( ' ' )->add( $from )->add( ' GROUP BY k' );
		}
		if ( in_array( 'instructor', $slugs, true ) ) {
			$parts[] = SqlPart::of( "SELECT 'i' AS kind, " . $key( 'st.user_id' ) . ' AS k, COUNT(DISTINCT st.course_id) AS n' . $zeros . ' FROM %i st WHERE st.role IN ( %d, %d ) AND st.course_id IN ( SELECT c.id ', Db::table( 'course_staff' ), StaffRole::PRINCIPAL->value, StaffRole::INSTRUCTOR->value )
				->add( $from )->add( ' ) GROUP BY st.user_id' );
		}
		if ( in_array( 'language', $slugs, true ) ) {
			$parts[] = SqlPart::of( "SELECT 'g' AS kind, " . $key( 'lp.lang' ) . ' AS k, COUNT(DISTINCT lp.object_id) AS n' . $zeros . ' FROM %i lp JOIN %i lpp ON lpp.ID = lp.post_id AND lpp.post_status = %s WHERE lp.object_type = %d AND lp.lang <> %s AND lp.object_id IN ( SELECT c.id ', Db::table( 'object_posts' ), $wpdb->posts, 'publish', ObjectType::COURSE->value, '' )
				->add( $from )->add( ' ) GROUP BY lp.lang' );
		}
		if ( in_array( 'location', $slugs, true ) ) {
			$parts[] = SqlPart::of( "SELECT 'l' AS kind, " . $key( 'v.city' ) . ' AS k, COUNT(DISTINCT x.id) AS n' . $zeros . ' FROM ( SELECT c.id, c.venue_id ' )->add( $from )->add(
				SqlPart::of(
					' ) x JOIN %i v ON v.state = %d AND v.city <> %s AND ( v.id = x.venue_id OR v.id IN ( SELECT ls.venue_id FROM %i ls WHERE ls.course_id = x.id AND ls.state = %d AND ls.venue_id IS NOT NULL ) ) GROUP BY v.city',
					Db::table( 'venues' ),
					Venue::ACTIVE,
					'',
					Db::table( 'live_sessions' ),
					SessionState::ACTIVE->value
				)
			);
		}
		if ( array() === $parts ) {
			return $out;
		}
		$totals = array_fill( 0, count( $sums ), 0 );
		$rows   = Db::rows( 1 === count( $parts ) ? $parts[0] : SqlPart::of( '( ' )->add( SqlPart::join( ' ) UNION ALL ( ', $parts ) )->add( ' )' ) );
		foreach ( $rows as $row ) {
			$n = (int) $row['n'];
			switch ( $row['kind'] ) {
				case 'a':
					foreach ( $totals as $i => $total ) {
						$totals[ $i ] = $total + (int) ( $row[ 's' . $i ] ?? 0 );
					}
					if ( $badge && (int) $row['k'] > 0 && $n > 0 ) {
						$out['badge'][ (int) $row['k'] ]       = $n;
						$out['badge_names'][ (int) $row['k'] ] = array(
							'slug'  => (string) ( $row['bs'] ?? '' ),
							'label' => (string) ( $row['bl'] ?? '' ),
						);
					}
					break;
				case 'i':
					$out['instructor'][ (int) $row['k'] ] = $n;
					break;
				case 'l':
					$out['location'][ (string) $row['k'] ] = $n;
					break;
				case 'g':
					$out['language'][ (string) $row['k'] ] = $n;
					break;
			}
		}
		foreach ( $keys as $i => $target ) {
			if ( $totals[ $i ] > 0 ) {
				$out[ $target[0] ][ $target[1] ] = $totals[ $i ];
			}
		}
		return $out;
	}

	public static function months(): array {
		$out   = array();
		$start = ( new \DateTimeImmutable( '@' . \RoosterLMS\Core\Clock::timestamp() ) )->setTimezone( wp_timezone() )->modify( 'first day of this month' );
		for ( $i = 0; $i < Catalogue::MONTHS; $i++ ) {
			$out[] = $start->modify( '+' . $i . ' month' )->format( 'Y-m' );
		}
		return $out;
	}

	private static function format_sql( array $slugs ): SqlPart {
		$values = array();
		foreach ( $slugs as $slug ) {
			$case = Delivery::from_slug( (string) $slug );
			if ( null !== $case ) {
				$values[] = $case->value;
			}
		}
		if ( array() === $values ) {
			return SqlPart::of( '' );
		}
		return SqlPart::of( ' AND c.delivery IN (' . implode( ',', array_fill( 0, count( $values ), '%d' ) ) . ')', $values );
	}

	private static function date_sql( array $months ): SqlPart {
		$test = self::occurs_sql( $months );
		return $test->is_empty() ? $test : SqlPart::of( ' AND ' )->add( $test );
	}

	private static function occurs_sql( array $months ): SqlPart {
		$ranges = array();
		foreach ( $months as $month ) {
			$range = Catalogue::month_range( (string) $month );
			if ( null !== $range ) {
				$ranges[] = SqlPart::of( '( o.starts_at >= %s AND o.starts_at < %s )', $range[0], $range[1] );
			}
		}
		if ( array() === $ranges ) {
			return SqlPart::of( '' );
		}
		global $wpdb;
		return SqlPart::of( 'EXISTS ( SELECT 1 FROM %i o JOIN %i ls ON ls.id = o.session_id WHERE ls.course_id = c.id AND ls.state = %d AND o.state = 1 AND ( ', Db::table( 'live_occurrences' ), Db::table( 'live_sessions' ), SessionState::ACTIVE->value )
			->add( SqlPart::join( ' OR ', $ranges ) )->add( ' ) )' );
	}

	private static function location_sql( array $cities ): SqlPart {
		if ( array() === $cities ) {
			return SqlPart::of( '' );
		}
		global $wpdb;
		return SqlPart::of(
			' AND EXISTS ( SELECT 1 FROM %i v WHERE v.city IN (' . implode( ',', array_fill( 0, count( $cities ), '%s' ) ) . ') AND v.state = %d AND ( v.id = c.venue_id OR v.id IN ( SELECT ls.venue_id FROM %i ls WHERE ls.course_id = c.id AND ls.state = %d AND ls.venue_id IS NOT NULL ) ) )',
			array_merge( array( Db::table( 'venues' ) ), array_values( $cities ), array( Venue::ACTIVE, Db::table( 'live_sessions' ), SessionState::ACTIVE->value ) )
		);
	}

	private static function price_sql( array $values ): SqlPart {
		$values = self::prices( $values );
		if ( array() === $values ) {
			return SqlPart::of( '' );
		}
		$any = array();
		foreach ( $values as $value ) {
			$cap = self::up_to( $value );
			if ( null !== $cap ) {
				$any[] = self::up_to_sql( $cap );
				continue;
			}
			$any[] = match ( $value ) {
				'paid' => self::sold_sql(),
				'free' => SqlPart::of( '( NOT ' )->add( self::sold_sql() )->add( SqlPart::of( ' AND c.enrol_policy = %d )', EnrolPolicy::OPEN->value ) ),
				default => SqlPart::of( '( NOT ' )->add( self::sold_sql() )->add( SqlPart::of( ' AND c.enrol_policy = %d )', EnrolPolicy::GRANTED->value ) ),
			};
		}
		return SqlPart::of( ' AND ( ' )->add( SqlPart::join( ' OR ', $any ) )->add( ' )' );
	}

	private static function up_to_sql( int $cap ): SqlPart {
		$free = SqlPart::of( '( NOT ' )->add( self::sold_sql() )->add( SqlPart::of( ' AND c.enrol_policy = %d )', EnrolPolicy::OPEN->value ) );
		if ( ! function_exists( 'WC' ) ) {
			return $free;
		}
		global $wpdb;
		return SqlPart::of( '( ' )->add( $free )->add(
			SqlPart::of(
				' OR EXISTS ( SELECT 1 FROM %i su JOIN %i pl ON pl.product_id = IF( su.variation_id > 0, su.variation_id, su.product_id ) WHERE su.target_type = %d AND su.target_id = c.id AND su.state = %d AND pl.min_price <= %d ) )',
				Db::table( 'offers' ),
				$wpdb->prefix . 'wc_product_meta_lookup',
				OfferTarget::COURSE->value,
				OfferState::ACTIVE->value,
				$cap
			)
		);
	}

	private static function sold_sql(): SqlPart {
		global $wpdb;
		return SqlPart::of( 'EXISTS ( SELECT 1 FROM %i so WHERE so.target_type = %d AND so.target_id = c.id AND so.state = %d )', Db::table( 'offers' ), OfferTarget::COURSE->value, OfferState::ACTIVE->value );
	}

	private static function rating_sql( int $stars ): SqlPart {
		return in_array( $stars, self::RATINGS, true ) ? SqlPart::of( ' AND COALESCE( cs.rating_avg, 0 ) >= %d', $stars ) : SqlPart::of( '' );
	}

	private static function instructor_sql( array $users ): SqlPart {
		$users = self::ids( $users );
		if ( array() === $users ) {
			return SqlPart::of( '' );
		}
		global $wpdb;
		return SqlPart::of(
			' AND EXISTS ( SELECT 1 FROM %i st WHERE st.course_id = c.id AND st.role IN ( %d, %d ) AND st.user_id IN (' . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ') )',
			array_merge( array( Db::table( 'course_staff' ), StaffRole::PRINCIPAL->value, StaffRole::INSTRUCTOR->value ), $users )
		);
	}

	private static function badge_sql( array $badges, string $now ): SqlPart {
		$badges = self::ids( $badges );
		if ( array() === $badges ) {
			return SqlPart::of( '' );
		}
		return SqlPart::of( ' AND cb.id IN (' . implode( ',', array_fill( 0, count( $badges ), '%d' ) ) . ')', $badges )->add( self::shown_sql( $now ) );
	}

	private static function shown_sql( string $now ): SqlPart {
		return SqlPart::of( ' AND ( c.badge_from IS NULL OR c.badge_from <= %s ) AND ( c.badge_until IS NULL OR c.badge_until > %s )', $now, $now );
	}

	private static function language_sql( array $langs ): SqlPart {
		if ( array() === $langs ) {
			return SqlPart::of( '' );
		}
		global $wpdb;
		return SqlPart::of(
			' AND EXISTS ( SELECT 1 FROM %i flp JOIN %i flpp ON flpp.ID = flp.post_id AND flpp.post_status = %s WHERE flp.object_type = %d AND flp.object_id = c.id AND flp.lang IN (' . implode( ',', array_fill( 0, count( $langs ), '%s' ) ) . ') )',
			array_merge( array( Db::table( 'object_posts' ), $wpdb->posts, 'publish', ObjectType::COURSE->value ), $langs )
		);
	}

	private static function duration_sql( array $bands ): SqlPart {
		if ( array() === $bands ) {
			return SqlPart::of( '' );
		}
		$any = array();
		foreach ( $bands as $band ) {
			$any[] = SqlPart::of( 'c.length_minutes BETWEEN %d AND %d', self::LENGTHS[ $band ][0], self::LENGTHS[ $band ][1] );
		}
		return SqlPart::of( ' AND ( ' )->add( SqlPart::join( ' OR ', $any ) )->add( ' )' );
	}

	public static function languages( array $values ): array {
		$out = array();
		foreach ( $values as $value ) {
			$value = strtolower( trim( (string) $value ) );
			if ( 1 === preg_match( '/^[a-z]{2,3}(-[a-z0-9]{2,8})?$/', $value ) && strlen( $value ) <= 12 ) {
				$out[ $value ] = true;
			}
		}
		return array_keys( $out );
	}

	public static function lengths( array $values ): array {
		return array_values( array_intersect( array_keys( self::LENGTHS ), array_map( 'strval', $values ) ) );
	}

	private static function prices( array $values ): array {
		return self::price_values( $values );
	}

	public static function price_values( array $values ): array {
		$values = array_map( 'strval', array_filter( $values, 'is_scalar' ) );
		$limits = array_values( array_unique( array_filter( $values, static fn( string $v ): bool => null !== self::up_to( $v ) ) ) );
		return array_merge( array_values( array_intersect( self::PRICES, $values ) ), $limits );
	}

	public static function up_to( string $value ): ?int {
		return 1 === preg_match( '/^' . preg_quote( self::UP_TO, '/' ) . '(\d{1,7})$/', $value, $m ) ? (int) $m[1] : null;
	}

	private static function ids( array $ids ): array {
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
	}
}
