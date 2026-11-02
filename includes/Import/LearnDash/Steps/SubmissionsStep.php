<?php

namespace RoosterLMS\Import\LearnDash\Steps;

use RoosterLMS\Assessment\SubmissionStatus;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ArchiveRepository;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnDash\LdSite;
use RoosterLMS\Import\LearnDash\LdStep;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsSource;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\TimeRules;
use RoosterLMS\Progress\ImportedProgress;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class SubmissionsStep extends LdStep {

	public const ARCHIVE_TABLE = 'submissions';

	public function key(): string {
		return 'submissions';
	}

	protected function source_type(): string {
		return 'sub';
	}

	protected function object_type(): ImportObject {
		return ImportObject::SUBMISSION;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		global $wpdb;
		$rows = RawReader::posts( array( LdSite::ASSIGNMENT ), LmsSource::options( $c->options ), self::after_id( $after ), $limit, array( 'ID', 'post_author', 'post_status', 'post_content', 'post_date_gmt', 'post_modified_gmt' ) );
		if ( array() === $rows ) {
			return array();
		}
		$ids      = array_keys( $rows );
		$meta     = RawReader::post_meta( $ids, array( 'course_id', 'lesson_id', 'file_name', 'file_link', 'disp_name', 'approval_status', 'points' ) );
		$feedback = array();
		foreach ( Db::rows( SqlPart::of( "SELECT comment_post_ID, user_id, comment_content FROM %i WHERE comment_approved = '1'", $wpdb->comments )->add( SqlPart::and_in( 'comment_post_ID', $ids ) )->add( ' ORDER BY comment_date_gmt, comment_ID' ) ) as $row ) {
			$feedback[ (int) $row['comment_post_ID'] ][] = array( (int) $row['user_id'], (string) $row['comment_content'] );
		}
		$out = array();
		foreach ( $rows as $id => $row ) {
			$m      = $meta[ $id ] ?? array();
			$author = (int) $row['post_author'];
			$notes  = array();
			foreach ( $feedback[ $id ] ?? array() as $f ) {
				if ( $f[0] !== $author && '' !== trim( $f[1] ) ) {
					$notes[] = trim( wp_strip_all_tags( $f[1] ) );
				}
			}
			$out[ $id ] = array(
				'user'     => $author,
				'course'   => RawReader::int( $m['course_id'] ?? 0 ),
				'lesson'   => RawReader::int( $m['lesson_id'] ?? 0 ),
				'name'     => RawReader::str( $m['file_name'] ?? ( $m['disp_name'] ?? '' ) ),
				'url'      => RawReader::str( $m['file_link'] ?? '' ),
				'approved' => RawReader::flag( $m['approval_status'] ?? '' ),
				'points'   => is_numeric( RawReader::str( $m['points'] ?? '' ) ) ? (float) $m['points'] : null,
				'body'     => (string) $row['post_content'],
				'date'     => TimeRules::from_utc( (string) $row['post_date_gmt'] ),
				'modified' => TimeRules::from_utc( (string) $row['post_modified_gmt'] ),
				'feedback' => implode( "\n\n", $notes ),
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		global $wpdb;
		$site   = $this->site( $c );
		$groups = LdSite::by_member( $site->lesson_groups( $c->options ) );
		$lesson = isset( $groups[ (int) $data['lesson'] ] ) ? $groups[ (int) $data['lesson'] ]->home : (int) $data['lesson'];
		$unit   = (int) ( self::entry( $c, 'asg', (string) $lesson )->object_id ?? 0 );
		$course = (int) ( $site->course_map( $c->options )[ (int) $data['course'] ] ?? 0 );
		$user   = (int) $data['user'];
		$item   = $unit > 0 && $course > 0 ? (int) Db::value( 'SELECT id FROM %i WHERE course_id = %d AND unit_id = %d AND state = 1 LIMIT 1', Db::table( 'items' ), $course, $unit ) : 0;
		$cycle  = $item > 0 ? (int) Db::value( 'SELECT cycle FROM %i WHERE user_id = %d AND course_id = %d', Db::table( 'enrolments' ), $user, $course ) : 0;
		$reason = array() === RawReader::existing_users( array( $user ) ) ? 'deleted_user' : ( $unit <= 0 ? 'assignment_not_imported' : ( $item <= 0 ? 'not_placed' : ( $cycle <= 0 ? 'not_enrolled' : '' ) ) );
		if ( '' !== $reason ) {
			Services::archive()->put( $c->run->id, LdSite::SOURCE, self::ARCHIVE_TABLE, $key, $user, $course, ArchiveRepository::ORPHAN, array( 'reason' => $reason ) );
			$this->totals( $c, array( 'archived_' . $reason => 1 ) );
			return null;
		}
		$settings = AssignmentsStep::upload_settings( array( $lesson ) )[ $lesson ] ?? array();
		$amount   = ! empty( $settings['points'] ) ? (int) ( $settings['amount'] ?? 0 ) : 0;
		$score    = $data['approved'] && null !== $data['points'] && $amount > 0 ? round( max( 0.0, min( 100.0, (float) $data['points'] / $amount * 100 ) ), 2 ) : null;
		$status   = $data['approved'] ? SubmissionStatus::PASSED : SubmissionStatus::SUBMITTED;
		$date     = $data['date'] ?? (string) ( $c->run->started_at ?? gmdate( 'Y-m-d H:i:s' ) );
		$files    = '' !== $data['url'] ? array(
			array(
				'url'  => esc_url_raw( (string) $data['url'] ),
				'name' => sanitize_file_name( (string) $data['name'] ),
				'kind' => 'file',
			),
		) : array();
		$no       = 1 + (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE user_id = %d AND item_id = %d AND cycle = %d', Db::table( 'submissions' ), $user, $item, $cycle );
		$values   = array(
			'user_id'      => $user,
			'item_id'      => $item,
			'unit_id'      => $unit,
			'course_id'    => $course,
			'cycle'        => $cycle,
			'status'       => $status->value,
			'body'         => wp_kses_post( (string) $data['body'] ),
			'files'        => array() === $files ? null : (string) wp_json_encode( $files ),
			'feedback'     => sanitize_textarea_field( (string) $data['feedback'] ),
			'score'        => $score,
			'started_at'   => $date,
			'submitted_at' => $date,
			'graded_at'    => $data['approved'] ? ( $data['modified'] ?? $date ) : null,
			'updated_at'   => $data['modified'] ?? $date,
		);
		if ( SubmissionStatus::PASSED === $status ) {
			Services::progress()->import_progress( $user, $course, new ImportedProgress( ProgressStatus::NOT_STARTED, 0, null, null, array( $item => $date ), 0 ), $c->actor );
		}
		$table = Db::table( 'submissions' );
		$sid   = null !== $entry && null !== Db::value( 'SELECT id FROM %i WHERE id = %d', $table, $entry->object_id ) ? $entry->object_id : 0;
		if ( $sid > 0 ) {
			$wpdb->update( $table, $values, array( 'id' => $sid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table, inside the item's transaction.
		} else {
			$wpdb->insert( $table, $values + array( 'try_no' => $no ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table, inside the item's transaction.
			$sid = (int) $wpdb->insert_id;
		}
		if ( $sid <= 0 ) {
			return null;
		}
		return new LmsWrite( ImportObject::SUBMISSION, $sid );
	}

	protected function undo_phases( ImportContext $c ): array {
		return array(
			fn( array $cur, float $deadline ): ?array => $this->walk(
				$c,
				ImportObject::SUBMISSION,
				'sub',
				$cur,
				$deadline,
				static function ( array $entries ): array {
					global $wpdb;
					$ids = RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
					Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'submissions' ) )->add( SqlPart::and_in( 'id', $ids ) ) );
					return $ids;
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
		);
	}
}
