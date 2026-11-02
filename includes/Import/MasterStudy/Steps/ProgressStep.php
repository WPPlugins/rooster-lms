<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\ProBridge;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\MasterStudy\Site;
use RoosterLMS\Import\StepCount;
use RoosterLMS\Progress\ImportedProgress;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class ProgressStep extends BaseStep {

	private array $lessons_memo = array();

	public function key(): string {
		return 'progress';
	}

	public static function status( string $status ): ProgressStatus {
		return match ( strtolower( trim( $status ) ) ) {
			'completed', 'passed' => ProgressStatus::COMPLETED,
			'in_progress', 'failed' => ProgressStatus::IN_PROGRESS,
			default => ProgressStatus::NOT_STARTED,
		};
	}

	public static function merge( array $groups ): array {
		$out = array();
		foreach ( $groups as $group ) {
			$course = $group['course'];
			foreach ( $group['rows'] as $row ) {
				$status = self::status( (string) $row['status'] );
				$cur    = $out[ $course ] ?? array(
					'status'    => ProgressStatus::NOT_STARTED,
					'percent'   => 0,
					'started'   => 0,
					'completed' => 0,
					'rows'      => array(),
				);
				$start  = Reader::int( $row['start_time'] );
				$end    = Reader::int( $row['end_time'] );

				$cur['status']  = $status->value > $cur['status']->value ? $status : $cur['status'];
				$cur['percent'] = max( $cur['percent'], max( 0, min( 100, (int) $row['progress_percent'] ) ) );
				$cur['started'] = $start > 0 && ( 0 === $cur['started'] || $start < $cur['started'] ) ? $start : $cur['started'];
				if ( ProgressStatus::COMPLETED === $status && $end > 0 && ( 0 === $cur['completed'] || $end < $cur['completed'] ) ) {
					$cur['completed'] = $end;
				}
				$cur['rows'][]  = (int) $row['user_course_id'];
				$out[ $course ] = $cur;
			}
		}
		foreach ( $out as $course => $p ) {
			sort( $p['rows'] );
			$out[ $course ] = array(
				'status'    => $p['status'],
				'percent'   => $p['percent'],
				'started'   => ProgressStatus::NOT_STARTED === $p['status'] ? null : Reader::utc( $p['started'] ),
				'completed' => ProgressStatus::COMPLETED === $p['status'] ? Reader::utc( $p['completed'] ) : null,
				'rows'      => $p['rows'],
			);
		}
		ksort( $out );
		return $out;
	}

	private function lessons( array $users ): array {
		$out = array(
			'done'    => array(),
			'rows'    => array(),
			'skipped' => array(),
		);
		if ( array() === $users || ! $this->site->has( Schema::USER_LESSONS ) ) {
			return $out;
		}
		$rows = Db::rows( 'SELECT user_id, course_id, lesson_id, start_time, end_time FROM %i WHERE user_id IN (' . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ') ORDER BY user_lesson_id', array_merge( array( Schema::table( Schema::USER_LESSONS ) ), $users ) );
		if ( array() === $rows ) {
			return $out;
		}
		$courses = Site::objects_of( ObjectType::COURSE, array_map( static fn( array $r ): int => (int) $r['course_id'], $rows ) );
		$units   = Site::objects_of( ObjectType::UNIT, array_map( static fn( array $r ): int => (int) $r['lesson_id'], $rows ) );
		$c_ids   = Reader::ids( array_values( $courses ) );
		$u_ids   = Reader::ids( array_values( $units ) );
		$items   = array();
		if ( array() !== $c_ids && array() !== $u_ids ) {
			foreach ( Db::rows( 'SELECT id, course_id, unit_id FROM %i WHERE state = 1 AND course_id IN (' . implode( ',', array_fill( 0, count( $c_ids ), '%d' ) ) . ') AND unit_id IN (' . implode( ',', array_fill( 0, count( $u_ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'items' ) ), $c_ids, $u_ids ) ) as $row ) {
				$items[ (int) $row['course_id'] . ':' . (int) $row['unit_id'] ] = (int) $row['id'];
			}
		}
		foreach ( $rows as $row ) {
			$course = $courses[ (int) $row['course_id'] ] ?? 0;
			$item   = $items[ $course . ':' . ( $units[ (int) $row['lesson_id'] ] ?? 0 ) ] ?? 0;
			$at     = Reader::utc( $row['end_time'] ) ?? Reader::utc( $row['start_time'] );
			$user   = (int) $row['user_id'];
			if ( $item <= 0 || null === $at ) {
				$reason = $item <= 0 ? 'not_placed' : 'no_date';
				$slot   = $course > 0 ? $course : - (int) $row['course_id'];

				$out['skipped'][ $user ][ $reason ][ $slot ] = ( $out['skipped'][ $user ][ $reason ][ $slot ] ?? 0 ) + 1;
				continue;
			}
			$out['rows'][ $user ][ $course ] = ( $out['rows'][ $user ][ $course ] ?? 0 ) + 1;
			if ( ! isset( $out['done'][ $user ][ $course ][ $item ] ) || $at < $out['done'][ $user ][ $course ][ $item ] ) {
				$out['done'][ $user ][ $course ][ $item ] = $at;
			}
		}
		return $out;
	}

	public static function former_progress( int $user, array $a ): array {
		list( $first, $last ) = GrantsStep::former_dates( $user, $a );
		return array(
			'status'    => $a['certificate'] ? ProgressStatus::COMPLETED : ProgressStatus::NOT_STARTED,
			'percent'   => $a['certificate'] ? 100 : 0,
			'started'   => null === $a['first'] && null === $a['last'] ? null : $first,
			'completed' => null === $a['last'] && null === $a['first'] ? null : $last,
			'rows'      => array(),
		);
	}

	public function count( ImportContext $c ): StepCount {
		$out = array(
			'completed'   => 0,
			'in_progress' => 0,
			'not_started' => 0,
			'no_date'     => 0,
			'former'      => 0,
		);
		if ( ! $this->site->has( Schema::USER_COURSES ) ) {
			return new StepCount( 0, $out );
		}
		$total = 0;
		$after = 0;
		do {
			$users = GrantsStep::users( $after, 500, $this->site );
			if ( array() === $users ) {
				break;
			}
			$after = (int) end( $users );
			$set   = GrantsStep::groups( $this->site, $users, true );
			foreach ( $set['groups'] as $groups ) {
				foreach ( self::merge( $groups ) as $p ) {
					++$total;
					++$out[ strtolower( $p['status']->name ) ];
					$out['no_date'] += ProgressStatus::COMPLETED === $p['status'] && null === $p['completed'] ? 1 : 0;
				}
			}
			foreach ( $set['former'] as $list ) {
				$total         += count( $list );
				$out['former'] += count( $list );
			}
		} while ( true );
		return new StepCount( $total, $out );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run || ! $this->site->has( Schema::USER_COURSES ) ) {
			return null;
		}
		$users = GrantsStep::users( (int) $after, max( 1, $limit ), $this->site );
		if ( array() === $users ) {
			return null;
		}
		$set     = GrantsStep::groups( $this->site, $users );
		$lessons = $this->lessons( $users );
		$sum     = array();
		$last    = null;
		$skipped = array();
		$exists  = Reader::existing_users( array_keys( $lessons['rows'] ) );
		foreach ( $users as $user ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$last = $user;
			$used = array();
			foreach ( self::merge( $set['groups'][ $user ] ?? array() ) as $course => $p ) {
				$outcome         = $this->one( $c, $user, $course, $p, $lessons['done'][ $user ][ $course ] ?? array() );
				$sum[ $outcome ] = ( $sum[ $outcome ] ?? 0 ) + 1;
				$used[ $course ] = true;
			}
			foreach ( $set['former'][ $user ] ?? array() as $course => $a ) {
				$outcome         = $this->one( $c, $user, $course, self::former_progress( $user, $a ), $lessons['done'][ $user ][ $course ] ?? array() );
				$sum[ $outcome ] = ( $sum[ $outcome ] ?? 0 ) + 1;
				$used[ $course ] = true;

				$sum['former_progress'] = ( $sum['former_progress'] ?? 0 ) + 1;
			}
			foreach ( $lessons['skipped'][ $user ] ?? array() as $reason => $by_course ) {
				foreach ( $by_course as $course => $n ) {
					$skipped[ $reason ][ $course ] = ( $skipped[ $reason ][ $course ] ?? 0 ) + $n;
				}
			}
			foreach ( $lessons['rows'][ $user ] ?? array() as $course => $n ) {
				if ( ! isset( $used[ $course ] ) ) {
					$reason = isset( $exists[ $user ] ) ? 'no_enrolment' : 'deleted_user';

					$skipped[ $reason ][ $course ] = ( $skipped[ $reason ][ $course ] ?? 0 ) + $n;
				}
			}
		}
		foreach ( $skipped as $reason => $by_course ) {
			foreach ( $by_course as $course => $n ) {
				$sum[ 'lessons_' . $reason ] = ( $sum[ 'lessons_' . $reason ] ?? 0 ) + $n;
				$this->finding(
					$c,
					'lesson_progress_skipped',
					$course > 0 ? ImportObject::COURSE : ImportObject::POST,
					abs( (int) $course ),
					array(
						'reason' => (string) $reason,
						'rows'   => $n,
					)
				);
			}
		}
		$this->totals( $c, $sum );
		return null === $last ? null : (string) $last;
	}

	private function one( ImportContext $c, int $user, int $course, array $p, array $items ): string {
		$row     = Services::course_repo()->get( $course );
		$lessons = null === $row ? array() : $this->lesson_items( (int) $row->home_post_id );
		$started = array();
		if ( ProgressStatus::COMPLETED === $p['status'] && null === $p['completed'] && array() !== $items ) {
			$p['completed'] = max( $items );
		}
		if ( ProgressStatus::COMPLETED === $p['status'] && null !== $p['completed'] ) {
			foreach ( $lessons as $lesson ) {
				$items[ $lesson['item'] ] = $p['completed'];
			}
			if ( array() === $lessons && null !== $row ) {
				$package = $this->entry( 'package_item', (string) $row->home_post_id );
				if ( null !== $package && $package->object_id > 0 ) {
					$items[ $package->object_id ] = $p['completed'];
				}
			}
		} elseif ( ProgressStatus::IN_PROGRESS === $p['status'] && array() !== $lessons ) {
			$at   = $this->location_item( $p['rows'], $lessons );
			$item = $at > 0 ? $at : (int) reset( $lessons )['item'];
			if ( $item > 0 && ! isset( $items[ $item ] ) ) {
				$started[ $item ] = $p['started'] ?? gmdate( 'Y-m-d H:i:s' );
			}
		}
		ksort( $items );
		$key   = $user . ':' . $course;
		$sum   = self::checksum( array( $p['status']->value, $p['percent'], $p['started'], $p['completed'], $p['rows'], $items, $started ) );
		$entry = $this->entry( 'progress', $key );
		if ( null !== $entry && $entry->checksum === $sum ) {
			return 'unchanged';
		}
		Transaction::run(
			static function () use ( $c, $user, $course, $p, $items, $started, $key, $sum ): void {
				Services::progress()->import_progress( $user, $course, new ImportedProgress( $p['status'], $p['percent'], $p['started'], $p['completed'], $items, 0, $started ), $c->actor );
				$c->ledger->put( 'progress', $key, ImportObject::PROGRESS, $course, $sum, LedgerMode::COPIED, null, $c->run->id );
			}
		);
		return null === $entry ? 'created' : 'updated';
	}

	private function lesson_items( int $home ): array {
		if ( isset( $this->lessons_memo[ $home ] ) ) {
			return $this->lessons_memo[ $home ];
		}
		global $wpdb;
		$out = array();
		foreach ( Db::rows( "SELECT source_type, source_key, object_id FROM %i WHERE source_lms = %s AND source_type IN ('pkg_lesson', 'pkg_lesson_unit') AND source_key LIKE %s AND checksum <> %s", Db::table( 'import_map' ), Schema::SOURCE, $wpdb->esc_like( $home . ':' ) . '%', PackagesStep::DROPPED ) as $r ) {
			$k = (int) substr( (string) $r['source_key'], strlen( $home . ':' ) );
			$out[ $k ][ 'pkg_lesson' === $r['source_type'] ? 'item' : 'unit' ] = (int) $r['object_id'];
		}
		ksort( $out );
		$out = array_filter( $out, static fn( array $l ): bool => isset( $l['item'], $l['unit'] ) );
		if ( count( $this->lessons_memo ) > 500 ) {
			$this->lessons_memo = array();
		}
		$this->lessons_memo[ $home ] = $out;
		return $out;
	}

	private function location_item( array $rows, array $lessons ): int {
		$rows = Reader::ids( $rows );
		if ( array() === $rows || ! $this->site->has( Schema::USER_SCORM ) ) {
			return 0;
		}
		$values = Db::col( "SELECT value FROM %i WHERE parameter IN ('cmi.core.lesson_location', 'cmi.location') AND user_course_id IN (" . implode( ',', array_fill( 0, count( $rows ), '%d' ) ) . ') ORDER BY id DESC', array_merge( array( Schema::table( Schema::USER_SCORM ) ), $rows ) );
		$by_key = array();
		$units  = array();
		foreach ( $lessons as $lesson ) {
			$units[ $lesson['unit'] ] = $lesson['item'];
		}
		foreach ( ProBridge::lesson_keys( array_keys( $units ) ) as $unit => $keys ) {
			foreach ( $keys as $key ) {
				if ( str_starts_with( (string) $key, 'rise:' ) ) {
					$by_key[ substr( (string) $key, 5 ) ] = $units[ (int) $unit ] ?? 0;
				}
			}
		}
		foreach ( $values as $value ) {
			if ( 1 === preg_match( '~#/lessons/([A-Za-z0-9_-]+)~', (string) $value, $m ) && ( $by_key[ $m[1] ] ?? 0 ) > 0 ) {
				return $by_key[ $m[1] ];
			}
		}
		return 0;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return $this->walk( $c, ImportObject::PROGRESS, $cursor, $deadline, static fn( array $entries ): array => array_map( static fn( $e ): int => $e->object_id, $entries ), 1000 );
	}
}
