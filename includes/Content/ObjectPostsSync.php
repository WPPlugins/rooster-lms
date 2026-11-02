<?php

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

namespace RoosterLMS\Content;

use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Providers;

defined( 'ABSPATH' ) || exit;

final class ObjectPostsSync {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		foreach ( PostTypes::all() as $type ) {
			add_action( 'save_post_' . $type, array( $this, 'on_save' ), 10, 2 );
		}
		add_action( 'transition_post_status', array( $this, 'on_transition' ), 10, 3 );
		add_action( 'deleted_post', array( $this, 'on_deleted' ), 10, 2 );
		add_action( 'wpml_after_save_post', array( $this, 'on_translation_saved' ), 20, 1 );
		add_action( 'wpml_pro_translation_completed', array( $this, 'on_translation_saved' ), 20, 1 );
		add_action( 'icl_make_duplicate', array( $this, 'on_duplicate' ), 20, 4 );
		add_action( 'pll_save_post', array( $this, 'on_translation_saved' ), 20, 1 );
		add_action( 'set_object_terms', array( $this, 'on_polylang_terms' ), 20, 4 );
	}

	public function on_polylang_terms( $object_id, $terms = null, $tt_ids = null, $taxonomy = '' ): void {
		unset( $terms, $tt_ids );
		if ( ! in_array( $taxonomy, array( 'language', 'post_translations' ), true ) || 'polylang' !== Providers::current()->id() ) {
			return;
		}
		$this->on_translation_saved( $object_id );
	}

	public function on_save( $post_id, $post = null ): void {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 || wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		$post = $post instanceof \WP_Post ? $post : get_post( $post_id );
		if ( ! $post instanceof \WP_Post || 'auto-draft' === $post->post_status ) {
			return;
		}
		$this->map( $post );
	}

	public function on_transition( $new_status, $old_status, $post ): void {
		if ( $post instanceof \WP_Post && PostTypes::COURSE === $post->post_type && $new_status !== $old_status ) {
			CourseCatalogue::forget_counts();
		}
		if ( ! $post instanceof \WP_Post || (string) $new_status === (string) $old_status || null === CourseService::type_of( $post ) ) {
			return;
		}
		Services::courses()->sync_post_state( (int) $post->ID );
	}

	public function on_deleted( $post_id, $post = null ): void {
		if ( $post instanceof \WP_Post && null === CourseService::type_of( $post ) ) {
			return;
		}
		Services::courses()->forget_post( (int) $post_id );
	}

	public function on_translation_saved( $post_id ): void {
		$post = get_post( (int) $post_id );
		if ( ! $post instanceof \WP_Post || null === CourseService::type_of( $post ) || 'auto-draft' === $post->post_status ) {
			return;
		}
		$this->map( $post );
		Services::courses()->reconcile_translation( (int) $post->ID );
		Services::courses()->sync_post_state( (int) $post->ID );
	}

	public function on_duplicate( $master_post_id, $lang = '', $post_array = array(), $id = 0 ): void {
		$this->on_translation_saved( $id );
	}

	private function map( \WP_Post $post ): void {
		$type = CourseService::type_of( $post );
		if ( null === $type ) {
			return;
		}
		if ( ObjectType::COURSE === $type ) {
			Services::courses()->ensure_course_for_post( (int) $post->ID );
		} else {
			Services::courses()->ensure_unit_for_post( (int) $post->ID );
		}
		Services::courses()->sync_post_state( (int) $post->ID );
	}
}
