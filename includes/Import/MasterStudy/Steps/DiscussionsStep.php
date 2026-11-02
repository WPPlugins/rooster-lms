<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Community\CourseFacts;
use RoosterLMS\Community\DiscussionState;
use RoosterLMS\Community\Discussions;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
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

final class DiscussionsStep extends BaseStep {

	public const TYPE = 'discussion';

	public function key(): string {
		return 'discussions';
	}

	public static function rows( int $after, int $limit ): array {
		global $wpdb;
		return Db::rows(

				"SELECT c.comment_ID, c.comment_post_ID, c.comment_parent, c.user_id, c.comment_content, c.comment_approved, c.comment_date_gmt FROM %i c JOIN %i p ON p.ID = c.comment_post_ID WHERE p.post_type IN (%s, %s) AND c.comment_type IN ('', 'comment') AND c.comment_ID > %d ORDER BY c.comment_ID LIMIT %d",
				$wpdb->comments,
				$wpdb->posts,
				Schema::LESSON,
				PostTypes::LESSON,
				$after,
				max( 1, $limit )

		);
	}

	public static function map( array $row, array $units, array $place, array $users, array $langs, array $members = array(), array $roots = array() ): array {
		$approved = (string) $row['comment_approved'];
		$post     = (int) $row['comment_post_ID'];
		$unit     = $units[ $post ] ?? 0;
		$courses  = $place[ $unit ] ?? array();
		$user     = (int) $row['user_id'];
		$skip     = '';
		$course   = $courses[0] ?? 0;
		if ( '1' !== $approved && '0' !== $approved ) {
			$skip = 'spam';
		} elseif ( $unit <= 0 ) {
			$skip = 'no_unit';
		} elseif ( array() === $courses ) {
			$skip = 'no_course';
		} elseif ( $user <= 0 || ! isset( $users[ $user ] ) ) {
			$skip = 'no_account';
		} elseif ( count( $courses ) > 1 ) {
			$of     = static function ( int $who ) use ( $courses, $members ): int {
				$mine = array_values( array_filter( $courses, static fn( int $id ): bool => isset( $members[ $who ][ $id ] ) ) );
				return 1 === count( $mine ) ? $mine[0] : 0;
			};
			$root   = (int) $row['comment_parent'] > 0 ? ( $roots[ (int) $row['comment_ID'] ] ?? 0 ) : 0;
			$course = $root > 0 ? $of( $root ) : 0;
			if ( $course > 0 ) {
				$skip = isset( $members[ $user ][ $course ] ) ? '' : 'reply_not_member';
			} else {
				$course = $of( $user );
				$skip   = $course > 0 ? '' : 'no_course_for_author';
			}
		}
		return array(
			'skip'    => $skip,
			'unit'    => $unit,
			'course'  => $course,
			'courses' => count( $courses ),
			'user'    => $user,
			'state'   => '1' === $approved ? DiscussionState::VISIBLE->value : DiscussionState::PENDING->value,
			'lang'    => $langs[ $post ] ?? '',
		);
	}

	public static function lookups( Site $site, array $rows ): array {
		$posts = array_values( array_unique( array_map( static fn( array $r ): int => (int) $r['comment_post_ID'], $rows ) ) );
		$units = Site::objects_of( ObjectType::UNIT, $posts );
		$place = array();
		$ids   = array_values( array_unique( array_filter( $units ) ) );
		if ( array() !== $ids ) {
			$found = Db::rows( 'SELECT unit_id, course_id FROM %i WHERE unit_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY unit_id, course_id', array_merge( array( Db::table( 'items' ) ), $ids ) );
			foreach ( $found as $r ) {
				$place[ (int) $r['unit_id'] ][] = (int) $r['course_id'];
			}
		}
		$users = Reader::existing_users( array_map( static fn( array $r ): int => (int) $r['user_id'], $rows ) );
		$langs = array();
		$want  = array_fill_keys( $posts, true );
		foreach ( $site->lessons() as $group ) {
			foreach ( $group->members as $lang => $id ) {
				if ( isset( $want[ (int) $id ] ) ) {
					$langs[ (int) $id ] = Language::normalize( (string) $lang );
				}
			}
		}
		foreach ( $posts as $post ) {
			$langs[ $post ] = '' !== ( $langs[ $post ] ?? '' ) ? $langs[ $post ] : $site->default_lang();
		}
		list( $members, $roots ) = self::members( $rows, $units, $place );
		return array( $units, $place, $users, $langs, $members, $roots );
	}

	private static function members( array $rows, array $units, array $place ): array {
		global $wpdb;
		$multi   = array();
		$courses = array();
		foreach ( $rows as $r ) {
			$of = $place[ $units[ (int) $r['comment_post_ID'] ] ?? 0 ] ?? array();
			if ( count( $of ) > 1 ) {
				$multi[] = $r;
				foreach ( $of as $course ) {
					$courses[ $course ] = true;
				}
			}
		}
		if ( array() === $multi ) {
			return array( array(), array() );
		}
		$courses = array_keys( $courses );
		$roots = array();
		$at    = array();
		foreach ( $multi as $r ) {
			if ( (int) $r['comment_parent'] > 0 ) {
				$at[ (int) $r['comment_ID'] ] = (int) $r['comment_parent'];
			}
		}
		for ( $level = 0; array() !== $at && $level < 20; $level++ ) {
			$ids   = array_values( array_unique( $at ) );
			$found = array();
			foreach ( Db::rows( 'SELECT comment_ID, comment_parent, user_id FROM %i WHERE comment_ID IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $wpdb->comments ), $ids ) ) as $p ) {
				$found[ (int) $p['comment_ID'] ] = $p;
			}
			$next = array();
			foreach ( $at as $reply => $parent ) {
				$p = $found[ $parent ] ?? null;
				if ( null === $p ) {
					$roots[ $reply ] = 0;
				} elseif ( (int) $p['comment_parent'] > 0 ) {
					$next[ $reply ] = (int) $p['comment_parent'];
				} else {
					$roots[ $reply ] = (int) $p['user_id'];
				}
			}
			$at = $next;
		}
		$who     = array_values( array_unique( array_filter( array_merge( array_map( static fn( array $r ): int => (int) $r['user_id'], $multi ), array_values( $roots ) ) ) ) );
		$members = array();
		if ( array() !== $who ) {
			foreach ( Db::rows( 'SELECT DISTINCT user_id, course_id FROM %i WHERE user_id IN (' . implode( ',', array_fill( 0, count( $who ), '%d' ) ) . ') AND course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ')', array_merge( array( Db::table( 'enrolments' ) ), $who, $courses ) ) as $e ) {
				$members[ (int) $e['user_id'] ][ (int) $e['course_id'] ] = true;
			}
			foreach ( $who as $user ) {
				foreach ( $courses as $course ) {
					if ( ! isset( $members[ $user ][ $course ] ) && CourseFacts::is_staff( $user, $course ) ) {
						$members[ $user ][ $course ] = true;
					}
				}
			}
		}
		return array( $members, $roots );
	}

	public function count( ImportContext $c ): StepCount {
		unset( $c );
		$out   = array(
			'visible' => 0,
			'pending' => 0,
		);
		$total = 0;
		$after = 0;
		do {
			$rows = self::rows( $after, 500 );
			if ( array() === $rows ) {
				break;
			}
			$after = (int) end( $rows )['comment_ID'];
			list( $units, $place, $users, $langs, $members, $roots ) = self::lookups( $this->site, $rows );
			foreach ( $rows as $row ) {
				++$total;
				$map  = self::map( $row, $units, $place, $users, $langs, $members, $roots );
				$slot = '' !== $map['skip'] ? 'skipped_' . $map['skip'] : ( DiscussionState::VISIBLE->value === $map['state'] ? 'visible' : 'pending' );
				$out[ $slot ] = ( $out[ $slot ] ?? 0 ) + 1;
				if ( '' === $map['skip'] && $map['courses'] > 1 ) {
					$out['placed_by_author'] = ( $out['placed_by_author'] ?? 0 ) + 1;
				}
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
		list( $units, $place, $users, $langs, $members, $roots ) = self::lookups( $this->site, $rows );
		$sum  = array();
		$last = null;
		foreach ( $rows as $row ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$last = (int) $row['comment_ID'];
			$slot = $this->one( $c, $row, self::map( $row, $units, $place, $users, $langs, $members, $roots ) );
			$sum[ $slot ] = ( $sum[ $slot ] ?? 0 ) + 1;
		}
		$this->totals( $c, $sum );
		return null === $last ? null : (string) $last;
	}

	private function one( ImportContext $c, array $row, array $map ): string {
		$key = (string) (int) $row['comment_ID'];
		if ( '' !== $map['skip'] ) {
			if ( in_array( $map['skip'], array( 'no_account', 'no_course', 'no_course_for_author', 'reply_not_member' ), true ) ) {
				$this->finding( $c, 'discussion_' . $map['skip'], ImportObject::DISCUSSION, (int) $key );
			}
			return 'skipped_' . $map['skip'];
		}
		$parent_key = (int) $row['comment_parent'];
		$parent     = 0;
		if ( $parent_key > 0 ) {
			$entry = $this->entry( self::TYPE, (string) $parent_key );
			if ( null !== $entry ) {
				$parent = $entry->object_id;
			}
		}
		$body  = Discussions::clean( GreekEntities::decode( (string) $row['comment_content'] ) );
		$check = self::checksum( array( $map, $parent_key, $parent, $body, (string) $row['comment_date_gmt'] ) );
		$own   = $this->entry( self::TYPE, $key );
		if ( null !== $own && $own->checksum === $check ) {
			return 'unchanged';
		}
		if ( '' === $body ) {
			$body = '&hellip;';
		}
		$at     = '' !== (string) $row['comment_date_gmt'] && '0000-00-00 00:00:00' !== (string) $row['comment_date_gmt'] ? (string) $row['comment_date_gmt'] : Transaction::now();
		$result = Transaction::run(
			function () use ( $c, $key, $map, $parent, $parent_key, $body, $check, $at, $own ): string {
			$table = Db::table( 'discussions' );
				if ( $parent > 0 ) {
					$p = Db::row( 'SELECT id, parent_id, course_id, unit_id FROM %i WHERE id = %d FOR UPDATE', $table, $parent );
					if ( null === $p ) {
						$parent = 0;
					} else {
						$parent = (int) $p['parent_id'] > 0 ? (int) $p['parent_id'] : (int) $p['id'];
						if ( (int) $p['parent_id'] > 0 ) {
							$p = Db::row( 'SELECT id, course_id, unit_id FROM %i WHERE id = %d', $table, $parent ) ?? $p;
						}
						$map['course'] = (int) $p['course_id'];
						$map['unit']   = (int) $p['unit_id'];
					}
				}
				if ( $parent_key > 0 && 0 === $parent ) {
					$this->finding( $c, 'discussion_orphan_reply', ImportObject::DISCUSSION, (int) $key );
				}
				$id = null !== $own && null !== Db::value( 'SELECT id FROM %i WHERE id = %d', $table, $own->object_id ) ? $own->object_id : 0;
				if ( $id > 0 ) {
					$old = (int) Db::value( 'SELECT parent_id FROM %i WHERE id = %d FOR UPDATE', $table, $id );
					Db::query( 'UPDATE %i SET course_id = %d, unit_id = %d, parent_id = %d, user_id = %d, body = %s, state = %d, lang = %s, created_at = %s, updated_at = %s WHERE id = %d', $table, $map['course'], $map['unit'], $parent, $map['user'], $body, $map['state'], $map['lang'], $at, $at, $id );
					if ( $old > 0 && $old !== $parent ) {
						Discussions::recount( $old );
					}
					$slot = 'updated';
				} else {
					Db::query( 'INSERT INTO %i (course_id, unit_id, parent_id, user_id, body, state, is_answer, pinned, reply_count, lang, last_activity_at, created_at, updated_at) VALUES (%d, %d, %d, %d, %s, %d, 0, 0, 0, %s, %s, %s, %s)', $table, $map['course'], $map['unit'], $parent, $map['user'], $body, $map['state'], $map['lang'], $at, $at, $at );
					$id   = Db::insert_id();
					$slot = 'created';
				}
				if ( $parent > 0 ) {
					Discussions::recount( $parent );
				} else {
					Discussions::recount( $id );
				}
				$c->ledger->put( self::TYPE, $key, ImportObject::DISCUSSION, $id, $check, LedgerMode::COPIED, null, $c->run->id );
				return $slot;
			}
		);
		return (string) $result;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return $this->walk(
			$c,
			ImportObject::DISCUSSION,
			$cursor,
			$deadline,
			static function ( array $entries ): array {
				$ids = array_map( static fn( $e ): int => $e->object_id, $entries );
				Transaction::run(
					static function () use ( $ids ): void {
				$table   = Db::table( 'discussions' );
						$parents = array_map( 'intval', Db::col( 'SELECT DISTINCT parent_id FROM %i WHERE parent_id > 0 AND id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $table ), $ids ) ) );
						Db::query( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') OR parent_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $table ), $ids, $ids ) );
						foreach ( $parents as $parent ) {
							Discussions::recount( $parent );
						}
					}
				);
				return $ids;
			}
		);
	}
}
