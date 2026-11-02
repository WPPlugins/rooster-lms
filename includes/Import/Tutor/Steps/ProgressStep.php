<?php

namespace RoosterLMS\Import\Tutor\Steps;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\GrantSource;
use RoosterLMS\Enrolment\ImportedGrant;
use RoosterLMS\Import\ArchiveRepository;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\TimeRules;
use RoosterLMS\Import\Tutor\Reader;
use RoosterLMS\Import\Tutor\Schema;
use RoosterLMS\Progress\ImportedProgress;
use RoosterLMS\Progress\ProgressFlag;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class ProgressStep extends TutorStep {

	public function key(): string {
		return 'progress';
	}

	protected function source_type(): string {
		return 'learner';
	}

	protected function object_type(): ImportObject {
		return ImportObject::PROGRESS;
	}

	public static function users( int $after, int $limit ): array {
		global $wpdb;
		$a   = array_map( 'intval', Db::col( 'SELECT DISTINCT user_id FROM %i WHERE meta_key LIKE %s AND user_id > %d ORDER BY user_id LIMIT %d', $wpdb->usermeta, $wpdb->esc_like( Schema::U_COMPLETED_LESSON ) . '%', $after, max( 1, $limit ) ) );
		$b   = array_map( 'intval', Db::col( 'SELECT DISTINCT user_id FROM %i WHERE comment_type = %s AND user_id > %d ORDER BY user_id LIMIT %d', $wpdb->comments, Schema::C_COMPLETED, $after, max( 1, $limit ) ) );
		$ids = RawReader::ids( array_merge( $a, $b ) );
		return array_slice( $ids, 0, max( 1, $limit ) );
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		global $wpdb;
		unset( $c );
		$users = self::users( self::after_id( $after ), $limit );
		if ( array() === $users ) {
			return array();
		}
		$out = array();
		foreach ( $users as $user ) {
			$out[ $user ] = array(
				'lessons'     => array(),
				'completions' => array(),
			);
		}
		foreach ( Db::rows( 'SELECT umeta_id, user_id, meta_key, meta_value FROM %i WHERE user_id IN (' . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ') AND meta_key LIKE %s ORDER BY umeta_id', array_merge( array( $wpdb->usermeta ), $users, array( $wpdb->esc_like( Schema::U_COMPLETED_LESSON ) . '%' ) ) ) as $row ) {
			$post = (int) substr( (string) $row['meta_key'], strlen( Schema::U_COMPLETED_LESSON ) );
			if ( $post > 0 ) {
				$out[ (int) $row['user_id'] ]['lessons'][ $post ] = RawReader::int( $row['meta_value'] );
			}
		}
		foreach ( Db::rows( 'SELECT comment_ID, comment_post_ID, user_id, comment_date, comment_date_gmt FROM %i WHERE comment_type = %s AND user_id IN (' . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ') ORDER BY comment_ID', array_merge( array( $wpdb->comments, Schema::C_COMPLETED ), $users ) ) as $row ) {
			$out[ (int) $row['user_id'] ]['completions'][] = array(
				'id'     => (int) $row['comment_ID'],
				'course' => (int) $row['comment_post_ID'],
				'at'     => self::utc_or_local( $row['comment_date_gmt'], $row['comment_date'] ),
			);
		}
		foreach ( $out as $user => $data ) {
			ksort( $out[ $user ]['lessons'] );
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		unset( $entry );
		$user = (int) $key;
		if ( array() === RawReader::existing_users( array( $user ) ) ) {
			$this->finding( $c, 'deleted_user', ImportObject::PROGRESS, $user );
			return null;
		}
		$lessons  = (array) $data['lessons'];
		$units    = Reader::objects( ObjectType::UNIT, array_keys( $lessons ) );
		$placed   = array();
		$unit_ids = array_values( array_unique( array_values( $units ) ) );
		if ( array() !== $unit_ids ) {
			foreach ( Db::rows( 'SELECT id, course_id, unit_id FROM %i WHERE state = 1 AND unit_id IN (' . implode( ',', array_fill( 0, count( $unit_ids ), '%d' ) ) . ') ORDER BY id', array_merge( array( Db::table( 'items' ) ), $unit_ids ) ) as $row ) {
				$placed[ (int) $row['unit_id'] ][ (int) $row['course_id'] ] = (int) $row['id'];
			}
		}
		$course_posts = array_map( static fn( array $x ): int => (int) $x['course'], (array) $data['completions'] );
		$courses      = Reader::objects( ObjectType::COURSE, $course_posts );
		$by = array();
		foreach ( $lessons as $post => $value ) {
			$unit = $units[ $post ] ?? 0;
			if ( $unit <= 0 ) {
				$this->finding( $c, 'progress_lesson_unknown', ImportObject::POST, (int) $post, array( 'user' => $user ) );
				continue;
			}
			$at = TimeRules::from_local_unix( $value );
			if ( null !== $at && TimeRules::ambiguous( (int) $value ) ) {
				$this->finding( $c, 'progress_time_ambiguous', ImportObject::POST, (int) $post, array( 'user' => $user ) );
			}
			foreach ( $placed[ $unit ] ?? array() as $course => $item ) {
				$by[ $course ]['items'][ $item ]      = $at;
				$by[ $course ]['rows'][ 'l' . $post ] = $value;
			}
		}
		foreach ( (array) $data['completions'] as $row ) {
			$course = $courses[ (int) $row['course'] ] ?? 0;
			if ( $course <= 0 ) {
				$this->finding( $c, 'completion_course_missing', ImportObject::POST, (int) $row['course'], array( 'user' => $user ) );
				continue;
			}
			$by[ $course ]['done'][]                   = $row['at'];
			$by[ $course ]['rows'][ 'c' . $row['id'] ] = (string) $row['at'];
		}
		if ( array() === $by ) {
			return new LmsWrite( ImportObject::PROGRESS, $user );
		}
		$cycles = Reader::cycles( array( $user ), array_keys( $by ) );
		$public = self::public_courses( array_keys( $by ) );
		foreach ( $by as $course => $rec ) {
			$dates = array_filter( array_merge( array_values( (array) ( $rec['items'] ?? array() ) ), (array) ( $rec['done'] ?? array() ) ) );
			if ( ! isset( $cycles[ $user . ':' . $course ] ) && isset( $public[ $course ] ) && array() !== $dates ) {
				Services::grants()->import_grants( 0, $user, array( new ImportedGrant( $course, GrantSource::IMPORT->value, (string) min( $dates ) ) ), $c->actor );
				$this->put( $c, 'public_grant', $user . ':' . $course, ImportObject::GRANT, $course );
				$cycles[ $user . ':' . $course ] = 1;
			}
			if ( ! isset( $cycles[ $user . ':' . $course ] ) ) {
				Services::archive()->put( $c->run->id, Schema::SOURCE, 'progress', $user . ':' . $course, $user, $course, ArchiveRepository::ORPHAN, array( 'rows' => $rec['rows'] ?? array() ) );
				$this->put( $c, 'progress_archive', $user . ':' . $course, ImportObject::ARCHIVE, $user );
				$this->finding( $c, 'progress_not_enrolled', ImportObject::COURSE, $course, array( 'user' => $user ) );
				continue;
			}
			$done = array_values( (array) ( $rec['done'] ?? array() ) );
			if ( count( $done ) > 1 ) {
				$this->finding(
					$c,
					'duplicate_completions',
					ImportObject::COURSE,
					$course,
					array(
						'user'  => $user,
						'count' => count( $done ),
					)
				);
			}
			$first = array() === array_filter( $done ) ? null : (string) min( array_filter( $done ) );
			$items = array_filter( (array) ( $rec['items'] ?? array() ) );
			$flags = count( $items ) < count( (array) ( $rec['items'] ?? array() ) ) ? ProgressFlag::DATE_UNKNOWN->value : 0;
			if ( count( $items ) < count( (array) ( $rec['items'] ?? array() ) ) ) {
				$this->finding( $c, 'progress_without_date', ImportObject::COURSE, $course, array( 'user' => $user ) );
			}
			Services::progress()->import_progress( $user, $course, new ImportedProgress( array() !== $done ? ProgressStatus::COMPLETED : ProgressStatus::NOT_STARTED, 0, null, $first, $items, $flags ), $c->actor );
		}
		return new LmsWrite( ImportObject::PROGRESS, $user );
	}

	public static function public_courses( array $course_ids ): array {
		$ids = RawReader::ids( $course_ids );
		if ( array() === $ids ) {
			return array();
		}
		$homes = array();
		foreach ( Db::rows( 'SELECT id, home_post_id FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'courses' ) ), $ids ) ) as $row ) {
			$homes[ (int) $row['home_post_id'] ] = (int) $row['id'];
		}
		$out = array();
		foreach ( RawReader::post_meta( array_keys( $homes ), array( Schema::M_PUBLIC ) ) as $post => $meta ) {
			if ( 'yes' === strtolower( RawReader::str( $meta[ Schema::M_PUBLIC ] ?? '' ) ) ) {
				$out[ $homes[ $post ] ] = true;
			}
		}
		return $out;
	}

	protected function undo_plan(): array {
		return array(
			array(
				'progress_archive',
				static function ( ImportContext $c, array $entries ): void {
					unset( $c );
					foreach ( $entries as $entry ) {
						Services::archive()->delete_key( Schema::SOURCE, 'progress', $entry->source_key );
					}
				},
			),
			array( 'public_grant', static function (): void {} ),
			array( 'learner', static function (): void {} ),
		);
	}
}
