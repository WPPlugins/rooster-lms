<?php

namespace RoosterLMS\Import\LearnPress\Steps;

use RoosterLMS\Assessment\AssignmentService;
use RoosterLMS\Assessment\SubmissionStatus;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnPress\Maps;
use RoosterLMS\Import\LearnPress\Reader;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\TimeRules;

defined( 'ABSPATH' ) || exit;

final class SubmissionsStep extends LpStep {

	private const META = array( '_lp_assignment_answer_note', '_lp_assignment_answer_upload', '_lp_assignment_instructor_note', '_lp_assignment_evaluate_upload', '_lp_assignment_mark' );

	public function key(): string {
		return 'submissions';
	}

	protected function source_type(): string {
		return 'submission';
	}

	protected function object_type(): ImportObject {
		return ImportObject::SUBMISSION;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$rows = Reader::user_items_page( Reader::ASSIGNMENT, self::after_id( $after ), $limit );
		if ( array() === $rows ) {
			return array();
		}
		$parents = Reader::user_items( array_map( static fn( array $r ): int => (int) $r['parent'], $rows ) );
		$meta    = Reader::user_item_meta( array_keys( $rows ), self::META );
		$marks   = Reader::meta( array_map( static fn( array $r ): int => (int) $r['item'], $rows ), array( '_lp_mark' ) );
		$out     = array();
		foreach ( $rows as $id => $row ) {
			$parent     = $parents[ $row['parent'] ] ?? null;
			$out[ $id ] = array(
				'row'    => $row,
				'course' => null !== $parent && Reader::COURSE === $parent['type'] ? $parent['item'] : $row['ref'],
				'meta'   => $meta[ $id ] ?? array(),
				'max'    => RawReader::str( $marks[ $row['item'] ]['_lp_mark'] ?? '' ),
			);
		}
		return $out;
	}

	public static function files( $value ): array {
		$out = array();
		foreach ( is_array( $value ) ? $value : ( '' === RawReader::str( $value ) ? array() : array( $value ) ) as $file ) {
			$url = is_array( $file ) ? RawReader::str( $file['url'] ?? ( $file['file'] ?? '' ) ) : RawReader::str( $file );
			$id  = ctype_digit( $url ) ? (int) $url : ( '' !== $url ? (int) attachment_url_to_postid( $url ) : 0 );
			if ( $id > 0 && 'attachment' === get_post_type( $id ) ) {
				$mime  = (string) get_post_mime_type( $id );
				$out[] = array(
					'id'   => $id,
					'kind' => str_starts_with( $mime, 'audio/' ) ? AssignmentService::KIND_AUDIO : ( str_starts_with( $mime, 'video/' ) ? AssignmentService::KIND_VIDEO : AssignmentService::KIND_FILE ),
				);
			} elseif ( 1 === preg_match( '#^https?://#i', $url ) ) {
				$out[] = array( 'url' => esc_url_raw( $url ) );
			}
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		global $wpdb;
		$row  = $data['row'];
		$user = (int) $row['user'];
		if ( array() === RawReader::existing_users( array( $user ) ) ) {
			$this->totals( $c, array( 'deleted_user' => 1 ) );
			return null;
		}
		$course = Maps::courses( array( (int) $data['course'] ) )[ (int) $data['course'] ] ?? 0;
		$unit   = Maps::units( array( (int) $row['item'] ) )[ (int) $row['item'] ] ?? 0;
		$item   = $course > 0 ? ( Maps::items( array( $course ) )[ $course . ':' . $unit ] ?? 0 ) : 0;
		$enrol  = $course > 0 ? ( Maps::enrolments( array( $user ), array( $course ) )[ $user . ':' . $course ] ?? null ) : null;
		if ( $item <= 0 || null === $enrol ) {
			$this->finding( $c, 'submission_not_mapped', ImportObject::SUBMISSION, (int) $key, array( 'reason' => $item <= 0 ? 'not_placed' : 'not_enrolled' ) );
			return null;
		}
		$cycle = $enrol['cycle'];
		if ( $row['parent'] > 0 ) {
			$periods = array();
			foreach ( Reader::user_items_of( array( $user ), array( Reader::COURSE ) )[ $user ] ?? array() as $period ) {
				if ( ( Maps::courses( array( (int) $period['item'] ) )[ (int) $period['item'] ] ?? 0 ) === $course ) {
					$periods[] = (int) $period['id'];
				}
			}
			$at    = array_search( (int) $row['parent'], $periods, true );
			$cycle = false === $at ? $cycle : min( $cycle, (int) $at + 1 );
		}
		$try   = 1 + Reader::earlier_rows( $user, (int) $row['item'], Reader::ASSIGNMENT, (int) $row['parent'], (int) $key );
		$meta  = (array) $data['meta'];
		$mark  = $meta['_lp_assignment_mark'] ?? null;
		$max   = is_numeric( $data['max'] ) ? (float) $data['max'] : 0.0;
		$score = is_numeric( $mark ) ? ( $max > 0 ? max( 0.0, min( 100.0, (float) $mark / $max * 100 ) ) : max( 0.0, min( 100.0, (float) $mark ) ) ) : null;
		$status = match ( true ) {
			'passed' === $row['graduation'] => SubmissionStatus::PASSED,
			'failed' === $row['graduation'] => SubmissionStatus::FAILED,
			in_array( $row['status'], array( 'completed', 'evaluated', 'submitted' ), true ) => SubmissionStatus::SUBMITTED,
			default => SubmissionStatus::DRAFT,
		};
		$start  = TimeRules::from_utc( $row['start'] ) ?? $enrol['enrolled_at'];
		$end    = TimeRules::from_utc( $row['end'] );
		$files  = self::files( $meta['_lp_assignment_answer_upload'] ?? array() );
		$staff  = self::files( $meta['_lp_assignment_evaluate_upload'] ?? array() );
		$values = array(
			'user_id'      => $user,
			'item_id'      => $item,
			'unit_id'      => $unit,
			'course_id'    => $course,
			'cycle'        => $cycle,
			'try_no'       => min( 65535, $try ),
			'status'       => $status->value,
			'body'         => wp_kses_post( RawReader::str( $meta['_lp_assignment_answer_note'] ?? '' ) ),
			'files'        => array() === $files ? null : (string) wp_json_encode( $files ),
			'staff_files'  => array() === $staff ? null : (string) wp_json_encode( $staff ),
			'feedback'     => sanitize_textarea_field( RawReader::str( $meta['_lp_assignment_instructor_note'] ?? '' ) ),
			'score'        => null === $score ? null : round( $score, 2 ),
			'lang'         => Language::normalize( Maps::langs( array( (int) $row['item'] ) )[ (int) $row['item'] ] ?? '' ),
			'started_at'   => $start,
			'submitted_at' => SubmissionStatus::DRAFT === $status ? null : ( $end ?? $start ),
			'graded_at'    => $status->is_graded() ? ( $end ?? $start ) : null,
			'updated_at'   => $end ?? $start,
		);
		$table  = Db::table( 'submissions' );
		$id     = null !== $entry && null !== Services::assignments()->get_row( $entry->object_id ) ? $entry->object_id : (int) Db::value( 'SELECT id FROM %i WHERE user_id = %d AND item_id = %d AND cycle = %d AND try_no = %d FOR UPDATE', $table, $user, $item, $cycle, $values['try_no'] );
		if ( $id > 0 ) {
			$wpdb->update( $table, $values, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table, inside the item's transaction.
		} else {
			$wpdb->insert( $table, $values ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table, inside the item's transaction.
			$id = (int) $wpdb->insert_id;
		}
		$urls = count( array_filter( array_merge( $files, $staff ), static fn( array $f ): bool => isset( $f['url'] ) ) );
		if ( $urls > 0 ) {
			$this->totals( $c, array( 'files_as_links' => $urls ) );
		}
		return new LmsWrite( ImportObject::SUBMISSION, $id );
	}

	protected function unwrite( ImportContext $c, array $entries ): array {
		global $wpdb;
		$ids = RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
		if ( array() !== $ids ) {
			Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'submissions' ) )->add( SqlPart::and_in( 'id', $ids ) ) );
		}
		return $ids;
	}
}
