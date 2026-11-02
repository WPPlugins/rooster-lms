<?php

namespace RoosterLMS\Progress;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Data\Db;

defined( 'ABSPATH' ) || exit;

final class ProgressRepository {

	private array $memo = array();

	private array $statuses = array();

	private array $facts = array();

	public const AWAITING_RESULTS = 1;

	public const MAY_CONTINUE = 2;

	private ?ScopedProgress $scoped = null;

	public function scoped(): ScopedProgress {
		if ( null === $this->scoped ) {
			$this->scoped = new ScopedProgress();
		}
		return $this->scoped;
	}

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
			$rows = Db::rows(

					'SELECT p.* FROM %i e
					JOIN %i p ON p.user_id = e.user_id AND p.course_id = e.course_id AND p.cycle = e.cycle
					WHERE e.user_id = %d AND e.course_id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ')',
					array_merge( array( Db::table( 'enrolments' ), Db::table( 'progress' ), $user_id ), $miss )

			);
			foreach ( $rows as $row ) {
				$this->memo[ $user_id . ':' . (int) $row['course_id'] ] = ProgressSnapshot::from_row( $row );
			}
		}
		$out = array();
		foreach ( $course_ids as $id ) {
			$snapshot = $this->memo[ $user_id . ':' . $id ];
			if ( null !== $snapshot ) {
				$out[ $id ] = $snapshot;
			}
		}
		return $out;
	}

	public function remember( int $user_id, array $snapshots ): void {
		foreach ( $snapshots as $course_id => $snapshot ) {
			$this->memo[ $user_id . ':' . (int) $course_id ] = $snapshot;
		}
	}

	public function item_statuses( int $user_id, int $course_id, int $cycle ): array {
		$key = $user_id . ':' . $course_id . ':' . $cycle;
		if ( isset( $this->statuses[ $key ] ) ) {
			return $this->statuses[ $key ];
		}
		$out   = array();
		$facts = array();
		$rows = Db::rows( 'SELECT item_id, status, flags, completed_at FROM %i WHERE user_id = %d AND course_id = %d AND cycle = %d', Db::table( 'item_progress' ), $user_id, $course_id, $cycle );
		foreach ( $rows as $row ) {
			$out[ (int) $row['item_id'] ]   = ProgressStatus::tryFrom( (int) $row['status'] ) ?? ProgressStatus::NOT_STARTED;
			$facts[ (int) $row['item_id'] ] = array(
				'flags'        => (int) ( $row['flags'] ?? 0 ),
				'completed_at' => isset( $row['completed_at'] ) ? (string) $row['completed_at'] : null,
			);
		}
		$this->statuses[ $key ] = $out;
		$this->facts[ $key ]    = $facts;
		return $out;
	}

	public function item_flags( int $user_id, int $course_id, int $cycle ): array {
		$this->item_statuses( $user_id, $course_id, $cycle );
		return array_map( static fn( array $f ): int => $f['flags'], $this->facts[ $user_id . ':' . $course_id . ':' . $cycle ] ?? array() );
	}

	public function item_completed_at( int $user_id, int $course_id, int $cycle ): array {
		$this->item_statuses( $user_id, $course_id, $cycle );
		return array_map( static fn( array $f ): ?string => $f['completed_at'], $this->facts[ $user_id . ':' . $course_id . ':' . $cycle ] ?? array() );
	}

	public function forget( int $user_id ): void {
		$this->scoped?->forget( $user_id );
		foreach ( array_keys( $this->memo ) as $key ) {
			if ( str_starts_with( $key, $user_id . ':' ) ) {
				unset( $this->memo[ $key ] );
			}
		}
		foreach ( array_keys( $this->statuses ) as $key ) {
			if ( str_starts_with( $key, $user_id . ':' ) ) {
				unset( $this->statuses[ $key ], $this->facts[ $key ] );
			}
		}
	}
}
