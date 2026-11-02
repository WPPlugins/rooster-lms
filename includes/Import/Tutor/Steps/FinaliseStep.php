<?php

namespace RoosterLMS\Import\Tutor\Steps;

use RoosterLMS\Categories\CategoryAudit;
use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Core\Migrator;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RunEvents;
use RoosterLMS\Import\StepCount;
use RoosterLMS\Import\Tutor\Schema;
use RoosterLMS\Ledger\StatsAudit;

defined( 'ABSPATH' ) || exit;

final class FinaliseStep extends TutorStep {

	public function key(): string {
		return 'finalise';
	}

	protected function source_type(): string {
		return 'finalise';
	}

	protected function object_type(): ImportObject {
		return ImportObject::SETTING;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		unset( $c, $after, $limit );
		return array();
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		unset( $c, $key, $data, $entry );
		return null;
	}

	public function count( ImportContext $c ): StepCount {
		return new StepCount( 0, array( 'courses' => count( self::courses( 0, 100000 ) ) ) );
	}

	private static function courses( int $after, int $limit ): array {
		return array_map( 'intval', Db::col( 'SELECT DISTINCT object_id FROM %i WHERE source_lms = %s AND source_type = %s AND object_type = %d AND object_id > %d ORDER BY object_id LIMIT %d', Db::table( 'import_map' ), Schema::SOURCE, 'course', ImportObject::COURSE->value, $after, max( 1, $limit ) ) );
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		if ( $c->dry_run ) {
			return null;
		}
		$phase = (int) ( $cursor['phase'] ?? 0 );
		if ( 0 === $phase ) {
			$next = $this->summaries( $c, (int) ( $cursor['after'] ?? 0 ), $deadline );
			if ( null !== $next ) {
				return array(
					'phase' => 0,
					'after' => $next,
				);
			}
			$phase = 1;
		}
		if ( 1 === $phase ) {
			$rebuild = isset( $cursor['rebuild'] ) && is_array( $cursor['rebuild'] ) ? $cursor['rebuild'] : null;
			if ( null === $rebuild ) {
				$drift   = ( new CategoryAudit() )->drift( CategoryTaxonomy::COURSE );
				$rebuild = array() === $drift ? null : array();
				if ( null !== $rebuild ) {
					$this->finding( $c, 'category_drift', ImportObject::CATEGORY, 0, array( 'count' => count( $drift ) ) );
				}
			}
			while ( null !== $rebuild ) {
				$rebuild = Services::categories()->rebuild_batch( CategoryTaxonomy::COURSE, $rebuild, 200 );
				if ( null !== $rebuild && ! self::in_time( $deadline ) ) {
					return array(
						'phase'   => 1,
						'rebuild' => $rebuild,
					);
				}
			}
		}
		update_option( Migrator::FLUSH_OPTION, 1, true );
		return null;
	}

	private function summaries( ImportContext $c, int $after, float $deadline ): ?int {
		$audit = new StatsAudit();
		$fixed = 0;
		do {
			$courses = self::courses( $after, 25 );
			if ( array() === $courses ) {
				$this->totals( $c, array( 'summaries_fixed' => $fixed ) );
				return null;
			}
			foreach ( $courses as $course_id ) {
				$fixed += (int) Transaction::run(
					static function () use ( $audit, $course_id ): int {
					$fixed = 0;
						$now   = Transaction::now();
						Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'courses' ), $course_id );
						$want = $audit->expected_course( $course_id );
						if ( $want !== $audit->actual_course( $course_id ) ) {
							++$fixed;
							Db::query( 'INSERT INTO %i (course_id, learners, in_progress, completions, updated_at) VALUES (%d, %d, %d, %d, %s) ON DUPLICATE KEY UPDATE learners = VALUES(learners), in_progress = VALUES(in_progress), completions = VALUES(completions), updated_at = VALUES(updated_at)', Db::table( 'course_stats' ), $course_id, $want['learners'], $want['in_progress'], $want['completions'], $now );
						}
						$orgs = array_map( 'intval', Db::col( 'SELECT DISTINCT org_id FROM %i WHERE course_id = %d AND org_id > 0 UNION SELECT org_id FROM %i WHERE course_id = %d', Db::table( 'grants' ), $course_id, Db::table( 'org_course_stats' ), $course_id ) );
						foreach ( array_unique( $orgs ) as $org_id ) {
							$want = $audit->expected_org( $org_id, $course_id );
							if ( $want === $audit->actual_org( $org_id, $course_id ) ) {
								continue;
							}
							++$fixed;
							Db::query( 'INSERT INTO %i (org_id, course_id, assigned, not_started, in_progress, completed, updated_at) VALUES (%d, %d, %d, %d, %d, %d, %s) ON DUPLICATE KEY UPDATE assigned = VALUES(assigned), not_started = VALUES(not_started), in_progress = VALUES(in_progress), completed = VALUES(completed), updated_at = VALUES(updated_at)', Db::table( 'org_course_stats' ), $org_id, $course_id, $want['assigned'], $want['not_started'], $want['in_progress'], $want['completed'], $now );
						}
						return $fixed;
					}
				);
				$after  = $course_id;
			}
		} while ( self::in_time( $deadline ) );
		$this->totals( $c, array( 'summaries_fixed' => $fixed ) );
		return $after;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		unset( $cursor );
		if ( RunEvents::delete( $c->run, $deadline ) ) {
			return array( 'events' => 1 );
		}
		update_option( Migrator::FLUSH_OPTION, 1, true );
		return null;
	}
}
