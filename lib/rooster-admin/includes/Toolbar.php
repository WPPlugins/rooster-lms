<?php

namespace Rooster\Admin;

defined( 'ABSPATH' ) || exit;

final class Toolbar {

	public const ID = 'rooster';

	public const META = 'rooster_admin_toolbar';

	public const MIN = 2;

	private static $items = null;

	public static function add( $bar ): void {
		if ( ! $bar instanceof \WP_Admin_Bar ) {
			return;
		}
		$items = self::items();
		if ( count( $items ) < self::MIN ) {
			return;
		}
		$bar->add_node(
			array(
				'id'    => self::ID,
				'title' => '<span class="ab-icon dashicons dashicons-screenoptions" aria-hidden="true"></span><span class="ab-label">' . esc_html_x( 'Rooster', 'the toolbar node of the ecosystem', 'rooster-lms' ) . '</span>',
				'href'  => reset( $items )[1],
				'meta'  => array( 'title' => __( 'The Rooster products on this site', 'rooster-lms' ) ),
			)
		);
		foreach ( $items as $slug => [ $title, $href ] ) {
			$bar->add_node(
				array(
					'id'     => self::ID . '-' . $slug,
					'parent' => self::ID,
					'title'  => $title,
					'href'   => $href,
				)
			);
		}
	}

	public static function style(): void {
		if ( ! function_exists( 'is_admin_bar_showing' ) || ! is_admin_bar_showing() || count( self::items() ) < self::MIN ) {
			return;
		}
		wp_add_inline_style( 'admin-bar', '#wpadminbar #wp-admin-bar-' . self::ID . ' .ab-icon:before{top:2px}' );
	}

	public static function items(): array {
		if ( null !== self::$items ) {
			return self::$items;
		}
		$user  = get_current_user_id();
		$token = function_exists( 'wp_get_session_token' ) ? (string) wp_get_session_token() : '';
		if ( ! $user || '' === $token ) {
			return self::$items = self::read();
		}
		$key   = hash( 'sha256', $token . '|' . Library::VERSION );
		$saved = get_user_meta( $user, self::META, true );
		if ( is_array( $saved ) && hash_equals( $key, (string) ( $saved['session'] ?? '' ) ) && is_array( $saved['items'] ?? null ) ) {
			return self::$items = $saved['items'];
		}
		self::$items = self::read();
		update_user_meta( $user, self::META, array( 'session' => $key, 'items' => self::$items ) );
		return self::$items;
	}

	public static function forget(): void {
		self::$items = null;
		delete_metadata( 'user', 0, self::META, '', true );
	}

	private static function read(): array {
		$registry = Library::registry();
		if ( null === $registry ) {
			return array();
		}
		$items = array();
		foreach ( $registry->products() as $slug => $product ) {
			if ( ! $product['home']['enabled'] || ! current_user_can( $product['home']['capability'] ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the product's own capability (the catalogue is not read here).
				continue;
			}
			$items[ (string) $slug ] = array( (string) $product['name'], (string) $registry->home_url( $slug ) );
		}
		return $items;
	}

	public static function reset(): void {
		self::$items = null;
	}
}
