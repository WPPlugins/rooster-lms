<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Community\CommunitySettings;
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
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\GreekEntities;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\MasterStudy\Site;
use RoosterLMS\Import\StepCount;

defined( 'ABSPATH' ) || exit;

final class ReviewsStep extends BaseStep {

	public const TYPE = 'review';

	public const SETTING = 'community_setting';

	public const POST_TYPE = 'stm-reviews';

	public const META = array( 'review_course', 'review_user', 'review_mark' );

	private const NONE = '__rooster_none__';

	public function key(): string {
		return 'reviews';
	}

	public static function rows( int $after, int $limit ): array {
		global $wpdb;
		return Db::rows( 'SELECT ID, post_content, post_status, post_date_gmt FROM %i WHERE post_type = %s AND ID > %d ORDER BY ID LIMIT %d', $wpdb->posts, self::POST_TYPE, $after, max( 1, $limit ) );
	}

	public static function lookups( Site $site, array $rows ): array {
		$meta    = Reader::post_meta( array_map( static fn( array $r ): int => (int) $r['ID'], $rows ), self::META );
		$posts   = array();
		$users   = array();
		foreach ( $meta as $m ) {
			$posts[] = Reader::int( $m['review_course'] ?? 0 );
			$users[] = Reader::int( $m['review_user'] ?? 0 );
		}
		$posts = array_values( array_unique( array_filter( $posts ) ) );
		$langs = array();
		$want  = array_fill_keys( $posts, true );
		foreach ( $site->courses() as $group ) {
			foreach ( $group->members as $lang => $id ) {
				if ( isset( $want[ (int) $id ] ) ) {
					$langs[ (int) $id ] = Language::normalize( (string) $lang );
				}
			}
		}
		return array( $meta, $site->course_ids( $posts, false ), Reader::existing_users( $users ), $langs );
	}

	public static function map( array $row, array $meta, array $courses, array $users, array $langs, string $default ): array {
		$m      = $meta[ (int) $row['ID'] ] ?? array();
		$post   = Reader::int( $m['review_course'] ?? 0 );
		$user   = Reader::int( $m['review_user'] ?? 0 );
		$mark   = Reader::int( $m['review_mark'] ?? 0 );
		$status = (string) $row['post_status'];
		$skip   = '';
		if ( in_array( $status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
			$skip = 'trash';
		} elseif ( ( $courses[ $post ] ?? 0 ) <= 0 ) {
			$skip = 'no_course';
		} elseif ( $user <= 0 || ! isset( $users[ $user ] ) ) {
			$skip = 'no_account';
		} elseif ( $mark <= 0 ) {
			$skip = 'no_mark';
		}
		return array(
			'skip'   => $skip,
			'course' => $courses[ $post ] ?? 0,
			'user'   => $user,
			'rating' => max( 1, min( 5, $mark ) ),
			'state'  => 'publish' === $status ? ReviewState::APPROVED->value : ReviewState::PENDING->value,
			'lang'   => '' !== ( $langs[ $post ] ?? '' ) ? $langs[ $post ] : $default,
		);
	}

	public function count( ImportContext $c ): StepCount {
		unset( $c );
		$out   = array(
			'approved' => 0,
			'pending'  => 0,
		);
		$total = 0;
		$after = 0;
		do {
			$rows = self::rows( $after, 500 );
			if ( array() === $rows ) {
				break;
			}
			$after = (int) end( $rows )['ID'];
			list( $meta, $courses, $users, $langs ) = self::lookups( $this->site, $rows );
			foreach ( $rows as $row ) {
				++$total;
				$map  = self::map( $row, $meta, $courses, $users, $langs, $this->site->default_lang() );
				$slot = '' !== $map['skip'] ? 'skipped_' . $map['skip'] : ( ReviewState::APPROVED->value === $map['state'] ? 'approved' : 'pending' );
				$out[ $slot ] = ( $out[ $slot ] ?? 0 ) + 1;
			}
		} while ( true );
		return new StepCount( $total, $out );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		$rows = self::rows( (int) $after, $limit );
		if ( array() === $rows ) {
			return null;
		}
		list( $meta, $courses, $users, $langs ) = self::lookups( $this->site, $rows );
		$sum  = array();
		$last = null;
		foreach ( $rows as $row ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$last         = (int) $row['ID'];
			$slot         = $this->one( $c, $row, self::map( $row, $meta, $courses, $users, $langs, $this->site->default_lang() ) );
			$sum[ $slot ] = ( $sum[ $slot ] ?? 0 ) + 1;
		}
		$this->totals( $c, $sum );
		return null === $last ? null : (string) $last;
	}

	private function one( ImportContext $c, array $row, array $map ): string {
		$key = (string) (int) $row['ID'];
		if ( '' !== $map['skip'] ) {
			if ( 'trash' !== $map['skip'] ) {
				$this->finding( $c, 'review_' . $map['skip'], ImportObject::COURSE_REVIEW, (int) $key );
			}
			return 'skipped_' . $map['skip'];
		}
		$body  = mb_substr( trim( wp_kses( GreekEntities::decode( (string) $row['post_content'] ), Discussions::KSES_TAGS ) ), 0, Reviews::MAX_BODY );
		$check = self::checksum( array( $map, $body, (string) $row['post_date_gmt'] ) );
		$own   = $this->entry( self::TYPE, $key );
		if ( null !== $own && $own->checksum === $check ) {
			return 'unchanged';
		}
		$at     = '' !== (string) $row['post_date_gmt'] && '0000-00-00 00:00:00' !== (string) $row['post_date_gmt'] ? (string) $row['post_date_gmt'] : Transaction::now();
		$result = Transaction::run(
			function () use ( $c, $key, $map, $body, $check, $at, $own ): string {
			$table = Db::table( 'course_reviews' );
				$pair  = Db::row( 'SELECT id, rating, state FROM %i WHERE course_id = %d AND user_id = %d FOR UPDATE', $table, $map['course'], $map['user'] );
				$mine  = null !== $own && null !== $pair && (int) $pair['id'] === $own->object_id;
				if ( null !== $pair && ! $mine ) {
					$this->finding( $c, 'review_duplicate', ImportObject::COURSE_REVIEW, (int) $key, array( 'review' => (int) $pair['id'] ) );
					return 'skipped_duplicate';
				}
				if ( null !== $own && ! $mine ) {
					$old = Db::row( 'SELECT id, course_id, rating, state FROM %i WHERE id = %d FOR UPDATE', $table, $own->object_id );
					if ( null !== $old ) {
						Db::query( 'DELETE FROM %i WHERE id = %d', $table, (int) $old['id'] );
						Reviews::apply( (int) $old['course_id'], array( (int) $old['state'], (int) $old['rating'] ), null );
					}
				}
				$approved = ReviewState::APPROVED->value === $map['state'];
				if ( $mine ) {
					$id = (int) $pair['id'];
					Db::query( 'UPDATE %i SET rating = %d, body = %s, lang = %s, state = %d, created_at = %s, updated_at = %s WHERE id = %d', $table, $map['rating'], $body, $map['lang'], $map['state'], $at, $at, $id );
					Reviews::apply( $map['course'], array( (int) $pair['state'], (int) $pair['rating'] ), array( $map['state'], $map['rating'] ) );
					$slot = 'updated';
				} else {
					Db::query(

							"INSERT INTO %i (course_id, user_id, rating, title, body, lang, state, source, approved_at, created_at, updated_at) VALUES (%d, %d, %d, %s, %s, %s, %d, %d, NULLIF(%s, ''), %s, %s)",
							$table,
							$map['course'],
							$map['user'],
							$map['rating'],
							'',
							$body,
							$map['lang'],
							$map['state'],
							ReviewSource::IMPORT->value,
							$approved ? $at : '',
							$at,
							$at

					);
					$id = Db::insert_id();
					Reviews::apply( $map['course'], null, array( $map['state'], $map['rating'] ) );
					$slot = 'created';
				}
				$c->ledger->put( self::TYPE, $key, ImportObject::COURSE_REVIEW, $id, $check, LedgerMode::COPIED, null, $c->run->id );
				return $slot;
			}
		);
		return (string) $result;
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		unset( $cursor, $deadline );
		if ( $c->dry_run ) {
			return null;
		}
		foreach ( array_map( 'intval', Db::col( 'SELECT DISTINCT course_id FROM %i WHERE source = %d', Db::table( 'course_reviews' ), ReviewSource::IMPORT->value ) ) as $course ) {
			Transaction::run( static fn() => Reviews::recount( $course ) );
		}
		$this->settings( $c );
		return null;
	}

	public static function wanted(): array {
		$ms     = get_option( Schema::OPT_MS_SETTINGS, array() );
		$ms     = is_array( $ms ) ? $ms : array();
		$wanted = array();
		if ( array_key_exists( 'course_player_discussions_sidebar', $ms ) ) {
			$wanted['qa_enabled'] = Reader::flag( $ms['course_player_discussions_sidebar'] );
		}
		return array( $wanted, array_key_exists( 'course_allow_review', $ms ) && Reader::flag( $ms['course_allow_review'] ) );
	}

	private function settings( ImportContext $c ): void {
		list( $wanted, $non_enrolled ) = self::wanted();
		if ( $non_enrolled ) {
			$this->finding( $c, 'reviews_non_enrolled', ImportObject::COMMUNITY_SETTING, 1 );
		}
		if ( array() === $wanted ) {
			return;
		}
		$sum   = self::checksum( $wanted );
		$entry = $this->entry( self::SETTING, CommunitySettings::OPTION );
		if ( null !== $entry && $entry->checksum === $sum ) {
			return;
		}
		$raw  = get_option( CommunitySettings::OPTION, self::NONE );
		$prev = array(
			'exists' => self::NONE !== $raw,
			'value'  => self::NONE !== $raw ? $raw : null,
		);
		CommunitySettings::update( $wanted );
		Transaction::run(
			static function () use ( $c, $sum, $prev ): void {
				$c->ledger->put( self::SETTING, CommunitySettings::OPTION, ImportObject::COMMUNITY_SETTING, 1, $sum, LedgerMode::ADOPTED, $prev, $c->run->id );
			}
		);
		$this->totals( $c, array( 'settings' => count( $wanted ) ) );
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return self::phases(
			$cursor,
			array(
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::COMMUNITY_SETTING,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						foreach ( $entries as $entry ) {
							if ( CommunitySettings::OPTION === $entry->source_key && is_array( $entry->prev ) ) {
								if ( ! empty( $entry->prev['exists'] ) ) {
									update_option( CommunitySettings::OPTION, $entry->prev['value'], true );
								} else {
									delete_option( CommunitySettings::OPTION );
								}
							}
						}
						return array_map( static fn( $e ): int => $e->object_id, $entries );
					}
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::COURSE_REVIEW,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						$ids = array_map( static fn( $e ): int => $e->object_id, $entries );
						Services::reviews()->remove( $ids );
						return $ids;
					}
				),
			)
		);
	}
}
