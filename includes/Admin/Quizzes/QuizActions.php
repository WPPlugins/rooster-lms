<?php

namespace RoosterLMS\Admin\Quizzes;

use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Content\ItemState;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\Unit;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Providers;

defined( 'ABSPATH' ) || exit;

final class QuizActions {

	public const BULK_MAX = 200;

	public const BULK = array( 'add', 'remove', 'publish', 'draft', 'trash', 'restore' );

	public static function quiz( int $unit_id ): Unit {
		$unit = $unit_id > 0 ? ( Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null ) : null;
		if ( null === $unit || UnitType::QUIZ !== $unit->type || (int) $unit->home_post_id <= 0 ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $unit;
	}

	public static function add( int $unit_id, int $course_id, ?int $section_id, Actor $actor ): int {
		self::quiz( $unit_id );
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course || ObjectState::TRASHED === $course->state ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$sections = Services::curriculum_repo()->outline( $course_id )->sections;
		$ids      = array_map( static fn( $s ): int => (int) $s->id, $sections );
		if ( null === $section_id || ! in_array( $section_id, $ids, true ) ) {
			$section_id = array() === $ids ? null : (int) end( $ids );
		}
		$map = Services::curriculum()->add_units( $course_id, array( $unit_id ), $section_id, $actor );
		Services::curriculum_repo()->forget();
		return (int) ( $map[ $unit_id ] ?? 0 );
	}

	public static function placement( int $item_id ): \RoosterLMS\Content\Item {
		$item = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		if ( null === $item || ItemState::ACTIVE !== $item->state ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		self::quiz( $item->unit_id );
		return $item;
	}

	public static function impact( array $item_ids ): array {
		$item_ids = array_values( array_unique( array_filter( array_map( 'intval', $item_ids ) ) ) );
		if ( array() === $item_ids ) {
			return array(
				'learners' => 0,
				'attempts' => 0,
			);
		}
		return array(
			'learners' => (int) Db::value( 'SELECT COUNT(DISTINCT user_id) FROM %i WHERE item_id IN (' . implode( ',', array_fill( 0, count( $item_ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'item_progress' ) ), $item_ids ) ),
			'attempts' => (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE item_id IN (' . implode( ',', array_fill( 0, count( $item_ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'attempts' ) ), $item_ids ) ),
		);
	}

	public static function remove( int $item_id, Actor $actor ): \RoosterLMS\Content\Item {
		$item = self::placement( $item_id );
		Services::curriculum()->remove_item( $item_id, $actor );
		Services::curriculum_repo()->forget();
		return $item;
	}

	public static function item_in( int $unit_id, int $course_id ): int {
		return (int) Db::value( 'SELECT id FROM %i WHERE course_id = %d AND unit_id = %d AND state = %d', Db::table( 'items' ), $course_id, $unit_id, ItemState::ACTIVE->value );
	}

	public static function chips( int $unit_id ): array {
		$courses    = array_map( 'intval', Db::col( 'SELECT course_id FROM %i WHERE unit_id = %d AND state = %d ORDER BY course_id', Db::table( 'items' ), $unit_id, ItemState::ACTIVE->value ) );
		$placements = QuizList::positions( $courses, array( $unit_id ) )[ $unit_id ] ?? array();
		$titles     = array() === $courses ? array() : Services::posts()->titles( ObjectType::COURSE, $courses, Names::display_language() );
		$chips      = array();
		$posts      = array();
		foreach ( $placements as $p ) {
			$title                 = wp_strip_all_tags( (string) ( $titles[ $p['course'] ]['title'] ?? '' ) );
			$posts[ $p['course'] ] = (int) ( $titles[ $p['course'] ]['post_id'] ?? 0 );
			/* translators: %d: course ID. */
			$name    = '' !== trim( $title ) ? $title : sprintf( __( 'Course #%d', 'rooster-lms' ), $p['course'] );
			$chips[] = QuizList::chip_of( $p, $name, $posts[ $p['course'] ] );
		}
		return array(
			'chips'      => $chips,
			'placements' => $placements,
			'posts'      => $posts,
		);
	}

	public static function title( int $unit_id ): string {
		$title = wp_strip_all_tags( (string) ( Services::posts()->titles( ObjectType::UNIT, array( $unit_id ), Names::display_language() )[ $unit_id ]['title'] ?? '' ) );
		return '' !== trim( $title ) ? $title : __( '(no title)', 'rooster-lms' );
	}

	public static function posts_of( Unit $unit ): array {
		$out  = array();
		$home = (int) $unit->home_post_id;
		foreach ( Db::rows( 'SELECT post_id, lang FROM %i WHERE object_type = %d AND object_id = %d ORDER BY post_id', Db::table( 'object_posts' ), ObjectType::UNIT->value, $unit->id ) as $row ) {
			$out[ (string) $row['lang'] ] = (int) $row['post_id'];
		}
		$lang = array_search( $home, $out, true );
		if ( false === $lang ) {
			return array( Language::normalize( Providers::current()->post_language( $home ) ) => $home ) + $out;
		}
		unset( $out[ $lang ] );
		return array( (string) $lang => $home ) + $out;
	}

	public static function duplicate( int $unit_id, Actor $actor ): int {
		$unit = self::quiz( $unit_id );
		Authorize::edit_post( $actor, (int) $unit->home_post_id );
		$type = get_post_type_object( PostTypes::QUIZ );
		if ( ! $actor->is_trusted() && ( null === $type || ! user_can( $actor->user_id, (string) $type->cap->create_posts ) ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the quiz type's own capability.
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$posts    = self::posts_of( $unit );
		$home     = 0;
		$new_unit = 0;
		$provider = Providers::current();
		foreach ( $posts as $lang => $post_id ) {
			$source = get_post( $post_id );
			if ( ! $source instanceof \WP_Post || ( $home > 0 && 'trash' === $source->post_status ) ) {
				continue;
			}
			$copy = wp_insert_post(
				wp_slash(
					array(
						'post_type'    => PostTypes::QUIZ,
						'post_status'  => 'draft',
						/* translators: %s: the title of the quiz copied. */
						'post_title'   => sprintf( __( '%s (copy)', 'rooster-lms' ), $source->post_title ),
						'post_content' => $source->post_content,
						'post_excerpt' => $source->post_excerpt,
						'post_author'  => $actor->user_id > 0 ? $actor->user_id : (int) $source->post_author,
						'menu_order'   => (int) $source->menu_order,
					)
				),
				true
			);
			if ( is_wp_error( $copy ) || (int) $copy <= 0 ) {
				if ( 0 === $home ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'copy' ) );
				}
				continue;
			}
			$copy = (int) $copy;
			if ( '' !== $lang && 'none' !== $provider->id() ) {
				$provider->set_post_language( $copy, (string) $lang, $home );
			}
			if ( 0 === $home ) {
				$home     = $copy;
				$new_unit = Services::courses()->ensure_unit_for_post( $copy );
			} else {
				Services::courses()->reconcile_translation( $copy );
				Services::courses()->ensure_unit_for_post( $copy );
			}
			Services::courses()->sync_post_state( $copy );
		}
		if ( $new_unit <= 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'copy' ) );
		}
		Services::unit_repo()->forget( array( $new_unit ) );
		Services::quizzes()->update_settings( $new_unit, Services::quizzes()->settings( $unit_id ), $actor );
		Services::quiz_sync()->sync_post( $home, $actor );
		$draws = Services::banks()->draws( $unit_id );
		if ( array() !== $draws ) {
			Services::banks()->set_draws(
				$new_unit,
				array_map(
					static fn( array $d ): array => array(
						'bank_unit_id'   => $d['bank_unit_id'],
						'category_id'    => $d['category_id'] ?? 0,
						'count'          => $d['count'],
						'difficulty_min' => $d['difficulty_min'] ?? 0,
						'difficulty_max' => $d['difficulty_max'] ?? 0,
						'skill_id'       => $d['skill_id'] ?? null,
					),
					$draws
				),
				$actor
			);
		}
		Services::quiz_repo()->forget( $new_unit );
		return $new_unit;
	}

	public static function set_state( int $unit_id, string $action, int $user ): int {
		$unit = self::quiz( $unit_id );
		$type = get_post_type_object( PostTypes::QUIZ );
		$done = 0;
		$seen = 0;
		foreach ( self::posts_of( $unit ) as $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			++$seen;
			$cap = match ( $action ) {
				'publish' => null !== $type && user_can( $user, (string) $type->cap->publish_posts ) && user_can( $user, 'edit_post', $post_id ), // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the quiz type's own capability.
				'draft' => user_can( $user, 'edit_post', $post_id ),
				default => user_can( $user, 'delete_post', $post_id ),
			};
			if ( ! $cap ) {
				continue;
			}
			if ( 'trash' === $action ) {
				$done += 'trash' !== $post->post_status && false !== wp_trash_post( $post_id ) ? 1 : 0;
			} elseif ( 'restore' === $action ) {
				if ( 'trash' === $post->post_status ) {
					add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );
					$done += false !== wp_untrash_post( $post_id ) ? 1 : 0;
					remove_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10 );
				}
			} elseif ( 'trash' !== $post->post_status && ( 'publish' === $action ? 'publish' : 'draft' ) !== $post->post_status ) {
				$result = wp_update_post(
					array(
						'ID'          => $post_id,
						'post_status' => 'publish' === $action ? 'publish' : 'draft',
					),
					true
				);
				$done  += is_wp_error( $result ) ? 0 : 1;
			}
		}
		if ( 0 === $done && $seen > 0 && ! self::any_allowed( $unit, $action, $user ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		Services::unit_repo()->forget( array( $unit_id ) );
		return $done;
	}

	private static function any_allowed( Unit $unit, string $action, int $user ): bool {
		foreach ( self::posts_of( $unit ) as $post_id ) {
			if ( user_can( $user, in_array( $action, array( 'trash', 'restore' ), true ) ? 'delete_post' : 'edit_post', $post_id ) ) {
				return true;
			}
		}
		return false;
	}

	public static function bulk( string $action, array $unit_ids, int $course_id, bool $dry_run, Actor $actor ): array {
		if ( ! in_array( $action, self::BULK, true ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'action' ) );
		}
		$unit_ids = array_slice( array_values( array_unique( array_filter( array_map( 'intval', $unit_ids ) ) ) ), 0, self::BULK_MAX );
		if ( in_array( $action, array( 'add', 'remove' ), true ) && $course_id <= 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'course' ) );
		}
		if ( 'remove' === $action && $dry_run ) {
			$items = array();
			foreach ( $unit_ids as $unit ) {
				$item = self::item_in( $unit, $course_id );
				if ( $item > 0 ) {
					$items[] = $item;
				}
			}
			return array(
				'done'       => 0,
				'failed'     => array(),
				'placements' => count( $items ),
			) + self::impact( $items );
		}
		$done   = 0;
		$failed = array();
		foreach ( $unit_ids as $unit ) {
			try {
				switch ( $action ) {
					case 'add':
						self::add( $unit, $course_id, null, $actor );
						++$done;
						break;
					case 'remove':
						$item = self::item_in( $unit, $course_id );
						if ( $item > 0 ) {
							self::remove( $item, $actor );
							++$done;
						}
						break;
					default:
						$done += self::set_state( $unit, $action, $actor->user_id ) > 0 ? 1 : 0;
				}
			} catch ( DomainError $e ) {
				$failed[] = array(
					'unit' => $unit,
					'code' => $e->error->value,
				);
			}
		}
		return array(
			'done'   => $done,
			'failed' => $failed,
		);
	}

	public static function is_bank( Unit $unit ): bool {
		return QuizMode::BANK->value === (int) $unit->quiz_mode;
	}
}
