<?php

namespace RoosterLMS\Import\LearnDash\Steps;

use RoosterLMS\Community\DiscussionState;
use RoosterLMS\Community\Discussions;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\I18n\Language;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnDash\LdSite;
use RoosterLMS\Import\LearnDash\LdStep;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\TimeRules;

defined( 'ABSPATH' ) || exit;

final class DiscussionsStep extends LdStep {

	public function key(): string {
		return 'discussions';
	}

	protected function source_type(): string {
		return 'disc';
	}

	protected function object_type(): ImportObject {
		return ImportObject::DISCUSSION;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$site  = $this->site( $c );
		$posts = array();
		foreach ( array_merge( $site->lesson_groups( $c->options ), $site->quiz_groups( $c->options ) ) as $group ) {
			$posts = array_merge( $posts, $group->ids() );
		}
		if ( array() === $posts ) {
			return array();
		}
		$out = array();
		foreach ( RawReader::comments( array( '', 'comment' ), $posts, self::after_id( $after ), $limit ) as $row ) {
			$out[ (int) $row['comment_ID'] ] = array(
				'post'   => (int) $row['comment_post_ID'],
				'parent' => (int) $row['comment_parent'],
				'user'   => (int) $row['user_id'],
				'state'  => (string) $row['comment_approved'],
				'body'   => (string) $row['comment_content'],
				'date'   => TimeRules::from_utc( (string) $row['comment_date_gmt'] ),
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		if ( ! in_array( $data['state'], array( '0', '1' ), true ) || (int) $data['user'] <= 0 ) {
			$this->totals( $c, array( (int) $data['user'] <= 0 ? 'skipped_guest' : 'skipped_spam_or_trash' => 1 ) );
			return null;
		}
		$unit = (int) ( LdSite::objects_of( ObjectType::UNIT, array( (int) $data['post'] ) )[ (int) $data['post'] ] ?? 0 );
		$all  = $unit > 0 ? array_map( 'intval', Db::col( 'SELECT DISTINCT course_id FROM %i WHERE unit_id = %d AND state = 1 ORDER BY course_id', Db::table( 'items' ), $unit ) ) : array();
		if ( array() === $all ) {
			$this->finding( $c, 'discussion_not_placed', ImportObject::DISCUSSION, (int) $key );
			return null;
		}
		if ( count( $all ) > 1 ) {
			$this->finding( $c, 'discussion_several_courses', ImportObject::DISCUSSION, (int) $key, array( 'courses' => count( $all ) ) );
		}
		$course = $all[0];
		$parent = 0;
		if ( (int) $data['parent'] > 0 ) {
			$p = self::entry( $c, 'disc', (string) (int) $data['parent'] );
			if ( null !== $p ) {
				$row    = Db::row( 'SELECT id, parent_id, course_id, unit_id FROM %i WHERE id = %d', Db::table( 'discussions' ), $p->object_id );
				$parent = null === $row ? 0 : ( (int) $row['parent_id'] > 0 ? (int) $row['parent_id'] : (int) $row['id'] );
				if ( null !== $row ) {
					$course = (int) $row['course_id'];
					$unit   = (int) $row['unit_id'];
				}
			} else {
				$this->finding( $c, 'discussion_orphan_reply', ImportObject::DISCUSSION, (int) $key );
			}
		}
		$group = LdSite::by_member( array_merge( $this->site( $c )->lesson_groups( $c->options ), $this->site( $c )->quiz_groups( $c->options ) ) )[ (int) $data['post'] ] ?? null;
		$lang  = Language::normalize( null === $group ? '' : $group->lang_of( (int) $data['post'] ) );
		$body  = Discussions::clean( (string) $data['body'] );
		$body  = '' === $body ? '&hellip;' : $body;
		$state = '1' === $data['state'] ? DiscussionState::VISIBLE : DiscussionState::PENDING;
		$at    = $data['date'] ?? Transaction::now();
		$table = Db::table( 'discussions' );
		$id    = null !== $entry && null !== Db::value( 'SELECT id FROM %i WHERE id = %d', $table, $entry->object_id ) ? $entry->object_id : 0;
		if ( $id > 0 ) {
			Db::query( 'UPDATE %i SET course_id = %d, unit_id = %d, parent_id = %d, user_id = %d, body = %s, state = %d, lang = %s, created_at = %s, updated_at = %s WHERE id = %d', $table, $course, $unit, $parent, (int) $data['user'], $body, $state->value, $lang, $at, $at, $id );
		} else {
			Db::query( 'INSERT INTO %i (course_id, unit_id, parent_id, user_id, body, state, is_answer, pinned, reply_count, lang, last_activity_at, created_at, updated_at) VALUES (%d, %d, %d, %d, %s, %d, 0, 0, 0, %s, %s, %s, %s)', $table, $course, $unit, $parent, (int) $data['user'], $body, $state->value, $lang, $at, $at, $at );
			$id = Db::insert_id();
		}
		Discussions::recount( $parent > 0 ? $parent : $id );
		return new LmsWrite( ImportObject::DISCUSSION, $id );
	}

	protected function unwrite( ImportContext $c, array $entries ): array {
		global $wpdb;
		$ids = RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
		if ( array() !== $ids ) {
			$table = Db::table( 'discussions' );
			Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', $table )->add( SqlPart::and_in( 'parent_id', $ids ) ) );
			Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', $table )->add( SqlPart::and_in( 'id', $ids ) ) );
		}
		return $ids;
	}
}
