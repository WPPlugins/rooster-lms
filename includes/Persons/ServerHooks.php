<?php

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's and Polylang's own hooks.

namespace RoosterLMS\Persons;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\DbError;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class ServerHooks {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'deleted_user', array( Privacy::class, 'on_deleted_user' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( Privacy::class, 'exporters' ), 9 );
		add_filter( 'wp_privacy_personal_data_erasers', array( Privacy::class, 'erasers' ), 9 );
		add_action( 'admin_init', array( Privacy::class, 'policy_text' ) );
		add_action( 'delete_attachment', array( Impact::class, 'attachment_deleted' ) );
		add_filter( 'rooster_lms_unit_impact', array( Impact::class, 'unit_lines' ), 10, 4 );
		add_action( 'rooster_lms_org_deleting', array( Impact::class, 'org_deleting' ), 10, 2 );
		add_action( 'save_post_' . PersonsModule::POST_TYPE, array( TextPosts::class, 'on_save' ), 10, 2 );
		add_action( 'wpml_after_save_post', array( TextPosts::class, 'on_translation_saved' ), 20, 1 );
		add_action( 'pll_save_post', array( TextPosts::class, 'on_translation_saved' ), 20, 1 );
		add_action( 'deleted_post', array( TextPosts::class, 'on_deleted' ), 10, 2 );
		add_action( 'deleted_post', array( self::class, 'page_deleted' ), 10, 2 );
	}

	public static function page_deleted( $post_id, $post = null ): void {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 || ( $post instanceof \WP_Post && ( PersonsModule::POST_TYPE === $post->post_type || 'revision' === $post->post_type || 'attachment' === $post->post_type ) ) ) {
			return;
		}
		try {
			$changed = (int) Transaction::run(
				static function () use ( $post_id ): int {
				return Db::query( 'UPDATE %i SET page_id = NULL WHERE page_id = %d', Db::table( 'person_groups' ), $post_id );
				}
			);
		} catch ( DbError $e ) {
			unset( $e );
			return;
		}
		if ( $changed > 0 ) {
			Services::person_repo()->forget();
			Cache::bump();
		}
	}
}
