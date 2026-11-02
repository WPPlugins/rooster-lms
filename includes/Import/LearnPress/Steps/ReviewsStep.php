<?php

namespace RoosterLMS\Import\LearnPress\Steps;

use RoosterLMS\Community\Discussions;
use RoosterLMS\Community\Reviews;
use RoosterLMS\Community\ReviewSource;
use RoosterLMS\Community\ReviewState;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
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
use RoosterLMS\Import\Lms\TranslationGroups;

defined( 'ABSPATH' ) || exit;

final class ReviewsStep extends LpStep {

	public const COMMENT_TYPE = 'review';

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
		$posts = array();
		foreach ( Reader::groups( Reader::COURSE, PostTypes::COURSE, $this->opts( $c ) ) as $group ) {
			$posts = array_merge( $posts, $group->ids() );
		}
		if ( array() === $posts ) {
			return array();
		}
		$rows = Reader::comments( array( self::COMMENT_TYPE ), $posts, self::after_id( $after ), $limit );
		$meta = RawReader::comment_meta( array_map( static fn( array $r ): int => (int) $r['comment_ID'], $rows ), array( '_lpr_rating', 'rating', '_lpr_review_title' ) );
		$out  = array();
		foreach ( $rows as $row ) {
			$id         = (int) $row['comment_ID'];
			$m          = $meta[ $id ] ?? array();
			$rating     = RawReader::int( $m['_lpr_rating'] ?? 0 ) ?: RawReader::int( $m['rating'] ?? 0 );
			$out[ $id ] = array(
				'post'     => (int) $row['comment_post_ID'],
				'user'     => (int) $row['user_id'],
				'approved' => (string) $row['comment_approved'],
				'rating'   => $rating,
				'title'    => RawReader::str( $m['_lpr_review_title'] ?? '' ),
				'body'     => (string) $row['comment_content'],
				'date'     => (string) $row['comment_date_gmt'],
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		global $wpdb;
		if ( ! in_array( $data['approved'], array( '0', '1' ), true ) ) {
			$this->totals( $c, array( 'skipped_' . sanitize_key( $data['approved'] ) => 1 ) );
			return null;
		}
		$course = Maps::courses( array( (int) $data['post'] ) )[ (int) $data['post'] ] ?? 0;
		$user   = (int) $data['user'];
		$reason = $course <= 0 ? 'review_no_course' : ( $user <= 0 || array() === RawReader::existing_users( array( $user ) ) ? 'review_no_account' : ( (int) $data['rating'] <= 0 ? 'review_no_rating' : '' ) );
		if ( '' !== $reason ) {
			$this->finding( $c, $reason, ImportObject::COURSE_REVIEW, (int) $key );
			return null;
		}
		$table = Db::table( 'course_reviews' );
		$state = '1' === $data['approved'] ? ReviewState::APPROVED->value : ReviewState::PENDING->value;
		$at    = TimeRules::from_utc( $data['date'] ) ?? Transaction::now();
		$lang  = Language::normalize( Maps::langs( array( (int) $data['post'] ) )[ (int) $data['post'] ] ?? '' );
		$lang  = '' !== $lang ? $lang : TranslationGroups::default_lang();
		$body  = mb_substr( trim( wp_kses( (string) $data['body'], Discussions::KSES_TAGS ) ), 0, Reviews::MAX_BODY );
		$title = mb_substr( trim( sanitize_text_field( (string) $data['title'] ) ), 0, 190 );
		$rate  = max( 1, min( 5, (int) $data['rating'] ) );
		$pair  = Db::row( 'SELECT id, rating, state FROM %i WHERE course_id = %d AND user_id = %d FOR UPDATE', $table, $course, $user );
		$mine  = null !== $entry && null !== $pair && (int) $pair['id'] === $entry->object_id;
		if ( null !== $pair && ! $mine ) {
			$this->finding( $c, 'review_duplicate', ImportObject::COURSE_REVIEW, (int) $key, array( 'review' => (int) $pair['id'] ) );
			return null;
		}
		if ( $mine ) {
			Db::query( 'UPDATE %i SET rating = %d, title = %s, body = %s, lang = %s, state = %d, created_at = %s, updated_at = %s WHERE id = %d', $table, $rate, $title, $body, $lang, $state, $at, $at, (int) $pair['id'] );
			Reviews::apply( $course, array( (int) $pair['state'], (int) $pair['rating'] ), array( $state, $rate ) );
			return new LmsWrite( ImportObject::COURSE_REVIEW, (int) $pair['id'] );
		}
		Db::query(
			SqlPart::of( 'INSERT INTO %i (course_id, user_id, rating, title, body, lang, state, source, approved_at, created_at, updated_at) VALUES (%d, %d, %d, %s, %s, %s, %d, %d, ', $table, $course, $user, $rate, $title, $body, $lang, $state, ReviewSource::IMPORT->value )->add( ReviewState::APPROVED->value === $state ? SqlPart::of( '%s', $at ) : SqlPart::of( 'NULL' ) )->add( SqlPart::of( ', %s, %s)', $at, $at ) )
		);
		$id = Db::insert_id();
		Reviews::apply( $course, null, array( $state, $rate ) );
		return new LmsWrite( ImportObject::COURSE_REVIEW, $id );
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		return null !== Services::reviews()->get( $entry->object_id );
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		unset( $cursor, $deadline );
		if ( $c->dry_run ) {
			return null;
		}
		foreach ( array_map( 'intval', Db::col( 'SELECT DISTINCT r.course_id FROM %i r JOIN %i m ON m.object_id = r.id AND m.object_type = %d AND m.source_lms = %s AND m.source_type = %s', Db::table( 'course_reviews' ), Db::table( 'import_map' ), ImportObject::COURSE_REVIEW->value, Reader::SOURCE, 'review' ) ) as $course ) {
			Transaction::run( static fn() => Reviews::recount( $course ) );
		}
		return null;
	}

	protected function unwrite( ImportContext $c, array $entries ): array {
		$ids = array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries );
		Services::reviews()->remove( $ids );
		return $ids;
	}
}
