<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\I18n\Fold;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class OfferingRepository {

	public const MAX = 500;

	private array $memo = array();

	private array $states = array();

	public function get( int $id ): ?Offering {
		if ( $id <= 0 ) {
			return null;
		}
		if ( ! array_key_exists( $id, $this->memo ) ) {
			$row               = Db::row( 'SELECT * FROM %i WHERE id = %d', Db::table( 'offerings' ), $id );
			$this->memo[ $id ] = null === $row ? null : Offering::from_row( $row );
		}
		return $this->memo[ $id ];
	}

	public function get_many( array $ids ): array {
		$ids  = CourseRepository::ids( $ids );
		$need = array_values( array_filter( $ids, fn( int $id ): bool => ! array_key_exists( $id, $this->memo ) ) );
		if ( array() !== $need ) {
			foreach ( $need as $id ) {
				$this->memo[ $id ] = null;
			}
			foreach ( Db::rows( 'SELECT * FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $need ), '%d' ) ) . ')', array_merge( array( Db::table( 'offerings' ) ), $need ) ) as $row ) {
				$offering                    = Offering::from_row( $row );
				$this->memo[ $offering->id ] = $offering;
			}
		}
		$out = array();
		foreach ( $ids as $id ) {
			if ( null !== ( $this->memo[ $id ] ?? null ) ) {
				$out[ $id ] = $this->memo[ $id ];
			}
		}
		return $out;
	}

	public function for_org( int $org_id, ?array $unit_ids = null, array $filters = array(), int $after_id = 0, int $limit = 50 ): array {
		if ( $org_id <= 0 ) {
			return array();
		}
		global $wpdb;
		$out = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT o.* ' )->add( self::org_where( $org_id, $unit_ids, $filters, $after_id ) )->add( SqlPart::of( ' ORDER BY o.id DESC LIMIT %d', max( 1, min( self::MAX, $limit ) ) ) ) ) as $row ) {
			$offering                    = Offering::from_row( $row );
			$this->memo[ $offering->id ] = $offering;
			$out[]                       = $offering;
		}
		return $out;
	}

	public function for_org_counted( int $org_id, ?array $unit_ids = null, array $filters = array(), int $after_id = 0, int $limit = 50 ): array {
		if ( $org_id <= 0 ) {
			return array();
		}
		global $wpdb;
		$select = SqlPart::of( 'SELECT o.*, ( SELECT COUNT(*) FROM %i ca WHERE ca.offering_id = o.id AND ca.status = %d ) AS n_active, ( SELECT COUNT(*) FROM %i cw WHERE cw.offering_id = o.id AND cw.status = %d ) AS n_withdrawn ', Db::table( 'offering_enrolments' ), OfferingEnrolment::ACTIVE, Db::table( 'offering_enrolments' ), OfferingEnrolment::WITHDRAWN );
		$out    = array();
		foreach ( Db::rows( $select->add( self::org_where( $org_id, $unit_ids, $filters, $after_id ) )->add( SqlPart::of( ' ORDER BY o.id DESC LIMIT %d', max( 1, min( self::MAX, $limit ) ) ) ) ) as $row ) {
			$offering                    = Offering::from_row( $row );
			$this->memo[ $offering->id ] = $offering;
			$out[]                       = array(
				'offering'  => $offering,
				'active'    => (int) $row['n_active'],
				'withdrawn' => (int) $row['n_withdrawn'],
			);
		}
		return $out;
	}

	public function state_counts( int $org_id, ?array $unit_ids = null, array $filters = array() ): array {
		if ( $org_id <= 0 ) {
			return array();
		}
		unset( $filters['state'] );
		$out = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT o.state, COUNT(*) AS n ' )->add( self::org_where( $org_id, $unit_ids, $filters, 0 ) )->add( ' GROUP BY o.state' ) ) as $row ) {
			$out[ (int) $row['state'] ] = (int) $row['n'];
		}
		return $out;
	}

	public function page_counted( int $org_id, ?array $unit_ids, array $filters, string $order, bool $desc, int $offset, int $limit ): array {
		if ( $org_id <= 0 ) {
			return array();
		}
		global $wpdb;
		$dir  = $desc ? 'DESC' : 'ASC';
		$sort = match ( $order ) {
			'starts' => 'o.starts_at ' . $dir . ', o.id ' . $dir,
			'ends' => 'o.ends_at ' . $dir . ', o.id ' . $dir,
			'learners' => 'n_active ' . $dir . ', o.id ' . $dir,
			default => 'o.id DESC',
		};
		$select = SqlPart::of( 'SELECT o.*, ( SELECT COUNT(*) FROM %i ca WHERE ca.offering_id = o.id AND ca.status = %d ) AS n_active, ( SELECT COUNT(*) FROM %i cw WHERE cw.offering_id = o.id AND cw.status = %d ) AS n_withdrawn ', Db::table( 'offering_enrolments' ), OfferingEnrolment::ACTIVE, Db::table( 'offering_enrolments' ), OfferingEnrolment::WITHDRAWN );
		$out    = array();
		foreach ( Db::rows( $select->add( self::org_where( $org_id, $unit_ids, $filters, 0 ) )->add( ' ORDER BY ' . $sort )->add( SqlPart::of( ' LIMIT %d OFFSET %d', max( 1, min( self::MAX, $limit ) ), max( 0, $offset ) ) ) ) as $row ) {
			$offering                    = Offering::from_row( $row );
			$this->memo[ $offering->id ] = $offering;
			$out[]                       = array(
				'offering'  => $offering,
				'active'    => (int) $row['n_active'],
				'withdrawn' => (int) $row['n_withdrawn'],
			);
		}
		return $out;
	}

	public function get_with_cohort_name( int $id ): ?array {
		if ( $id <= 0 ) {
			return null;
		}
		$row = Db::row( 'SELECT o.*, c.name AS cohort_name FROM %i o LEFT JOIN %i c ON c.id = o.cohort_id WHERE o.id = %d', Db::table( 'offerings' ), Db::table( 'cohorts' ), $id );
		if ( null === $row ) {
			$this->memo[ $id ] = null;
			return null;
		}
		$offering          = Offering::from_row( $row );
		$this->memo[ $id ] = $offering;
		return array(
			'offering'    => $offering,
			'cohort_name' => (string) ( $row['cohort_name'] ?? '' ),
		);
	}

	private static function org_where( int $org_id, ?array $unit_ids, array $filters, int $after_id ): SqlPart {
		global $wpdb;
		$sql  = SqlPart::of( 'FROM %i o WHERE o.org_id = %d', Db::table( 'offerings' ), $org_id );
		$sql = $sql->add( OrgUnitRepository::subtree_where( 'o.unit_id', null === $unit_ids ? null : array_values( array_map( 'intval', $unit_ids ) ) ) );
		$unit = (int) ( $filters['unit_id'] ?? 0 );
		if ( $unit > 0 ) {
			$sql = $sql->add( OrgUnitRepository::subtree_where( 'o.unit_id', array( $unit ) ) );
		}
		foreach ( array( 'course_id', 'cohort_id', 'period_id', 'state' ) as $column ) {
			$value = (int) ( $filters[ $column ] ?? 0 );
			if ( $value > 0 ) {
				$sql = $sql->add( SqlPart::of( ' AND o.' . $column )->add( SqlPart::of( ' = %d', $value ) ) );
			}
		}
		if ( $after_id > 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND o.id < %d', $after_id ) );
		}
		return $sql;
	}

	public function for_cohort( int $cohort_id, bool $archived = false ): array {
		if ( $cohort_id <= 0 ) {
			return array();
		}
		global $wpdb;
		$sql = SqlPart::of( 'SELECT * FROM %i WHERE cohort_id = %d', Db::table( 'offerings' ), $cohort_id );
		if ( ! $archived ) {
			$sql = $sql->add( SqlPart::of( ' AND state IN (%d, %d)', Offering::OPEN, Offering::CLOSED ) );
		}
		return $this->typed( Db::rows( $sql->add( SqlPart::of( ' ORDER BY starts_at DESC, id DESC LIMIT %d', self::MAX ) ) ) );
	}

	public function for_period( int $period_id, int $stage_id = 0 ): array {
		if ( $period_id <= 0 ) {
			return array();
		}
		global $wpdb;
		$sql = SqlPart::of( 'SELECT * FROM %i WHERE period_id = %d', Db::table( 'offerings' ), $period_id );
		if ( $stage_id > 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND stage_id = %d', $stage_id ) );
		}
		return $this->typed( Db::rows( $sql->add( SqlPart::of( ' ORDER BY id LIMIT %d', self::MAX ) ) ) );
	}

	public function find( int $org_id, int $course_id, int $cohort_id, int $period_id ): ?Offering {
		$row = Db::row( 'SELECT * FROM %i WHERE org_id = %d AND course_id = %d AND cohort_id = %d AND period_id = %d', Db::table( 'offerings' ), $org_id, $course_id, $cohort_id, $period_id );
		if ( null === $row ) {
			return null;
		}
		$offering                    = Offering::from_row( $row );
		$this->memo[ $offering->id ] = $offering;
		return $offering;
	}

	public function roster( int $offering_id, int $after_user = 0, int $limit = 50, int $status = 0 ): array {
		if ( $offering_id <= 0 ) {
			return array();
		}
		global $wpdb;
		$sql = SqlPart::of( 'SELECT oe.*, p.status AS p_status, p.percent AS p_percent, p.completed_at AS p_completed, u.display_name AS u_name, u.user_email AS u_email FROM %i oe LEFT JOIN %i p ON p.user_id = oe.user_id AND p.course_id = oe.course_id AND p.cycle = oe.cycle LEFT JOIN %i u ON u.ID = oe.user_id WHERE oe.offering_id = %d AND oe.user_id > %d', Db::table( 'offering_enrolments' ), Db::table( 'progress' ), $wpdb->users, $offering_id, max( 0, $after_user ) );
		if ( $status > 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND oe.status = %d', $status ) );
		}
		$out = array();
		foreach ( Db::rows( $sql->add( SqlPart::of( ' ORDER BY oe.user_id LIMIT %d', max( 1, min( self::MAX, $limit ) ) ) ) ) as $row ) {
			$out[] = array(
				'enrolment' => OfferingEnrolment::from_row( $row ),
				'name'      => (string) ( $row['u_name'] ?? '' ),
				'email'     => (string) ( $row['u_email'] ?? '' ),
				'progress'  => self::progress( $row ),
			);
		}
		return $out;
	}

	public function roster_page( int $offering_id, int $status, string $search, string $orderby, bool $desc, int $limit, int $offset = 0 ): array {
		if ( $offering_id <= 0 ) {
			return array();
		}
		global $wpdb;
		$dir   = $desc ? 'DESC' : 'ASC';
		$order = 'progress' === $orderby ? 'COALESCE(p.percent, 0) ' . $dir . ', pe.name_key ASC, oe.user_id ASC' : 'pe.name_key ' . $dir . ', oe.user_id ' . $dir;
		$out   = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT oe.*, p.status AS p_status, p.percent AS p_percent, p.completed_at AS p_completed, u.display_name AS u_name, u.user_email AS u_email ' )->add( self::roster_from( $offering_id, $status, $search ) )->add( ' ORDER BY ' . $order )->add( SqlPart::of( ' LIMIT %d OFFSET %d', max( 1, min( self::MAX, $limit ) ), max( 0, $offset ) ) ) ) as $row ) {
			$out[] = array(
				'enrolment' => OfferingEnrolment::from_row( $row ),
				'name'      => (string) ( $row['u_name'] ?? '' ),
				'email'     => (string) ( $row['u_email'] ?? '' ),
				'progress'  => self::progress( $row ),
			);
		}
		return $out;
	}

	public function roster_total( int $offering_id, int $status, string $search ): int {
		return $offering_id <= 0 ? 0 : (int) Db::value( SqlPart::of( 'SELECT COUNT(*) ' )->add( self::roster_from( $offering_id, $status, $search ) ) );
	}

	private static function roster_from( int $offering_id, int $status, string $search ): SqlPart {
		global $wpdb;
		$sql = SqlPart::of( 'FROM %i oe LEFT JOIN %i p ON p.user_id = oe.user_id AND p.course_id = oe.course_id AND p.cycle = oe.cycle LEFT JOIN %i u ON u.ID = oe.user_id LEFT JOIN %i pe ON pe.user_id = oe.user_id WHERE oe.offering_id = %d', Db::table( 'offering_enrolments' ), Db::table( 'progress' ), $wpdb->users, Db::table( 'people' ), $offering_id );
		if ( $status > 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND oe.status = %d', $status ) );
		}
		return $sql->add( self::search_where( $search ) );
	}

	public function candidates( Offering $offering, int $limit = self::MAX, int $offset = 0, string $search = '', bool $by_name = false, bool $desc = false ): array {
		global $wpdb;
		$dir = $desc ? 'DESC' : 'ASC';
		$rows = Db::rows( SqlPart::of( 'SELECT m.user_id, e.cycle, u.display_name, u.user_email ' )->add( self::candidates_from( $offering, $search ) )->add( ' ORDER BY ' . ( $by_name ? 'pe.name_key ' . $dir . ', ' : '' ) . 'm.user_id ' . $dir )->add( SqlPart::of( ' LIMIT %d OFFSET %d', max( 1, min( self::MAX, $limit ) ), max( 0, $offset ) ) ) );
		$out  = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'user_id' => (int) $row['user_id'],
				'name'    => (string) $row['display_name'],
				'email'   => (string) $row['user_email'],
				'cycle'   => (int) $row['cycle'],
			);
		}
		return $out;
	}

	public function candidates_total( Offering $offering, string $search = '' ): int {
		return (int) Db::value( SqlPart::of( 'SELECT COUNT(*) ' )->add( self::candidates_from( $offering, $search ) ) );
	}

	private static function candidates_from( Offering $offering, string $search ): SqlPart {
		global $wpdb;
		return SqlPart::of( 'FROM %i m JOIN %i e ON e.user_id = m.user_id AND e.course_id = %d AND e.status = %d JOIN %i u ON u.ID = m.user_id LEFT JOIN %i pe ON pe.user_id = m.user_id WHERE m.org_id = %d AND m.left_at IS NULL AND ( m.roles & %d ) <> 0 AND NOT EXISTS ( SELECT 1 FROM %i oe WHERE oe.offering_id = %d AND oe.user_id = m.user_id AND ( oe.status = %d OR oe.cycle <> e.cycle ) )', Db::table( 'org_members' ), Db::table( 'enrolments' ), $offering->course_id, \RoosterLMS\Enrolment\EnrolmentStatus::ACTIVE->value, $wpdb->users, Db::table( 'people' ), $offering->org_id, MemberRole::LEARNER->value, Db::table( 'offering_enrolments' ), $offering->id, OfferingEnrolment::ACTIVE )->add( self::candidates_grant( $offering ) )->add( self::search_where( $search ) );
	}

	private static function candidates_grant( Offering $offering ): SqlPart {
		if ( $offering->org_id <= 0 || ! ( \RoosterLMS\Domain\Services::org_repo()->get( $offering->org_id )?->settings->multi_org ?? false ) ) {
			return SqlPart::of( '' );
		}
		global $wpdb;
		return SqlPart::of( ' AND EXISTS ( SELECT 1 FROM %i rlb2g WHERE rlb2g.org_id = m.org_id AND rlb2g.user_id = m.user_id AND rlb2g.course_id = %d AND rlb2g.revoked_at IS NULL )', Db::table( 'grants' ), $offering->course_id );
	}

	private static function search_where( string $search ): SqlPart {
		if ( '' === $search ) {
			return SqlPart::of( '' );
		}
		global $wpdb;
		return SqlPart::of( ' AND ( pe.name_key LIKE %s OR u.user_email LIKE %s )', '% ' . $wpdb->esc_like( Fold::fold( $search ) ) . '%', '%' . $wpdb->esc_like( $search ) . '%' );
	}

	public function counts( array $offering_ids ): array {
		$ids = CourseRepository::ids( $offering_ids );
		if ( array() === $ids ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT offering_id, SUM(status = %d) AS active, SUM(status = %d) AS withdrawn FROM %i WHERE offering_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') GROUP BY offering_id', array_merge( array( OfferingEnrolment::ACTIVE, OfferingEnrolment::WITHDRAWN, Db::table( 'offering_enrolments' ) ), $ids ) ) as $row ) {
			$out[ (int) $row['offering_id'] ] = array(
				'active'    => (int) $row['active'],
				'withdrawn' => (int) $row['withdrawn'],
			);
		}
		return $out;
	}

	public function in_offering( int $offering_id, array $user_ids ): array {
		$ids = CourseRepository::ids( $user_ids );
		if ( $offering_id <= 0 || array() === $ids ) {
			return array();
		}
		global $wpdb;
		$out = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT * FROM %i WHERE offering_id = %d', Db::table( 'offering_enrolments' ), $offering_id )->add( SqlPart::and_in( 'user_id', $ids ) ) ) as $row ) {
			$out[ (int) $row['user_id'] ] = OfferingEnrolment::from_row( $row );
		}
		return $out;
	}

	public function history( int $user_id, int $org_id = 0, ?array $unit_ids = null ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		global $wpdb;
		$sql = SqlPart::of(
			'SELECT oe.id, oe.offering_id, oe.user_id, oe.course_id, oe.cycle, oe.status, oe.joined_at, oe.left_at, oe.added_by, oe.run_id, o.org_id AS o_org, o.unit_id AS o_unit, o.cohort_id AS o_cohort, o.period_id AS o_period, o.stage_id AS o_stage, o.name AS o_name, o.starts_at AS o_starts, o.ends_at AS o_ends, o.state AS o_state, o.closed_at AS o_closed, o.run_id AS o_run, o.created_by AS o_by, o.created_at AS o_created, o.updated_at AS o_updated, p.status AS p_status, p.percent AS p_percent, p.completed_at AS p_completed FROM %i oe JOIN %i o ON o.id = oe.offering_id LEFT JOIN %i p ON p.user_id = oe.user_id AND p.course_id = oe.course_id AND p.cycle = oe.cycle WHERE oe.user_id = %d',
			Db::table( 'offering_enrolments' ),
			Db::table( 'offerings' ),
			Db::table( 'progress' ),
			$user_id
		);
		if ( $org_id > 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND o.org_id = %d', $org_id ) );
			$sql = $sql->add( OrgUnitRepository::subtree_where( 'o.unit_id', null === $unit_ids ? null : array_values( array_map( 'intval', $unit_ids ) ) ) );
		}
		$out = array();
		foreach ( Db::rows( $sql->add( SqlPart::of( ' ORDER BY o.starts_at DESC, oe.id DESC LIMIT %d', self::MAX ) ) ) as $row ) {
			$offering                    = new Offering( (int) $row['offering_id'], (int) $row['o_org'], (int) $row['o_unit'], (int) $row['course_id'], (int) $row['o_cohort'], (int) $row['o_period'], (int) $row['o_stage'], (string) $row['o_name'], (string) $row['o_starts'], (string) $row['o_ends'], (int) $row['o_state'], null === $row['o_closed'] ? null : (string) $row['o_closed'], (int) $row['o_run'], (int) $row['o_by'], (string) $row['o_created'], (string) $row['o_updated'] );
			$this->memo[ $offering->id ] = $offering;
			$out[]                       = array(
				'enrolment' => OfferingEnrolment::from_row( $row ),
				'offering'  => $offering,
				'progress'  => self::progress( $row ),
			);
		}
		return $out;
	}

	public function states_for( int $user_id, array $course_ids ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		if ( ! isset( $this->states[ $user_id ] ) ) {
			$all = array();
			$rows  = Db::rows( 'SELECT oe.course_id, oe.offering_id, oe.cycle, oe.status, o.state, o.name, o.ends_at, o.closed_at, o.org_id FROM %i oe JOIN %i e ON e.user_id = oe.user_id AND e.course_id = oe.course_id AND e.cycle = oe.cycle JOIN %i o ON o.id = oe.offering_id WHERE oe.user_id = %d AND EXISTS (SELECT 1 FROM %i m WHERE m.org_id = o.org_id AND m.user_id = oe.user_id AND m.left_at IS NULL) ORDER BY oe.id', Db::table( 'offering_enrolments' ), Db::table( 'enrolments' ), Db::table( 'offerings' ), $user_id, Db::table( 'org_members' ) );
			$steer = null;
			$spans = count( array_unique( array_map( static fn( array $r ): int => (int) $r['org_id'], $rows ) ) ) > 1;
			if ( ! $spans && array() !== $rows && MemberService::multi_members_seen() ) {
				$spans = count( \RoosterLMS\Domain\Services::member_repo()->memberships_of( $user_id ) ) > 1;
			}
			if ( $spans ) {
				$steer = \RoosterLMS\Domain\Services::steering()->orgs_for( $user_id, array_map( static fn( array $r ): int => (int) $r['course_id'], $rows ) );
			}
			foreach ( $rows as $row ) {
				if ( null !== $steer && ( $steer[ (int) $row['course_id'] ] ?? -1 ) !== (int) $row['org_id'] ) {
					continue;
				}
				if ( OfferingEnrolment::ACTIVE === ( $all[ (int) $row['course_id'] ]['status'] ?? 0 ) ) {
					continue;
				}
				$all[ (int) $row['course_id'] ] = array(
					'offering_id' => (int) $row['offering_id'],
					'name'        => (string) $row['name'],
					'state'       => (int) $row['state'],
					'status'      => (int) $row['status'],
					'cycle'       => (int) $row['cycle'],
					'ends_at'     => (string) $row['ends_at'],
					'closed_at'   => null === $row['closed_at'] ? null : (string) $row['closed_at'],
				);
			}
			$this->states[ $user_id ] = $all;
		}
		$out = array();
		foreach ( CourseRepository::ids( $course_ids ) as $course_id ) {
			if ( isset( $this->states[ $user_id ][ $course_id ] ) ) {
				$out[ $course_id ] = $this->states[ $user_id ][ $course_id ];
			}
		}
		return $out;
	}

	public function outcomes( array $offering_ids ): array {
		$ids = array_slice( CourseRepository::ids( $offering_ids ), 0, self::MAX );
		if ( array() === $ids ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT oe.offering_id, oe.user_id, oe.cycle, oe.status, p.status AS p_status, p.percent AS p_percent, p.completed_at AS p_completed FROM %i oe LEFT JOIN %i p ON p.user_id = oe.user_id AND p.course_id = oe.course_id AND p.cycle = oe.cycle WHERE oe.offering_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY oe.offering_id, oe.user_id', array_merge( array( Db::table( 'offering_enrolments' ), Db::table( 'progress' ) ), $ids ) ) as $row ) {
			$progress                           = self::progress( $row );
			$out[ (int) $row['offering_id'] ][] = array(
				'user_id'         => (int) $row['user_id'],
				'cycle'           => (int) $row['cycle'],
				'status'          => (int) $row['status'],
				'progress_status' => $progress['status'],
				'percent'         => $progress['percent'],
				'completed_at'    => $progress['completed_at'],
			);
		}
		return $out;
	}

	public function prime( Offering $offering ): void {
		$this->memo[ $offering->id ] = $offering;
	}

	public function forget_states( int $user_id = 0 ): void {
		if ( $user_id > 0 ) {
			unset( $this->states[ $user_id ] );
			return;
		}
		$this->states = array();
	}

	public function forget(): void {
		$this->memo   = array();
		$this->states = array();
	}

	private function typed( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$offering                    = Offering::from_row( $row );
			$this->memo[ $offering->id ] = $offering;
			$out[]                       = $offering;
		}
		return $out;
	}

	private static function progress( array $row ): array {
		return array(
			'status'       => ProgressStatus::tryFrom( (int) ( $row['p_status'] ?? 0 ) ) ?? ProgressStatus::NOT_STARTED,
			'percent'      => (int) ( $row['p_percent'] ?? 0 ),
			'completed_at' => null === ( $row['p_completed'] ?? null ) ? null : (string) $row['p_completed'],
		);
	}
}
