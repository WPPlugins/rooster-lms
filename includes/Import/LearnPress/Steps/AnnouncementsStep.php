<?php

namespace RoosterLMS\Import\LearnPress\Steps;

use RoosterLMS\Account\Announcement;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\I18n\Language;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnPress\Maps;
use RoosterLMS\Import\LearnPress\Reader;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\TimeRules;
use RoosterLMS\Import\Lms\TranslationGroups;

defined( 'ABSPATH' ) || exit;

final class AnnouncementsStep extends LpStep {

	public function key(): string {
		return 'announcements';
	}

	protected function source_type(): string {
		return 'announcement';
	}

	protected function object_type(): ImportObject {
		return ImportObject::ANNOUNCEMENT;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$rows    = RawReader::posts( array( Reader::ANNOUNCEMENT ), $this->opts( $c ), self::after_id( $after ), $limit, array( 'ID', 'post_status' ) );
		$posts   = Reader::posts( array_keys( $rows ) );
		$courses = Reader::meta_all( array_keys( $rows ), array( '_lp_course_announcement' ) );
		$out     = array();
		foreach ( $rows as $id => $row ) {
			$out[ $id ] = array(
				'status'  => (string) $row['post_status'],
				'author'  => (int) ( $posts[ $id ]['author'] ?? 0 ),
				'title'   => (string) ( $posts[ $id ]['title'] ?? '' ),
				'body'    => (string) ( $posts[ $id ]['content'] ?? '' ),
				'date'    => (string) ( $posts[ $id ]['date_gmt'] ?? '' ),
				'courses' => Reader::id_list( $courses[ $id ]['_lp_course_announcement'] ?? array() ),
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		if ( 'publish' !== $data['status'] ) {
			$this->totals( $c, array( 'unpublished' => 1 ) );
			return null;
		}
		$table = Db::table( 'announcements' );
		$title = mb_substr( trim( sanitize_text_field( (string) $data['title'] ) ), 0, 190 );
		$body  = mb_substr( trim( wp_kses_post( (string) $data['body'] ) ), 0, 20000 );
		$at    = TimeRules::from_utc( $data['date'] ) ?? Transaction::now();
		$lang  = Language::normalize( Maps::langs( array( (int) $key ) )[ (int) $key ] ?? '' );
		$lang  = '' !== $lang ? $lang : TranslationGroups::default_lang();
		$map   = Maps::courses( (array) $data['courses'] );
		$last  = 0;
		foreach ( (array) $data['courses'] as $post ) {
			$course = $map[ (int) $post ] ?? 0;
			if ( $course <= 0 ) {
				$this->finding( $c, 'announcement_course_missing', ImportObject::ANNOUNCEMENT, (int) $key, array( 'post' => (int) $post ) );
				continue;
			}
			$row_key = $key . ':' . $post;
			$known   = $this->entry( $c, 'announce', $row_key );
			$id      = null !== $known && null !== Db::value( 'SELECT id FROM %i WHERE id = %d', $table, $known->object_id ) ? $known->object_id : 0;
			if ( $id > 0 ) {
				Db::query( 'UPDATE %i SET scope_id = %d, author_id = %d, title = %s, body = %s, lang = %s, published_at = %s, updated_at = %s WHERE id = %d', $table, $course, max( 0, (int) $data['author'] ), $title, $body, $lang, $at, $at, $id );
			} else {
				Db::query( 'INSERT INTO %i (scope_type, scope_id, course_id, author_id, title, body, lang, status, notify, published_at, updated_at) VALUES (%d, %d, 0, %d, %s, %s, %s, %d, 0, %s, %s)', $table, Announcement::SCOPE_COURSE, $course, max( 0, (int) $data['author'] ), $title, $body, $lang, Announcement::PUBLISHED, $at, $at );
				$id = Db::insert_id();
			}
			$this->put( $c, 'announce', $row_key, ImportObject::ANNOUNCEMENT, $id, self::checksum( $data ) );
			$last = $id;
		}
		return $last > 0 ? new LmsWrite( ImportObject::ANNOUNCEMENT, $last ) : null;
	}

	protected function undo_plan(): array {
		$delete = static function ( ImportContext $c, array $entries ): array {
			global $wpdb;
			$ids = RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
			if ( array() !== $ids ) {
				Db::query( SqlPart::of( 'DELETE FROM %i WHERE scope_type = %d', Db::table( 'announcements' ), Announcement::SCOPE_COURSE )->add( SqlPart::and_in( 'id', $ids ) ) );
			}
			return $ids;
		};
		return array(
			array( 'announce', ImportObject::ANNOUNCEMENT, $delete ),
			array( 'announcement', ImportObject::ANNOUNCEMENT, $delete ),
		);
	}
}
