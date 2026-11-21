<?php

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

namespace RoosterLMS\Plans;

use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class PlansModule {

	public const POST_TYPE = 'rooster_plan';

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'init', array( self::class, 'register_post_type' ), 5 );
		add_action( 'save_post_' . self::POST_TYPE, array( self::class, 'on_save' ), 10, 2 );
		add_action( 'wpml_after_save_post', array( self::class, 'on_translation_saved' ), 20, 1 );
		add_action( 'pll_save_post', array( self::class, 'on_translation_saved' ), 20, 1 );
		add_action( 'deleted_post', array( self::class, 'on_deleted' ), 10, 2 );
		add_action( 'load-post-new.php', array( self::class, 'redirect_new' ) );
	}

	public static function redirect_new(): void {
		if ( self::POST_TYPE !== \RoosterLMS\Admin\Request::post_type() || ! current_user_can( PlanService::CAP ) || \RoosterLMS\Admin\Request::translating() ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			return;
		}
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( \RoosterLMS\Admin\Plans\PlansPage::url( array( 'action' => 'new' ) ) ) );
		exit;
	}

	public static function register_post_type(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array(
					'name'          => _x( 'Plans', 'post type general name', 'rooster-lms' ),
					'singular_name' => _x( 'Plan', 'post type singular name', 'rooster-lms' ),
					'add_new'       => __( 'Add new plan', 'rooster-lms' ),
					'add_new_item'  => __( 'Add new plan', 'rooster-lms' ),
					'new_item'      => __( 'New plan', 'rooster-lms' ),
					'edit_item'     => __( 'Edit plan', 'rooster-lms' ),
					'all_items'     => __( 'Plans', 'rooster-lms' ),
					'not_found'     => __( 'No plans found.', 'rooster-lms' ),
				),
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => true,
				'show_in_menu'        => false,
				'show_in_nav_menus'   => false,
				'show_in_rest'        => true,
				'has_archive'         => false,
				'rewrite'             => false,
				'query_var'           => false,
				'supports'            => array( 'title', 'editor', 'excerpt', 'thumbnail', 'revisions' ),
				'capability_type'     => array( 'rooster_plan', 'rooster_plans' ),
				'map_meta_cap'        => true,
				'delete_with_user'    => false,
			)
		);
	}

	public static function on_save( $post_id, $post = null ): void {
		$post_id = (int) $post_id;
		if ( $post instanceof \WP_Post && self::POST_TYPE !== $post->post_type ) {
			return;
		}
		if ( $post_id <= 0 || wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		Services::plans()->ensure_plan_for_post( $post_id );
	}

	public static function on_translation_saved( $post_id ): void {
		if ( self::POST_TYPE === get_post_type( (int) $post_id ) ) {
			Services::plans()->ensure_plan_for_post( (int) $post_id );
		}
	}

	public static function on_deleted( $post_id, $post = null ): void {
		if ( $post instanceof \WP_Post && self::POST_TYPE !== $post->post_type ) {
			return;
		}
		if ( Services::plan_repo()->id_for_post( (int) $post_id ) > 0 || ( $post instanceof \WP_Post ) ) {
			Services::plans()->forget_post( (int) $post_id );
		}
	}
}
