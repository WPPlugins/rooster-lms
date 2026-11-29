<?php

namespace RoosterLMS\I18n;

use RoosterLMS\Categories\TermRows;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\Taxonomies;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class Translations {

	public const POST_TYPES = array( PostTypes::COURSE, PostTypes::LESSON, PostTypes::QUIZ );

	private const NATIVE_EDITOR_TYPES = array( PostTypes::COURSE, PostTypes::LESSON );

	private const LOCK_WAIT = 10;

	public static function version( int $post_id, string $lang ): int {
		$lang = Language::normalize( $lang );
		if ( $post_id <= 0 || '' === $lang ) {
			return 0;
		}
		foreach ( Providers::current()->post_translations( $post_id ) as $code => $other ) {
			if ( Language::normalize( (string) $code ) === $lang && (int) $other > 0 ) {
				return (int) $other;
			}
		}
		$object = self::object_of( $post_id );
		if ( null === $object ) {
			return 0;
		}
		return (int) Db::value( 'SELECT post_id FROM %i WHERE object_type = %d AND object_id = %d AND lang = %s ORDER BY post_id LIMIT 1', Db::table( 'object_posts' ), $object[0], $object[1], $lang );
	}

	public static function allowed( int $post_id, Actor $actor ): bool {
		if ( $actor->is_trusted() ) {
			return true;
		}
		$type = get_post_type_object( (string) get_post_type( $post_id ) );
		return null !== $type && $actor->user_id > 0
			&& user_can( $actor->user_id, 'edit_post', $post_id )
			&& user_can( $actor->user_id, (string) $type->cap->create_posts ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the post type's own create capability.
	}

	public static function create( int $post_id, string $lang, Actor $actor ): int {
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, self::POST_TYPES, true ) || in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$provider = Providers::current();
		if ( 'none' === $provider->id() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'no_plugin' ) );
		}
		$lang = Language::normalize( $lang );
		if ( '' === $lang || ! in_array( $lang, Names::languages(), true ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'language' ) );
		}
		if ( ! self::allowed( $post_id, $actor ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$from = Language::normalize( $provider->post_language( $post_id ) );
		if ( '' === $from ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'no_language' ) );
		}
		if ( $from === $lang ) {
			return $post_id;
		}
		$object = self::object_of( $post_id );
		$lock   = 'rooster_lms_tr_' . ( null === $object ? 'p' . $post_id : $object[0] . '_' . $object[1] ) . '_' . $lang;
		Db::value( 'SELECT GET_LOCK( %s, %d )', $lock, self::LOCK_WAIT );
		try {
			$existing = self::version( $post_id, $lang );
			if ( $existing > 0 ) {
				if ( 'trash' === get_post_status( $existing ) ) {
					DomainError::raise(
						ErrorCode::INVALID,
						array(
							'reason' => 'trashed',
							'post'   => $existing,
						)
					);
				}
				return $existing;
			}
			$new = self::copy( $post, $lang, $actor );
		} finally {
			Db::value( 'SELECT RELEASE_LOCK( %s )', $lock );
		}
		do_action( 'rooster_lms_translation_created', $new, $post_id, $lang, $actor );
		return $new;
	}

	private static function copy( \WP_Post $post, string $lang, Actor $actor ): int {
		$provider = Providers::current();
		$type     = $post->post_type;
		$source   = (int) $post->ID;
		$linked   = 0;
		$setter   = static function ( $post_id, $saved = null ) use ( $provider, $lang, $source, $type, &$linked ): void {
			$saved = $saved instanceof \WP_Post ? $saved : get_post( (int) $post_id );
			if ( $linked > 0 || ! $saved instanceof \WP_Post || (int) $saved->ID === $source || $saved->post_type !== $type || 'draft' !== $saved->post_status ) {
				return;
			}
			$linked = (int) $saved->ID;
			$provider->set_post_language( $linked, $lang, $source );
		};
		add_action( 'save_post_' . $type, $setter, 1, 2 );
		$native = static function ( $is_native, $post_id = 0 ) use ( &$linked ) {
			return $linked > 0 && (int) $post_id === $linked ? true : $is_native;
		};
		$mark   = 'wpml' === $provider->id() && in_array( $type, self::NATIVE_EDITOR_TYPES, true );
		if ( $mark ) {
			add_filter( 'wpml_pb_is_editing_translation_with_native_editor', $native, 10, 2 );
		}
		try {
			$id = Switcher::with(
				$lang,
				static fn() => wp_insert_post(
					wp_slash(
						array(
							'post_type'      => $type,
							'post_status'    => 'draft',
							'post_title'     => (string) $post->post_title,
							'post_content'   => (string) $post->post_content,
							'post_excerpt'   => (string) $post->post_excerpt,
							'post_author'    => $actor->user_id > 0 ? $actor->user_id : (int) $post->post_author,
							'menu_order'     => (int) $post->menu_order,
							'comment_status' => (string) $post->comment_status,
						)
					),
					true
				),
				false
			);
		} finally {
			remove_action( 'save_post_' . $type, $setter, 1 );
			if ( $mark ) {
				remove_filter( 'wpml_pb_is_editing_translation_with_native_editor', $native, 10 );
			}
		}
		if ( is_wp_error( $id ) || (int) $id <= 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'post' ) );
		}
		$id = (int) $id;
		if ( $linked !== $id ) {
			$provider->set_post_language( $id, $lang, $source );
		}
		$courses = Services::courses();
		if ( PostTypes::COURSE === $type ) {
			$courses->ensure_course_for_post( $id );
		} else {
			$courses->ensure_unit_for_post( $id );
		}
		$courses->reconcile_translation( $id );
		$courses->sync_post_state( $id );
		if ( self::version( $source, $lang ) !== $id ) {
			wp_delete_post( $id, true );
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'not_linked' ) );
		}
		$thumb = (int) get_post_thumbnail_id( $post );
		if ( $thumb > 0 ) {
			set_post_thumbnail( $id, $thumb );
		}
		if ( PostTypes::COURSE === $type ) {
			self::copy_tags( $source, $id, $lang );
		}
		return $id;
	}

	private static function copy_tags( int $source, int $copy, string $lang ): void {
		$provider = Providers::current();
		$terms    = array();
		foreach ( TermRows::object_terms( $source, Taxonomies::COURSE_TAG ) as $term ) {
			$found = 0;
			foreach ( $provider->term_translations( $term ) as $code => $other ) {
				if ( Language::normalize( (string) $code ) === $lang && (int) $other > 0 ) {
					$found = (int) $other;
				}
			}
			if ( 0 === $found && '' === Language::normalize( $provider->term_language( $term ) ) ) {
				$found = $term;
			}
			if ( $found > 0 ) {
				$terms[] = $found;
			}
		}
		if ( array() !== $terms ) {
			Switcher::with( $lang, static fn() => wp_set_object_terms( $copy, array_values( array_unique( $terms ) ), Taxonomies::COURSE_TAG ), false );
		}
	}

	private static function object_of( int $post_id ): ?array {
		$row = Db::row( 'SELECT object_type, object_id FROM %i WHERE post_id = %d', Db::table( 'object_posts' ), $post_id );
		return null === $row ? null : array( (int) $row['object_type'], (int) $row['object_id'] );
	}
}
