<?php

namespace RoosterLMS\Elementor;

defined( 'ABSPATH' ) || exit;

class MenuWalker extends \Walker_Nav_Menu {

	private string $prefix;

	private string $next_sub = '';

	private int $items = 0;

	public function __construct( string $prefix ) {
		$this->prefix = $prefix;
	}

	public function start_lvl( &$output, $depth = 0, $args = null ) {
		unset( $args );
		$id      = '' !== $this->next_sub ? $this->next_sub : $this->prefix . '-sub-' . $this->items;
		$output .= '<ul class="rooster-lms-menu__sub" id="' . esc_attr( $id ) . '" data-depth="' . esc_attr( (string) ( $depth + 1 ) ) . '">';
	}

	public function end_lvl( &$output, $depth = 0, $args = null ) {
		unset( $depth, $args );
		$output .= '</ul>';
	}

	public function start_el( &$output, $data_object, $depth = 0, $args = null, $current_object_id = 0 ) {
		unset( $current_object_id );
		$item = $data_object;
		if ( ! is_object( $item ) || ++$this->items > NavMenu::MAX_ITEMS ) {
			return;
		}
		$current = ! empty( $item->current );
		$classes = array( 'rooster-lms-menu__item' );
		if ( $current ) {
			$classes[] = 'is-current';
		}
		if ( ! empty( $item->current_item_ancestor ) || ! empty( $item->current_item_parent ) ) {
			$classes[] = 'is-current-ancestor';
		}
		if ( $this->has_children ) {
			$classes[] = 'has-children';
		}
		foreach ( (array) ( $item->classes ?? array() ) as $class ) {
			if ( is_string( $class ) && '' !== $class && ! str_starts_with( $class, 'menu-item' ) && ! str_starts_with( $class, 'current' ) && ! str_starts_with( $class, 'page' ) ) {
				$classes[] = sanitize_html_class( $class );
			}
		}
		$title = apply_filters( 'the_title', (string) ( $item->title ?? '' ), (int) ( $item->ID ?? 0 ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
		$title = apply_filters( 'nav_menu_item_title', $title, $item, $args, $depth ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
		$atts  = array(
			'href'         => ! empty( $item->url ) ? (string) $item->url : '',
			'target'       => ! empty( $item->target ) ? (string) $item->target : '',
			'rel'          => ! empty( $item->xfn ) ? (string) $item->xfn : '',
			'title'        => ! empty( $item->attr_title ) ? (string) $item->attr_title : '',
			'aria-current' => $current ? 'page' : '',
		);
		if ( '_blank' === $atts['target'] && ! str_contains( $atts['rel'], 'noopener' ) ) {
			$atts['rel'] = trim( $atts['rel'] . ' noopener' );
		}
		$atts = apply_filters( 'nav_menu_link_attributes', $atts, $item, $args, $depth ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
		$html = '';
		foreach ( is_array( $atts ) ? $atts : array() as $name => $value ) {
			if ( ! is_scalar( $value ) || '' === (string) $value || ! is_string( $name ) ) {
				continue;
			}
			$value = 'href' === $name ? esc_url( (string) $value ) : esc_attr( (string) $value );
			$html .= ' ' . esc_attr( $name ) . '="' . $value . '"';
		}
		$output .= '<li class="' . esc_attr( implode( ' ', array_unique( $classes ) ) ) . '" data-depth="' . esc_attr( (string) $depth ) . '">'
			. '<a class="rooster-lms-menu__link"' . $html . '>' . wp_kses_post( (string) $title ) . '</a>';
		if ( $this->has_children ) {
			$this->next_sub = $this->prefix . '-sub-' . $this->items;
			/* translators: %s: menu item title. */
			$label   = sprintf( __( 'Show the submenu of %s', 'rooster-lms' ), wp_strip_all_tags( (string) $title ) );
			$output .= '<button type="button" class="rooster-lms-menu__sub-toggle" aria-expanded="false" aria-controls="' . esc_attr( $this->next_sub ) . '">'
				. '<span class="rooster-lms-menu__caret" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html( $label ) . '</span></button>';
		}
	}

	public function end_el( &$output, $data_object, $depth = 0, $args = null ) {
		unset( $data_object, $depth, $args );
		if ( $this->items > NavMenu::MAX_ITEMS ) {
			return;
		}
		$output .= '</li>';
	}
}
