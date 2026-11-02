<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Categories\CategoryAudit;
use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Core\Migrator;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\StepCount;
use RoosterLMS\Ledger\StatsAudit;
use RoosterLMS\Ledger\UnitStats;

defined( 'ABSPATH' ) || exit;

final class FinaliseStep extends BaseStep {

	public function key(): string {
		return 'finalise';
	}

	private static function courses( int $after, int $limit ): array {
		return array_map( 'intval', Db::col( 'SELECT DISTINCT object_id FROM %i WHERE source_lms = %s AND source_type = %s AND object_type = %d AND object_id > %d ORDER BY object_id LIMIT %d', Db::table( 'import_map' ), Schema::SOURCE, 'course_group', ImportObject::COURSE->value, $after, max( 1, $limit ) ) );
	}

	public function count( ImportContext $c ): StepCount {
		return new StepCount( count( $this->site->courses() ), array( 'organisations' => count( $this->site->hotels() ) ) );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		return null;
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		if ( $c->dry_run ) {
			return null;
		}
		return self::phases(
			$cursor,
			array(
				fn( array $cur ): ?array => $this->summaries( $c, $cur, $deadline ),
				fn( array $cur ): ?array => $this->categories( $c, $cur, $deadline ),
				fn( array $cur ): ?array => $this->unit_stats( $c, $cur, $deadline ),
				static function (): ?array {
					update_option( Migrator::FLUSH_OPTION, 1, true );
					return null;
				},
			)
		);
	}

	private function unit_stats( ImportContext $c, array $cursor, float $deadline ): ?array {
		$after = (int) ( $cursor['after'] ?? 0 );
		$fixed = 0;
		do {
			$orgs = array_map( 'intval', Db::col( 'SELECT DISTINCT m.object_id FROM %i m JOIN %i o ON o.id = m.object_id AND o.status <> %d WHERE m.source_lms = %s AND m.object_type = %d AND m.object_id > %d ORDER BY m.object_id LIMIT 10', Db::table( 'import_map' ), Db::table( 'orgs' ), \RoosterLMS\Orgs\OrgStatus::DELETED->value, Schema::SOURCE, ImportObject::ORG->value, $after ) );
			if ( array() === $orgs ) {
				$this->totals( $c, array( 'unit_stats_fixed' => $fixed ) );
				return null;
			}
			foreach ( $orgs as $org_id ) {
				$fixed += UnitStats::fill( $org_id )['repaired'];
				$after  = $org_id;
			}
		} while ( self::in_time( $deadline ) );
		$this->totals( $c, array( 'unit_stats_fixed' => $fixed ) );
		return array( 'after' => $after );
	}

	private function summaries( ImportContext $c, array $cursor, float $deadline ): ?array {
		$audit = new StatsAudit();
		$after = (int) ( $cursor['after'] ?? 0 );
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
		return array( 'after' => $after );
	}

	private function categories( ImportContext $c, array $cursor, float $deadline ): ?array {
		$rebuild = isset( $cursor['rebuild'] ) && is_array( $cursor['rebuild'] ) ? $cursor['rebuild'] : null;
		if ( null === $rebuild ) {
			$drift = ( new CategoryAudit() )->drift( CategoryTaxonomy::COURSE );
			if ( array() === $drift ) {
				return null;
			}
			$this->finding( $c, 'category_drift', ImportObject::CATEGORY, 0, array( 'count' => count( $drift ) ) );
			$rebuild = array();
		}
		do {
			$rebuild = Services::categories()->rebuild_batch( CategoryTaxonomy::COURSE, $rebuild, 200 );
			if ( null === $rebuild ) {
				return null;
			}
		} while ( self::in_time( $deadline ) );
		return array( 'rebuild' => $rebuild );
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		if ( \RoosterLMS\Import\Lms\RunEvents::delete( $c->run, $deadline ) ) {
			return array( 'events' => 1 );
		}
		update_option( Migrator::FLUSH_OPTION, 1, true );
		return null;
	}
}
