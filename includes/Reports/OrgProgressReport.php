<?php

namespace RoosterLMS\Reports;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\I18n\Fold;
use RoosterLMS\Core\Clock;
use RoosterLMS\Orgs\Branch;
use RoosterLMS\Orgs\Membership;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\OrgUnitRepository;
use RoosterLMS\Orgs\PlacementRepository;
use RoosterLMS\Orgs\StaffStatus;
use RoosterLMS\Orgs\SteeringResolver;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class OrgProgressReport {

	public const FULL_SORT_LIMIT = 5000;

	public const MAX_PER_PAGE = 200;

	private const CHUNK_LEARNERS = 250;

	private const FORMER_COLUMNS = 'e.user_id, e.course_id, e.enrolled_at, e.ended_at, p.status, p.percent, p.items_done, p.items_total, p.started_at, p.completed_at, p.last_activity_at';

	private const MEMBER_COLUMNS = 'm.job_role_id AS rl_job_role, m.location_id AS rl_location, m.status AS rl_member_status, m.active_until AS rl_active_until, m.left_at AS rl_left_at, m.user_id AS rl_member';

	private ?OrgScope $viewer = null;

	private array $driven = array();

	private const ORDER = array(
		'name'         => 'pe.name_key',
		'status'       => 'p.status',
		'percent'      => 'p.percent',
		'completed_at' => 'p.completed_at',
		'enrolled_at'  => 'e.enrolled_at',
	);

	public function page( OrgScope $scope, ReportQuery $q ): ReportPage {
		$scope->require_reports( $q->org_id );
		if ( ! isset( self::ORDER[ $q->orderby ] ) || ! in_array( $q->order, array( 'asc', 'desc' ), true ) ) {
			DomainError::raise( ErrorCode::INVALID );
		}
		self::check_staff( $q );
		$unit     = $this->unit_where( $scope, $q->org_id );
		$per_page = max( 1, min( self::MAX_PER_PAGE, $q->per_page ) );
		$page     = max( 1, $q->page );
		$offset   = ( $page - 1 ) * $per_page;
		$term     = Fold::fold( $q->search );
		$courses  = $q->course_list();
		$counts = $q->known_counts ?? $this->counts_query( $q->org_id, $courses, $unit );
		if ( $q->not_assigned && array() !== $courses ) {
			return $this->not_assigned_page( $q, $term, $counts, $per_page, $page, $unit );
		}
		if ( $q->former ) {
			return $this->former_page( $q, $term, $counts, $per_page, $page, $unit );
		}
		$limited  = array() === $courses && $counts->assigned > self::FULL_SORT_LIMIT;
		$orderby  = $limited ? 'name' : $q->orderby;
		$order    = $limited && 'name' !== $q->orderby ? 'asc' : $q->order;
		$dir      = 'desc' === $order ? 'DESC' : 'ASC';
		$users    = array();
		$matching = $this->total_from_counts( $counts, $q->status_list() );
		if ( 'name' === $orderby && array() === $courses && '' === $term && ! $q->has_member_filter() && array() === $q->user_list() && ! self::deep_filtered( $counts, $matching, $offset + $per_page ) ) {
			$rows = $this->learner_first_rows( $q, $dir, $offset, $per_page, $counts->assigned, $matching, $unit );
			foreach ( $rows as $row ) {
				if ( null !== $row['display_name'] ) {
					$users[ (int) $row['user_id'] ] = array(
						'display_name' => (string) $row['display_name'],
						'user_email'   => (string) $row['user_email'],
					);
				}
			}
			$total = $matching;
		} else {
			$from = $this->from( $q, $term, false, $unit );
			$rows  = Db::rows(
				SqlPart::of( 'SELECT g.user_id, g.course_id, g.granted_at, e.enrolled_at, p.status, p.percent, p.items_done, p.items_total, p.started_at, p.completed_at, p.last_activity_at, u.display_name, u.user_email, ' )->add( $this->member_columns( $q->org_id ) )->add( $this->steers_column( $q->org_id ) )->add( ' ' )->add( $this->from( $q, $term, true, $unit ) )->add( ' ORDER BY ' . $this->order_key( $q->org_id, $orderby ) . ' ' . $dir . ', g.user_id ASC, g.course_id ASC' )->add( self::limit( $per_page, $offset ) )
			);
			$total = '' === $term && ! $q->has_member_filter() && array() === $q->user_list() ? $matching : ( $q->known_total ?? (int) Db::value( SqlPart::of( 'SELECT COUNT(*) ' )->add( $from ) ) );
			foreach ( $rows as $row ) {
				if ( null !== $row['display_name'] ) {
					$users[ (int) $row['user_id'] ] = array(
						'display_name' => (string) $row['display_name'],
						'user_email'   => (string) $row['user_email'],
					);
				}
			}
		}
		$out = $this->build_rows( $q, $rows, $users );
		return new ReportPage( $out, $total, (int) ceil( $total / $per_page ), $counts, $orderby, $limited );
	}

	public function learner_chunk( OrgScope $scope, ReportQuery $q, ?array $after, int $limit ): array {
		$scope->require_reports( $q->org_id );
		self::check_staff( $q );
		$unit = $this->unit_where( $scope, $q->org_id );
		global $wpdb;
		$limit = max( 1, min( 1000, $limit ) );
		if ( $unit->is_empty() && ! $q->former && ! ( $q->not_assigned && array() !== $q->course_list() ) && false !== ( $this->driven[ $q->org_id ] ?? null ) ) {
			$chunk = $this->whole_org_chunk( $q, $after, $limit );
			if ( null !== $chunk ) {
				return $chunk;
			}
		}
		$sql   = SqlPart::of( 'SELECT t.user_id, COALESCE(pe.name_key, %s) AS name_key FROM ( ', '' )->add( $this->learner_grants( $q->org_id, $unit, 'g.user_id' ) )->add( SqlPart::of(
				' GROUP BY g.user_id
				) t
				LEFT JOIN %i pe ON pe.user_id = t.user_id',
				Db::table( 'people' )
			) );
		$where = array();
		if ( null !== $after ) {
			$where[] = SqlPart::of( '( COALESCE(pe.name_key, %s) > %s OR ( COALESCE(pe.name_key, %s) = %s AND t.user_id > %d ) )', '', (string) $after[0], '', (string) $after[0], (int) $after[1] );
		}
		$term = Fold::fold( $q->search );
		if ( '' !== $term ) {
			$where[] = SqlPart::of( 'pe.name_key LIKE %s', '% ' . $wpdb->esc_like( $term ) . '%' );
		}
		$learners = SqlPart::and_in( 't.user_id', $q->user_list() );
		if ( ! $learners->is_empty() ) {
			$where[] = $learners->strip_prefix( ' AND ' );
		}
		if ( $q->not_assigned && array() !== $q->course_list() ) {
			return $this->not_assigned_chunk( $q, $term, $after, $limit, $unit );
		}
		if ( $q->former ) {
			return $this->former_chunk( $q, $term, $after, $limit, $unit );
		}
		$learners = Db::rows(
			$sql->add( array() === $where ? SqlPart::of( '' ) : SqlPart::of( ' WHERE ' )->add( SqlPart::join( ' AND ', $where ) ) )->add( SqlPart::of( ' ORDER BY name_key ASC, t.user_id ASC LIMIT %d', $limit ) )
		);
		$ids      = array_map( static fn( array $l ): int => (int) $l['user_id'], $learners );
		$rows     = $this->rows_for_learners( $q, $ids, $unit );
		$users    = array();
		foreach ( $rows as $row ) {
			if ( null !== $row['display_name'] ) {
				$users[ (int) $row['user_id'] ] = array(
					'display_name' => (string) $row['display_name'],
					'user_email'   => (string) $row['user_email'],
				);
			}
		}
		$out  = $this->build_rows( $q, $rows, $users );
		$last = end( $learners );
		return array(
			'rows' => $out,
			'next' => count( $learners ) === $limit && false !== $last ? array( (string) $last['name_key'], (int) $last['user_id'] ) : null,
		);
	}

	public function columns( int $org_id ): array {
		$columns = array(
			'name'          => __( 'Name', 'rooster-lms' ),
			'email'         => __( 'E-mail', 'rooster-lms' ),
			'job_role'      => __( 'Job role', 'rooster-lms' ),
			'location'      => __( 'Location', 'rooster-lms' ),
			'staff_status'  => __( 'Staff status', 'rooster-lms' ),
			'course'        => __( 'Course', 'rooster-lms' ),
			'status'        => __( 'Status', 'rooster-lms' ),
			'percent'       => __( 'Progress (%)', 'rooster-lms' ),
			'items'         => __( 'Items done', 'rooster-lms' ),
			'enrolled_at'   => __( 'Enrolled', 'rooster-lms' ),
			'started_at'    => __( 'Started', 'rooster-lms' ),
			'completed_at'  => __( 'Completed', 'rooster-lms' ),
			'last_activity' => __( 'Last activity', 'rooster-lms' ),
		);
		$filtered = apply_filters( 'rooster_lms_report_columns', $columns, $org_id );
		$out      = array();
		foreach ( is_array( $filtered ) ? $filtered : $columns as $key => $label ) {
			$key = sanitize_key( (string) $key );
			if ( '' !== $key ) {
				$out[ $key ] = wp_strip_all_tags( (string) $label );
			}
		}
		return $out;
	}

	private function build_rows( ReportQuery $q, array $rows, array $users ): array {
		if ( array() === $rows ) {
			return array();
		}
		$courses = array_values( array_unique( array_map( static fn( array $r ): int => (int) $r['course_id'], $rows ) ) );
		$posts   = Services::posts()->for_objects( ObjectType::COURSE, $courses, $q->lang, false );
		$scoped = Services::progress_repo()->scoped()->for_pairs( array_map( static fn( array $r ): array => array( (int) $r['user_id'], (int) $r['course_id'] ), $rows ) );
		$today  = null;
		$out    = array();
		foreach ( $rows as $row ) {
			$user_id   = (int) $row['user_id'];
			$course_id = (int) $row['course_id'];
			$user      = $users[ $user_id ] ?? null;
			$post_id   = $posts[ $course_id ] ?? 0;
			$member    = null !== ( $row['rl_member'] ?? null ) && null === ( $row['rl_left_at'] ?? null );
			$staff     = '';
			if ( $member ) {
				$today = null === $today && null !== ( $row['rl_active_until'] ?? null ) ? Clock::org_today( $q->org_id ) : $today;
				$staff = StaffStatus::effective(
					Membership::from_row(
						array(
							'org_id'       => $q->org_id,
							'user_id'      => $user_id,
							'roles'        => 1,
							'status'       => (int) $row['rl_member_status'],
							'joined_at'    => '',
							'left_at'      => null,
							'added_by'     => 0,
							'active_until' => $row['rl_active_until'] ?? null,
						)
					),
					(string) $today
				);
			}
			$steers = ! isset( $row['rl_steers'] ) || 1 === (int) $row['rl_steers'];
			$out[]  = new ReportRow(
				$user_id,
				$course_id,
				/* translators: %d: user ID. */
				null === $user ? sprintf( __( 'Deleted user #%d', 'rooster-lms' ), $user_id ) : $user['display_name'],
				null === $user ? '' : $user['user_email'],
				/* translators: %d: course ID. */
				$post_id > 0 ? Services::posts()->title( $post_id ) : sprintf( __( 'Unavailable course #%d', 'rooster-lms' ), $course_id ),
				$post_id > 0 ? Services::posts()->permalink( $post_id ) : '',
				ProgressStatus::tryFrom( (int) $row['status'] ) ?? ProgressStatus::NOT_STARTED,
				(int) $row['percent'],
				$steers ? (int) $row['items_done'] : null,
				$steers ? (int) $row['items_total'] : null,
				(string) $row['granted_at'],
				$steers ? (string) $row['enrolled_at'] : '',
				null === $row['started_at'] ? null : (string) $row['started_at'],
				null === $row['completed_at'] ? null : (string) $row['completed_at'],
				null === $row['last_activity_at'] ? null : (string) $row['last_activity_at'],
				$member ? (int) $row['rl_job_role'] : 0,
				$member ? (int) $row['rl_location'] : 0,
				$staff,
				array(),
				true,
				$scoped[ $user_id . ':' . $course_id ] ?? null,
				$member ? PlacementRepository::units_from_row( $row ) : null
			);
		}
		$cells = apply_filters( 'rooster_lms_report_cells', array(), $q->org_id, $out );
		if ( is_array( $cells ) && array() !== $cells ) {
			foreach ( $out as $i => $report_row ) {
				$extra = $cells[ $report_row->user_id . ':' . $report_row->course_id ] ?? null;
				if ( is_array( $extra ) ) {
					$out[ $i ] = $report_row->with_extra( $extra );
				}
			}
		}
		return $out;
	}

	private function member_where( ReportQuery $q, SqlPart $unit = new SqlPart(), bool $set = true ): SqlPart {
		if ( ! $q->has_member_filter() && $unit->is_empty() ) {
			return SqlPart::of( '' );
		}
		$units = $q->unit_list();
		$multi = null !== $this->viewer && $this->viewer->multi_unit( $q->org_id );
		$sql = SqlPart::of( ' AND m.user_id IS NOT NULL AND m.left_at IS NULL' );
		$sql = $sql->add( SqlPart::and_in( 'm.job_role_id', $q->job_role_list() )->add( array() === $units || $multi ? SqlPart::of( '' ) : OrgUnitRepository::subtree_where( 'm.location_id', $units ) ) );
		if ( array() !== $q->staff_list() ) {
			$sql = $sql->add( StaffStatus::where_any( 'm', $q->staff_list(), Clock::org_today( $q->org_id ) ) );
		}
		if ( $multi ) {
			$filter = array() === $units ? null : $units;
			return $sql->add( $set ? Branch::where( $this->viewer, $q->org_id, 'm', OrgScope::REPORT_MASK, $filter ) : $this->viewer->member_where( $q->org_id, 'm', OrgScope::REPORT_MASK, $filter ) );
		}
		return $sql->add( $unit );
	}

	private function member_columns( int $org_id ): SqlPart {
		if ( null === $this->viewer || ! $this->viewer->multi_unit( $org_id ) ) {
			return SqlPart::of( self::MEMBER_COLUMNS );
		}
		$scope = $this->viewer->unit_scope( $org_id, OrgScope::REPORT_MASK );
		$expr  = Services::placement_repo()->first_unit_sql( 'm', $scope );
		list( $before, $after ) = explode( 'm.location_id AS rl_location', self::MEMBER_COLUMNS, 2 );
		return SqlPart::of( $before )->add( $expr )->add( ' AS rl_location' . $after . ', ' )->add( Services::placement_repo()->units_in_scope_columns( 'm', $scope ) );
	}

	private function steers_column( int $org_id ): SqlPart {
		if ( null === $this->viewer || ! $this->viewer->multi_org( $org_id ) ) {
			return SqlPart::of( '' );
		}
		return SqlPart::of( ', ( NOT ' )->add( SteeringResolver::multi_member_sql( 'g.user_id', 'g.org_id' ) )->add( ' OR ' )->add( SteeringResolver::steer_sql( 'p', 'g.user_id', 'g.course_id' ) )->add( ' = g.org_id ) AS rl_steers' );
	}

	private function order_key( int $org_id, string $orderby ): string {
		if ( 'enrolled_at' === $orderby && null !== $this->viewer && $this->viewer->multi_org( $org_id ) ) {
			return 'g.granted_at';
		}
		return self::ORDER[ $orderby ];
	}

	private function unit_where( OrgScope $scope, int $org_id ): SqlPart {
		$this->viewer = $scope;
		return $scope->member_where( $org_id, 'm', OrgScope::REPORT_MASK );
	}

	private function learner_grants( int $org_id, SqlPart $unit, string $columns ): SqlPart {
		global $wpdb;
		$source = $unit->is_empty() || null === $this->viewer || ! $this->viewer->multi_unit( $org_id ) ? null : Branch::source( $this->viewer, $org_id, OrgScope::REPORT_MASK );
		if ( null === $source ) {
			$members = $unit->is_empty() ? SqlPart::of( '' ) : SqlPart::of( ' AND g.user_id IN (SELECT m.user_id FROM %i m WHERE m.org_id = %d AND m.left_at IS NULL', Db::table( 'org_members' ), $org_id )->add( $unit )->add( ')' );
			return SqlPart::of( 'SELECT ' . $columns )->add( SqlPart::of( ' FROM %i g FORCE INDEX (by_org_user) WHERE g.org_id = %d AND g.revoked_at IS NULL', Db::table( 'grants' ), $org_id ) )->add( $members );
		}
		return SqlPart::of( 'SELECT ' . $columns . ' FROM' )->add( $source )->add( SqlPart::of( ' STRAIGHT_JOIN %i g FORCE INDEX (by_org_user) ON g.org_id = %d AND g.user_id = rls.user_id AND g.revoked_at IS NULL WHERE 1 = 1', Db::table( 'grants' ), $org_id ) );
	}

	private static function check_staff( ReportQuery $q ): void {
		if ( array() !== array_diff( $q->staff_list(), StaffStatus::ALL ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'staff_status' ) );
		}
	}

	public function course_sorts_only( OrgScope $scope, int $org_id ): bool {
		return $this->counts( $scope, $org_id )->assigned > self::FULL_SORT_LIMIT;
	}

	private static function deep_filtered( ReportCounts $counts, int $matching, int $reach ): bool {
		if ( $matching >= $counts->assigned || $matching <= 0 ) {
			return false;
		}
		return $reach * $counts->assigned / $matching > 0.4 * $counts->assigned;
	}

	private function member_driven( int $org_id, ?int $assigned = null ): bool {
		unset( $assigned );
		if ( ! isset( $this->driven[ $org_id ] ) ) {
			$this->counts_query( $org_id, array() );
		}
		return $this->driven[ $org_id ] ?? false;
	}

	private function whole_org_learners( int $org_id, string $dir, ?array $after, int $limit, string $term = '', array $users = array(), bool $check = false ): array {
		global $wpdb;
		$desc = 'DESC' === $dir;
		$ok  = $check ? SqlPart::of( ',' )->add( UnitRollup::stored_assigned_sql( $org_id ) )->add( SqlPart::of( ' = ( SELECT COALESCE(SUM(rloc.assigned), 0) FROM %i rloc WHERE rloc.org_id = %d ) AS rl_ok', Db::table( 'org_course_stats' ), $org_id ) ) : SqlPart::of( '' );
		$sql = SqlPart::of( 'SELECT m.user_id, m.name_key, ( SELECT COUNT(*) FROM %i g WHERE g.org_id = m.org_id AND g.user_id = m.user_id AND g.revoked_at IS NULL ) AS n', Db::table( 'grants' ) )->add( $ok )->add( SqlPart::of( ' FROM %i m FORCE INDEX (by_org_name) WHERE m.org_id = %d AND m.left_at IS NULL', Db::table( 'org_members' ), $org_id ) );
		if ( null !== $after ) {
			$sql = $sql->add( $desc
				? SqlPart::of( ' AND ( m.name_key < %s OR ( m.name_key = %s AND m.user_id < %d ) )', (string) $after[0], (string) $after[0], (int) $after[1] )
				: SqlPart::of( ' AND ( m.name_key > %s OR ( m.name_key = %s AND m.user_id > %d ) )', (string) $after[0], (string) $after[0], (int) $after[1] ) );
		}
		if ( '' !== $term ) {
			$sql = $sql->add( SqlPart::of( ' AND m.name_key LIKE %s', '% ' . $wpdb->esc_like( $term ) . '%' ) );
		}
		$sql = $sql->add( SqlPart::and_in( 'm.user_id', $users ) );
		$rows = Db::rows( $sql->add( ' HAVING n > 0 ORDER BY m.name_key ' . ( $desc ? 'DESC' : 'ASC' ) . ', m.user_id ' . ( $desc ? 'DESC' : 'ASC' ) )->add( SqlPart::of( ' LIMIT %d', max( 1, $limit ) ) ) );
		return array_map(
			static fn( array $r ): array => array(
				'user_id'  => (int) $r['user_id'],
				'n'        => (int) $r['n'],
				'name_key' => (string) $r['name_key'],
				'ok'       => ! isset( $r['rl_ok'] ) || 1 === (int) $r['rl_ok'],
			),
			$rows
		);
	}

	private function whole_org_chunk( ReportQuery $q, ?array $after, int $limit ): ?array {
		$known    = isset( $this->driven[ $q->org_id ] );
		$learners = $this->whole_org_learners( $q->org_id, 'ASC', $after, $limit, Fold::fold( $q->search ), $q->user_list(), ! $known );
		if ( ! $known ) {
			if ( array() === $learners || ! $learners[0]['ok'] ) {
				$this->driven[ $q->org_id ] = false;
				return null;
			}
			$this->driven[ $q->org_id ] = true;
		}
		$rows  = $this->rows_for_learners( $q, array_column( $learners, 'user_id' ) );
		$users = array();
		foreach ( $rows as $row ) {
			if ( null !== $row['display_name'] ) {
				$users[ (int) $row['user_id'] ] = array(
					'display_name' => (string) $row['display_name'],
					'user_email'   => (string) $row['user_email'],
				);
			}
		}
		$last = end( $learners );
		return array(
			'rows' => $this->build_rows( $q, $rows, $users ),
			'next' => count( $learners ) === $limit && false !== $last ? array( $last['name_key'], $last['user_id'] ) : null,
		);
	}

	private function learner_first_rows( ReportQuery $q, string $dir, int $offset, int $per_page, int $assigned, int $matching, SqlPart $unit = new SqlPart() ): array {
		global $wpdb;
		$plain = array() === $q->status_list();
		$whole = $unit->is_empty() && $this->member_driven( $q->org_id, $assigned );
		if ( $whole && ! $plain ) {
			return $this->whole_org_filtered( $q, $dir, $offset, $per_page, $assigned, $matching );
		}
		$learners = $whole
			? $this->whole_org_learners( $q->org_id, $dir, null, $offset + $per_page )
			: Db::rows(
				SqlPart::of( 'SELECT t.user_id, t.n FROM ( ' )->add( $this->learner_grants( $q->org_id, $unit, 'g.user_id, COUNT(*) AS n' ) )->add( SqlPart::of(
					' GROUP BY g.user_id
					) t
					LEFT JOIN %i pe ON pe.user_id = t.user_id',
					Db::table( 'people' )
				) )->add( ( 'DESC' === $dir ? ' ORDER BY pe.name_key DESC, t.user_id ASC' : ' ORDER BY pe.name_key ASC, t.user_id ASC' ) )->add( $plain ? SqlPart::of( ' LIMIT %d', $offset + $per_page ) : SqlPart::of( '' ) )
			);
		if ( $plain ) {
			$chosen = array();
			$skip   = $offset;
			$have   = 0;
			$first  = 0;
			foreach ( $learners as $learner ) {
				$n = (int) $learner['n'];
				if ( array() === $chosen && $skip >= $n ) {
					$skip -= $n;
					continue;
				}
				if ( array() === $chosen ) {
					$first = $skip;
				}
				$chosen[] = (int) $learner['user_id'];
				$have    += $n;
				if ( $have - $first >= $per_page ) {
					break;
				}
			}
			return array_slice( $this->rows_for_learners( $q, $chosen, $unit ), $first, $per_page );
		}
		$ids      = array_map( static fn( array $l ): int => (int) $l['user_id'], $learners );
		$share    = max( 1, $matching ) / max( 1, $assigned );
		$per_user = max( 1, $assigned ) / max( 1, count( $ids ) );
		$out      = array();
		$skip     = $offset;
		$at       = 0;
		$all      = count( $ids );
		while ( $at < $all ) {
			$wanted = $skip + $per_page - count( $out );
			$size   = (int) min( self::CHUNK_LEARNERS, max( 8, ceil( 1.5 * $wanted / $share / $per_user ) ) );
			$rows   = $this->rows_for_learners( $q, array_slice( $ids, $at, $size ), $unit );
			$at    += $size;
			if ( $skip >= count( $rows ) ) {
				$skip -= count( $rows );
				continue;
			}
			foreach ( array_slice( $rows, $skip ) as $row ) {
				$out[] = $row;
				if ( count( $out ) >= $per_page ) {
					return $out;
				}
			}
			$skip = 0;
		}
		return $out;
	}

	private function whole_org_filtered( ReportQuery $q, string $dir, int $offset, int $per_page, int $assigned, int $matching ): array {
		$share = max( 1, $matching ) / max( 1, $assigned );
		$out   = array();
		$skip  = $offset;
		$after = null;
		while ( true ) {
			$wanted   = $skip + $per_page - count( $out );
			$size     = (int) min( self::CHUNK_LEARNERS, max( 8, ceil( 1.5 * $wanted / $share ) ) );
			$learners = $this->whole_org_learners( $q->org_id, $dir, $after, $size );
			if ( array() === $learners ) {
				return $out;
			}
			$last  = end( $learners );
			$after = array( $last['name_key'], $last['user_id'] );
			$rows  = $this->rows_for_learners( $q, array_column( $learners, 'user_id' ) );
			if ( $skip >= count( $rows ) ) {
				$skip -= count( $rows );
			} else {
				foreach ( array_slice( $rows, $skip ) as $row ) {
					$out[] = $row;
					if ( count( $out ) >= $per_page ) {
						return $out;
					}
				}
				$skip = 0;
			}
			if ( count( $learners ) < $size ) {
				return $out;
			}
		}
	}

	private function rows_for_learners( ReportQuery $q, array $user_ids, SqlPart $unit = new SqlPart() ): array {
		if ( array() === $user_ids ) {
			return array();
		}
		global $wpdb;
		$select   = SqlPart::of( 'SELECT g.user_id, g.course_id, g.granted_at, e.enrolled_at, p.status, p.percent, p.items_done, p.items_total, p.started_at, p.completed_at, p.last_activity_at, u.display_name, u.user_email, ' )->add( $this->member_columns( $q->org_id ) )->add( $this->steers_column( $q->org_id ) );
		$sql      = $select->add( SqlPart::of(
			'
			FROM %i g FORCE INDEX (by_org_user)
			JOIN %i e ON e.user_id = g.user_id AND e.course_id = g.course_id
			JOIN %i p ON p.user_id = g.user_id AND p.course_id = g.course_id AND p.cycle = e.cycle
			LEFT JOIN %i u ON u.ID = g.user_id
			LEFT JOIN %i m ON m.org_id = g.org_id AND m.user_id = g.user_id
			WHERE g.org_id = %d AND g.revoked_at IS NULL AND g.user_id IN (' . implode( ',', array_fill( 0, count( $user_ids ), '%d' ) ) . ')',
			array_merge( array( Db::table( 'grants' ), Db::table( 'enrolments' ), Db::table( 'progress' ), $wpdb->users, Db::table( 'org_members' ), $q->org_id ), $user_ids )
		) );
		$sql = $sql->add( self::status_where( $q )->add( SqlPart::and_in( 'g.course_id', $q->course_list() ) ) );
		$sql = $sql->add( $this->member_where( $q, $unit, false ) );
		$rows     = Db::rows( $sql );
		$position = array_flip( array_values( $user_ids ) );
		usort(
			$rows,
			static fn( array $a, array $b ): int => array( $position[ (int) $a['user_id'] ], (int) $a['course_id'] ) <=> array( $position[ (int) $b['user_id'] ], (int) $b['course_id'] )
		);
		return $rows;
	}

	private function from( ReportQuery $q, string $term, bool $users = false, SqlPart $unit = new SqlPart() ): SqlPart {
		global $wpdb;
		$hint = array() !== $q->course_list() ? ' FORCE INDEX (by_org_course)' : ' FORCE INDEX (by_org_user)';
		$from = SqlPart::of( 'FROM %i g', Db::table( 'grants' ) )->add( $hint )->add( SqlPart::of(
			'
			JOIN %i e ON e.user_id = g.user_id AND e.course_id = g.course_id
			JOIN %i p ON p.user_id = g.user_id AND p.course_id = g.course_id AND p.cycle = e.cycle
			LEFT JOIN %i pe ON pe.user_id = g.user_id
			LEFT JOIN %i m ON m.org_id = g.org_id AND m.user_id = g.user_id',
			Db::table( 'enrolments' ),
			Db::table( 'progress' ),
			Db::table( 'people' ),
			Db::table( 'org_members' )
		) );
		if ( $users ) {
			$from = $from->add( SqlPart::of( ' LEFT JOIN %i u ON u.ID = g.user_id', $wpdb->users ) );
		}
		$from = $from->add( SqlPart::of( ' WHERE g.org_id = %d AND g.revoked_at IS NULL', $q->org_id ) );
		$from = $from->add( SqlPart::and_in( 'g.course_id', $q->course_list() )->add( self::status_where( $q ) ) );
		if ( '' !== $term ) {
			$from = $from->add( SqlPart::of( ' AND pe.name_key LIKE %s', '% ' . $wpdb->esc_like( $term ) . '%' ) );
		}
		$from = $from->add( SqlPart::and_in( 'g.user_id', $q->user_list() ) );
		return $from->add( $this->member_where( $q, $unit ) );
	}

	private static function status_where( ReportQuery $q ): SqlPart {
		return SqlPart::and_in( 'p.status', array_map( static fn( ProgressStatus $s ): int => $s->value, $q->status_list() ) );
	}

	private function not_assigned_page( ReportQuery $q, string $term, ReportCounts $counts, int $per_page, int $page, SqlPart $unit = new SqlPart() ): ReportPage {
		global $wpdb;
		$dir   = 'desc' === $q->order ? 'DESC' : 'ASC';
		$rows  = Db::rows(
			SqlPart::of( 'SELECT m.user_id, ' . self::not_assigned_course( $q ) . ' AS rl_course, u.display_name, u.user_email, ' )->add( $this->member_columns( $q->org_id ) )->add( ' ' )->add( $this->not_assigned_from( $q, $term, true, $unit ) )->add( ' ORDER BY m.name_key ' . $dir . ', m.user_id ASC' . ( count( $q->course_list() ) > 1 ? ', c.course_id ASC' : '' ) )->add( self::limit( $per_page, ( $page - 1 ) * $per_page ) )
		);
		$total = $q->known_total ?? (int) Db::value( SqlPart::of( 'SELECT COUNT(*) ' )->add( $this->not_assigned_from( $q, $term, false, $unit ) ) );
		return new ReportPage( $this->unassigned_rows( $q, $rows ), $total, (int) ceil( $total / $per_page ), $counts, 'name', false );
	}

	private function not_assigned_chunk( ReportQuery $q, string $term, ?array $after, int $limit, SqlPart $unit = new SqlPart() ): array {
		global $wpdb;
		$many = count( $q->course_list() ) > 1;
		$from = $this->not_assigned_from( $q, $term, true, $unit );
		if ( null !== $after && $many && isset( $after[2] ) ) {
			$from = $from->add( SqlPart::of( ' AND ( m.name_key > %s OR ( m.name_key = %s AND ( m.user_id > %d OR ( m.user_id = %d AND c.course_id > %d ) ) ) )', (string) $after[0], (string) $after[0], (int) $after[1], (int) $after[1], (int) $after[2] ) );
		} elseif ( null !== $after ) {
			$from = $from->add( SqlPart::of( ' AND ( m.name_key > %s OR ( m.name_key = %s AND m.user_id > %d ) )', (string) $after[0], (string) $after[0], (int) $after[1] ) );
		}
		$rows = Db::rows(
			SqlPart::of( 'SELECT m.user_id, ' . self::not_assigned_course( $q ) . ' AS rl_course, m.name_key, u.display_name, u.user_email, ' )->add( $this->member_columns( $q->org_id ) )->add( ' ' )->add( $from )->add( $many ? SqlPart::of( ' ORDER BY m.name_key ASC, m.user_id ASC, c.course_id ASC LIMIT %d', $limit ) : SqlPart::of( ' ORDER BY m.name_key ASC, m.user_id ASC LIMIT %d', $limit ) )
		);
		$last = end( $rows );
		$next = null;
		if ( count( $rows ) === $limit && false !== $last ) {
			$next = $many ? array( (string) $last['name_key'], (int) $last['user_id'], (int) $last['rl_course'] ) : array( (string) $last['name_key'], (int) $last['user_id'] );
		}
		return array(
			'rows' => $this->unassigned_rows( $q, $rows ),
			'next' => $next,
		);
	}

	private static function not_assigned_course( ReportQuery $q ): string {
		$courses = $q->course_list();
		return count( $courses ) > 1 ? 'c.course_id' : (string) (int) ( $courses[0] ?? 0 );
	}

	private function not_assigned_from( ReportQuery $q, string $term, bool $users = false, SqlPart $unit = new SqlPart() ): SqlPart {
		global $wpdb;
		$courses = $q->course_list();
		if ( count( $courses ) > 1 ) {
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the course list is one SELECT %d per course; every value is a replacement (one merged array).
			$sql = SqlPart::of(
				'FROM %i m
				JOIN ( ' . implode( ' UNION ALL ', array_fill( 0, count( $courses ), 'SELECT %d AS course_id' ) ) . ' ) c
				LEFT JOIN %i g ON g.org_id = m.org_id AND g.user_id = m.user_id AND g.course_id = c.course_id AND g.revoked_at IS NULL',
				array_merge( array( Db::table( 'org_members' ) ), $courses, array( Db::table( 'grants' ) ) )
			);
		} else {
			$sql = SqlPart::of(
				'FROM %i m
				LEFT JOIN %i g ON g.org_id = m.org_id AND g.user_id = m.user_id AND g.course_id = %d AND g.revoked_at IS NULL',
				Db::table( 'org_members' ),
				Db::table( 'grants' ),
				(int) ( $courses[0] ?? 0 )
			);
		}
		if ( $users ) {
			$sql = $sql->add( SqlPart::of( ' LEFT JOIN %i u ON u.ID = m.user_id', $wpdb->users ) );
		}
		$where = SqlPart::of( ' WHERE m.org_id = %d AND m.left_at IS NULL AND ( m.roles & %d ) <> 0 AND g.id IS NULL', $q->org_id, \RoosterLMS\Orgs\MemberRole::LEARNER->value );
		if ( '' !== $term ) {
			$where = $where->add( SqlPart::of( ' AND m.name_key LIKE %s', '% ' . $wpdb->esc_like( $term ) . '%' ) );
		}
		$where = $where->add( SqlPart::and_in( 'm.user_id', $q->user_list() ) );
		return $sql->add( $where )->add( $this->member_where( $q, $unit ) );
	}

	private function unassigned_rows( ReportQuery $q, array $rows ): array {
		if ( array() === $rows ) {
			return array();
		}
		$posts  = Services::posts()->for_objects( ObjectType::COURSE, $q->course_list(), $q->lang, false );
		$titles = array();
		$today  = null;
		$out    = array();
		foreach ( $rows as $row ) {
			$user_id = (int) $row['user_id'];
			$course  = (int) ( $row['rl_course'] ?? 0 );
			if ( ! isset( $titles[ $course ] ) ) {
				$post_id           = $posts[ $course ] ?? 0;
				$titles[ $course ] = array(
					$post_id > 0 ? Services::posts()->title( $post_id ) : sprintf( /* translators: %d: course ID. */ __( 'Unavailable course #%d', 'rooster-lms' ), $course ),
					$post_id > 0 ? Services::posts()->permalink( $post_id ) : '',
				);
			}
			$today = null === $today && null !== ( $row['rl_active_until'] ?? null ) ? Clock::org_today( $q->org_id ) : $today;
			$staff = StaffStatus::effective(
				Membership::from_row(
					array(
						'org_id'       => $q->org_id,
						'user_id'      => $user_id,
						'roles'        => 1,
						'status'       => (int) $row['rl_member_status'],
						'joined_at'    => '',
						'left_at'      => null,
						'added_by'     => 0,
						'active_until' => $row['rl_active_until'] ?? null,
					)
				),
				(string) $today
			);
			$out[] = new ReportRow(
				$user_id,
				$course,
				/* translators: %d: user ID. */
				null === $row['display_name'] ? sprintf( __( 'Deleted user #%d', 'rooster-lms' ), $user_id ) : (string) $row['display_name'],
				null === $row['user_email'] ? '' : (string) $row['user_email'],
				$titles[ $course ][0],
				$titles[ $course ][1],
				ProgressStatus::NOT_STARTED,
				0,
				0,
				0,
				'',
				'',
				null,
				null,
				null,
				(int) $row['rl_job_role'],
				(int) $row['rl_location'],
				$staff,
				array(),
				false,
				null,
				PlacementRepository::units_from_row( $row )
			);
		}
		return $out;
	}

	private function former_page( ReportQuery $q, string $term, ReportCounts $counts, int $per_page, int $page, SqlPart $unit = new SqlPart() ): ReportPage {
		$dir   = 'desc' === $q->order ? 'DESC' : 'ASC';
		$rows  = Db::rows(
			SqlPart::of( 'SELECT ' . self::FORMER_COLUMNS . ', u.display_name, u.user_email, ' )->add( $this->member_columns( $q->org_id ) )->add( ' ' )->add( $this->former_from( $q, $term, true, $unit ) )->add( ' ORDER BY COALESCE(pe.name_key, u.display_name, \'\') ' . $dir . ', e.user_id ASC, e.course_id ASC' )->add( self::limit( $per_page, ( $page - 1 ) * $per_page ) )
		);
		$total = $q->known_total ?? (int) Db::value( SqlPart::of( 'SELECT COUNT(*) ' )->add( $this->former_from( $q, $term, false, $unit ) ) );
		return new ReportPage( $this->former_rows( $q, $rows ), $total, (int) ceil( $total / $per_page ), $counts, 'name', false );
	}

	private function former_chunk( ReportQuery $q, string $term, ?array $after, int $limit, SqlPart $unit = new SqlPart() ): array {
		global $wpdb;
		$from = $this->former_from( $q, $term, true, $unit );
		if ( null !== $after ) {
			$from = $from->add( SqlPart::of( ' AND ( COALESCE(pe.name_key, u.display_name, %s) > %s OR ( COALESCE(pe.name_key, u.display_name, %s) = %s AND ( e.user_id > %d OR ( e.user_id = %d AND e.course_id > %d ) ) ) )', '', (string) $after[0], '', (string) $after[0], (int) $after[1], (int) $after[1], (int) ( $after[2] ?? 0 ) ) );
		}
		$rows = Db::rows(
			SqlPart::of( 'SELECT ' . self::FORMER_COLUMNS . ', COALESCE(pe.name_key, u.display_name, \'\') AS name_key, u.display_name, u.user_email, ' )->add( $this->member_columns( $q->org_id ) )->add( ' ' )->add( $from )->add( SqlPart::of( ' ORDER BY name_key ASC, e.user_id ASC, e.course_id ASC LIMIT %d', $limit ) )
		);
		$last = end( $rows );
		return array(
			'rows' => $this->former_rows( $q, $rows ),
			'next' => count( $rows ) === $limit && false !== $last ? array( (string) $last['name_key'], (int) $last['user_id'], (int) $last['course_id'] ) : null,
		);
	}

	private function former_from( ReportQuery $q, string $term, bool $users = false, SqlPart $unit = new SqlPart() ): SqlPart {
		global $wpdb;
		$sql = SqlPart::of(
			'FROM %i e
			LEFT JOIN %i p ON p.user_id = e.user_id AND p.course_id = e.course_id AND p.cycle = e.cycle
			LEFT JOIN %i pe ON pe.user_id = e.user_id
			LEFT JOIN %i m ON m.org_id = %d AND m.user_id = e.user_id',
			Db::table( 'enrolments' ),
			Db::table( 'progress' ),
			Db::table( 'people' ),
			Db::table( 'org_members' ),
			$q->org_id
		);
		if ( $users ) {
			$sql = $sql->add( SqlPart::of( ' LEFT JOIN %i u ON u.ID = e.user_id', $wpdb->users ) );
		}
		$sql = $sql->add( SqlPart::of(
			' WHERE e.status IN (%d, %d) AND EXISTS ( SELECT 1 FROM %i g WHERE g.org_id = %d AND g.user_id = e.user_id AND g.course_id = e.course_id )',
			EnrolmentStatus::ENDED->value,
			EnrolmentStatus::EXPIRED->value,
			Db::table( 'grants' ),
			$q->org_id
		) );
		$sql = $sql->add( SqlPart::and_in( 'e.course_id', $q->course_list() ) );
		if ( '' !== $term ) {
			$sql = $sql->add( SqlPart::of( ' AND pe.name_key LIKE %s', '% ' . $wpdb->esc_like( $term ) . '%' ) );
		}
		$sql = $sql->add( SqlPart::and_in( 'e.user_id', $q->user_list() ) );
		if ( ! $unit->is_empty() || $q->has_member_filter() ) {
			$sql = $sql->add( $this->member_where( $q, $unit ) );
		}
		return $sql;
	}

	private function former_rows( ReportQuery $q, array $rows ): array {
		if ( array() === $rows ) {
			return array();
		}
		$courses = array_values( array_unique( array_map( static fn( array $r ): int => (int) $r['course_id'], $rows ) ) );
		$posts   = Services::posts()->for_objects( ObjectType::COURSE, $courses, $q->lang, false );
		$titles  = array();
		$today   = null;
		$out     = array();
		foreach ( $rows as $row ) {
			$user_id = (int) $row['user_id'];
			$course  = (int) $row['course_id'];
			if ( ! isset( $titles[ $course ] ) ) {
				$post_id           = $posts[ $course ] ?? 0;
				$titles[ $course ] = array(
					$post_id > 0 ? Services::posts()->title( $post_id ) : sprintf( /* translators: %d: course ID. */ __( 'Unavailable course #%d', 'rooster-lms' ), $course ),
					$post_id > 0 ? Services::posts()->permalink( $post_id ) : '',
				);
			}
			$member = null !== ( $row['rl_member_status'] ?? null );
			$today  = null === $today && $member && null !== ( $row['rl_active_until'] ?? null ) ? Clock::org_today( $q->org_id ) : $today;
			$staff  = $member ? StaffStatus::effective(
				Membership::from_row(
					array(
						'org_id'       => $q->org_id,
						'user_id'      => $user_id,
						'roles'        => 1,
						'status'       => (int) $row['rl_member_status'],
						'joined_at'    => '',
						'left_at'      => null,
						'added_by'     => 0,
						'active_until' => $row['rl_active_until'] ?? null,
					)
				),
				(string) $today
			) : '';
			$out[]  = new ReportRow(
				$user_id,
				$course,
				/* translators: %d: user ID. */
				isset( $row['display_name'] ) ? (string) $row['display_name'] : sprintf( __( 'Deleted user #%d', 'rooster-lms' ), $user_id ),
				isset( $row['user_email'] ) ? (string) $row['user_email'] : '',
				$titles[ $course ][0],
				$titles[ $course ][1],
				ProgressStatus::tryFrom( (int) ( $row['status'] ?? 0 ) ) ?? ProgressStatus::NOT_STARTED,
				(int) ( $row['percent'] ?? 0 ),
				isset( $row['items_done'] ) ? (int) $row['items_done'] : null,
				isset( $row['items_total'] ) ? (int) $row['items_total'] : null,
				(string) $row['enrolled_at'],
				(string) $row['enrolled_at'],
				isset( $row['started_at'] ) ? (string) $row['started_at'] : null,
				isset( $row['completed_at'] ) ? (string) $row['completed_at'] : null,
				isset( $row['last_activity_at'] ) ? (string) $row['last_activity_at'] : null,
				(int) ( $row['rl_job_role'] ?? 0 ),
				(int) ( $row['rl_location'] ?? 0 ),
				$staff,
				array(),
				true,
				null,
				PlacementRepository::units_from_row( $row ),
				true
			);
		}
		return $out;
	}

	public function not_assigned_count( OrgScope $scope, ReportQuery $q ): int {
		$scope->require_reports( $q->org_id );
		if ( array() === $q->course_list() ) {
			return 0;
		}
		return (int) Db::value( SqlPart::of( 'SELECT COUNT(*) ' )->add( $this->not_assigned_from( $q, Fold::fold( $q->search ), false, $this->unit_where( $scope, $q->org_id ) ) ) );
	}

	private static function limit( int $limit, int $offset ): SqlPart {
		global $wpdb;
		return SqlPart::of( ' LIMIT %d OFFSET %d', $limit, $offset );
	}

	private function total_from_counts( ReportCounts $counts, array $statuses ): int {
		if ( array() === $statuses ) {
			return $counts->assigned;
		}
		$total = 0;
		foreach ( $statuses as $status ) {
			$total += match ( $status ) {
				ProgressStatus::NOT_STARTED => $counts->not_started,
				ProgressStatus::IN_PROGRESS => $counts->in_progress,
				ProgressStatus::COMPLETED => $counts->completed,
			};
		}
		return $total;
	}

	public function counts( OrgScope $scope, int $org_id, int $course_id = 0 ): ReportCounts {
		$scope->require_reports( $org_id );
		return $this->counts_query( $org_id, $course_id > 0 ? array( $course_id ) : array(), $this->unit_where( $scope, $org_id ) );
	}

	private function counts_query( int $org_id, array $course_ids, SqlPart $unit = new SqlPart() ): ReportCounts {
		if ( ! $unit->is_empty() && null !== $this->viewer ) {
			return ScopedStats::totals( $this->viewer, $org_id, $course_ids );
		}
		global $wpdb;
		$stored = array() === $course_ids ? SqlPart::of( ',' )->add( UnitRollup::stored_assigned_sql( $org_id ) )->add( ' AS rl_stored' ) : SqlPart::of( '' );
		$sql    = SqlPart::of( 'SELECT COALESCE(SUM(assigned), 0) AS assigned, COALESCE(SUM(not_started), 0) AS not_started,
				COALESCE(SUM(in_progress), 0) AS in_progress, COALESCE(SUM(completed), 0) AS completed' )->add( $stored );
		$sql = $sql->add( SqlPart::of( ' FROM %i WHERE org_id = %d', Db::table( 'org_course_stats' ), $org_id ) );
		$sql = $sql->add( SqlPart::and_in( 'course_id', $course_ids ) );
		$row    = Db::row( $sql );
		$counts = new ReportCounts( (int) ( $row['assigned'] ?? 0 ), (int) ( $row['not_started'] ?? 0 ), (int) ( $row['in_progress'] ?? 0 ), (int) ( $row['completed'] ?? 0 ) );
		if ( array() === $course_ids ) {
			$this->driven[ $org_id ] = isset( $row['rl_stored'] ) && (int) $row['rl_stored'] === $counts->assigned;
		}
		return $counts;
	}
}
