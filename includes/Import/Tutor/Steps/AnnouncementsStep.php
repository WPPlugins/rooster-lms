<?php

namespace RoosterLMS\Import\Tutor\Steps;

use RoosterLMS\Account\Announcement;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Tutor\Reader;
use RoosterLMS\Import\Tutor\Schema;

defined( 'ABSPATH' ) || exit;

final class AnnouncementsStep extends TutorStep {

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
		$rows  = RawReader::posts( array( Schema::ANNOUNCEMENT ), $c->options, self::after_id( $after ), $limit, array( 'ID', 'post_author', 'post_parent', 'post_status', 'post_title', 'post_content', 'post_date', 'post_date_gmt', 'post_modified_gmt' ) );
		$langs = Reader::post_langs( array_keys( $rows ), array( Schema::ANNOUNCEMENT ) );
		$out   = array();
		foreach ( $rows as $id => $row ) {
			$out[ $id ] = array(
				'author' => (int) $row['post_author'],
				'course' => (int) $row['post_parent'],
				'status' => (string) $row['post_status'],
				'title'  => (string) $row['post_title'],
				'body'   => (string) $row['post_content'],
				'at'     => self::utc_or_local( $row['post_date_gmt'], $row['post_date'] ),
				'lang'   => (string) ( $langs[ $id ] ?? '' ),
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$course = (int) ( Reader::objects( ObjectType::COURSE, array( (int) $data['course'] ) )[ (int) $data['course'] ] ?? 0 );
		if ( $course <= 0 ) {
			$this->finding( $c, 'announcement_course_missing', ImportObject::ANNOUNCEMENT, (int) $key );
			return null;
		}
		$title  = self::line( $data['title'] );
		$title  = '' !== $title ? $title : __( 'Announcement', 'rooster-lms' );
		$body   = wp_kses_post( (string) $data['body'] );
		$at     = (string) ( $data['at'] ?? \RoosterLMS\Data\Transaction::now() );
		$status = 'publish' === $data['status'] ? Announcement::PUBLISHED : Announcement::WITHDRAWN;
		$table  = Db::table( 'announcements' );
		$id     = null !== $entry ? (int) Db::value( 'SELECT id FROM %i WHERE id = %d', $table, $entry->object_id ) : 0;
		if ( $id > 0 ) {
			Db::query( 'UPDATE %i SET scope_id = %d, author_id = %d, title = %s, body = %s, lang = %s, status = %d, published_at = %s, updated_at = %s WHERE id = %d', $table, $course, max( 0, (int) $data['author'] ), $title, $body, (string) $data['lang'], $status, $at, $at, $id );
		} else {
			Db::query( 'INSERT INTO %i (scope_type, scope_id, course_id, author_id, title, body, lang, status, notify, published_at, updated_at) VALUES (%d, %d, 0, %d, %s, %s, %s, %d, 0, %s, %s)', $table, Announcement::SCOPE_COURSE, $course, max( 0, (int) $data['author'] ), $title, $body, (string) $data['lang'], $status, $at, $at );
			$id = Db::insert_id();
		}
		return new LmsWrite( ImportObject::ANNOUNCEMENT, $id );
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		return null !== Db::value( 'SELECT id FROM %i WHERE id = %d', Db::table( 'announcements' ), $entry->object_id );
	}

	protected function unwrite( ImportContext $c, array $entries ): array {
		unset( $c );
		self::delete_ids( 'announcements', self::object_ids( $entries ) );
		return self::object_ids( $entries );
	}
}
