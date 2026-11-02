<?php

namespace RoosterLMS\Import\LearnDash\Steps;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ArchiveRepository;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnDash\LdSite;
use RoosterLMS\Import\LearnDash\LdStep;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\TimeRules;
use RoosterLMS\Progress\ImportedProgress;
use RoosterLMS\Progress\ProgressFlag;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class ProgressStep extends LdStep {

	public const ARCHIVE_TABLE = 'progress';

	public function key(): string {
		return 'progress';
	}

	protected function source_type(): string {
		return 'prog';
	}

	protected function object_type(): ImportObject {
		return ImportObject::USER;
	}

	public static function users( LdSite $site, int $after, int $limit ): array {
		global $wpdb;
		$parts = array();
		if ( $site->has( LdSite::ACTIVITY ) ) {
			$parts[] = SqlPart::of( "SELECT user_id FROM %i WHERE user_id > %d AND activity_type IN ('lesson', 'topic', 'course')", LdSite::full( LdSite::ACTIVITY ), $after );
		}
		$parts[] = SqlPart::of( 'SELECT user_id FROM %i WHERE user_id > %d AND (meta_key LIKE %s OR meta_key = %s)', $wpdb->usermeta, $after, 'course\_completed\_%', '_sfwd-course_progress' );
		return array_map( 'intval', Db::col( SqlPart::of( 'SELECT DISTINCT user_id FROM (' )->add( SqlPart::join( ' UNION ', $parts ) )->add( SqlPart::of( ') u ORDER BY user_id LIMIT %d', max( 1, $limit ) ) ) ) );
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$site  = $this->site( $c );
		$users = self::users( $site, self::after_id( $after ), $limit );
		if ( array() === $users ) {
			return array();
		}
		$map      = $site->course_map( $c->options );
		$activity = GrantsStep::activity( $site, $users, array( 'lesson', 'topic', 'course' ) );
		$meta     = RawReader::user_meta( $users, array( '_sfwd-course_progress' ) );
		$done     = self::completed_meta( $users );
		$out      = array();
		foreach ( $users as $user ) {
			$courses = array();
			$touch   = static function ( int $post ) use ( &$courses, $map ): ?int {
				$course = (int) ( $map[ $post ] ?? 0 );
				if ( $course <= 0 ) {
					return null;
				}
				$courses[ $course ] ??= array(
					'post'      => $post,
					'items'     => array(),
					'nodate'    => array(),
					'started'   => null,
					'completed' => null,
					'percent'   => 0,
					'rows'      => 0,
				);
				return $course;
			};
			foreach ( $activity[ $user ] ?? array() as $row ) {
				$course = $touch( 'course' === $row['type'] ? $row['post'] : $row['course'] );
				if ( null === $course ) {
					continue;
				}
				++$courses[ $course ]['rows'];
				$start = $row['started'] > 0 ? $row['started'] : null;
				if ( null !== $start && ( null === $courses[ $course ]['started'] || $start < $courses[ $course ]['started'] ) ) {
					$courses[ $course ]['started'] = $start;
				}
				if ( 'course' === $row['type'] ) {
					if ( 1 === $row['status'] && $row['completed'] > 0 && ( null === $courses[ $course ]['completed'] || $row['completed'] < $courses[ $course ]['completed'] ) ) {
						$courses[ $course ]['completed'] = $row['completed'];
					}
					continue;
				}
				if ( 1 === $row['status'] && $row['completed'] > 0 ) {
					$at = $courses[ $course ]['items'][ $row['post'] ] ?? PHP_INT_MAX;
					$courses[ $course ]['items'][ $row['post'] ] = min( $at, $row['completed'] );
				}
			}
			foreach ( $done[ $user ] ?? array() as $post => $at ) {
				$course = $touch( (int) $post );
				if ( null !== $course && $at > 0 && ( null === $courses[ $course ]['completed'] || $at < $courses[ $course ]['completed'] ) ) {
					$courses[ $course ]['completed'] = $at;
				}
			}
			$progress = $meta[ $user ]['_sfwd-course_progress'] ?? array();
			foreach ( is_array( $progress ) ? $progress : array() as $post => $p ) {
				$course = is_array( $p ) ? $touch( (int) $post ) : null;
				if ( null === $course ) {
					continue;
				}
				$total = RawReader::int( $p['total'] ?? 0 );
				if ( $total > 0 ) {
					$courses[ $course ]['percent'] = max( $courses[ $course ]['percent'], min( 100, (int) floor( RawReader::int( $p['completed'] ?? 0 ) * 100 / $total ) ) );
				}
				$steps = array();
				foreach ( (array) ( $p['lessons'] ?? array() ) as $lesson => $flag ) {
					if ( RawReader::flag( $flag ) ) {
						$steps[] = (int) $lesson;
					}
				}
				foreach ( (array) ( $p['topics'] ?? array() ) as $topics ) {
					foreach ( (array) $topics as $topic => $flag ) {
						if ( RawReader::flag( $flag ) ) {
							$steps[] = (int) $topic;
						}
					}
				}
				foreach ( $steps as $step ) {
					if ( ! isset( $courses[ $course ]['items'][ $step ] ) ) {
						$courses[ $course ]['nodate'][ $step ] = true;
					}
				}
			}
			ksort( $courses );
			$out[ $user ] = array( 'courses' => $courses );
		}
		return $out;
	}

	public static function completed_meta( array $users ): array {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( RawReader::ids( $users ), RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( SqlPart::of( 'SELECT user_id, meta_key, meta_value FROM %i WHERE meta_key LIKE %s', $wpdb->usermeta, 'course\_completed\_%' )->add( SqlPart::and_in( 'user_id', $chunk ) ) ) as $row ) {
				$post = (int) substr( (string) $row['meta_key'], strlen( 'course_completed_' ) );
				if ( $post > 0 ) {
					$out[ (int) $row['user_id'] ][ $post ] = RawReader::int( $row['meta_value'] );
				}
			}
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		global $wpdb;
		$user    = (int) $key;
		$courses = (array) $data['courses'];
		if ( array() === $courses ) {
			return new LmsWrite( ImportObject::USER, $user );
		}
		$enrol = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT id, course_id, cycle FROM %i WHERE user_id = %d', Db::table( 'enrolments' ), $user )->add( SqlPart::and_in( 'course_id', array_keys( $courses ) ) ) ) as $row ) {
			$enrol[ (int) $row['course_id'] ] = array( (int) $row['id'], (int) $row['cycle'] );
		}
		$posts = array();
		foreach ( $courses as $p ) {
			$posts = array_merge( $posts, array_keys( $p['items'] ), array_keys( $p['nodate'] ) );
		}
		$units = LdSite::objects_of( ObjectType::UNIT, $posts );
		$items = array();
		if ( array() !== $units ) {
			foreach ( Db::rows( SqlPart::of( 'SELECT id, course_id, unit_id FROM %i WHERE state = 1', Db::table( 'items' ) )->add( SqlPart::and_in( 'course_id', array_keys( $courses ) ) )->add( SqlPart::and_in( 'unit_id', array_values( $units ) ) ) ) as $row ) {
				$items[ (int) $row['course_id'] . ':' . (int) $row['unit_id'] ] = (int) $row['id'];
			}
		}
		$sum = array();
		foreach ( $courses as $course => $p ) {
			$course = (int) $course;
			if ( ! isset( $enrol[ $course ] ) ) {
				Services::archive()->put(
					$c->run->id,
					LdSite::SOURCE,
					self::ARCHIVE_TABLE,
					$user . ':' . $course,
					$user,
					$course,
					ArchiveRepository::ORPHAN,
					array(
						'rows'      => (int) $p['rows'],
						'items'     => count( $p['items'] ),
						'completed' => null !== $p['completed'],
					)
				);
				self::add( $sum, 'archived' );
				continue;
			}
			$done = array();
			foreach ( $p['items'] as $post => $at ) {
				$item = $items[ $course . ':' . ( $units[ (int) $post ] ?? 0 ) ] ?? 0;
				if ( $item > 0 ) {
					$done[ $item ] = (string) TimeRules::from_unix( $at );
				}
			}
			$nodate = 0;
			foreach ( array_keys( $p['nodate'] ) as $post ) {
				$item = $items[ $course . ':' . ( $units[ (int) $post ] ?? 0 ) ] ?? 0;
				if ( $item > 0 && ! isset( $done[ $item ] ) ) {
					Db::query( 'INSERT INTO %i (user_id, item_id, cycle, course_id, status, completed_by, updated_at, flags) VALUES (%d, %d, %d, %d, %d, %d, %s, %d) ON DUPLICATE KEY UPDATE status = VALUES(status), flags = flags | VALUES(flags)', Db::table( 'item_progress' ), $user, $item, $enrol[ $course ][1], $course, ProgressStatus::COMPLETED->value, \RoosterLMS\Progress\CompletedBy::IMPORT->value, Transaction::now(), ProgressFlag::DATE_UNKNOWN->value );
					++$nodate;
				}
			}
			$completed = null !== $p['completed'] ? TimeRules::from_unix( $p['completed'] ) : null;
			$status    = null !== $completed ? ProgressStatus::COMPLETED : ( array() !== $done || $nodate > 0 || null !== $p['started'] ? ProgressStatus::IN_PROGRESS : ProgressStatus::NOT_STARTED );
			$flags     = $nodate > 0 ? ProgressFlag::DATE_UNKNOWN->value : 0;
			Services::progress()->import_progress( $user, $course, new ImportedProgress( $status, (int) $p['percent'], null === $p['started'] ? null : TimeRules::from_unix( $p['started'] ), $completed, $done, $flags ), $c->actor );
			self::put( $c, 'p', $user . ':' . $course, ImportObject::PROGRESS, $enrol[ $course ][0] );
			self::add( $sum, 'courses' );
			self::add( $sum, 'items', count( $done ) );
			self::add( $sum, 'items_no_date', $nodate );
			self::add( $sum, 'completions', null !== $completed ? 1 : 0 );
		}
		$this->totals( $c, $sum );
		return new LmsWrite( ImportObject::USER, $user );
	}

	protected function undo_phases( ImportContext $c ): array {
		return array(
			fn( array $cur, float $deadline ): ?array => $this->walk(
				$c,
				ImportObject::PROGRESS,
				'p',
				$cur,
				$deadline,
				static function ( array $entries ): array {
				foreach ( $entries as $e ) {
						[ $user, $course ] = array_map( 'intval', explode( ':', $e->source_key ) );
						foreach ( array( 'progress', 'item_progress' ) as $table ) {
							Db::query( 'DELETE FROM %i WHERE user_id = %d AND course_id = %d', Db::table( $table ), $user, $course );
						}
						Services::progress_repo()->forget( $user );
					}
					return array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries );
				},
				500
			),
			static function ( array $cur, float $deadline ) use ( $c ): ?array {
				do {
					if ( 0 === Services::archive()->delete_run_table( $c->run->id, LdSite::SOURCE, self::ARCHIVE_TABLE, 1000 ) ) {
						return null;
					}
				} while ( microtime( true ) < $deadline );
				return $cur + array( 'more' => 1 );
			},
			fn( array $cur, float $deadline ): ?array => $this->walk( $c, ImportObject::USER, 'prog', $cur, $deadline, static fn( array $entries ): array => array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ), 1000 ),
		);
	}
}
