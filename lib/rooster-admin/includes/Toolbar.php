<?php

namespace Rooster\Admin;

defined( 'ABSPATH' ) || exit;

final class Toolbar {

	public const ID = 'rooster';

	public static function add( $bar ): void {
		$registry = Library::registry();
		if ( ! $bar instanceof \WP_Admin_Bar || null === $registry ) {
			return;
		}
		$items = array();
		foreach ( $registry->products() as $slug => $product ) {
			if ( ! $product['home']['enabled'] || ! current_user_can( $product['home']['capability'] ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the product's own capability (the catalogue is not read here).
				continue;
			}
			$items[ $slug ] = array( $product['name'], $registry->home_url( $slug ) );
		}
		if ( array() === $items ) {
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
}
