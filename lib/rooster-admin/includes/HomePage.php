<?php

namespace Rooster\Admin;

defined( 'ABSPATH' ) || exit;

final class HomePage {

	public const COLUMNS = 3;

	public const MIN = 18;

	public static function admin_menu(): void {
		$registry = Library::registry();
		if ( null === $registry ) {
			return;
		}
		foreach ( $registry->products() as $slug => $product ) {
			$home = $product['home'];
			if ( ! $home['enabled'] || ! current_user_can( $home['capability'] ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the product's own capability.
				continue;
			}
			$render = static function () use ( $slug ): void {
				self::render( $slug );
			};
			if ( '' === $home['parent'] ) {
				add_menu_page( $home['title'], self::menu_wordmark( $product ), $home['capability'], $home['slug'], $render, $home['menu_icon'], $home['position'] );
				add_submenu_page( $home['slug'], $home['title'], $home['menu_title'], $home['capability'], $home['slug'], $render );
			} else {
				$label = $home['menu_title'] === $product['name'] ? self::menu_wordmark( $product ) : $home['menu_title'];
				add_submenu_page( $home['parent'], $home['title'], $label, $home['capability'], $home['slug'], $render, $home['position'] );
			}
		}
	}

	public static function menu_wordmark( array $product ): string {
		$name = (string) $product['name'];
		if ( 1 !== preg_match( '/^Rooster [^\s]{2,}$/u', $name ) ) {
			return esc_html( $name );
		}
		return '<span class="rooster-admin-menuword is-' . esc_attr( (string) $product['slug'] ) . '">'
			. '<span class="rooster-admin-mw-rooster">' . esc_html( substr( $name, 0, 7 ) ) . '</span> '
			. '<span class="rooster-admin-mw-4">' . esc_html( substr( $name, 8 ) ) . '</span></span>';
	}

	public const ROOSTER_DARK  = 'linear-gradient(90deg,#75beff,#8fe03a 28%,#f3f1f1 50%,#d90b0e 64%,#d90b0e 72%,#ffde00)';
	public const ROOSTER_LIGHT = 'linear-gradient(90deg,#184fa6,#3a680c 28%,#212222 50%,#d90b0e 64%,#d90b0e 72%,#7a6a00)';

	public static function menu_id( array $product ): string {
		$parent = (string) $product['home']['parent'];
		if ( '' === $parent ) {
			return 'toplevel_page_' . $product['home']['slug'];
		}
		if ( 1 === preg_match( '/^edit\.php\?post_type=([a-z0-9_-]+)$/', $parent, $m ) ) {
			return 'menu-posts-' . $m[1];
		}
		if ( str_ends_with( $parent, '.php' ) || str_contains( $parent, '?' ) ) {
			return '';
		}
		return 'toplevel_page_' . $parent;
	}

	public static function custom_menu_order( $custom ): bool {
		$registry = Library::registry();
		if ( null === $registry ) {
			return (bool) $custom;
		}
		foreach ( $registry->products() as $product ) {
			if ( '' !== $product['home']['after'] && '' === $product['home']['parent'] ) {
				return true;
			}
		}
		return (bool) $custom;
	}

	public static function menu_order( $order ): array {
		$order    = is_array( $order ) ? array_values( $order ) : array();
		$registry = Library::registry();
		if ( null === $registry ) {
			return $order;
		}
		foreach ( $registry->products() as $product ) {
			$after = (string) $product['home']['after'];
			$slug  = (string) $product['home']['slug'];
			if ( '' === $after || '' !== $product['home']['parent'] || ! in_array( $slug, $order, true ) || ! in_array( $after, $order, true ) ) {
				continue;
			}
			$order = array_values( array_diff( $order, array( $slug ) ) );
			$at    = array_search( $after, $order, true );
			array_splice( $order, (int) $at + 1, 0, array( $slug ) );
		}
		return $order;
	}

	public static function enqueue_menu_css(): void {
		$css = self::menu_css();
		if ( '' === $css ) {
			return;
		}
		wp_register_style( 'rooster-admin-menu', false, array(), Library::VERSION );
		wp_enqueue_style( 'rooster-admin-menu' );
		wp_add_inline_style( 'rooster-admin-menu', wp_strip_all_tags( $css ) );
	}

	public static function menu_css(): string {
		$registry = Library::registry();
		if ( null === $registry ) {
			return '';
		}
		$css = '#adminmenu .rooster-admin-menuword{white-space:nowrap}#adminmenu li.menu-top > a .rooster-admin-menuword{font-weight:600}'
			. '#adminmenu .rooster-admin-mw-rooster{color:#8fe03a;background-image:' . self::ROOSTER_DARK . ';-webkit-background-clip:text;background-clip:text;-webkit-text-fill-color:transparent}'
			. 'body.admin-color-light #adminmenu .rooster-admin-mw-rooster{color:#3a680c;background-image:' . self::ROOSTER_LIGHT . '}'
			. '#adminmenu .rooster-admin-mw-4{color:#ffde00}body.admin-color-light #adminmenu .rooster-admin-mw-4{color:#7a6a00}';
		foreach ( $registry->products() as $product ) {
			if ( 1 !== preg_match( '/^#[0-9a-f]{6}$/i', (string) $product['colour'] ) ) {
				continue;
			}
			$mark  = '#adminmenu .rooster-admin-menuword.is-' . sanitize_html_class( (string) $product['slug'] ) . ' .rooster-admin-mw-4';
			$dark  = Colour::lift( $product['colour'] );
			$light = Colour::ink( $product['colour'] );
			$css  .= $mark . '{color:' . $dark . ';background-image:linear-gradient(90deg,' . Colour::mix( $dark, '#ffde00', 0.4 ) . ',' . $dark . ' 55%,' . Colour::tint( $dark, 0.4 ) . ');-webkit-background-clip:text;background-clip:text;-webkit-text-fill-color:transparent}'
				. 'body.admin-color-light ' . $mark . '{color:' . $light . ';background-image:linear-gradient(90deg,' . Colour::mix( $light, '#7a6a00', 0.4 ) . ',' . $light . ' 55%,' . Colour::tint( $light, 0.3 ) . ')}';
			$id   = self::menu_id( $product );
			if ( '' === $id ) {
				continue;
			}
			$css .= '#adminmenu #' . $id . ' div.wp-menu-image::before,#adminmenu #' . $id . ':hover div.wp-menu-image::before,#adminmenu #' . $id . '.wp-has-current-submenu div.wp-menu-image::before{color:' . $product['colour'] . '}';
		}
		return $css;
	}

	public static function render( string $slug ): void {
		$registry = Library::registry();
		if ( null === $registry || null === $registry->product( $slug ) ) {
			return;
		}
		Markup::out( self::html( $registry, $slug ) );
	}

	public static function default_layout( array $weights ): array {
		$cols = array_fill( 0, self::COLUMNS, array() );
		$load = array_fill( 0, self::COLUMNS, 0 );
		foreach ( $weights as $key => $weight ) {
			$col            = (int) array_search( min( $load ), $load, true );
			$cols[ $col ][] = $key;
			$load[ $col ]  += max( 1, $weight ) + 2;
		}
		return $cols;
	}

	public static function layout( $saved, array $weights ): array {
		if ( ! is_array( $saved ) || array() === $saved ) {
			return self::default_layout( $weights );
		}
		$cols = array_fill( 0, self::COLUMNS, array() );
		$load = array_fill( 0, self::COLUMNS, 0 );
		$seen = array();
		foreach ( array_values( array_slice( $saved, 0, self::COLUMNS ) ) as $i => $column ) {
			foreach ( is_array( $column ) ? $column : array() as $key ) {
				if ( is_string( $key ) && isset( $weights[ $key ] ) && ! isset( $seen[ $key ] ) ) {
					$cols[ $i ][] = $key;
					$load[ $i ]  += $weights[ $key ] + 2;
					$seen[ $key ] = true;
				}
			}
		}
		foreach ( $weights as $key => $weight ) {
			if ( ! isset( $seen[ $key ] ) ) {
				$col            = (int) array_search( min( $load ), $load, true );
				$cols[ $col ][] = $key;
				$load[ $col ]  += $weight + 2;
			}
		}
		return $cols;
	}

	public static function clean_layout( $value, array $known ): ?array {
		if ( ! is_array( $value ) || count( $value ) > self::COLUMNS ) {
			return null;
		}
		$seen = array();
		$out  = array();
		foreach ( array_values( $value ) as $column ) {
			if ( ! is_array( $column ) ) {
				return null;
			}
			$keys = array();
			foreach ( $column as $key ) {
				if ( ! is_string( $key ) || ! in_array( $key, $known, true ) || isset( $seen[ $key ] ) ) {
					return null;
				}
				$seen[ $key ] = true;
				$keys[]       = $key;
			}
			$out[] = $keys;
		}
		return array_pad( $out, self::COLUMNS, array() );
	}

	public static function html( Registry $registry, string $slug ): string {
		$product  = $registry->product( $slug );
		$visible  = Registry::listed( $registry->visible( $slug, Registry::HOME_KINDS ) );
		$selected = Personas::selected( get_current_user_id(), $product );
		return '<div class="wrap rooster-admin rooster-admin-home"><hr class="wp-header-end" />'
			. self::hero( $registry, $product, $visible ) . self::slot( $registry, $slug, 'after_hero' ) . self::slot( $registry, $slug, 'before_catalogue' )
			. self::catalogue( $registry, $product, $visible, $selected ) . self::slot( $registry, $slug, 'after_catalogue' )
			. self::status( $product )
			. Board::reset_dialog() . '</div>';
	}

	private static function slot( Registry $registry, string $slug, string $slot ): string {
		$html = '';
		foreach ( $registry->home_cards( $slug, $slot ) as $card ) {
			$out   = is_callable( $card ) ? call_user_func( $card ) : $card;
			$html .= is_string( $out ) ? $out : '';
		}
		return $html;
	}

	private static function hero( Registry $registry, array $product, array $visible ): string {
		$user = wp_get_current_user();
		$tags = array(
			'strong' => array(),
			'em'     => array(),
			'a'      => array( 'href' => array() ),
		);
		$html = '<section class="rooster-admin-hero" id="rooster-admin-homepage-hero" aria-labelledby="rooster-admin-hero-title"><div class="rooster-admin-hero__main">'
			. '<h1 class="rooster-admin-hero__title" id="rooster-admin-hero-title">' . esc_html( $product['name'] )
			. ( '' !== $product['strapline'] ? '<span class="rooster-admin-hero__tagline">' . esc_html( $product['strapline'] ) . '</span>' : '' ) . '</h1>'
			/* translators: %s: the user's display name. */
			. '<p class="rooster-admin-hero__welcome">' . sprintf( esc_html__( 'Welcome back %s :)', 'rooster-lms' ), '<strong>' . esc_html( $user->display_name ) . '</strong>' ) . '</p>';
		$intro = $product['intro'];
		/* translators: %s: the product's name. */
		$intro[] = sprintf( __( 'Press <strong>Ctrl+K</strong> on any %s screen to jump straight to a page, tab, card or setting. Every destination below says in one line what you can do there; pin the ones you use to the menu bar.', 'rooster-lms' ), $product['name'] );
		$html   .= '<div class="rooster-admin-hero__intro">';
		foreach ( $intro as $paragraph ) {
			$html .= '<p>' . wp_kses( $paragraph, $tags ) . '</p>';
		}
		$html .= '</div></div><section class="rooster-admin-hero__side" aria-label="' . esc_attr__( 'Quick links', 'rooster-lms' ) . '"><ul class="rooster-admin-shortlinks">';
		$html .= '<li><button type="button" class="rooster-admin-shortlinks__link" data-ra-palette="">' . Icons::ui( 'search', 22 ) . '<span><strong>' . esc_html__( 'Quick navigator', 'rooster-lms' ) . '</strong> <kbd>' . esc_html_x( 'Ctrl+K', 'keyboard shortcut', 'rooster-lms' ) . '</kbd></span>' . Icons::ui( 'chevron', 18 ) . '</button></li>';
		$first = null;
		foreach ( $visible as $entry ) {
			if ( Registry::PAGE === $entry['kind'] && $entry['available'] ) {
				$first = $entry;
				break;
			}
		}
		if ( null !== $first ) {
			/* translators: %s: the title of the product's first page. */
			$html .= '<li><a class="rooster-admin-shortlinks__link" href="' . esc_url( (string) $first['url'] ) . '">' . Icons::ui( 'grid', 22 ) . '<span>' . wp_kses( sprintf( __( 'Go to <strong>%s</strong>', 'rooster-lms' ), esc_html( (string) $first['title'] ) ), $tags ) . '</span>' . Icons::ui( 'chevron', 18 ) . '</a></li>';
		}
		if ( '' !== $product['links']['manual'] ) {
			$html .= '<li><a class="rooster-admin-shortlinks__link" href="' . esc_url( $product['links']['manual'] ) . '" target="_blank" rel="noopener noreferrer">' . Icons::ui( 'book', 22 ) . '<span>' . wp_kses( __( 'Read the <strong>manual</strong>', 'rooster-lms' ), $tags ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'rooster-lms' ) . '</span></span>' . Icons::ui( 'chevron', 18 ) . '</a></li>';
		}
		$html .= '</ul>';
		$ai    = Chrome::ai_chat_url( $product['slug'] );
		if ( '' !== $ai ) {
			$html .= '<a class="rooster-admin-hero__ai" href="' . esc_url( $ai ) . '"' . ( Chrome::is_external( $ai ) ? ' target="_blank" rel="noopener"' : '' ) . '>' . Icons::ui( 'sparkle', 16 ) . esc_html__( 'Ask AI', 'rooster-lms' ) . ( Chrome::is_external( $ai ) ? '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'rooster-lms' ) . '</span>' : '' ) . '</a>';
		}
		/* translators: %s: the product's name. */
		$label = sprintf( __( 'Search %s', 'rooster-lms' ), $product['name'] );
		$html .= '<form class="rooster-admin-hero__search" role="search" action="#"><label class="screen-reader-text" for="rooster-admin-homepage-search">' . esc_html( $label ) . '</label>'
			. '<input type="search" id="rooster-admin-homepage-search" autocomplete="off" data-ra-palette-input="" placeholder="' . esc_attr__( 'Search pages, cards and settings…', 'rooster-lms' ) . '" /></form>';
		return $html . '</section></section>';
	}

	private static function status( array $product ): string {
		$rows = Chrome::status_rows( $product );
		if ( array() === $rows ) {
			return '';
		}
		return '<section class="rooster-admin-card rooster-admin-home__status" id="rooster-admin-homepage-status" aria-labelledby="rooster-admin-homepage-status-title"><header class="rooster-admin-card__head"><h2 class="rooster-admin-card__title" id="rooster-admin-homepage-status-title">' . esc_html__( 'Status', 'rooster-lms' ) . '</h2></header><div class="rooster-admin-card__body">' . Chrome::status_list( $rows ) . '</div></section>';
	}

	private static function catalogue( Registry $registry, array $product, array $visible, array $selected ): string {
		$slug     = $product['slug'];
		$sections = $registry->by_section( $visible, $slug );
		$weights  = array_map( 'count', $sections );
		$layout   = self::layout( Prefs::get( get_current_user_id(), Prefs::LAYOUT, $slug ), $weights );
		$count    = count( $visible );
		/* translators: 1: number of functions, 2: number of pages. */
		$title = sprintf( _n( 'Full catalogue — %1$s function across %2$s pages', 'Full catalogue — %1$s functions across %2$s pages', $count, 'rooster-lms' ), number_format_i18n( $count ), number_format_i18n( $registry->page_count( $visible ) ) );
		/* translators: %s: the product's name. */
		$lead = sprintf( __( 'Every page, card and setting of %s you may open, with what you can do there. Press Ctrl+K to search them, drag a block by its handle to move it, or pin any item to the menu bar.', 'rooster-lms' ), $product['name'] );
		$html = '<section class="rooster-admin-catalogue" id="rooster-admin-homepage-catalogue" aria-labelledby="rooster-admin-catalogue-title"><div class="rooster-admin-summary" id="rooster-admin-homepage-summary">'
			. '<span class="rooster-admin-summary__icon" aria-hidden="true">i</span><div class="rooster-admin-summary__text">'
			. '<h2 id="rooster-admin-catalogue-title">' . esc_html( $title ) . '</h2><p>' . esc_html( $lead ) . '</p>'
			. '<p class="rooster-admin-summary__filter" data-ra-filter-note=""' . ( array() === $selected ? ' hidden' : '' ) . '>' . esc_html__( 'Showing the functions of the roles chosen under "For:" in the menu bar.', 'rooster-lms' ) . '</p>'
			. '</div><button type="button" class="rooster-admin-summary__reset is-tip-end" data-ra-reset="" aria-label="' . esc_attr__( 'Reset layout', 'rooster-lms' ) . '" data-ra-tip="' . esc_attr__( 'Reset the layout: every block back to its own place and width, as the product arranged them.', 'rooster-lms' ) . '">' . Icons::ui( 'reset', 20 ) . '</button></div>';
		$columns = array();
		foreach ( $layout as $column ) {
			$units = array();
			foreach ( $column as $key ) {
				$units[] = Board::unit( self::block( $registry, $product, $key, $sections[ $key ], $selected ) );
			}
			$columns[] = $units;
		}
		$band   = array(
			'key'         => 'catalogue',
			'title'       => '',
			'description' => '',
			'cols'        => self::COLUMNS,
			'ratio'       => '',
			'rows'        => false,
			'fixed'       => false,
			'full'        => false,
			'min'         => self::MIN,
			'cards'       => array_merge( array(), ...$columns ),
			'columns'     => $columns,
		);
		$html .= Board::html(
			'home',
			array( $band ),
			array(
				'store' => 'layout',
				'reset' => false,
			)
		) . self::rest( $product, Personas::sections( $product, $sections, $selected )['folded'], $sections );
		return $html . '<p class="rooster-admin-home__none" data-ra-none=""' . ( self::any_match( $product, $visible, $selected ) ? ' hidden' : '' ) . '>' . esc_html__( 'Nothing here for the chosen roles. Choose "Everything" under "For:" in the menu bar.', 'rooster-lms' ) . '</p></section>';
	}

	private static function rest( array $product, array $folded, array $sections ): string {
		if ( array() === $folded ) {
			return '';
		}
		$count = 0;
		$body  = '';
		foreach ( $folded as $key ) {
			$def   = $product['sections'][ $key ];
			$body .= '<section class="rooster-admin-home__restsec ' . esc_attr( Chrome::sec_class( $product['slug'], $key ) ) . '"><h3>' . Icons::svg( $def['icon'], 16 ) . esc_html( $def['label'] ) . '</h3><ul>';
			foreach ( $sections[ $key ] as $entry ) {
				++$count;
				$body .= '<li><a href="' . esc_url( (string) $entry['url'] ) . '">' . Icons::entry( $entry, $product, 16 ) . esc_html( (string) $entry['title'] ) . '</a>' . Chrome::badge( $entry )
					. ( '' !== (string) $entry['description'] ? '<span class="rooster-admin-home__restdesc">' . esc_html( (string) $entry['description'] ) . '</span>' : '' ) . '</li>';
			}
			$body .= '</ul></section>';
		}
		/* translators: %s: number of functions. */
		$summary = sprintf( _n( 'Everything else — %s function for other roles', 'Everything else — %s functions for other roles', $count, 'rooster-lms' ), number_format_i18n( $count ) );
		return '<details class="rooster-admin-home__rest"><summary>' . esc_html( $summary ) . '</summary><div class="rooster-admin-home__restgrid">' . $body . '</div></details>';
	}

	private static function any_match( array $product, array $visible, array $selected ): bool {
		foreach ( $visible as $entry ) {
			if ( Personas::matches( $product, (array) $entry['audiences'], $selected ) ) {
				return true;
			}
		}
		return array() === $visible;
	}

	private static function block( Registry $registry, array $product, string $key, array $entries, array $selected ): string {
		$def   = $product['sections'][ $key ];
		$shown = 0;
		$items = '';
		if ( array() !== $def['groups'] ) {
			foreach ( $registry->by_group( $product['slug'], $key, $entries ) as $group => $members ) {
				if ( array() === $members ) {
					continue;
				}
				$any = false;
				foreach ( $members as $entry ) {
					$match  = Personas::matches( $product, (array) $entry['audiences'], $selected );
					$any    = $any || $match;
					$shown += $match ? 1 : 0;
				}
				$items .= '<p class="rooster-admin-block__group" data-ra-group="' . esc_attr( $group ) . '"' . ( $any ? '' : ' hidden' ) . '>' . esc_html( $def['groups'][ $group ] ?? $group ) . '</p><ul class="rooster-admin-block__list">' . self::items( $registry, $product, $members, $selected ) . '</ul>';
			}
		} else {
			foreach ( $entries as $entry ) {
				$shown += Personas::matches( $product, (array) $entry['audiences'], $selected ) ? 1 : 0;
			}
			$items = '<ul class="rooster-admin-block__list">' . self::items( $registry, $product, $entries, $selected ) . '</ul>';
		}
		$id = 'rooster-admin-home-' . $key;
		return '<section class="rooster-admin-card rooster-admin-block ' . esc_attr( Chrome::sec_class( $product['slug'], $key ) ) . '" id="' . esc_attr( $id ) . '" data-ra-key="' . esc_attr( $key ) . '" data-section="' . esc_attr( $key ) . '" aria-labelledby="' . esc_attr( $id ) . '-title"' . ( 0 === $shown ? ' hidden' : '' ) . '>'
			. '<header class="rooster-admin-card__head">' . Icons::svg( $def['icon'], 20, 'rooster-admin-card__icon' ) . '<h3 class="rooster-admin-card__title" id="' . esc_attr( $id ) . '-title">' . esc_html( $def['label'] ) . '</h3><span class="rooster-admin-block__count" data-ra-count="">' . esc_html( number_format_i18n( $shown ) ) . '</span></header>'
			. '<div class="rooster-admin-block__body">' . $items . '</div></section>';
	}

	public static function items( Registry $registry, array $product, array $entries, array $selected ): string {
		$html = '';
		foreach ( $registry->tree( $entries ) as $node ) {
			$html .= self::node( $product, $node, $selected );
		}
		return $html;
	}

	private static function node( array $product, array $node, array $selected ): string {
		$sub = '';
		foreach ( $node['children'] as $child ) {
			$sub .= self::node( $product, $child, $selected );
		}
		return self::item( $product, $node['entry'], $selected, '' !== $sub ? '<ul class="rooster-admin-block__sub">' . $sub . '</ul>' : '', $node['foreign'] );
	}

	public static function item( array $product, array $entry, array $selected, string $sub = '', bool $foreign = false ): string {
		$html = '<li class="rooster-admin-block__item' . ( $foreign ? ' is-foreign' : '' ) . '" data-id="' . esc_attr( (string) $entry['id'] ) . '"' . ( $foreign ? '' : Chrome::audience_attrs( $product, $entry, $selected ) ) . '><div class="rooster-admin-block__row">'
			. Icons::entry( $entry, $product, 18 ) . '<a class="rooster-admin-block__link" href="' . esc_url( (string) $entry['url'] ) . '">' . esc_html( (string) $entry['title'] ) . '</a>' . Chrome::badge( $entry ) . ( $foreign ? '' : Chrome::pin_button( $entry ) ) . '</div>';
		if ( ! $foreign && '' !== (string) $entry['description'] ) {
			$html .= '<p class="rooster-admin-block__desc">' . esc_html( (string) $entry['description'] ) . '</p>';
		}
		return $html . $sub . '</li>';
	}
}
