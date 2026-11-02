<?php

namespace RoosterLMS\Import\LearnPress\Steps;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ArchiveRepository;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnPress\Maps;
use RoosterLMS\Import\LearnPress\Reader;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\TimeRules;
use RoosterLMS\Progress\CompletedBy;
use RoosterLMS\Progress\ImportedProgress;
use RoosterLMS\Progress\ProgressFlag;
use RoosterLMS\Progress\ProgressResult;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class ProgressStep extends LpStep {

	public const ITEM_TYPES = array( Reader::LESSON, Reader::QUIZ, Reader::ASSIGNMENT );

	public function key(): string {
		return 'progress';
	}

	protected function source_type(): string {
		return 'progress';
	}

	protected function object_type(): ImportObject {
		return ImportObject::PROGRESS;
	}

	public static function item_rows( array $pairs ): array {
		$users = array_values( array_unique( array_map( static fn( array $p ): int => (int) $p['user'], $pairs ) ) );
		$rows  = Reader::user_items_of( $users, self::ITEM_TYPES );
		$owner = array();
		$posts = array();
		foreach ( $pairs as $key => $pair ) {
			foreach ( (array) ( $pair['periods'] ?? GrantsStep::periods( $pair['rows'] ) ) as $i => $period ) {
				foreach ( (array) $period['ids'] as $id ) {
					$owner[ (int) $id ] = array( $key, $i );
				}
			}
			foreach ( $pair['rows'] as $row ) {
				$posts[ $pair['user'] . ':' . $row['item'] ] = $owner[ (int) $row['id'] ] ?? null;
			}
		}
		$out = array();
		foreach ( $rows as $user => $list ) {
			foreach ( $list as $row ) {
				$to = $owner[ $row['parent'] ] ?? ( 0 === $row['parent'] ? ( $posts[ $user . ':' . $row['ref'] ] ?? null ) : null );
				if ( null !== $to ) {
					$out[ $to[0] ][ $to[1] ][] = $row;
				}
			}
		}
		return $out;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$pairs = GrantsStep::pairs( $after, $limit, $this->more );
		if ( array() === $pairs ) {
			return array();
		}
		$items   = self::item_rows( $pairs );
		$periods = array();
		foreach ( $pairs as $pair ) {
			foreach ( $pair['rows'] as $row ) {
				$periods[] = $row['id'];
			}
		}
		$results = Reader::results( $periods );
		foreach ( $pairs as $key => $pair ) {
			$pairs[ $key ]['items']   = $items[ $key ] ?? array();
			$pairs[ $key ]['percent'] = array();
			foreach ( $pair['periods'] as $i => $period ) {
				foreach ( (array) $period['ids'] as $id ) {
					$list = $results[ (int) $id ] ?? array();
					$last = end( $list );
					if ( false !== $last && isset( $last['result']['result'] ) && is_numeric( $last['result']['result'] ) ) {
						$pairs[ $key ]['percent'][ $i ] = max( $pairs[ $key ]['percent'][ $i ] ?? 0, (int) round( max( 0.0, min( 100.0, (float) $last['result']['result'] ) ) ) );
					}
				}
			}
		}
		return $pairs;
	}

	public static function records( array $rows, array $units, array $items, int $course ): array {
		$done     = array();
		$started  = array();
		$estimate = 0;
		$unknown  = 0;
		foreach ( $rows as $row ) {
			$item = $items[ $course . ':' . ( $units[ $row['item'] ] ?? 0 ) ] ?? 0;
			if ( $item <= 0 ) {
				continue;
			}
			$completed = match ( $row['type'] ) {
				Reader::LESSON => in_array( $row['status'], array( 'completed', 'passed' ), true ),
				Reader::QUIZ => 'completed' === $row['status'] && 'passed' === $row['graduation'],
				default => 'passed' === $row['graduation'],
			};
			$start = TimeRules::from_utc( $row['start'] );
			if ( $completed ) {
				$at = TimeRules::from_utc( $row['end'] );
				if ( null === $at && null !== $start ) {
					$at = $start;
					++$estimate;
				}
				if ( null === $at ) {
					++$unknown;
					continue;
				}
				$done[ $item ] = isset( $done[ $item ] ) ? min( $done[ $item ], $at ) : $at;
			} elseif ( null !== $start ) {
				$started[ $item ] = isset( $started[ $item ] ) ? min( $started[ $item ], $start ) : $start;
			}
		}
		return array( $done, array_diff_key( $started, $done ), $estimate, $unknown );
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$user   = (int) $data['user'];
		$course = (int) $data['course'];
		if ( array() === RawReader::existing_users( array( $user ) ) ) {
			return null;
		}
		$enrolment = Maps::enrolments( array( $user ), array( $course ) )[ $user . ':' . $course ] ?? null;
		if ( null === $enrolment ) {
			Services::archive()->put( $c->run->id, Reader::SOURCE, Reader::USER_ITEMS, 'pair:' . $key, $user, $course, ArchiveRepository::ORPHAN, array( 'periods' => $data['rows'], 'items' => $data['items'] ) );
			$archive = (int) Db::value( 'SELECT id FROM %i WHERE source_lms = %s AND source_table = %s AND source_key = %s', Db::table( 'import_archive' ), Reader::SOURCE, Reader::USER_ITEMS, 'pair:' . $key );
			$this->put( $c, 'orphan', $key, ImportObject::ARCHIVE, $archive, self::checksum( $data ) );
			$this->finding( $c, 'progress_orphan', ImportObject::PROGRESS, $user, array( 'course' => $course ) );
			return null;
		}
		$posts = array();
		foreach ( (array) $data['items'] as $list ) {
			foreach ( $list as $row ) {
				$posts[] = $row['item'];
			}
		}
		$units   = Maps::units( $posts );
		$items   = Maps::items( array( $course ) );
		$periods = array_values( (array) ( $data['periods'] ?? GrantsStep::periods( (array) $data['rows'] ) ) );
		$last    = count( $periods ) - 1;
		$flags   = 0;
		foreach ( $periods as $i => $period ) {
			list( $done, $started, $estimate, $unknown ) = self::records( (array) ( $data['items'][ $i ] ?? array() ), $units, $items, $course );
			if ( $unknown > 0 ) {
				$this->finding( $c, 'item_date_unknown', ImportObject::PROGRESS, $user, array( 'course' => $course, 'count' => $unknown ) );
			}
			$passed    = 'passed' === $period['graduation'];
			$failed    = 'failed' === $period['graduation'];
			$completed = $passed ? TimeRules::from_utc( $period['end'] ) : null;
			$flags     = ( $estimate > 0 ? ProgressFlag::DATES_ESTIMATED->value : 0 ) | ( $passed && null === $completed ? ProgressFlag::DATE_UNKNOWN->value : 0 );
			$start     = TimeRules::from_utc( $period['start'] );
			$status    = $passed ? ProgressStatus::COMPLETED : ( null !== $start || array() !== $done ? ProgressStatus::IN_PROGRESS : ProgressStatus::NOT_STARTED );
			$result    = $passed ? ProgressResult::PASSED : ( $failed ? ProgressResult::FAILED : ProgressResult::NONE );
			$percent   = (int) ( $data['percent'][ $i ] ?? 0 );
			if ( $failed && $i === $last ) {
				$this->finding( $c, 'course_failed', ImportObject::PROGRESS, $user, array( 'course' => $course ) );
			}
			if ( $i === $last ) {
				Services::progress()->import_progress( $user, $course, new ImportedProgress( $status, $percent, $start, $completed, $done, $flags, $started ), $c->actor );
				Db::query( 'UPDATE %i SET result = %d WHERE user_id = %d AND course_id = %d AND cycle = %d', Db::table( 'progress' ), $result->value, $user, $course, $enrolment['cycle'] );
				continue;
			}
			$this->cycle( $user, $course, $i + 1, $status, $result, $percent, $start, $completed, $flags | ProgressFlag::IMPORTED->value, $done );
		}
		Services::progress_repo()->forget( $user );
		return new LmsWrite( ImportObject::PROGRESS, (int) $enrolment['id'] );
	}

	private function cycle( int $user, int $course, int $cycle, ProgressStatus $status, ProgressResult $result, int $percent, ?string $start, ?string $completed, int $flags, array $done ): void {
		global $wpdb;
		$now   = gmdate( 'Y-m-d H:i:s' );
		$total = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE course_id = %d AND state = 1 AND is_required = 1', Db::table( 'items' ), $course );
		Db::query(
			SqlPart::of( 'INSERT INTO %i (user_id, course_id, cycle, status, result, percent, items_done, items_total, flags, updated_at, started_at, completed_at) VALUES (%d, %d, %d, %d, %d, %d, %d, %d, %d, %s, ', Db::table( 'progress' ), $user, $course, $cycle, $status->value, $result->value, ProgressStatus::COMPLETED === $status ? 100 : $percent, count( $done ), $total, $flags, $now )->add( null === $start ? SqlPart::of( 'NULL' ) : SqlPart::of( '%s', $start ) )->add( ', ' )->add( null === $completed ? SqlPart::of( 'NULL' ) : SqlPart::of( '%s', $completed ) )->add( ')' . ' ON DUPLICATE KEY UPDATE status = VALUES(status), result = VALUES(result), percent = VALUES(percent), items_done = VALUES(items_done), items_total = VALUES(items_total), flags = VALUES(flags), started_at = VALUES(started_at), completed_at = VALUES(completed_at), updated_at = VALUES(updated_at)' )
		);
		foreach ( $done as $item => $at ) {
			Db::query( 'INSERT INTO %i (user_id, item_id, cycle, course_id, status, started_at, completed_at, completed_by, updated_at) VALUES (%d, %d, %d, %d, %d, %s, %s, %d, %s) ON DUPLICATE KEY UPDATE status = VALUES(status), completed_at = VALUES(completed_at), completed_by = VALUES(completed_by)', Db::table( 'item_progress' ), $user, $item, $cycle, $course, ProgressStatus::COMPLETED->value, $at, $at, CompletedBy::IMPORT->value, $now );
		}
	}

	protected function undo_plan(): array {
		return array(
			array(
				'orphan',
				ImportObject::ARCHIVE,
				static function ( ImportContext $c, array $entries ): array {
					foreach ( $entries as $entry ) {
						Services::archive()->delete_key( Reader::SOURCE, Reader::USER_ITEMS, 'pair:' . $entry->source_key );
					}
					return array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries );
				},
			),
			array(
				'progress',
				ImportObject::PROGRESS,
				static function ( ImportContext $c, array $entries ): array {
				$done = array();
					foreach ( $entries as $entry ) {
						list( $user, $course ) = array_map( 'intval', array_pad( explode( ':', $entry->source_key ), 2, 0 ) );
						foreach ( array( 'item_progress', 'progress' ) as $table ) {
							Db::query( 'DELETE FROM %i WHERE user_id = %d AND course_id = %d', Db::table( $table ), $user, $course );
						}
						Services::progress_repo()->forget( $user );
						$done[] = $entry->object_id;
					}
					return $done;
				},
			),
		);
	}
}
