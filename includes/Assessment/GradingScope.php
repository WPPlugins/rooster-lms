<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Data\SqlName;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\OrgUnitRepository;

defined( 'ABSPATH' ) || exit;

final class GradingScope {

	public function __construct( public readonly bool $site, public readonly array $org_ids, public readonly array $course_ids, public readonly array $units = array(), public readonly array $multi = array() ) {}

	public function is_empty(): bool {
		return ! $this->site && array() === $this->org_ids && array() === $this->course_ids && array() === $this->units;
	}

	public function covers( int $org_id ): bool {
		return $this->site || ( $org_id > 0 && ( in_array( $org_id, $this->org_ids, true ) || isset( $this->units[ $org_id ] ) ) );
	}

	public function member_where( int $org_id, string $column ): SqlPart {
		if ( $this->site || in_array( $org_id, $this->org_ids, true ) ) {
			return SqlPart::of( '' );
		}
		if ( in_array( $org_id, $this->multi, true ) && str_ends_with( $column, '.location_id' ) ) {
			return OrgScope::placed_where( $org_id, substr( $column, 0, -strlen( '.location_id' ) ), $this->units[ $org_id ] ?? array() );
		}
		return OrgUnitRepository::subtree_where( $column, $this->units[ $org_id ] ?? array() );
	}

	public function orgs_sql( string $alias ): SqlPart {
		if ( $this->site ) {
			return SqlPart::of( '' );
		}
		global $wpdb;
		$alias = SqlName::alias( $alias );
		$parts = array();
		$orgs  = CourseRepository::ids( $this->org_ids );
		if ( array() !== $orgs ) {
			$parts[] = SqlPart::of( $alias . '.org_id IN (' )->add( SqlPart::of( implode( ',', array_fill( 0, count( $orgs ), '%d' ) ), $orgs ) )->add( ')' );
		}
		foreach ( $this->units as $org_id => $units ) {
			$units = CourseRepository::ids( $units );
			if ( (int) $org_id > 0 && array() !== $units ) {
				$placed  = in_array( (int) $org_id, $this->multi, true ) ? OrgScope::placed_where( (int) $org_id, $alias, $units ) : OrgUnitRepository::subtree_where( $alias . '.location_id', $units );
				$parts[] = SqlPart::of( '( ' . $alias )->add( SqlPart::of( '.org_id = %d', (int) $org_id ) )->add( $placed )->add( ' )' );
			}
		}
		if ( array() === $parts ) {
			return SqlPart::of( '' );
		}
		return 1 === count( $parts ) ? $parts[0] : SqlPart::of( '( ' )->add( SqlPart::join( ' OR ', $parts ) )->add( ' )' );
	}
}
