<?php

namespace RoosterLMS\Enrolment;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Progress\ProgressSnapshot;

defined( 'ABSPATH' ) || exit;

final class EnrolmentRepository {

	private array $memo = array();

	public function for_user( int $user_id, array $course_ids ): array {
		$course_ids = CourseRepository::ids( $course_ids );
		if ( $user_id <= 0 || array() === $course_ids ) {
			return array();
		}
		$miss = array();
		foreach ( $course_ids as $id ) {
			if ( ! array_key_exists( $user_id . ':' . $id, $this->memo ) ) {
				$miss[]                             = $id;
				$this->memo[ $user_id . ':' . $id ] = null;
			}
		}
		if ( array() !== $miss ) {
			$rows      = Db::rows(

					'SELECT e.*, p.cycle AS p_cycle, p.status AS p_status, p.percent AS p_percent, p.items_done AS p_items_done, p.items_total AS p_items_total, p.started_at AS p_started_at, p.completed_at AS p_completed_at, p.last_activity_at AS p_last_activity_at
					FROM %i e LEFT JOIN %i p ON p.user_id = e.user_id AND p.course_id = e.course_id AND p.cycle = e.cycle
					WHERE e.user_id = %d AND e.course_id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ')',
					array_merge( array( Db::table( 'enrolments' ), Db::table( 'progress' ), $user_id ), $miss )

			);
			$snapshots = array_fill_keys( $miss, null );
			foreach ( $rows as $row ) {
				$e = Enrolment::from_row( $row );
				$this->memo[ $user_id . ':' . $e->course_id ] = $e;
				if ( null !== $row['p_cycle'] ) {
					$snapshots[ $e->course_id ] = ProgressSnapshot::from_row(
						array(
							'user_id'          => $user_id,
							'course_id'        => $e->course_id,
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
				}
			}
			Services::progress_repo()->remember( $user_id, $snapshots );
		}
		$out = array();
		foreach ( $course_ids as $id ) {
			$e = $this->memo[ $user_id . ':' . $id ];
			if ( null !== $e ) {
				$out[ $id ] = $e;
			}
		}
		return $out;
	}

	public function prime( int $user_id, array $by_course ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		foreach ( $by_course as $course_id => $enrolment ) {
			$key = $user_id . ':' . (int) $course_id;
			if ( ! array_key_exists( $key, $this->memo ) ) {
				$this->memo[ $key ] = $enrolment;
			}
		}
	}

	public function forget( int $user_id ): void {
		foreach ( array_keys( $this->memo ) as $key ) {
			if ( str_starts_with( $key, $user_id . ':' ) ) {
				unset( $this->memo[ $key ] );
			}
		}
	}
}
