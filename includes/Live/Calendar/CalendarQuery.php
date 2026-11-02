<?php

namespace RoosterLMS\Live\Calendar;

use RoosterLMS\Content\Delivery;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\SessionState;
use RoosterLMS\Venues\Venue;

defined( 'ABSPATH' ) || exit;

final class CalendarQuery {

	public const LIMIT = 1000;

	public const COLUMNS = array( 'o_id', 'o_starts_at', 'o_ends_at', 'o_state', 'o_provider_ref', 'c_state', 'c_visibility', 'v_id', 'v_name', 'v_city', 'cat' );

	public function __construct(
		public readonly CalendarScope $scope,
		public readonly CalendarRange $range,
		public readonly CalendarFilters $filters
	) {}

	public function rows(): array {
		global $wpdb;
		$visible = $this->scope->where_sql();
		if ( null === $visible ) {
			return array(
				'rows'      => array(),
				'truncated' => false,
			);
		}
		$sql  = SqlPart::of( 'SELECT /* outside-tx */ ' )->add( self::select_sql() )->add( ', ' )->add( $this->cta_columns_sql() )->add( ' ' )->add( self::from_sql() )->add( ' WHERE ' )->add( $visible )->add( ' AND ' )->add( $this->state_sql() )->add( ' AND ' )->add( $this->span_sql() )->add( $this->filters->sql( $this->scope ) )->add( SqlPart::of( ' ORDER BY o.starts_at, o.id LIMIT %d', self::LIMIT + 1 ) );
		$rows = Db::rows( $sql );
		$truncated = count( $rows ) > self::LIMIT;
		return array(
			'rows'      => $truncated ? array_slice( $rows, 0, self::LIMIT ) : $rows,
			'truncated' => $truncated,
		);
	}

	public function cta_columns_sql(): SqlPart {
		global $wpdb;
		$may_join = SqlPart::of( '0' );
		if ( CalendarScope::PUBLIC === $this->scope->scope && $this->scope->user_id > 0 ) {
			$may_join = SqlPart::of( '( CASE WHEN ' )->add( \RoosterLMS\Domain\Services::live_visibility()->sql_for_user( $this->scope->user_id, 's' ) )->add( ' THEN 1 ELSE 0 END )' );
		}
		return SqlPart::of( 'c.enrol_policy AS c_policy, c.capacity AS c_capacity, ( SELECT cst.learners FROM %i cst WHERE cst.course_id = c.id ) AS c_learners, ', Db::table( 'course_stats' ) )->add( $may_join )->add( ' AS may_join' );
	}

	public static function select_sql(): SqlPart {
		return SqlPart::of( 's.id, s.unit_id, s.placement, s.course_id, s.provider, s.provider_ref, s.eroom_post_id, s.timezone, s.starts_local, s.starts_at, s.duration_min, s.rrule, s.ends_at,' . " '' AS join_url, '' AS host_url, '' AS password, '' AS stream_url, '' AS studio_url," . ' s.join_before_min, s.orgs_only, s.options, s.state, s.created_by, s.created_at, s.updated_at, s.venue_id, s.delivery, s.capacity,' . ' o.id AS o_id, o.starts_at AS o_starts_at, o.ends_at AS o_ends_at, o.state AS o_state, o.provider_ref AS o_provider_ref,' . ' c.state AS c_state, c.visibility AS c_visibility,' . ' vn.id AS v_id, vn.name AS v_name, vn.city AS v_city, ' )->add( CalendarColours::category_sql( 's' ) )->add( ' AS cat' );
	}

	public static function from_sql(): SqlPart {
		global $wpdb;
		return SqlPart::of(
			'FROM %i o JOIN %i s ON s.id = o.session_id LEFT JOIN %i c ON c.id = s.course_id LEFT JOIN %i vn ON vn.id = COALESCE( s.venue_id, CASE WHEN s.delivery <> %d THEN c.venue_id END ) AND vn.state = %d',
			Db::table( 'live_occurrences' ),
			Db::table( 'live_sessions' ),
			Db::table( 'courses' ),
			Db::table( 'venues' ),
			Delivery::ONLINE->value,
			Venue::ACTIVE
		);
	}

	public function state_sql(): SqlPart {
		global $wpdb;
		if ( $this->filters->cancelled && $this->scope->allows_cancelled() ) {
			return SqlPart::of( 's.state IN (%d, %d) AND o.state IN (%d, %d)', SessionState::ACTIVE->value, SessionState::CANCELLED->value, Occurrence::SCHEDULED, Occurrence::CANCELLED );
		}
		return SqlPart::of( 's.state = %d AND o.state = %d', SessionState::ACTIVE->value, Occurrence::SCHEDULED );
	}

	public function span_sql(): SqlPart {
		global $wpdb;
		return SqlPart::of( 'o.ends_at > %s AND o.starts_at < %s AND o.starts_at > %s', $this->range->utc_start(), $this->range->utc_end(), $this->range->utc_lower_bound() );
	}
}
