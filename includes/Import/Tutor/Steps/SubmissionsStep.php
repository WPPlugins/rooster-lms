<?php

namespace RoosterLMS\Import\Tutor\Steps;

use RoosterLMS\Assessment\AssignmentService;
use RoosterLMS\Assessment\SubmissionStatus;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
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
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class SubmissionsStep extends TutorStep {

	public function key(): string {
		return 'submissions';
	}

	protected function source_type(): string {
		return 'submission';
	}

	protected function object_type(): ImportObject {
		return ImportObject::SUBMISSION;
	}

	public static function files( $value ): array {
		$list = is_string( $value ) ? json_decode( $value, true ) : $value;
		$base = untrailingslashit( (string) ( wp_get_upload_dir()['baseurl'] ?? '' ) );
		$out  = array();
		foreach ( is_array( $list ) ? $list : array() as $file ) {
			if ( ! is_array( $file ) ) {
				continue;
			}
			$path = ltrim( wp_normalize_path( RawReader::str( $file['uploaded_path'] ?? '' ) ), '/' );
			$url  = RawReader::str( $file['url'] ?? '' );
			$url  = '' !== $url ? $url : ( '' !== $path && ! str_contains( $path, '..' ) ? $base . '/' . $path : '' );
			$url  = esc_url_raw( $url, array( 'http', 'https' ) );
			if ( '' === $url ) {
				continue;
			}
			$type  = RawReader::str( $file['type'] ?? '' );
			$out[] = array(
				'url'  => $url,
				'name' => mb_substr( sanitize_file_name( RawReader::str( $file['name'] ?? basename( $path ) ) ), 0, 190 ),
				'kind' => str_starts_with( $type, 'audio/' ) ? AssignmentService::KIND_AUDIO : ( str_starts_with( $type, 'video/' ) ? AssignmentService::KIND_VIDEO : AssignmentService::KIND_FILE ),
			);
		}
		return $out;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		global $wpdb;
		unset( $c );
		$rows = RawReader::comments( array( Schema::C_SUBMISSION ), array(), self::after_id( $after ), $limit );
		if ( array() === $rows ) {
			return array();
		}
		$ids   = array_map( static fn( array $r ): int => (int) $r['comment_ID'], $rows );
		$meta  = RawReader::comment_meta( $ids, array( Schema::CM_FILES, Schema::CM_MARK, Schema::CM_NOTE, Schema::CM_EVALUATED ) );
		$posts = RawReader::ids( array_map( static fn( array $r ): int => (int) $r['comment_post_ID'], $rows ) );
		$marks = array();
		foreach ( RawReader::post_meta( $posts, array( Schema::M_ASSIGN_OPTION, Schema::M_ASSIGN_TOTAL, Schema::M_ASSIGN_PASS ) ) as $post => $m ) {
			$marks[ $post ] = AssignmentsStep::marks( $m );
		}
		$users = RawReader::ids( array_map( static fn( array $r ): int => (int) $r['user_id'], $rows ) );
		$order = array();
		if ( array() !== $users && array() !== $posts ) {
			$n = array();
			foreach ( Db::rows( 'SELECT comment_ID, comment_post_ID, user_id FROM %i WHERE comment_type = %s AND user_id IN (' . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ') AND comment_post_ID IN (' . implode( ',', array_fill( 0, count( $posts ), '%d' ) ) . ') ORDER BY comment_ID', array_merge( array( $wpdb->comments, Schema::C_SUBMISSION ), $users, $posts ) ) as $r ) {
				$k                               = (int) $r['user_id'] . ':' . (int) $r['comment_post_ID'];
				$n[ $k ]                         = ( $n[ $k ] ?? 0 ) + 1;
				$order[ (int) $r['comment_ID'] ] = $n[ $k ];
			}
		}
		$out = array();
		foreach ( $rows as $r ) {
			$id         = (int) $r['comment_ID'];
			$m          = $meta[ $id ] ?? array();
			$out[ $id ] = array(
				'user'      => (int) $r['user_id'],
				'post'      => (int) $r['comment_post_ID'],
				'course'    => (int) $r['comment_parent'],
				'state'     => sanitize_key( (string) $r['comment_approved'] ),
				'body'      => (string) $r['comment_content'],
				'at'        => TimeRules::from_utc( $r['comment_date_gmt'] ),
				'files'     => self::files( $m[ Schema::CM_FILES ] ?? '' ),
				'mark'      => is_numeric( $m[ Schema::CM_MARK ] ?? null ) ? (float) $m[ Schema::CM_MARK ] : null,
				'note'      => RawReader::str( $m[ Schema::CM_NOTE ] ?? '' ),
				'evaluated' => TimeRules::from_local( RawReader::str( $m[ Schema::CM_EVALUATED ] ?? '' ) ),
				'marks'     => $marks[ (int) $r['comment_post_ID'] ] ?? array(
					'total' => 0.0,
					'pass'  => 0.0,
				),
				'try'       => $order[ $id ] ?? 1,
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		global $wpdb;
		$user   = (int) $data['user'];
		$unit   = (int) ( Reader::objects( ObjectType::UNIT, array( (int) $data['post'] ) )[ (int) $data['post'] ] ?? 0 );
		$course = (int) ( Reader::objects( ObjectType::COURSE, array( (int) $data['course'] ) )[ (int) $data['course'] ] ?? 0 );
		$item   = $course > 0 && $unit > 0 ? (int) ( Reader::items( array( $course ) )[ $course . ':' . $unit ] ?? 0 ) : 0;
		if ( $item <= 0 && $unit > 0 ) {
			$first  = Reader::placements( array( $unit ) )[ $unit ] ?? null;
			$item   = null === $first ? 0 : $first['item'];
			$course = null === $first ? $course : $first['course'];
		}
		$cycle  = $item > 0 ? (int) ( Reader::cycles( array( $user ), array( $course ) )[ $user . ':' . $course ] ?? 0 ) : 0;
		$reason = array() === RawReader::existing_users( array( $user ) ) ? 'deleted_user' : ( $item <= 0 ? 'not_placed' : ( $cycle <= 0 ? 'not_enrolled' : '' ) );
		if ( '' !== $reason ) {
			$payload = $data;
			unset( $payload['body'] );
			Services::archive()->put(
				$c->run->id,
				Schema::SOURCE,
				'comments',
				$key,
				max( 0, $user ),
				max( 0, $course ),
				ArchiveRepository::ORPHAN,
				array(
					'reason' => $reason,
					'type'   => Schema::C_SUBMISSION,
				) + $payload
			);
			$this->finding( $c, 'submission_archived', ImportObject::SUBMISSION, (int) $key, array( 'reason' => $reason ) );
			return new LmsWrite( ImportObject::ARCHIVE, (int) $key );
		}
		$marks  = (array) $data['marks'];
		$score  = null !== $data['mark'] && $marks['total'] > 0 ? round( max( 0.0, min( 100.0, 100 * (float) $data['mark'] / $marks['total'] ) ), 2 ) : null;
		$graded = null !== $data['evaluated'] || null !== $data['mark'];
		if ( 'submitting' === $data['state'] ) {
			$status = SubmissionStatus::DRAFT;
		} elseif ( $graded && null !== $data['mark'] ) {
			$status = (float) $data['mark'] >= (float) $marks['pass'] ? SubmissionStatus::PASSED : SubmissionStatus::FAILED;
		} else {
			$status = SubmissionStatus::SUBMITTED;
		}
		$at = $data['at'];
		if ( null === $at ) {
			$this->finding( $c, 'submission_without_date', ImportObject::SUBMISSION, (int) $key );
			$at = $data['evaluated'];
		}
		if ( null === $at ) {
			return null;
		}
		$values = array(
			'user_id'      => $user,
			'item_id'      => $item,
			'unit_id'      => $unit,
			'course_id'    => $course,
			'cycle'        => $cycle,
			'try_no'       => max( 1, (int) $data['try'] ),
			'status'       => $status->value,
			'body'         => wp_kses_post( (string) $data['body'] ),
			'files'        => array() === $data['files'] ? null : (string) wp_json_encode( $data['files'] ),
			'feedback'     => sanitize_textarea_field( (string) $data['note'] ),
			'score'        => $score,
			'lang'         => (string) ( Reader::post_langs( array( (int) $data['post'] ), array( Schema::ASSIGNMENT, PostTypes::LESSON ) )[ (int) $data['post'] ] ?? '' ),
			'started_at'   => (string) $at,
			'submitted_at' => SubmissionStatus::DRAFT === $status ? null : (string) $at,
			'graded_at'    => $status->is_graded() ? ( $data['evaluated'] ?? (string) $at ) : null,
			'updated_at'   => (string) ( $data['evaluated'] ?? $at ),
		);
		if ( SubmissionStatus::PASSED === $status ) {
			Services::progress()->import_progress( $user, $course, new ImportedProgress( ProgressStatus::NOT_STARTED, 0, null, null, array( $item => (string) $at ), 0 ), $c->actor );
		}
		$table = Db::table( 'submissions' );
		$sid   = null !== $entry && ImportObject::SUBMISSION === $entry->object_type ? $entry->object_id : 0;
		if ( $sid > 0 && null === Db::value( 'SELECT id FROM %i WHERE id = %d', $table, $sid ) ) {
			$sid = 0;
		}
		if ( $sid <= 0 ) {
			$sid = (int) Db::value( 'SELECT id FROM %i WHERE user_id = %d AND item_id = %d AND cycle = %d AND try_no = %d FOR UPDATE', $table, $user, $item, $cycle, $values['try_no'] );
		}
		if ( $sid > 0 ) {
			$wpdb->update( $table, $values, array( 'id' => $sid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table, inside the item's transaction.
		} else {
			$wpdb->insert( $table, $values ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table, inside the item's transaction.
			$sid = (int) $wpdb->insert_id;
		}
		Services::archive()->delete_key( Schema::SOURCE, 'comments', $key );
		return new LmsWrite( ImportObject::SUBMISSION, $sid );
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		return ImportObject::SUBMISSION !== $entry->object_type || null !== Db::value( 'SELECT id FROM %i WHERE id = %d', Db::table( 'submissions' ), $entry->object_id );
	}

	protected function unwrite( ImportContext $c, array $entries ): array {
		$ids = array();
		foreach ( $entries as $entry ) {
			if ( ImportObject::SUBMISSION === $entry->object_type ) {
				$ids[] = $entry->object_id;
			} else {
				Services::archive()->delete_key( Schema::SOURCE, 'comments', $entry->source_key );
			}
		}
		self::delete_ids( 'submissions', $ids );
		unset( $c );
		return self::object_ids( $entries );
	}
}
