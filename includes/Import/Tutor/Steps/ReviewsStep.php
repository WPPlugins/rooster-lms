<?php

namespace RoosterLMS\Import\Tutor\Steps;

use RoosterLMS\Community\Reviews;
use RoosterLMS\Community\ReviewSource;
use RoosterLMS\Community\ReviewState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\TimeRules;
use RoosterLMS\Import\Tutor\Reader;
use RoosterLMS\Import\Tutor\Schema;

defined( 'ABSPATH' ) || exit;

final class ReviewsStep extends TutorStep {

	public function key(): string {
		return 'reviews';
	}

	protected function source_type(): string {
		return 'review';
	}

	protected function object_type(): ImportObject {
		return ImportObject::COURSE_REVIEW;
	}

	public static function state( string $approved ): ReviewState {
		return match ( strtolower( $approved ) ) {
			'1', 'approved', 'approve' => ReviewState::APPROVED,
			'trash' => ReviewState::TRASHED,
			'spam' => ReviewState::REJECTED,
			default => ReviewState::PENDING,
		};
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		unset( $c );
		$rows = RawReader::comments( array( Schema::C_RATING ), array(), self::after_id( $after ), $limit );
		if ( array() === $rows ) {
			return array();
		}
		$ids    = array_map( static fn( array $r ): int => (int) $r['comment_ID'], $rows );
		$meta   = RawReader::comment_meta( $ids, array( Schema::CM_RATING ) );
		$rivals = self::rivals( $rows );
		$out    = array();
		foreach ( $rows as $r ) {
			$id         = (int) $r['comment_ID'];
			$out[ $id ] = array(
				'user'   => (int) $r['user_id'],
				'course' => (int) $r['comment_post_ID'],
				'rating' => (int) round( (float) RawReader::str( $meta[ $id ][ Schema::CM_RATING ] ?? '0' ) ),
				'body'   => (string) $r['comment_content'],
				'state'  => self::state( (string) $r['comment_approved'] )->value,
				'at'     => TimeRules::from_utc( $r['comment_date_gmt'] ),
				'rivals' => $rivals[ $id ] ?? array(),
			);
		}
		return $out;
	}

	private static function rivals( array $rows ): array {
		global $wpdb;
		$users = RawReader::ids( array_map( static fn( array $r ): int => (int) $r['user_id'], $rows ) );
		$all   = array();
		foreach ( array_chunk( $users, RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( 'SELECT comment_ID, comment_post_ID, user_id, comment_date_gmt FROM %i WHERE comment_type = %s AND user_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY comment_ID', array_merge( array( $wpdb->comments, Schema::C_RATING ), $chunk ) ) as $row ) {
				$all[ (int) $row['comment_ID'] ] = $row;
			}
		}
		$courses = Reader::objects( ObjectType::COURSE, array_map( static fn( array $r ): int => (int) $r['comment_post_ID'], $all ) );
		$group   = static fn( array $r ): string => (int) $r['user_id'] . ':' . ( isset( $courses[ (int) $r['comment_post_ID'] ] ) ? 'c' . $courses[ (int) $r['comment_post_ID'] ] : 'p' . (int) $r['comment_post_ID'] );
		$ratings = RawReader::comment_meta( array_keys( $all ), array( Schema::CM_RATING ) );
		$groups  = array();
		foreach ( $all as $id => $row ) {
			if ( (int) round( (float) RawReader::str( $ratings[ $id ][ Schema::CM_RATING ] ?? '0' ) ) < 1 ) {
				continue;
			}
			$groups[ $group( $row ) ][] = array(
				'id'   => $id,
				'post' => (int) $row['comment_post_ID'],
				'at'   => (string) ( TimeRules::from_utc( $row['comment_date_gmt'] ) ?? '' ),
			);
		}
		$out = array();
		foreach ( $rows as $row ) {
			$list = $groups[ $group( $row ) ] ?? array();
			if ( count( $list ) > 1 ) {
				$out[ (int) $row['comment_ID'] ] = $list;
			}
		}
		return $out;
	}

	public static function winner( array $rivals, int $home ): int {
		$best = null;
		foreach ( $rivals as $r ) {
			$rank = array( (int) $r['post'] === $home ? 1 : 0, (string) $r['at'], (int) $r['id'] );
			if ( null === $best || $rank > $best ) {
				$best = $rank;
			}
		}
		return null === $best ? 0 : $best[2];
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		global $wpdb;
		$user   = (int) $data['user'];
		$course = (int) ( Reader::objects( ObjectType::COURSE, array( (int) $data['course'] ) )[ (int) $data['course'] ] ?? 0 );
		if ( $course <= 0 ) {
			$this->finding( $c, 'review_course_missing', ImportObject::COURSE_REVIEW, (int) $key );
			return null;
		}
		if ( $user <= 0 || array() === RawReader::existing_users( array( $user ) ) ) {
			$this->finding( $c, 'review_user_missing', ImportObject::COURSE_REVIEW, (int) $key );
			return null;
		}
		if ( (int) $data['rating'] < 1 ) {
			$this->finding( $c, 'review_without_rating', ImportObject::COURSE_REVIEW, (int) $key );
			return null;
		}
		$rivals = (array) ( $data['rivals'] ?? array() );
		if ( array() !== $rivals ) {
			$kept = self::winner( $rivals, (int) ( Services::course_repo()->get( $course )->home_post_id ?? 0 ) );
			if ( $kept !== (int) $key ) {
				$this->finding(
					$c,
					'translation_conflict',
					ImportObject::COURSE_REVIEW,
					(int) $key,
					array(
						'course' => $course,
						'kept'   => $kept,
					)
				);
				if ( null !== $entry ) {
					$c->ledger->forget_key( $entry->run_id, $this->source_type(), $key );
				}
				return null;
			}
		}
		$rating   = max( 1, min( 5, (int) $data['rating'] ) );
		$at       = (string) ( $data['at'] ?? \RoosterLMS\Data\Transaction::now() );
		$body     = mb_substr( sanitize_textarea_field( (string) $data['body'] ), 0, Reviews::MAX_BODY );
		$lang     = (string) ( Reader::post_langs( array( (int) $data['course'] ), array( Schema::COURSE, PostTypes::COURSE ) )[ (int) $data['course'] ] ?? '' );
		$state    = (int) $data['state'];
		$approved = ReviewState::APPROVED->value === $state;
		$table    = Db::table( 'course_reviews' );
		$id       = null !== $entry ? (int) Db::value( 'SELECT id FROM %i WHERE id = %d', $table, $entry->object_id ) : 0;
		$id       = $id > 0 ? $id : (int) Db::value( 'SELECT id FROM %i WHERE course_id = %d AND user_id = %d FOR UPDATE', $table, $course, $user );
		if ( $id > 0 ) {
			Db::query( 'UPDATE %i SET rating = %d, body = %s, lang = %s, state = %d, created_at = %s, updated_at = %s WHERE id = %d', $table, $rating, $body, $lang, $state, $at, $at, $id );
		} else {
			Db::query( 'INSERT INTO %i (course_id, user_id, rating, title, body, lang, state, source, approved_at, created_at, updated_at) VALUES (%d, %d, %d, %s, %s, %s, %d, %d, NULL, %s, %s)', $table, $course, $user, $rating, '', $body, $lang, $state, ReviewSource::IMPORT->value, $at, $at );
			$id = Db::insert_id();
		}
		Db::query( $approved ? SqlPart::of( 'UPDATE %i SET approved_at = COALESCE(approved_at, %s) WHERE id = %d', $table, $at, $id ) : SqlPart::of( 'UPDATE %i SET approved_at = NULL WHERE id = %d', $table, $id ) );
		Reviews::recount( $course );
		return new LmsWrite( ImportObject::COURSE_REVIEW, $id );
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		return null !== Db::value( 'SELECT id FROM %i WHERE id = %d', Db::table( 'course_reviews' ), $entry->object_id );
	}

	protected function unwrite( ImportContext $c, array $entries ): array {
		unset( $c );
		Services::reviews()->remove( self::object_ids( $entries ) );
		return self::object_ids( $entries );
	}
}
