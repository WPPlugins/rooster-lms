<?php

namespace RoosterLMS\Admin\Courses;

use RoosterLMS\Content\CourseSettings;
use RoosterLMS\Content\ItemRules;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\Taxonomies;
use RoosterLMS\Core\InstructorCaps;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class CourseDuplicator {

	public static function duplicate( int $course_id, Actor $actor ): array {
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		Authorize::edit_post( $actor, $course->home_post_id );
		if ( ! $actor->is_trusted() && ! Users::can( $actor->user_id, InstructorCaps::CREATE_COURSES ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$posts = array();
		foreach ( Db::rows( 'SELECT post_id, lang FROM %i WHERE object_type = %d AND object_id = %d ORDER BY post_id', Db::table( 'object_posts' ), ObjectType::COURSE->value, $course_id ) as $row ) {
			if ( 'trash' !== get_post_status( (int) $row['post_id'] ) ) {
				$posts[ Language::normalize( (string) $row['lang'] ) ] = (int) $row['post_id'];
			}
		}
		$found     = array_search( $course->home_post_id, $posts, true );
		$home_lang = false === $found ? '' : (string) $found;
		if ( '' === $home_lang ) {
			$home_lang = (string) array_key_first( $posts );
		}
		if ( null === $home_lang || ! isset( $posts[ $home_lang ] ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$provider = Providers::current();
		$created  = array();
		try {
			$home      = self::copy_post( $posts[ $home_lang ], $actor );
			$created[] = $home;
			if ( 'none' !== $provider->id() ) {
				$provider->set_post_language( $home, $home_lang );
			}
			$new_id = Services::courses()->ensure_course_for_post( $home );
			if ( $new_id <= 0 || $new_id === $course_id ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'duplicate' ) );
			}
			foreach ( $posts as $lang => $post_id ) {
				if ( $lang === $home_lang ) {
					continue;
				}
				$copy      = self::copy_post( $post_id, $actor );
				$created[] = $copy;
				$provider->set_post_language( $copy, (string) $lang, $home );
				Services::courses()->ensure_course_for_post( $copy );
				Services::courses()->reconcile_translation( $copy );
				self::mark_native( $copy );
			}
		} catch ( \Throwable $e ) {
			foreach ( $created as $post_id ) {
				wp_delete_post( $post_id, true );
			}
			throw $e;
		}
		Services::course_repo()->forget( array( $new_id ), $created );
		Services::courses()->update_settings(
			$new_id,
			new CourseSettings( $course->visibility, $course->enrol_policy, $course->completion_rule, $course->completion_percent, $course->sequential, $course->certificate_tpl_id ),
			$actor
		);
		\RoosterLMS\Points\CoursePoints::copy( $course_id, $new_id );
		$filing = Services::category_repo()->filings( ObjectType::COURSE, array( $course_id ) )[ $course_id ] ?? array();
		if ( array() !== $filing ) {
			Services::categories()->set_filing( ObjectType::COURSE, $new_id, array_map( 'intval', $filing ), $actor );
		}
		self::copy_curriculum( $course_id, $new_id, $actor );
		return array(
			'course' => $new_id,
			'post'   => $home,
		);
	}

	private static function mark_native( int $post_id ): void {
		if ( 'wpml' !== Providers::current()->id() ) {
			return;
		}
		$native = static function ( $is_native, $id = 0 ) use ( $post_id ) {
			return (int) $id === $post_id ? true : $is_native;
		};
		add_filter( 'wpml_pb_is_editing_translation_with_native_editor', $native, 10, 2 );
		try {
			wp_update_post( array( 'ID' => $post_id ) );
		} finally {
			remove_filter( 'wpml_pb_is_editing_translation_with_native_editor', $native, 10 );
		}
	}

	private static function copy_post( int $post_id, Actor $actor ): int {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || PostTypes::COURSE !== $post->post_type ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$copy = wp_insert_post(
			wp_slash(
				array(
					'post_type'      => PostTypes::COURSE,
					'post_status'    => 'draft',
					/* translators: %s: course title. */
					'post_title'     => sprintf( __( '%s (copy)', 'rooster-lms' ), $post->post_title ),
					'post_content'   => $post->post_content,
					'post_excerpt'   => $post->post_excerpt,
					'menu_order'     => $post->menu_order,
					'comment_status' => $post->comment_status,
					'post_author'    => $actor->user_id > 0 ? $actor->user_id : (int) $post->post_author,
				)
			),
			true
		);
		if ( is_wp_error( $copy ) || (int) $copy <= 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'duplicate' ) );
		}
		$thumb = (int) get_post_thumbnail_id( $post );
		if ( $thumb > 0 ) {
			set_post_thumbnail( (int) $copy, $thumb );
		}
		$tags = wp_get_object_terms( $post_id, Taxonomies::COURSE_TAG, array( 'fields' => 'ids' ) );
		if ( is_array( $tags ) && array() !== $tags ) {
			wp_set_object_terms( (int) $copy, array_map( 'intval', $tags ), Taxonomies::COURSE_TAG );
		}
		return (int) $copy;
	}

	private static function copy_curriculum( int $from, int $to, Actor $actor ): void {
		$curriculum = Services::curriculum();
		$strings    = Services::strings();
		$map        = array( 0 => null );
		$sections   = Db::rows( 'SELECT id, title FROM %i WHERE course_id = %d ORDER BY position, id', Db::table( 'sections' ), $from );
		$titles     = array();
		foreach ( $sections as $s ) {
			$titles[ (int) $s['id'] ] = (string) $s['title'];
		}
		$others = Providers::current()->supports_strings() ? Names::other_languages() : array();
		$tr     = array();
		foreach ( $others as $lang ) {
			if ( array() !== $titles ) {
				$tr[ $lang ] = $strings->translate_many( TextObject::SECTION, $titles, $lang );
			}
		}
		foreach ( $sections as $s ) {
			$old         = (int) $s['id'];
			$new         = $curriculum->add_section( $to, '' !== $titles[ $old ] ? $titles[ $old ] : __( 'New section', 'rooster-lms' ), $actor );
			$map[ $old ] = $new->id;
			foreach ( $tr as $lang => $translated ) {
				$text = (string) ( $translated[ $old ] ?? '' );
				if ( '' !== $text && $text !== $titles[ $old ] ) {
					$strings->save_translation( TextObject::SECTION, $new->id, $new->title, $lang, $text, $actor );
				}
			}
		}
		$items  = Db::rows( 'SELECT id, section_id, unit_id, is_required, is_preview, unlock_rule, unlock_days, unlock_at, quiz_completion FROM %i WHERE course_id = %d AND state = 1 ORDER BY section_id IS NOT NULL, position, id', Db::table( 'items' ), $from );
		$groups = array();
		foreach ( $items as $item ) {
			$groups[ (int) ( $item['section_id'] ?? 0 ) ][] = $item;
		}
		foreach ( array_keys( $map ) as $old ) {
			if ( empty( $groups[ $old ] ) ) {
				continue;
			}
			$placed = $curriculum->add_units( $to, array_map( static fn( array $i ): int => (int) $i['unit_id'], $groups[ $old ] ), $map[ $old ], $actor );
			foreach ( $groups[ $old ] as $item ) {
				$new_item = (int) ( $placed[ (int) $item['unit_id'] ] ?? 0 );
				if ( $new_item <= 0 ) {
					continue;
				}
				$curriculum->set_item_flags( $new_item, 1 === (int) $item['is_required'], 1 === (int) $item['is_preview'], $actor );
				$rules = ItemRules::from_row( $item );
				if ( ! $rules->equals( new ItemRules() ) ) {
					$curriculum->set_item_rules( $new_item, $rules, $actor );
				}
			}
		}
	}
}
