<?php

namespace RoosterLMS\Import\Tutor\Steps;

use RoosterLMS\Community\Discussions;
use RoosterLMS\Community\DiscussionState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\TimeRules;
use RoosterLMS\Import\Tutor\Reader;
use RoosterLMS\Import\Tutor\Schema;

defined( 'ABSPATH' ) || exit;

final class DiscussionsStep extends TutorStep {

	public function key(): string {
		return 'discussions';
	}

	protected function source_type(): string {
		return 'discussion';
	}

	protected function object_type(): ImportObject {
		return ImportObject::DISCUSSION;
	}

	public static function state( string $approved ): DiscussionState {
		return match ( strtolower( $approved ) ) {
			'1', 'approved', 'approve' => DiscussionState::VISIBLE,
			'trash' => DiscussionState::TRASHED,
			'spam' => DiscussionState::HIDDEN,
			default => DiscussionState::PENDING,
		};
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		unset( $c );
		$out = array();
		foreach ( RawReader::comments( array( Schema::C_QA ), array(), self::after_id( $after ), $limit ) as $r ) {
			$out[ (int) $r['comment_ID'] ] = array(
				'user'   => (int) $r['user_id'],
				'course' => (int) $r['comment_post_ID'],
				'parent' => (int) $r['comment_parent'],
				'body'   => (string) $r['comment_content'],
				'state'  => self::state( (string) $r['comment_approved'] )->value,
				'at'     => TimeRules::from_utc( $r['comment_date_gmt'] ),
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		global $wpdb;
		$course = (int) ( Reader::objects( ObjectType::COURSE, array( (int) $data['course'] ) )[ (int) $data['course'] ] ?? 0 );
		if ( $course <= 0 ) {
			$this->finding( $c, 'discussion_course_missing', ImportObject::DISCUSSION, (int) $key );
			return null;
		}
		$parent = 0;
		if ( (int) $data['parent'] > 0 ) {
			$parent = (int) ( Reader::ledger( 'discussion', array( (string) $data['parent'] ) )[ (string) $data['parent'] ] ?? 0 );
			if ( $parent <= 0 ) {
				$this->finding( $c, 'discussion_parent_missing', ImportObject::DISCUSSION, (int) $key );
				return null;
			}
		}
		$user     = (int) $data['user'];
		$user     = $user > 0 && array() !== RawReader::existing_users( array( $user ) ) ? $user : 0;
		$at       = (string) ( $data['at'] ?? \RoosterLMS\Data\Transaction::now() );
		$body     = mb_substr( wp_kses( (string) $data['body'], Discussions::KSES_TAGS ), 0, Discussions::MAX_BODY );
		$lang     = (string) ( Reader::post_langs( array( (int) $data['course'] ), array( Schema::COURSE, PostTypes::COURSE ) )[ (int) $data['course'] ] ?? '' );
		$table    = Db::table( 'discussions' );
		$id       = null !== $entry ? (int) Db::value( 'SELECT id FROM %i WHERE id = %d', $table, $entry->object_id ) : 0;
		$user_sql = $user > 0 ? SqlPart::of( '%d', $user ) : SqlPart::of( 'NULL' );
		if ( $id > 0 ) {
			Db::query( SqlPart::of( 'UPDATE %i SET course_id = %d, unit_id = 0, parent_id = %d, body = %s, state = %d, lang = %s, created_at = %s, updated_at = %s, user_id = ', $table, $course, $parent, $body, (int) $data['state'], $lang, $at, $at )->add( $user_sql )->add( SqlPart::of( ' WHERE id = %d', $id ) ) );
		} else {
			Db::query( SqlPart::of( 'INSERT INTO %i (course_id, unit_id, parent_id, user_id, body, state, is_answer, pinned, reply_count, lang, last_activity_at, created_at, updated_at) VALUES (%d, 0, %d, ', $table, $course, $parent )->add( $user_sql )->add( SqlPart::of( ', %s, %d, 0, 0, 0, %s, %s, %s, %s)', $body, (int) $data['state'], $lang, $at, $at, $at ) ) );
			$id = Db::insert_id();
		}
		if ( $parent > 0 ) {
			$replies = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE parent_id = %d', $table, $parent );
			Db::query( 'UPDATE %i SET reply_count = %d, last_activity_at = GREATEST(last_activity_at, %s) WHERE id = %d', $table, min( 65535, $replies ), $at, $parent );
		}
		return new LmsWrite( ImportObject::DISCUSSION, $id );
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		return null !== Db::value( 'SELECT id FROM %i WHERE id = %d', Db::table( 'discussions' ), $entry->object_id );
	}

	protected function unwrite( ImportContext $c, array $entries ): array {
		unset( $c );
		$ids = self::object_ids( $entries );
		if ( array() !== $ids ) {
			Db::query( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') OR parent_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'discussions' ) ), $ids, $ids ) );
		}
		return $ids;
	}
}
