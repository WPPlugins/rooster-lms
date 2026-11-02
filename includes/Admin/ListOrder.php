<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Content\PostTypes;

defined( 'ABSPATH' ) || exit;

final class ListOrder {

	public const COLUMN = 'rooster_lms_order';

	private const HANDLE = 'rooster-lms-list-order';

	public static function post_types(): array {
		return array( PostTypes::COURSE, PostTypes::LESSON, PostTypes::QUIZ, PostTypes::CERTIFICATE_TPL );
	}

	public function register(): void {
		foreach ( self::post_types() as $type ) {
			add_filter( 'manage_' . $type . '_posts_columns', array( $this, 'columns' ), 999 );
			add_action( 'manage_' . $type . '_posts_custom_column', array( $this, 'column' ), 10, 2 );
			add_filter( 'manage_edit-' . $type . '_sortable_columns', array( $this, 'sortable' ) );
		}
		add_action( 'pre_get_posts', array( $this, 'default_order' ) );
		add_action( 'admin_menu', array( $this, 'remove_reorder_pages' ), 999 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ), 100 );
	}

	public function columns( $columns ) {
		if ( ! is_array( $columns ) ) {
			return $columns;
		}
		unset( $columns[ self::COLUMN ] );
		$columns[ self::COLUMN ] = '<span class="rooster-lms-order__head">' . esc_html_x( 'Order', 'sort position', 'rooster-lms' ) . '</span>';
		return $columns;
	}

	public function sortable( $columns ) {
		if ( is_array( $columns ) ) {
			$columns[ self::COLUMN ] = array( 'menu_order', false );
		}
		return $columns;
	}

	public function column( $column, $post_id ): void {
		if ( self::COLUMN !== $column ) {
			return;
		}
		$title = get_the_title( (int) $post_id );
		echo '<div class="rooster-lms-order" data-id="' . esc_attr( (string) (int) $post_id ) . '">'
			. '<span class="rooster-lms-order__handle" aria-hidden="true" title="' . esc_attr__( 'Drag to reorder', 'rooster-lms' ) . '"><span class="dashicons dashicons-move"></span></span>'
			/* translators: %s: post title. */
			. '<button type="button" class="rooster-lms-order__up" data-move="-1" aria-label="' . esc_attr( sprintf( __( 'Move "%s" up', 'rooster-lms' ), $title ) ) . '"><span class="dashicons dashicons-arrow-up-alt2" aria-hidden="true"></span></button>'
			/* translators: %s: post title. */
			. '<button type="button" class="rooster-lms-order__down" data-move="1" aria-label="' . esc_attr( sprintf( __( 'Move "%s" down', 'rooster-lms' ), $title ) ) . '"><span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span></button>'
			. '</div>';
	}

	public function remove_reorder_pages(): void {
		foreach ( self::post_types() as $type ) {
			remove_submenu_page( 'edit.php?post_type=' . $type, 'order-post-types-' . $type );
			remove_submenu_page( 'edit.php?post_type=' . PostTypes::COURSE, 'order-post-types-' . $type );
			remove_submenu_page( 'edit.php?post_type=' . $type, 'to-interface-' . $type );
			remove_submenu_page( 'edit.php?post_type=' . PostTypes::COURSE, 'to-interface-' . $type );
		}
	}

	public function default_order( $query ): void {
		if ( ! is_admin() || ! $query instanceof \WP_Query || ! $query->is_main_query() || ! self::is_list_screen() ) {
			return;
		}
		if ( '' === ( is_string( $query->get( 'orderby' ) ) ? $query->get( 'orderby' ) : 'x' ) ) {
			$query->set(
				'orderby',
				array(
					'menu_order' => 'ASC',
					'title'      => 'ASC',
				)
			);
		}
	}

	private static function is_list_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return null !== $screen && 'edit' === $screen->base && in_array( $screen->post_type, self::post_types(), true );
	}

	public static function can_reorder_view(): bool {
		global $wp_query;
		if ( ! $wp_query instanceof \WP_Query ) {
			return false;
		}
		$orderby = $wp_query->get( 'orderby' );
		$orderby = is_array( $orderby ) ? ( array( 'menu_order', 'title' ) === array_keys( $orderby ) ? 'menu_order' : 'x' ) : (string) $orderby;
		$status  = $wp_query->get( 'post_status' );
		return in_array( $orderby, array( '', 'menu_order', 'menu_order title' ), true )
			&& '' === (string) $wp_query->get( 's' )
			&& ( '' === $status || 'all' === $status || ( is_array( $status ) && array() === $status ) );
	}

	public function enqueue( $hook_suffix ): void {
		if ( 'edit.php' !== $hook_suffix || ! self::is_list_screen() ) {
			return;
		}
		wp_dequeue_script( 'cpto' );
		wp_dequeue_style( 'cpt-archive-dd' );
		$url = plugins_url( 'assets/admin/', ROOSTER_LMS_FILE );
		wp_enqueue_style( self::HANDLE, $url . 'list-order.css', array(), ROOSTER_LMS_VERSION . '.' . (int) @filemtime( ROOSTER_LMS_DIR . 'assets/admin/list-order.css' ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing file only loses the suffix.
		wp_enqueue_script( self::HANDLE, $url . 'list-order.js', array( 'jquery', 'jquery-ui-sortable' ), ROOSTER_LMS_VERSION . '.' . (int) @filemtime( ROOSTER_LMS_DIR . 'assets/admin/list-order.js' ), array( 'in_footer' => true ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing file only loses the suffix.
		$screen = get_current_screen();
		wp_localize_script(
			self::HANDLE,
			'roosterLmsListOrder',
			array(
				'restUrl'  => rest_url( 'rooster-lms/v1/admin/list-order' ),
				'nonce'    => wp_create_nonce( 'wp_rest' ),
				'postType' => null === $screen ? '' : $screen->post_type,
				'enabled'  => self::can_reorder_view(),
				'i18n'     => array(
					'saved'    => __( 'Order saved.', 'rooster-lms' ),
					'failed'   => __( 'The order could not be saved. Reload the page and try again.', 'rooster-lms' ),
					'disabled' => __( 'Sort the list by Order (no search, all statuses) to change the order.', 'rooster-lms' ),
				),
			)
		);
	}

	public static function apply( array $ids, array $orders ): int {
		global $wpdb;
		$sorted = $orders;
		sort( $sorted );
		if ( count( array_unique( $sorted ) ) !== count( $sorted ) ) {
			$start  = $sorted[0];
			$sorted = range( $start, $start + count( $ids ) - 1 );
		}
		$changed = 0;
		foreach ( $ids as $i => $id ) {
			if ( $orders[ $i ] === $sorted[ $i ] ) {
				continue;
			}
			$changed += (int) $wpdb->update( $wpdb->posts, array( 'menu_order' => $sorted[ $i ] ), array( 'ID' => $id ), array( '%d' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- core column, caches cleaned below.
			clean_post_cache( $id );
		}
		return $changed;
	}
}
