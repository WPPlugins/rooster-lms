<?php

namespace RoosterLMS\Import\LearnPress\Steps;

use RoosterLMS\Content\AttachmentAccess;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnPress\Reader;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Materials\MaterialRelease;

defined( 'ABSPATH' ) || exit;

final class AssignmentsStep extends LpStep {

	public function key(): string {
		return 'assignments';
	}

	protected function source_type(): string {
		return 'assignment';
	}

	protected function object_type(): ImportObject {
		return ImportObject::ASSIGNMENT;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$page = self::page( Reader::groups( Reader::ASSIGNMENT, PostTypes::LESSON, $this->opts( $c ) ), $after, $limit );
		if ( array() === $page ) {
			return array();
		}
		$homes = array_keys( $page );
		$meta  = Reader::meta( $homes, array( '_lp_mark', '_lp_passing_grade', '_lp_retake_count', '_lp_duration', '_lp_introduction' ) );
		$files = Reader::meta_all( $homes, array( '_lp_attachments' ) );
		$posts = Reader::posts( $homes );
		$out   = array();
		foreach ( $page as $home => $group ) {
			$m            = $meta[ $home ] ?? array();
			$out[ $home ] = array(
				'members'  => $group->members,
				'author'   => (int) ( $posts[ $home ]['author'] ?? 0 ),
				'mark'     => RawReader::str( $m['_lp_mark'] ?? '' ),
				'pass'     => RawReader::str( $m['_lp_passing_grade'] ?? '' ),
				'retakes'  => RawReader::str( $m['_lp_retake_count'] ?? '' ),
				'duration' => Reader::seconds( $m['_lp_duration'] ?? '' ),
				'intro'    => '' !== trim( RawReader::str( $m['_lp_introduction'] ?? '' ) ),
				'files'    => Reader::id_list( $files[ $home ]['_lp_attachments'] ?? array() ),
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$unit_entry = $this->entry( $c, 'unit', $key );
		if ( null === $unit_entry || array() === Services::unit_repo()->get_many( array( $unit_entry->object_id ) ) ) {
			$this->finding( $c, 'assignment_not_in_course', ImportObject::POST, (int) $key );
			return null;
		}
		$unit    = $unit_entry->object_id;
		$retakes = is_numeric( $data['retakes'] ) ? (int) $data['retakes'] : 0;
		$tries   = $retakes < 0 ? null : min( 65535, $retakes + 1 );
		$mark    = is_numeric( $data['mark'] ) ? (float) $data['mark'] : 0.0;
		$pass    = is_numeric( $data['pass'] ) ? (float) $data['pass'] : null;
		$percent = null === $pass ? null : ( $mark > 0 ? (int) round( max( 0.0, min( 100.0, $pass / $mark * 100 ) ) ) : max( 0, min( 100, (int) round( $pass ) ) ) );
		$seconds = null === $data['duration'] ? null : min( 30 * DAY_IN_SECONDS, (int) $data['duration'] );
		Services::assignments()->save_settings( $unit, $tries, $seconds, $percent, false, $c->actor );
		if ( $data['intro'] ) {
			$this->finding( $c, 'assignment_introduction', ImportObject::ASSIGNMENT, $unit );
		}
		foreach ( (array) $data['files'] as $attachment ) {
			$file_key = $key . ':' . $attachment;
			$known    = $this->entry( $c, 'assignment_file', $file_key );
			if ( null !== $known && null !== Services::materials()->get( $known->object_id ) ) {
				continue;
			}
			if ( 'attachment' !== get_post_type( (int) $attachment ) || ! AttachmentAccess::can_use( max( 0, (int) $data['author'] ), (int) $attachment ) ) {
				$this->finding( $c, 'material_refused', ImportObject::ASSIGNMENT, $unit, array( 'attachment' => (int) $attachment ) );
				continue;
			}
			$title    = mb_substr( trim( wp_strip_all_tags( (string) get_post_field( 'post_title', (int) $attachment, 'raw' ) ) ), 0, 190 );
			$material = Services::materials()->add( $unit, (int) $attachment, '', '' !== $title ? $title : (string) $attachment, MaterialRelease::BEFORE, $c->actor );
			$this->put( $c, 'assignment_file', $file_key, ImportObject::MATERIAL, $material->id, (string) $attachment );
		}
		return new LmsWrite( ImportObject::ASSIGNMENT, $unit );
	}

	protected function undo_plan(): array {
		return array(
			array(
				'assignment_file',
				ImportObject::MATERIAL,
				static function ( ImportContext $c, array $entries ): array {
					$done = array();
					foreach ( $entries as $entry ) {
						if ( null !== Services::materials()->get( $entry->object_id ) ) {
							Services::materials()->remove( $entry->object_id, $c->actor );
						}
						$done[] = $entry->object_id;
					}
					return $done;
				},
			),
			array(
				'assignment',
				ImportObject::ASSIGNMENT,
				static function ( ImportContext $c, array $entries ): array {
					global $wpdb;
					$ids = RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
					if ( array() !== $ids ) {
						Db::query( SqlPart::of( 'UPDATE %i SET settings = NULL, max_attempts = NULL, time_limit_sec = NULL, pass_percent = NULL WHERE 1 = 1', Db::table( 'units' ) )->add( SqlPart::and_in( 'id', $ids ) ) );
					}
					Services::unit_repo()->forget();
					return $ids;
				},
			),
		);
	}
}
