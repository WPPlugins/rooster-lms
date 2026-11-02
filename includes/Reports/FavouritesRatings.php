<?php

namespace RoosterLMS\Reports;

use RoosterLMS\Community\ReviewState;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlName;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class FavouritesRatings {

	public const PERIODS = array( 0, 30, 90, 365 );

	public const MIN_REVIEWS = 3;

	public const TOP = 20;

	public const DEPTHS = array( 1, 3, 5, 10 );

	public function __construct(
		private readonly OrgScope $scope,
		private readonly int $org = 0,
		private readonly int $days = 0
	) {}

	public function allowed(): bool {
		if ( $this->org > 0 ) {
			return $this->scope->can_view_reports( $this->org );
		}
		return $this->scope->is_site_wide() || $this->scope->can_view_all_reports();
	}

	public function org(): int {
		return $this->org;
	}

	public function favourites(): array {
		global $wpdb;
		$from   = SqlPart::of( 'FROM %i w', Db::table( 'wishlists' ) )->add( $this->members( 'w.user_id' ) )->add( ' WHERE 1 = 1' )->add( $this->since( 'w.created_at' ) );
		$totals = Db::row( SqlPart::of( 'SELECT COUNT(*) AS saves, COUNT(DISTINCT w.course_id) AS courses, COUNT(DISTINCT w.user_id) AS savers ' )->add( $from ) ) ?? array();
		$top    = array();
		foreach ( Db::rows(
			SqlPart::of( 'SELECT w.course_id, COUNT(*) AS saves, SUM(EXISTS (SELECT 1 FROM %i e WHERE e.user_id = w.user_id AND e.course_id = w.course_id)) AS enrolled ', Db::table( 'enrolments' ) )->add( $from )->add( ' GROUP BY w.course_id ORDER BY saves DESC, w.course_id LIMIT ' . self::TOP )
		) as $row ) {
			$top[] = array(
				'course_id' => (int) $row['course_id'],
				'saves'     => (int) $row['saves'],
				'enrolled'  => (int) $row['enrolled'],
			);
		}
		return array(
			'saves'   => (int) ( $totals['saves'] ?? 0 ),
			'courses' => (int) ( $totals['courses'] ?? 0 ),
			'savers'  => (int) ( $totals['savers'] ?? 0 ),
			'top'     => $top,
		);
	}

	public function ratings(): array {
		$from   = $this->reviews_from();
		$totals = Db::row( SqlPart::of( 'SELECT COUNT(*) AS n, COUNT(DISTINCT r.course_id) AS courses, COUNT(DISTINCT r.user_id) AS reviewers, SUM(r.rating) AS total, SUM(r.rating = 1) AS n1, SUM(r.rating = 2) AS n2, SUM(r.rating = 3) AS n3, SUM(r.rating = 4) AS n4, SUM(r.rating = 5) AS n5 ' )->add( $from ) ) ?? array();
		$per    = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT r.course_id, COUNT(*) AS n, SUM(r.rating) AS total ' )->add( $from )->add( ' GROUP BY r.course_id' ) ) as $row ) {
			$n                               = (int) $row['n'];
			$per[ (int) $row['course_id'] ] = array(
				'n'       => $n,
				'average' => $n > 0 ? round( (int) $row['total'] / $n, 2 ) : 0.0,
			);
		}
		$active = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE state = %d', Db::table( 'courses' ), ObjectState::ACTIVE->value );
		$n      = (int) ( $totals['n'] ?? 0 );
		$stars  = array();
		for ( $i = 5; $i >= 1; $i-- ) {
			$stars[ $i ] = (int) ( $totals[ 'n' . $i ] ?? 0 );
		}
		$coverage = array_fill_keys( self::DEPTHS, 0 );
		foreach ( $per as $course ) {
			foreach ( self::DEPTHS as $depth ) {
				if ( $course['n'] >= $depth ) {
					++$coverage[ $depth ];
				}
			}
		}
		$list = array();
		foreach ( $per as $id => $course ) {
			$list[] = array( 'course_id' => $id ) + $course;
		}
		$rated = array_values( array_filter( $list, static fn( array $c ): bool => $c['n'] >= self::MIN_REVIEWS ) );
		$top   = $rated;
		usort( $top, static fn( array $a, array $b ): int => array( $b['average'], $b['n'], $a['course_id'] ) <=> array( $a['average'], $a['n'], $b['course_id'] ) );
		$lowest = $rated;
		usort( $lowest, static fn( array $a, array $b ): int => array( $a['average'], $b['n'], $a['course_id'] ) <=> array( $b['average'], $a['n'], $b['course_id'] ) );
		$most = $list;
		usort( $most, static fn( array $a, array $b ): int => array( $b['n'], $b['average'], $a['course_id'] ) <=> array( $a['n'], $a['average'], $b['course_id'] ) );
		return array(
			'reviews'    => $n,
			'courses'    => (int) ( $totals['courses'] ?? 0 ),
			'reviewers'  => (int) ( $totals['reviewers'] ?? 0 ),
			'average'    => $n > 0 ? round( (int) $totals['total'] / $n, 2 ) : null,
			'stars'      => $stars,
			'per_course' => $per,
			'top'        => array_slice( $top, 0, self::TOP ),
			'lowest'     => array_slice( $lowest, 0, self::TOP ),
			'most'       => array_slice( $most, 0, self::TOP ),
			'active'     => $active,
			'coverage'   => $coverage,
		);
	}

	public function by_org(): array {
		if ( $this->org > 0 ) {
			return array();
		}
		global $wpdb;
		$out   = array();
		$blank = array(
			'saves'     => 0,
			'savers'    => 0,
			'reviews'   => 0,
			'reviewers' => 0,
			'average'   => null,
		);
		foreach ( Db::rows(
			SqlPart::of( 'SELECT m.org_id, COUNT(*) AS saves, COUNT(DISTINCT w.user_id) AS savers FROM %i w JOIN %i m ON m.user_id = w.user_id AND m.left_at IS NULL WHERE 1 = 1', Db::table( 'wishlists' ), Db::table( 'org_members' ) )->add( $this->since( 'w.created_at' ) )->add( ' GROUP BY m.org_id' )
		) as $row ) {
			$out[ (int) $row['org_id'] ] = array(
				'saves'  => (int) $row['saves'],
				'savers' => (int) $row['savers'],
			) + $blank;
		}
		foreach ( Db::rows(
			SqlPart::of( 'SELECT m.org_id, COUNT(*) AS n, SUM(r.rating) AS total, COUNT(DISTINCT r.user_id) AS reviewers FROM %i r JOIN %i m ON m.user_id = r.user_id AND m.left_at IS NULL WHERE r.state = %d', Db::table( 'course_reviews' ), Db::table( 'org_members' ), ReviewState::APPROVED->value )->add( $this->since( 'r.created_at' ) )->add( ' GROUP BY m.org_id' )
		) as $row ) {
			$org                      = (int) $row['org_id'];
			$n                        = (int) $row['n'];
			$out[ $org ]              = ( $out[ $org ] ?? $blank );
			$out[ $org ]['reviews']   = $n;
			$out[ $org ]['reviewers'] = (int) $row['reviewers'];
			$out[ $org ]['average']   = $n > 0 ? round( (int) $row['total'] / $n, 2 ) : null;
		}
		ksort( $out );
		return $out;
	}

	public function comparison( array $mine ): array {
		global $wpdb;
		$out = array();
		if ( $this->org > 0 ) {
			if ( array() === $mine ) {
				return array();
			}
			foreach ( Db::rows(
				SqlPart::of( 'SELECT r.course_id, COUNT(*) AS n, SUM(r.rating) AS total FROM %i r WHERE r.state = %d', Db::table( 'course_reviews' ), ReviewState::APPROVED->value )->add( $this->since( 'r.created_at' ) )->add( SqlPart::and_in( 'r.course_id', array_keys( $mine ) ) )->add( ' GROUP BY r.course_id' )
			) as $row ) {
				$n                               = (int) $row['n'];
				$out[ (int) $row['course_id'] ] = array(
					'all'  => array(
						'n'       => $n,
						'average' => round( (int) $row['total'] / max( 1, $n ), 2 ),
					),
					'orgs' => array( $this->org => $mine[ (int) $row['course_id'] ] ),
				);
			}
			return $out;
		}
		foreach ( $mine as $course => $all ) {
			$out[ $course ] = array(
				'all'  => $all,
				'orgs' => array(),
			);
		}
		foreach ( Db::rows(
			SqlPart::of( 'SELECT m.org_id, r.course_id, COUNT(*) AS n, SUM(r.rating) AS total FROM %i r JOIN %i m ON m.user_id = r.user_id AND m.left_at IS NULL WHERE r.state = %d', Db::table( 'course_reviews' ), Db::table( 'org_members' ), ReviewState::APPROVED->value )->add( $this->since( 'r.created_at' ) )->add( ' GROUP BY m.org_id, r.course_id' )
		) as $row ) {
			$course = (int) $row['course_id'];
			$n      = (int) $row['n'];
			if ( ! isset( $out[ $course ] ) ) {
				$out[ $course ] = array(
					'all'  => null,
					'orgs' => array(),
				);
			}
			$out[ $course ]['orgs'][ (int) $row['org_id'] ] = array(
				'n'       => $n,
				'average' => round( (int) $row['total'] / max( 1, $n ), 2 ),
			);
		}
		return $out;
	}

	public function rows( callable $course_names, callable $org_names ): array {
		global $wpdb;
		$cells = array();
		$add   = static function ( int $org, int $course, array $values ) use ( &$cells ): void {
			$key           = $org . ':' . $course;
			$cells[ $key ] = array_merge(
				$cells[ $key ] ?? array(
					'org_id'    => $org,
					'course_id' => $course,
					'saves'     => 0,
					'savers'    => 0,
					'reviews'   => 0,
					'n1'        => 0,
					'n2'        => 0,
					'n3'        => 0,
					'n4'        => 0,
					'n5'        => 0,
					'total'     => 0,
				),
				$values
			);
		};
		$stars = 'SUM(r.rating = 1) AS n1, SUM(r.rating = 2) AS n2, SUM(r.rating = 3) AS n3, SUM(r.rating = 4) AS n4, SUM(r.rating = 5) AS n5';
		$join_w = $this->org > 0 ? $this->members( 'w.user_id', 'm' ) : SqlPart::of( ' JOIN %i m ON m.user_id = w.user_id AND m.left_at IS NULL', Db::table( 'org_members' ) );
		$join_r = $this->org > 0 ? $this->members( 'r.user_id', 'm' ) : SqlPart::of( ' JOIN %i m ON m.user_id = r.user_id AND m.left_at IS NULL', Db::table( 'org_members' ) );
		foreach ( Db::rows( SqlPart::of( 'SELECT m.org_id, w.course_id, COUNT(*) AS saves, COUNT(DISTINCT w.user_id) AS savers FROM %i w', Db::table( 'wishlists' ) )->add( $join_w )->add( ' WHERE 1 = 1' )->add( $this->since( 'w.created_at' ) )->add( ' GROUP BY m.org_id, w.course_id' ) ) as $row ) {
			$add(
				(int) $row['org_id'],
				(int) $row['course_id'],
				array(
					'saves'  => (int) $row['saves'],
					'savers' => (int) $row['savers'],
				)
			);
		}
		foreach ( Db::rows( SqlPart::of( 'SELECT m.org_id, r.course_id, COUNT(*) AS reviews, SUM(r.rating) AS total, ' . $stars )->add( SqlPart::of( ' FROM %i r', Db::table( 'course_reviews' ) ) )->add( $join_r )->add( SqlPart::of( ' WHERE r.state = %d', ReviewState::APPROVED->value ) )->add( $this->since( 'r.created_at' ) )->add( ' GROUP BY m.org_id, r.course_id' ) ) as $row ) {
			$add( (int) $row['org_id'], (int) $row['course_id'], self::star_values( $row ) );
		}
		if ( $this->org <= 0 ) {
			foreach ( Db::rows( SqlPart::of( 'SELECT w.course_id, COUNT(*) AS saves, COUNT(DISTINCT w.user_id) AS savers FROM %i w WHERE 1 = 1', Db::table( 'wishlists' ) )->add( $this->since( 'w.created_at' ) )->add( ' GROUP BY w.course_id' ) ) as $row ) {
				$add(
					0,
					(int) $row['course_id'],
					array(
						'saves'  => (int) $row['saves'],
						'savers' => (int) $row['savers'],
					)
				);
			}
			foreach ( Db::rows( SqlPart::of( 'SELECT r.course_id, COUNT(*) AS reviews, SUM(r.rating) AS total, ' . $stars )->add( SqlPart::of( ' FROM %i r WHERE r.state = %d', Db::table( 'course_reviews' ), ReviewState::APPROVED->value ) )->add( $this->since( 'r.created_at' ) )->add( ' GROUP BY r.course_id' ) ) as $row ) {
				$add( 0, (int) $row['course_id'], self::star_values( $row ) );
			}
		}
		ksort( $cells, SORT_NATURAL );
		$courses = $course_names( array_values( array_unique( array_map( static fn( array $c ): int => (int) $c['course_id'], $cells ) ) ) );
		$orgs    = $org_names( array_values( array_filter( array_unique( array_map( static fn( array $c ): int => (int) $c['org_id'], $cells ) ) ) ) );
		$out     = array();
		foreach ( $cells as $c ) {
			$out[] = array(
				'org_id'       => (int) $c['org_id'],
				'org_name'     => 0 === (int) $c['org_id'] ? __( 'Every organisation', 'rooster-lms' ) : (string) ( $orgs[ (int) $c['org_id'] ] ?? '' ),
				'course_id'    => (int) $c['course_id'],
				'course_title' => (string) ( $courses[ (int) $c['course_id'] ] ?? '' ),
				'saves'        => (int) $c['saves'],
				'savers'       => (int) $c['savers'],
				'reviews'      => (int) $c['reviews'],
				'n1'           => (int) $c['n1'],
				'n2'           => (int) $c['n2'],
				'n3'           => (int) $c['n3'],
				'n4'           => (int) $c['n4'],
				'n5'           => (int) $c['n5'],
				'average'      => (int) $c['reviews'] > 0 ? round( (int) $c['total'] / (int) $c['reviews'], 2 ) : null,
			);
		}
		return $out;
	}

	private function reviews_from(): SqlPart {
		global $wpdb;
		return SqlPart::of( 'FROM %i r', Db::table( 'course_reviews' ) )->add( $this->members( 'r.user_id' ) )->add( SqlPart::of( ' WHERE r.state = %d', ReviewState::APPROVED->value ) )->add( $this->since( 'r.created_at' ) );
	}

	private function members( string $user, string $alias = 'rlm' ): SqlPart {
		if ( $this->org <= 0 ) {
			return SqlPart::of( '' );
		}
		global $wpdb;
		$a = SqlName::alias( $alias );
		return SqlPart::of( ' JOIN %i ', Db::table( 'org_members' ) )->add( $a . ' ON ' . $a . '.user_id = ' . SqlName::column( $user ) . ' AND ' . $a )->add( SqlPart::of( '.org_id = %d AND ', $this->org ) )->add( $a . '.left_at IS NULL' )->add( $this->scope->member_where( $this->org, $alias, OrgScope::REPORT_MASK ) );
	}

	private function since( string $column ): SqlPart {
		if ( $this->days <= 0 || ! in_array( $this->days, self::PERIODS, true ) ) {
			return SqlPart::of( '' );
		}
		global $wpdb;
		return SqlPart::of( ' AND ' . SqlName::column( $column ) )->add( SqlPart::of( ' >= %s', gmdate( 'Y-m-d H:i:s', Clock::timestamp() - $this->days * DAY_IN_SECONDS ) ) );
	}

	private static function star_values( array $row ): array {
		return array(
			'reviews' => (int) $row['reviews'],
			'total'   => (int) $row['total'],
			'n1'      => (int) $row['n1'],
			'n2'      => (int) $row['n2'],
			'n3'      => (int) $row['n3'],
			'n4'      => (int) $row['n4'],
			'n5'      => (int) $row['n5'],
		);
	}
}
