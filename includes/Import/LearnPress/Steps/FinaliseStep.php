<?php

namespace RoosterLMS\Import\LearnPress\Steps;

use RoosterLMS\Categories\CategoryAudit;
use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Core\Migrator;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnPress\Reader;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\ReadOnlyGuard;
use RoosterLMS\Import\Lms\RunEvents;
use RoosterLMS\Ledger\StatsAudit;

defined( 'ABSPATH' ) || exit;

final class FinaliseStep extends LpStep {

	public function key(): string {
		return 'finalise';
	}

	protected function source_type(): string {
		return 'finalise';
	}

	protected function object_type(): ImportObject {
		return ImportObject::COURSE;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		return array();
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		return null;
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		if ( $c->dry_run ) {
			return null;
		}
		global $wpdb;
		if ( 'categories' !== ( $cursor['phase'] ?? '' ) ) {
			$audit = new StatsAudit();
			$after = (int) ( $cursor['after'] ?? 0 );
			$fixed = 0;
			do {
				$courses = array_map( 'intval', Db::col( 'SELECT DISTINCT object_id FROM %i WHERE source_lms = %s AND source_type = %s AND object_type = %d AND object_id > %d ORDER BY object_id LIMIT 25', Db::table( 'import_map' ), Reader::SOURCE, 'course', ImportObject::COURSE->value, $after ) );
				foreach ( $courses as $course ) {
					$fixed += (int) Transaction::run(
						static function () use ( $audit, $course ): int {
							$n   = 0;
							$now = Transaction::now();
							Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'courses' ), $course );
							$want = $audit->expected_course( $course );
							if ( $want !== $audit->actual_course( $course ) ) {
								++$n;
								Db::query( 'INSERT INTO %i (course_id, learners, in_progress, completions, updated_at) VALUES (%d, %d, %d, %d, %s) ON DUPLICATE KEY UPDATE learners = VALUES(learners), in_progress = VALUES(in_progress), completions = VALUES(completions), updated_at = VALUES(updated_at)', Db::table( 'course_stats' ), $course, $want['learners'], $want['in_progress'], $want['completions'], $now );
							}
							foreach ( array_unique( array_map( 'intval', Db::col( 'SELECT DISTINCT org_id FROM %i WHERE course_id = %d AND org_id > 0 UNION SELECT org_id FROM %i WHERE course_id = %d', Db::table( 'grants' ), $course, Db::table( 'org_course_stats' ), $course ) ) ) as $org ) {
								$want = $audit->expected_org( $org, $course );
								if ( $want !== $audit->actual_org( $org, $course ) ) {
									++$n;
									Db::query( 'INSERT INTO %i (org_id, course_id, assigned, not_started, in_progress, completed, updated_at) VALUES (%d, %d, %d, %d, %d, %d, %s) ON DUPLICATE KEY UPDATE assigned = VALUES(assigned), not_started = VALUES(not_started), in_progress = VALUES(in_progress), completed = VALUES(completed), updated_at = VALUES(updated_at)', Db::table( 'org_course_stats' ), $org, $course, $want['assigned'], $want['not_started'], $want['in_progress'], $want['completed'], $now );
								}
							}
							return $n;
						}
					);
					$after = $course;
				}
				if ( array() === $courses ) {
					$this->totals( $c, array( 'summaries_fixed' => $fixed ) );
					return array( 'phase' => 'categories' );
				}
			} while ( self::in_time( $deadline ) );
			$this->totals( $c, array( 'summaries_fixed' => $fixed ) );
			return array( 'after' => $after );
		}
		$rebuild = isset( $cursor['rebuild'] ) && is_array( $cursor['rebuild'] ) ? $cursor['rebuild'] : null;
		if ( null === $rebuild ) {
			if ( array() === ( new CategoryAudit() )->drift( CategoryTaxonomy::COURSE ) ) {
				update_option( Migrator::FLUSH_OPTION, 1, true );
				return null;
			}
			$rebuild = array();
		}
		do {
			$rebuild = Services::categories()->rebuild_batch( CategoryTaxonomy::COURSE, $rebuild, 200 );
			if ( null === $rebuild ) {
				update_option( Migrator::FLUSH_OPTION, 1, true );
				return null;
			}
		} while ( self::in_time( $deadline ) );
		return array(
			'phase'   => 'categories',
			'rebuild' => $rebuild,
		);
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return ReadOnlyGuard::run(
			$this->source->signals()->table_prefixes,
			function () use ( $c, $deadline ): ?array {
				return RunEvents::delete( $c->run, $deadline ) ? array( 'events' => 1 ) : null;
			}
		);
	}
}
