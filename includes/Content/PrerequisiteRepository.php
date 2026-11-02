<?php

namespace RoosterLMS\Content;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\Enrolment;
use RoosterLMS\Progress\ProgressSnapshot;

defined( 'ABSPATH' ) || exit;

final class PrerequisiteRepository {

	private array $by_course = array();

	private array $statuses = array();

	private array|false|null $graph = null;

	private array $facts = array();

	public function for_courses( array $course_ids ): array {
		$course_ids = CourseRepository::ids( $course_ids );
		$miss       = array_values( array_diff( $course_ids, array_keys( $this->by_course ) ) );
		if ( array() !== $miss && is_array( $this->graph ) ) {
			foreach ( $miss as $id ) {
				$this->by_course[ $id ] = $this->graph[ $id ] ?? array();
			}
			$miss = array();
		}
		if ( array() !== $miss ) {
			foreach ( $miss as $id ) {
				$this->by_course[ $id ] = array();
			}
			$rows = Db::rows(

					'SELECT course_id, requires_course_id, rule, min_percent FROM %i WHERE course_id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ') ORDER BY course_id, requires_course_id',
					array_merge( array( Db::table( 'course_prereqs' ) ), $miss )

			);
			foreach ( $rows as $row ) {
				$p                                  = Prerequisite::from_row( $row );
				$this->by_course[ $p->course_id ][] = $p;
			}
		}
		$out = array();
		foreach ( $course_ids as $id ) {
			$out[ $id ] = $this->by_course[ $id ];
		}
		return $out;
	}

	public function status_many( int $user_id, array $course_ids ): array {
		$course_ids = CourseRepository::ids( $course_ids );
		$courses    = Services::course_repo()->get_many( $course_ids );
		$need       = array();
		$out        = array();
		foreach ( $course_ids as $id ) {
			$key = $user_id . ':' . $id;
			if ( isset( $this->statuses[ $key ] ) ) {
				$out[ $id ] = $this->statuses[ $key ];
				continue;
			}
			if ( ! isset( $courses[ $id ] ) || $courses[ $id ]->prereq_count <= 0 ) {
				$this->statuses[ $key ] = new PrereqStatus( true );
				$out[ $id ]             = $this->statuses[ $key ];
				continue;
			}
			$need[] = $id;
		}
		if ( array() !== $need ) {
			$rows   = Db::rows(

					'SELECT cp.course_id, cp.requires_course_id, cp.rule, cp.min_percent, p.status AS p_status, p.percent AS p_percent, rc.state AS r_state
					FROM %i cp
					LEFT JOIN %i rc ON rc.id = cp.requires_course_id
					LEFT JOIN %i e ON e.user_id = %d AND e.course_id = cp.requires_course_id
					LEFT JOIN %i p ON p.user_id = e.user_id AND p.course_id = e.course_id AND p.cycle = e.cycle
					WHERE cp.course_id IN (' . implode( ',', array_fill( 0, count( $need ), '%d' ) ) . ')
					ORDER BY cp.course_id, cp.requires_course_id',
					array_merge( array( Db::table( 'course_prereqs' ), Db::table( 'courses' ), Db::table( 'enrolments' ), $user_id, Db::table( 'progress' ) ), $need )

			);
			$lists  = array_fill_keys( $need, array() );
			$misses = array_fill_keys( $need, array() );
			foreach ( $rows as $row ) {
				$p                        = Prerequisite::from_row( $row );
				$lists[ $p->course_id ][] = $p;
				$status                   = null === $row['p_status'] || $user_id <= 0 ? null : (int) $row['p_status'];
				$percent                  = null === $row['p_percent'] ? null : (int) $row['p_percent'];
				if ( self::is_missing( $p, null === $row['r_state'] ? null : (int) $row['r_state'], $status, $percent ) ) {
					$misses[ $p->course_id ][] = $p->requires_course_id;
				}
			}
			foreach ( $need as $id ) {
				$this->by_course[ $id ]                 = $lists[ $id ];
				$this->statuses[ $user_id . ':' . $id ] = new PrereqStatus( array() === $misses[ $id ], $misses[ $id ] );
				$out[ $id ]                             = $this->statuses[ $user_id . ':' . $id ];
			}
		}
		return $out;
	}

	public static function is_missing( Prerequisite $p, ?int $r_state, ?int $status, ?int $percent ): bool {
		return null !== $r_state && ObjectState::ACTIVE->value === $r_state && ! $p->met_by( $status, $percent );
	}

	public function graph(): ?array {
		if ( null === $this->graph ) {
			$limit = self::graph_limit();
			$rows  = Db::rows( self::graph_sql( $limit ) );
			if ( count( $rows ) > $limit ) {
				$this->graph = false;
			} else {
				$graph = array();
				foreach ( $rows as $row ) {
					$p                        = Prerequisite::from_row( $row );
					$graph[ $p->course_id ][] = $p;
				}
				$this->graph = $graph;
				foreach ( $graph as $course_id => $list ) {
					$this->by_course[ $course_id ] = $list;
				}
			}
		}
		return false === $this->graph ? null : $this->graph;
	}

	public function active_edges(): array {
		$limit    = self::graph_limit();
		$out      = array();
		$course   = 0;
		$requires = 0;
		do {
			$rows = Db::rows(

					'SELECT cp.course_id, cp.requires_course_id FROM %i cp JOIN %i rc ON rc.id = cp.requires_course_id WHERE rc.state = %d AND ( cp.course_id > %d OR ( cp.course_id = %d AND cp.requires_course_id > %d ) ) ORDER BY cp.course_id, cp.requires_course_id LIMIT %d',
					Db::table( 'course_prereqs' ),
					Db::table( 'courses' ),
					ObjectState::ACTIVE->value,
					$course,
					$course,
					$requires,
					$limit

			);
			foreach ( $rows as $row ) {
				$course           = (int) $row['course_id'];
				$requires         = (int) $row['requires_course_id'];
				$out[ $course ][] = $requires;
			}
			$full = count( $rows ) === $limit;
		} while ( $full );
		return $out;
	}

	public static function graph_limit(): int {
		return max( 1, (int) apply_filters( 'rooster_lms_prerequisite_graph_limit', PrerequisitePaths::GRAPH_LIMIT ) );
	}

	public static function graph_sql( int $limit ): SqlPart {
		global $wpdb;
		return SqlPart::of( 'SELECT course_id, requires_course_id, rule, min_percent FROM %i ORDER BY course_id, requires_course_id LIMIT %d', Db::table( 'course_prereqs' ), $limit + 1 );
	}

	public function facts( int $user_id, array $course_ids ): array {
		$course_ids = CourseRepository::ids( $course_ids );
		if ( $user_id <= 0 || array() === $course_ids ) {
			return array();
		}
		$miss = array();
		foreach ( $course_ids as $id ) {
			if ( ! isset( $this->facts[ $user_id . ':' . $id ] ) ) {
				$miss[] = $id;
			}
		}
		if ( array() !== $miss ) {
			$orgs     = Services::member_repo()->catalogue_org_ids( $user_id );
			$by_id    = array();
			$catalog  = array_fill_keys( $orgs, array() );
			$courses  = array();
			$enrolled = array();
			$progress = array();
			foreach ( Db::rows( self::facts_sql( $user_id, $miss, $orgs ) ) as $row ) {
				$by_id[ (int) $row['id'] ] = $row;
			}
			foreach ( $miss as $id ) {
				$row             = $by_id[ $id ] ?? null;
				$enrolment       = null === $row ? null : self::enrolment_of( $user_id, $id, $row );
				$snapshot        = null === $enrolment || null === $row['p_cycle'] ? null : ProgressSnapshot::from_row(
					array(
						'user_id'          => $user_id,
						'course_id'        => $id,
						'cycle'            => $row['p_cycle'],
						'status'           => $row['p_status'],
						'percent'          => $row['p_percent'],
						'items_done'       => $row['p_items_done'],
						'items_total'      => $row['p_items_total'],
						'started_at'       => $row['p_started_at'],
						'completed_at'     => $row['p_completed_at'],
						'last_activity_at' => $row['p_last_activity_at'],
					)
				);
				$courses[ $id ]  = $row;
				$enrolled[ $id ] = $enrolment;
				$progress[ $id ] = $snapshot;
				$listed          = null === $row || ! isset( $row['cat_orgs'] ) ? array() : array_map( 'intval', explode( ',', (string) $row['cat_orgs'] ) );
				foreach ( $orgs as $org_id ) {
					$catalog[ $org_id ][ $id ] = in_array( $org_id, $listed, true );
				}
				$this->facts[ $user_id . ':' . $id ] = array(
					'course'    => null === $row ? null : Course::from_row( $row ),
					'enrolment' => $enrolment,
					'snapshot'  => $snapshot,
				);
			}
			Services::course_repo()->prime( $courses );
			Services::enrolment_repo()->prime( $user_id, $enrolled );
			Services::progress_repo()->remember( $user_id, $progress );
			foreach ( $catalog as $org_id => $listed ) {
				Services::catalogue_repo()->prime( (int) $org_id, $listed );
			}
			$this->prime_statuses( $user_id, $miss );
		}
		$out = array();
		foreach ( $course_ids as $id ) {
			$out[ $id ] = $this->facts[ $user_id . ':' . $id ];
		}
		return $out;
	}

	public static function facts_sql( int $user_id, array $course_ids, array $org_ids ): SqlPart {
		global $wpdb;
		$course_ids = CourseRepository::ids( $course_ids );
		$org_ids    = CourseRepository::ids( $org_ids );
		$catalogue = SqlPart::of( '' );
		if ( array() !== $org_ids ) {
			$catalogue = SqlPart::of(
				', ( SELECT GROUP_CONCAT(oc.org_id) FROM %i oc WHERE oc.org_id IN (' . implode( ',', array_fill( 0, count( $org_ids ), '%d' ) ) . ') AND oc.course_id = c.id ) AS cat_orgs',
				array_merge( array( Db::table( 'org_catalogue' ) ), $org_ids )
			);
		}
		return SqlPart::of( 'SELECT c.*, e.id AS e_id, e.status AS e_status, e.cycle AS e_cycle, e.enrolled_at AS e_enrolled_at, e.access_until AS e_access_until, e.ended_at AS e_ended_at,' . ' p.cycle AS p_cycle, p.status AS p_status, p.percent AS p_percent, p.items_done AS p_items_done, p.items_total AS p_items_total, p.started_at AS p_started_at, p.completed_at AS p_completed_at, p.last_activity_at AS p_last_activity_at' )->add( $catalogue )->add( SqlPart::of(
				' FROM %i c LEFT JOIN %i e ON e.user_id = %d AND e.course_id = c.id LEFT JOIN %i p ON p.user_id = e.user_id AND p.course_id = e.course_id AND p.cycle = e.cycle WHERE c.id IN (' . implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) . ')',
				array_merge( array( Db::table( 'courses' ), Db::table( 'enrolments' ), $user_id, Db::table( 'progress' ) ), $course_ids )
			) );
	}

	public function remember_statuses( int $user_id, array $statuses ): void {
		foreach ( $statuses as $course_id => $status ) {
			$key = $user_id . ':' . (int) $course_id;
			if ( ! isset( $this->statuses[ $key ] ) ) {
				$this->statuses[ $key ] = $status;
			}
		}
	}

	public function forget_facts(): void {
		$this->facts = array();
	}

	private static function enrolment_of( int $user_id, int $course_id, array $row ): ?Enrolment {
		if ( null === $row['e_id'] ) {
			return null;
		}
		return Enrolment::from_row(
			array(
				'id'           => $row['e_id'],
				'user_id'      => $user_id,
				'course_id'    => $course_id,
				'status'       => $row['e_status'],
				'cycle'        => $row['e_cycle'],
				'enrolled_at'  => $row['e_enrolled_at'],
				'access_until' => $row['e_access_until'],
				'ended_at'     => $row['e_ended_at'],
			)
		);
	}

	private function prime_statuses( int $user_id, array $course_ids ): void {
		$out = array();
		foreach ( $course_ids as $id ) {
			$course = $this->facts[ $user_id . ':' . $id ]['course'] ?? null;
			if ( null === $course || $course->prereq_count <= 0 ) {
				$out[ $id ] = new PrereqStatus( true );
				continue;
			}
			if ( ! isset( $this->by_course[ $id ] ) ) {
				continue;
			}
			$missing = array();
			$known   = true;
			foreach ( $this->by_course[ $id ] as $p ) {
				$fact = $this->facts[ $user_id . ':' . $p->requires_course_id ] ?? null;
				if ( null === $fact ) {
					$known = false;
					break;
				}
				$snapshot = $fact['snapshot'];
				if ( self::is_missing( $p, null === $fact['course'] ? null : $fact['course']->state->value, null === $snapshot ? null : $snapshot->status->value, null === $snapshot ? null : $snapshot->percent ) ) {
					$missing[] = $p->requires_course_id;
				}
			}
			if ( $known ) {
				$out[ $id ] = new PrereqStatus( array() === $missing, $missing );
			}
		}
		$this->remember_statuses( $user_id, $out );
	}

	public function dependants( int $course_id ): array {
		return array_map( 'intval', Db::col( 'SELECT course_id FROM %i WHERE requires_course_id = %d ORDER BY course_id', Db::table( 'course_prereqs' ), $course_id ) );
	}

	public function forget( ?int $user_id = null ): void {
		if ( null === $user_id ) {
			$this->by_course = array();
			$this->statuses  = array();
			$this->graph     = null;
			$this->facts     = array();
			return;
		}
		foreach ( array_keys( $this->statuses ) as $key ) {
			if ( str_starts_with( $key, $user_id . ':' ) ) {
				unset( $this->statuses[ $key ] );
			}
		}
		foreach ( array_keys( $this->facts ) as $key ) {
			if ( str_starts_with( $key, $user_id . ':' ) ) {
				unset( $this->facts[ $key ] );
			}
		}
	}
}
