<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Content\PostTypes;

defined( 'ABSPATH' ) || exit;

final class CoreList {

	public const TYPES = array( PostTypes::COURSE, PostTypes::LESSON, PostTypes::QUIZ, PostTypes::CERTIFICATE_TPL );

	private const FLASH = 'rooster_lms_core_list_';

	private const TTL = 300;

	public const VERBS = array( 'trashed', 'untrashed', 'deleted' );

	public function register(): void {
		add_action( 'trashed_post', array( self::class, 'trashed' ), 10, 1 );
		add_action( 'untrashed_post', array( self::class, 'untrashed' ), 10, 1 );
		add_action( 'deleted_post', array( self::class, 'deleted' ), 10, 2 );
	}

	public static function trashed( $post_id ): void {
		self::record( 'trashed', (int) $post_id, (string) get_post_type( (int) $post_id ) );
	}

	public static function untrashed( $post_id ): void {
		self::record( 'untrashed', (int) $post_id, (string) get_post_type( (int) $post_id ) );
	}

	public static function deleted( $post_id, $post = null ): void {
		self::record( 'deleted', (int) $post_id, $post instanceof \WP_Post ? $post->post_type : '' );
	}

	private static function record( string $verb, int $post_id, string $type ): void {
		$user = get_current_user_id();
		if ( $post_id <= 0 || $user <= 0 || ! in_array( $type, self::TYPES, true ) || ! is_admin() || ! in_array( (string) ( $GLOBALS['pagenow'] ?? '' ), array( 'post.php', 'edit.php' ), true ) ) {
			return;
		}
		$flash = get_transient( self::FLASH . $user );
		$flash = is_array( $flash ) ? $flash : array();
		if ( ! in_array( $post_id, (array) ( $flash[ $type ][ $verb ] ?? array() ), true ) ) {
			$flash[ $type ][ $verb ][] = $post_id;
		}
		set_transient( self::FLASH . $user, $flash, self::TTL );
	}

	public static function take( string $type ): array {
		$user  = get_current_user_id();
		$flash = $user > 0 ? get_transient( self::FLASH . $user ) : false;
		if ( ! is_array( $flash ) || ! isset( $flash[ $type ] ) || ! is_array( $flash[ $type ] ) ) {
			return array( '', array() );
		}
		$done = $flash[ $type ];
		unset( $flash[ $type ] );
		if ( array() === $flash ) {
			delete_transient( self::FLASH . $user );
		} else {
			set_transient( self::FLASH . $user, $flash, self::TTL );
		}
		foreach ( self::VERBS as $verb ) {
			$ids = array_values( array_filter( array_map( 'intval', (array) ( $done[ $verb ] ?? array() ) ) ) );
			if ( array() !== $ids ) {
				return array( $verb, $ids );
			}
		}
		return array( '', array() );
	}

	public static function is_list( $query, string $type ): bool {
		return $query instanceof \WP_Query && $query->is_main_query() && is_admin() && 'edit.php' === ( $GLOBALS['pagenow'] ?? '' )
			&& (string) ( $GLOBALS['typenow'] ?? '' ) === $type && '' === (string) ( $GLOBALS['plugin_page'] ?? '' );
	}

	public static function vars( \WP_Query $query, string $taxonomy = '' ): array {
		$tax  = '' !== $taxonomy ? get_taxonomy( $taxonomy ) : false;
		$var  = $tax instanceof \WP_Taxonomy && is_string( $tax->query_var ) ? $tax->query_var : '';
		$term = '' !== $var ? $query->get( $var ) : '';
		return array(
			'status' => is_string( $query->get( 'post_status' ) ) ? sanitize_key( $query->get( 'post_status' ) ) : '',
			'search' => is_string( $query->get( 's' ) ) ? mb_substr( trim( sanitize_text_field( $query->get( 's' ) ) ), 0, 100 ) : '',
			'author' => absint( $query->get( 'author' ) ),
			'term'   => is_string( $term ) ? sanitize_title( $term ) : '',
		);
	}
}
