<?php

namespace RoosterLMS\Import\LearnPress\Steps;

use RoosterLMS\Community\Discussions;
use RoosterLMS\Community\DiscussionState;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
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

final class DiscussionsStep extends LpStep {

	public function key(): string {
		return 'discussions';
	}

	protected function source_type(): string {
		return 'discussion';
	}

	protected function object_type(): ImportObject {
		return ImportObject::DISCUSSION;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$posts = array();
		foreach ( Reader::groups( Reader::LESSON, PostTypes::LESSON, $this->opts( $c ) ) as $group ) {
			$posts = array_merge( $posts, $group->ids() );
		}
		if ( array() === $posts ) {
			return array();
		}
		$out = array();
		foreach ( Reader::comments( array( '', 'comment' ), $posts, self::after_id( $after ), $limit ) as $row ) {
			$out[ (int) $row['comment_ID'] ] = array(
				'post'     => (int) $row['comment_post_ID'],
				'parent'   => (int) $row['comment_parent'],
				'user'     => (int) $row['user_id'],
				'approved' => (string) $row['comment_approved'],
				'body'     => (string) $row['comment_content'],
				'date'     => (string) $row['comment_date_gmt'],
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		if ( ! in_array( $data['approved'], array( '0', '1' ), true ) ) {
			$this->totals( $c, array( 'skipped_' . sanitize_key( $data['approved'] ) => 1 ) );
			return null;
		}
		$user = (int) $data['user'];
		if ( $user <= 0 || array() === RawReader::existing_users( array( $user ) ) ) {
			$this->finding( $c, 'discussion_no_account', ImportObject::DISCUSSION, (int) $key );
			return null;
		}
		$unit       = Maps::units( array( (int) $data['post'] ) )[ (int) $data['post'] ] ?? 0;
		$placements = $unit > 0 ? ( Maps::placements( array( $unit ) )[ $unit ] ?? array() ) : array();
		if ( array() === $placements ) {
			$this->finding( $c, 'discussion_not_placed', ImportObject::DISCUSSION, (int) $key );
			return null;
		}
		if ( count( $placements ) > 1 ) {
			$this->finding( $c, 'discussion_first_placement', ImportObject::DISCUSSION, (int) $key );
		}
		$table  = Db::table( 'discussions' );
		$course = $placements[0]['course'];
		$parent = 0;
		if ( $data['parent'] > 0 ) {
			$pe = $this->entry( $c, 'discussion', (string) $data['parent'] );
			$p  = null === $pe ? null : Db::row( 'SELECT id, parent_id, course_id, unit_id FROM %i WHERE id = %d FOR UPDATE', $table, $pe->object_id );
			if ( null === $p ) {
				$this->finding( $c, 'discussion_orphan_reply', ImportObject::DISCUSSION, (int) $key );
			} else {
				$parent = (int) $p['parent_id'] > 0 ? (int) $p['parent_id'] : (int) $p['id'];
				$root   = (int) $p['parent_id'] > 0 ? ( Db::row( 'SELECT course_id, unit_id FROM %i WHERE id = %d', $table, $parent ) ?? $p ) : $p;
				$course = (int) $root['course_id'];
				$unit   = (int) $root['unit_id'];
			}
		}
		$body  = Discussions::clean( (string) $data['body'] );
		$body  = '' !== $body ? $body : '&hellip;';
		$at    = TimeRules::from_utc( $data['date'] ) ?? Transaction::now();
		$state = '1' === $data['approved'] ? DiscussionState::VISIBLE->value : DiscussionState::PENDING->value;
		$lang  = Language::normalize( Maps::langs( array( (int) $data['post'] ) )[ (int) $data['post'] ] ?? '' );
		$lang  = '' !== $lang ? $lang : TranslationGroups::default_lang();
		$id    = null !== $entry && null !== Db::value( 'SELECT id FROM %i WHERE id = %d', $table, $entry->object_id ) ? $entry->object_id : 0;
		if ( $id > 0 ) {
			Db::query( 'UPDATE %i SET course_id = %d, unit_id = %d, parent_id = %d, user_id = %d, body = %s, state = %d, lang = %s, created_at = %s, updated_at = %s WHERE id = %d', $table, $course, $unit, $parent, $user, $body, $state, $lang, $at, $at, $id );
		} else {
			Db::query( 'INSERT INTO %i (course_id, unit_id, parent_id, user_id, body, state, is_answer, pinned, reply_count, lang, last_activity_at, created_at, updated_at) VALUES (%d, %d, %d, %d, %s, %d, 0, 0, 0, %s, %s, %s, %s)', $table, $course, $unit, $parent, $user, $body, $state, $lang, $at, $at, $at );
			$id = Db::insert_id();
		}
		Discussions::recount( $parent > 0 ? $parent : $id );
		return new LmsWrite( ImportObject::DISCUSSION, $id );
	}

	protected function unwrite( ImportContext $c, array $entries ): array {
		$ids = RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
		if ( array() === $ids ) {
			return array();
		}
		$table   = Db::table( 'discussions' );
		$parents = array_map( 'intval', Db::col( 'SELECT DISTINCT parent_id FROM %i WHERE parent_id > 0 AND id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $table ), $ids ) ) );
		Db::query( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') OR parent_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $table ), $ids, $ids ) );
		foreach ( array_diff( $parents, $ids ) as $parent ) {
			Discussions::recount( $parent );
		}
		return $ids;
	}
}
