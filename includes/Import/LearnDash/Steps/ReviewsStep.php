<?php

namespace RoosterLMS\Import\LearnDash\Steps;

use RoosterLMS\Community\Discussions;
use RoosterLMS\Community\Reviews;
use RoosterLMS\Community\ReviewSource;
use RoosterLMS\Community\ReviewState;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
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

final class ReviewsStep extends LdStep {

	public const COMMENT_TYPE = 'ld_review';

	public const WDM_TYPE = 'wdm_course_review';

	public function key(): string {
		return 'reviews';
	}

	protected function source_type(): string {
		return 'review';
	}

	protected function object_type(): ImportObject {
		return ImportObject::COURSE_REVIEW;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$out           = array();
		[ $kind, $id ] = '' === $after ? array( 'c', 0 ) : array_map( 'strval', explode( ':', $after, 2 ) );
		if ( 'c' === $kind ) {
			$rows = RawReader::comments( array( self::COMMENT_TYPE ), array(), (int) $id, $limit );
			$meta = RawReader::comment_meta( array_map( static fn( array $r ): int => (int) $r['comment_ID'], $rows ), array( 'rating', 'review_title' ) );
			foreach ( $rows as $row ) {
				$cid                = (int) $row['comment_ID'];
				$out[ 'c:' . $cid ] = array(
					'course' => (int) $row['comment_post_ID'],
					'user'   => (int) $row['user_id'],
					'rating' => (int) round( (float) RawReader::str( $meta[ $cid ]['rating'] ?? 0 ) ),
					'title'  => RawReader::str( $meta[ $cid ]['review_title'] ?? '' ),
					'body'   => (string) $row['comment_content'],
					'state'  => (string) $row['comment_approved'],
					'date'   => TimeRules::from_utc( (string) $row['comment_date_gmt'] ),
				);
			}
			if ( count( $out ) >= $limit ) {
				return $out;
			}
			$id = 0;
		}
		$posts = RawReader::posts( array( self::WDM_TYPE ), array( 'include_trash' => false ), (int) $id, $limit - count( $out ), array( 'ID', 'post_author', 'post_status', 'post_title', 'post_content', 'post_date_gmt' ) );
		$meta  = RawReader::post_meta( array_keys( $posts ), array( 'wdm_course_review_review_on_course', 'wdm_course_review_review_rating' ) );
		foreach ( $posts as $pid => $row ) {
			$out[ 'w:' . $pid ] = array(
				'course' => RawReader::int( $meta[ $pid ]['wdm_course_review_review_on_course'] ?? 0 ),
				'user'   => (int) $row['post_author'],
				'rating' => (int) round( (float) RawReader::str( $meta[ $pid ]['wdm_course_review_review_rating'] ?? 0 ) ),
				'title'  => (string) $row['post_title'],
				'body'   => (string) $row['post_content'],
				'state'  => 'publish' === $row['post_status'] ? '1' : '0',
				'date'   => TimeRules::from_utc( (string) $row['post_date_gmt'] ),
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$course = (int) ( $this->site( $c )->course_map( $c->options )[ (int) $data['course'] ] ?? 0 );
		$user   = (int) $data['user'];
		$reason = in_array( $data['state'], array( 'spam', 'trash', 'post-trashed' ), true ) ? 'spam_or_trash' : ( $course <= 0 ? 'course_not_imported' : ( $data['rating'] < 1 || $data['rating'] > 5 ? 'rating' : ( array() === RawReader::existing_users( array( $user ) ) ? 'deleted_user' : '' ) ) );
		if ( '' !== $reason ) {
			$this->finding( $c, 'review_skipped', ImportObject::COURSE_REVIEW, 0, array( 'reason' => $reason ) );
			return null;
		}
		$table = Db::table( 'course_reviews' );
		$state = '1' === (string) $data['state'] ? ReviewState::APPROVED : ReviewState::PENDING;
		$body  = mb_substr( trim( wp_kses( (string) $data['body'], Discussions::KSES_TAGS ) ), 0, Reviews::MAX_BODY );
		$title = mb_substr( trim( sanitize_text_field( (string) $data['title'] ) ), 0, Reviews::MAX_TITLE );
		$at    = $data['date'] ?? Transaction::now();
		$group = LdSite::by_member( $this->site( $c )->course_groups( $c->options ) )[ (int) $data['course'] ] ?? null;
		$lang  = Language::normalize( null === $group ? '' : $group->lang_of( (int) $data['course'] ) );
		$own   = null !== $entry ? Db::row( 'SELECT id, course_id, rating, state FROM %i WHERE id = %d FOR UPDATE', $table, $entry->object_id ) : null;
		$pair  = Db::row( 'SELECT id, rating, state FROM %i WHERE course_id = %d AND user_id = %d FOR UPDATE', $table, $course, $user );
		if ( null !== $pair && ( null === $own || (int) $pair['id'] !== (int) $own['id'] ) ) {
			$this->finding( $c, 'review_duplicate', ImportObject::COURSE_REVIEW, (int) $pair['id'] );
			return null;
		}
		if ( null !== $own ) {
			Db::query( 'UPDATE %i SET rating = %d, title = %s, body = %s, lang = %s, state = %d, created_at = %s, updated_at = %s WHERE id = %d', $table, (int) $data['rating'], $title, $body, $lang, $state->value, $at, $at, (int) $own['id'] );
			Reviews::apply( $course, array( (int) $own['state'], (int) $own['rating'] ), array( $state->value, (int) $data['rating'] ) );
			return new LmsWrite( ImportObject::COURSE_REVIEW, (int) $own['id'] );
		}
		Db::query( 'INSERT INTO %i (course_id, user_id, rating, title, body, lang, state, source, created_at, updated_at) VALUES (%d, %d, %d, %s, %s, %s, %d, %d, %s, %s)', $table, $course, $user, (int) $data['rating'], $title, $body, $lang, $state->value, ReviewSource::IMPORT->value, $at, $at );
		$id = Db::insert_id();
		if ( ReviewState::APPROVED === $state ) {
			Db::query( 'UPDATE %i SET approved_at = %s WHERE id = %d', $table, $at, $id );
		}
		Reviews::apply( $course, null, array( $state->value, (int) $data['rating'] ) );
		return new LmsWrite( ImportObject::COURSE_REVIEW, $id );
	}

	protected function unwrite( ImportContext $c, array $entries ): array {
		$ids = RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
		if ( array() !== $ids ) {
			Services::reviews()->remove( $ids );
		}
		return $ids;
	}
}
