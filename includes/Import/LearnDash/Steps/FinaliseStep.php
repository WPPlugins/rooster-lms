<?php

namespace RoosterLMS\Import\LearnDash\Steps;

use RoosterLMS\Categories\CategoryAudit;
use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Community\ReviewSource;
use RoosterLMS\Community\Reviews;
use RoosterLMS\Core\Migrator;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnDash\LdSite;
use RoosterLMS\Import\LearnDash\LdStep;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RunEvents;
use RoosterLMS\Import\StepCount;
use RoosterLMS\Ledger\StatsAudit;
use RoosterLMS\Ledger\UnitStats;

defined( 'ABSPATH' ) || exit;

final class FinaliseStep extends LdStep {

	public function key(): string {
		return 'finalise';
	}

	protected function source_type(): string {
		return 'finalise';
	}

	protected function object_type(): ImportObject {
		return ImportObject::SETTING;
	}

	public function count( ImportContext $c ): StepCount {
		return new StepCount( count( $this->site( $c )->course_groups( $c->options ) ) );
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		return array();
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		return null;
	}

	private static function ours( string $type, ImportObject $kind, int $after ): array {
		return array_map( 'intval', Db::col( 'SELECT DISTINCT object_id FROM %i WHERE source_lms = %s AND source_type = %s AND object_type = %d AND object_id > %d ORDER BY object_id LIMIT 25', Db::table( 'import_map' ), LdSite::SOURCE, $type, $kind->value, $after ) );
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		if ( $c->dry_run ) {
			return null;
		}
		$phase = (int) ( $cursor['phase'] ?? 0 );
		$after = (int) ( $cursor['after'] ?? 0 );
		$audit = new StatsAudit();
		while ( $phase < 4 ) {
			if ( 0 === $phase ) {
				$courses = self::ours( 'course', ImportObject::COURSE, $after );
				foreach ( $courses as $course ) {
					Transaction::run(
						static function () use ( $audit, $course ): void {
						$now  = Transaction::now();
							$want = $audit->expected_course( $course );
							Db::query( 'INSERT INTO %i (course_id, learners, in_progress, completions, updated_at) VALUES (%d, %d, %d, %d, %s) ON DUPLICATE KEY UPDATE learners = VALUES(learners), in_progress = VALUES(in_progress), completions = VALUES(completions), updated_at = VALUES(updated_at)', Db::table( 'course_stats' ), $course, $want['learners'], $want['in_progress'], $want['completions'], $now );
							foreach ( array_map( 'intval', Db::col( 'SELECT DISTINCT org_id FROM %i WHERE course_id = %d AND org_id > 0', Db::table( 'grants' ), $course ) ) as $org ) {
								$o = $audit->expected_org( $org, $course );
								Db::query( 'INSERT INTO %i (org_id, course_id, assigned, not_started, in_progress, completed, updated_at) VALUES (%d, %d, %d, %d, %d, %d, %s) ON DUPLICATE KEY UPDATE assigned = VALUES(assigned), not_started = VALUES(not_started), in_progress = VALUES(in_progress), completed = VALUES(completed), updated_at = VALUES(updated_at)', Db::table( 'org_course_stats' ), $org, $course, $o['assigned'], $o['not_started'], $o['in_progress'], $o['completed'], $now );
							}
						}
					);
					if ( Db::value( 'SELECT 1 FROM %i WHERE course_id = %d AND source = %d LIMIT 1', Db::table( 'course_reviews' ), $course, ReviewSource::IMPORT->value ) ) {
						Transaction::run( static fn() => Reviews::recount( $course ) );
					}
					$after = $course;
				}
			} elseif ( 1 === $phase ) {
				$orgs = array_merge( self::ours( 'group', ImportObject::ORG, $after ), self::ours( 'gorg', ImportObject::ORG, $after ) );
				sort( $orgs );
				$courses = array_slice( $orgs, 0, 10 );
				foreach ( $courses as $org ) {
					if ( null !== Services::org_repo()->get( $org ) ) {
						UnitStats::fill( $org );
					}
					$after = $org;
				}
			} elseif ( 2 === $phase ) {
				$courses = array();
				$drift   = ( new CategoryAudit() )->drift( CategoryTaxonomy::COURSE );
				if ( array() !== $drift ) {
					$this->finding( $c, 'category_drift', ImportObject::CATEGORY, 0, array( 'count' => count( $drift ) ) );
					$rebuild = array();
					do {
						$rebuild = Services::categories()->rebuild_batch( CategoryTaxonomy::COURSE, $rebuild, 500 );
					} while ( null !== $rebuild );
				}
			} else {
				$courses = array();
				update_option( Migrator::FLUSH_OPTION, 1, true );
			}
			if ( array() === $courses ) {
				++$phase;
				$after = 0;
			}
			if ( ! self::in_time( $deadline ) ) {
				return $phase < 4 ? array(
					'phase' => $phase,
					'after' => $after,
				) : null;
			}
		}
		return null;
	}

	protected function undo_phases( ImportContext $c ): array {
		return array(
			static function ( array $cur, float $deadline ) use ( $c ): ?array {
				if ( RunEvents::delete( $c->run, $deadline ) ) {
					return array( 'events' => 1 );
				}
				update_option( Migrator::FLUSH_OPTION, 1, true );
				return null;
			},
		);
	}
}
