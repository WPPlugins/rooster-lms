<?php

namespace Rooster\Admin;

defined( 'ABSPATH' ) || exit;

final class Chrome {

	public const LIST_MAX = 6;

	public const MAX_COLS = 5;

	public const MAX_PINS = 32;

	public static function print(): void {
		$registry = Library::registry();
		if ( null === $registry ) {
			return;
		}
		$product = $registry->current_product();
		if ( '' === $product ) {
			return;
		}
		Markup::out( self::html( $registry, $product ) );
	}

	public static function html( Registry $registry, string $slug ): string {
		$product  = $registry->product( $slug );
		if ( null === $product ) {
			return '';
		}
		$visible  = $registry->visible( $slug );
		$selected = Personas::selected( get_current_user_id(), $product );
		return self::topbar( $registry, $product ) . '<div class="rooster-admin-stickytop rooster-admin" id="rooster-admin-chrome">' . self::menubar( $registry, $product, $visible, $selected ) . self::pins( $registry, $product, $visible ) . '</div>';
	}

	private static function text( string $escaped ): string {
		return '<span class="rooster-admin-pill__text">' . $escaped . '</span>';
	}

	public static function brandmark( array $product ): string {
		$light = (string) ( $product['wordmark']['light'] ?? '' );
		if ( '' !== $light ) {
			$dark = (string) ( $product['wordmark']['dark'] ?? '' );
			return '<span class="rooster-admin-lockup"><img class="rooster-admin-lockup__img" src="' . esc_url( $light ) . '" alt="" />'
				. ( '' !== $dark ? '<img class="rooster-admin-lockup__img is-dark" src="' . esc_url( $dark ) . '" alt="" loading="lazy" />' : '' )
				. '<span class="screen-reader-text">' . esc_html( (string) $product['name'] ) . '</span></span>';
		}
		$style = (array) ( $product['word'] ?? array() );
		$extra = ( 'outline' === (string) ( $style['style'] ?? '' ) ? ' is-outline' : '' ) . ( array() !== (array) ( $style['gradient'] ?? array() ) ? ' is-gradient' : '' );
		$html  = '<img src="' . esc_url( (string) $product['logo'] ) . '" alt="" width="78" height="40" /><span class="rooster-admin-brandmark">';
		foreach ( (array) $product['words'] as $i => $word ) {
			$html .= ( $i > 0 ? ' ' : '' ) . '<span class="rooster-admin-brandmark__word' . ( $i > 0 ? ' is-product' . $extra : '' ) . '">' . esc_html( (string) $word ) . '</span>';
		}
		return $html . '</span>';
	}

	public static function theme_button(): string {
		$theme  = Prefs::theme( get_current_user_id() );
		$labels = self::theme_labels();
		return '<li class="rooster-admin-topbar__item"><button type="button" class="rooster-admin-iconlink is-theme" data-ra-theme="' . esc_attr( $theme ) . '" aria-label="' . esc_attr( $labels[ $theme ] ) . '" data-ra-tip="' . esc_attr( $labels[ $theme ] ) . '">' . Icons::ui( 'theme-' . $theme ) . '</button></li>';
	}

	public static function theme_labels(): array {
		return array(
			'light' => __( 'Theme: light. Switch to dark', 'rooster-lms' ),
			'dark'  => __( 'Theme: dark. Switch to the device’s', 'rooster-lms' ),
			'auto'  => __( 'Theme: the device’s. Switch to light', 'rooster-lms' ),
		);
	}

	private static function tools( string $product ): string {
		$html = apply_filters( 'rooster/admin/menubar_tools', '', $product );
		return is_string( $html ) ? $html : '';
	}

	public static function sec_class( string $product, string $section ): string {
		return 'rooster-admin-sec-' . sanitize_html_class( $product ) . '--' . sanitize_html_class( $section );
	}

	public static function is_external( string $url ): bool {
		return ! str_starts_with( $url, admin_url() );
	}

	public static function ai_chat_url( string $product, string $section = '' ): string {
		$url = apply_filters( 'rooster/admin/ai_chat_url', '', $product, $section );
		return is_string( $url ) ? esc_url_raw( $url ) : '';
	}

	public static function status_rows( array $product ): array {
		$rows = array();
		if ( '' !== $product['version'] ) {
			$rows['core'] = array(
				'name'   => $product['name'],
				'state'  => 'on',
				/* translators: 1: version number, 2: the tier label ("Free", "Pro", "Hub edition"). */
				'detail' => '' !== $product['tier']['label'] ? sprintf( __( 'v%1$s · %2$s', 'rooster-lms' ), $product['version'], $product['tier']['label'] ) : sprintf( /* translators: %s: version number. */ __( 'v%s', 'rooster-lms' ), $product['version'] ),
			);
		}
		$filtered = apply_filters( 'rooster/admin/status_rows', $rows, $product['slug'] );
		$out      = array();
		foreach ( is_array( $filtered ) ? $filtered : $rows as $id => $row ) {
			if ( ! is_string( $id ) || ! is_array( $row ) || ! is_string( $row['name'] ?? null ) || '' === $row['name'] ) {
				continue;
			}
			$out[] = array(
				'id'     => sanitize_key( $id ),
				'name'   => $row['name'],
				'state'  => in_array( $row['state'] ?? '', array( 'on', 'hold', 'off', 'error' ), true ) ? (string) $row['state'] : 'off',
				'detail' => is_string( $row['detail'] ?? null ) ? $row['detail'] : '',
				'url'    => is_string( $row['url'] ?? null ) ? esc_url_raw( $row['url'] ) : '',
				'fix'    => is_string( $row['fix'] ?? null ) && '' !== $row['fix'] ? $row['fix'] : __( 'Fix', 'rooster-lms' ),
			);
		}
		return $out;
	}

	private static function topbar( Registry $registry, array $product ): string {
		$links = $product['links'];
		$home  = $registry->home_url( $product['slug'] );
		$html  = '<header class="rooster-admin-topbar rooster-admin">';
		$html .= '<a class="rooster-admin-topbar__brand" href="' . esc_url( $home ) . '">' . self::brandmark( $product ) . '</a>';
		$html .= '<ul class="rooster-admin-topbar__info">';
		$html .= self::site_pill( $product );
		$services = self::services( $product['slug'] );
		$link     = static function ( string $key, string $icon, string $label ) use ( $links ): string {
			/* translators: %s: the link's name (Manual, Help…). */
			return '' === $links[ $key ] ? '' : '<li class="rooster-admin-topbar__item"><a class="rooster-admin-iconlink is-' . esc_attr( $key ) . '" href="' . esc_url( $links[ $key ] ) . '" target="_blank" rel="noopener noreferrer" aria-label="' . esc_attr( sprintf( __( '%s (opens in a new tab)', 'rooster-lms' ), $label ) ) . '" data-ra-tip="' . esc_attr( $label ) . '">' . Icons::ui( $icon ) . '</a></li>';
		};
		$items    = array(
			'survey'   => $services['survey'] ?? '',
			'feedback' => $services['feedback'] ?? ( Feedback::applies( $product ) ? Feedback::button() : $link( 'feedback', 'bulb', __( 'Send feedback or an idea', 'rooster-lms' ) ) ),
			'chat'     => $services['chat'] ?? $link( 'chat', 'chat', self::chat_label( $links['chat'] ) ),
			'manual'   => $link( 'manual', 'book', __( 'Read the manual', 'rooster-lms' ) ),
			'welcome'  => $services['welcome'] ?? ( Welcome::applies( $product ) ? Welcome::button() : '' ),
			'help'     => $link( 'help', 'help', __( 'Help and support', 'rooster-lms' ) ),
			'guidance' => Guidance::button(),
			'theme'    => self::theme_button(),
		);
		$items    = array_filter( $items, static fn( string $item ): bool => '' !== $item );
		$items = apply_filters( 'rooster/admin/topbar_items', $items, $product['slug'] );
		foreach ( is_array( $items ) ? $items : array() as $key => $item ) {
			if ( ! is_string( $item ) || '' === $item ) {
				continue;
			}
			if ( ! str_contains( $item, 'rooster-admin-iconlink' ) ) {
				_doing_it_wrong(
					'rooster/admin/topbar_items',
					sprintf(
						/* translators: 1: the item's key, 2: the product slug. */
						esc_html__( 'The brand bar takes icon controls only (an li.rooster-admin-topbar__item around a .rooster-admin-iconlink); the item "%1$s" of %2$s is not one and was dropped. A product\'s state belongs in a status row (rooster/admin/status_rows).', 'rooster-lms' ),
						esc_html( (string) $key ),
						esc_html( $product['slug'] )
					),
					'0.13.2'
				);
				continue;
			}
			$html .= $item;
		}
		if ( '' !== $product['tier']['label'] ) {
			$html .= '<li class="rooster-admin-topbar__item rooster-admin-tierpill' . ( $product['tier']['on'] ? ' is-on' : '' ) . '" data-ra-popover="">'
				. '<button type="button" class="rooster-admin-tierpill__pill" aria-expanded="false" aria-controls="rooster-admin-tier-panel" popovertarget="rooster-admin-tier-panel"><span class="rooster-admin-tierpill__dot" aria-hidden="true"></span>' . esc_html( $product['tier']['label'] ) . '</button>'
				. self::tier_panel( $product ) . '</li>';
		}
		/* translators: %s: version number. */
		$version = '' !== $product['version'] ? sprintf( _x( 'v%s', 'product version in the brand bar', 'rooster-lms' ), $product['version'] ) : '';
		if ( '' !== $links['product'] ) {
			$html .= '<li class="rooster-admin-topbar__item"><a class="rooster-admin-product" href="' . esc_url( $links['product'] ) . '" target="_blank" rel="noopener"' . ( '' !== $version ? ' data-ra-tip="' . esc_attr( $product['name'] . ' ' . $version ) . '"' : '' ) . '>' . esc_html( $product['name'] ) . Icons::ui( 'external', 15 ) . '<span class="screen-reader-text"> ' . ( '' !== $version ? esc_html( $version ) . ' ' : '' ) . esc_html__( '(opens in a new tab)', 'rooster-lms' ) . '</span></a></li>';
		} elseif ( '' !== $version ) {
			$html .= '<li class="rooster-admin-topbar__item"><span class="rooster-admin-version">' . esc_html( $version ) . '</span></li>';
		}
		$html .= self::ecosystem( $registry, $product['slug'] );
		return $html . '</ul></header>';
	}

	public static function chat_label( string $url ): string {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		foreach ( array( 'viber' => 'Viber', 'telegram' => 'Telegram', 't.me' => 'Telegram', 'discord' => 'Discord', 'slack' => 'Slack', 'whatsapp' => 'WhatsApp' ) as $needle => $name ) {
			if ( str_contains( $host, $needle ) ) {
				/* translators: %s: the chat service (Viber, Telegram…). */
				return sprintf( __( 'Talk to us on %s', 'rooster-lms' ), $name );
			}
		}
		return __( 'Talk to us', 'rooster-lms' );
	}

	public static function services( string $product ): array {
		$raw = apply_filters( 'rooster/admin/services', array(), $product );
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $key => $item ) {
			if ( ! is_string( $item ) || '' === $item ) {
				continue;
			}
			if ( ! str_contains( $item, 'rooster-admin-iconlink' ) ) {
				_doing_it_wrong(
					'rooster/admin/services',
					sprintf(
						/* translators: 1: the service's key, 2: the product slug. */
						esc_html__( 'A service is an icon control (an li.rooster-admin-topbar__item around a .rooster-admin-iconlink); the service "%1$s" offered to %2$s is not one and was dropped.', 'rooster-lms' ),
						esc_html( (string) $key ),
						esc_html( $product )
					),
					'0.20.0'
				);
				continue;
			}
			$out[ (string) $key ] = $item;
		}
		return $out;
	}

	public static function dialogs(): void {
		$registry = Library::registry();
		if ( null === $registry || '' === $registry->current_product() ) {
			return;
		}
		Markup::out( self::dialogs_html( $registry, $registry->current_product() ) );
	}

	public static function dialogs_html( Registry $registry, string $slug ): string {
		$product = $registry->product( $slug );
		if ( null === $product ) {
			return '';
		}
		$html = Ui::toast_region() . ( Feedback::applies( $product ) ? Feedback::dialog( $product ) : '' );
		if ( ! isset( self::services( $slug )['welcome'] ) && Welcome::applies( $product ) ) {
			$user     = get_current_user_id();
			$autoopen = $user > 0 && ! Welcome::offered( $user, $slug );
			if ( $autoopen ) {
				Welcome::offer( $user, $slug );
			}
			$html .= Welcome::dialog( $registry, $product, $autoopen );
		}
		return $html;
	}

	private static function ecosystem( Registry $registry, string $current ): string {
		$items = '';
		foreach ( $registry->products() as $slug => $other ) {
			if ( $slug === $current || ! $other['home']['enabled'] || ! $registry->any_visible( $slug ) || ! current_user_can( $other['home']['capability'] ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the product's own capability.
				continue;
			}
			$short  = (string) preg_replace( '/^Rooster\s+/u', '', (string) $other['name'] );
			$items .= '<a class="rooster-admin-eco__link rooster-admin-product-' . esc_attr( $slug ) . '" href="' . esc_url( $registry->home_url( $slug ) ) . '"><span class="rooster-admin-eco__dot" aria-hidden="true"></span>' . esc_html( '' !== $short ? $short : (string) $other['name'] ) . '</a>';
		}
		if ( '' === $items ) {
			return '';
		}
		return '<li class="rooster-admin-topbar__item rooster-admin-eco" aria-label="' . esc_attr__( 'Other Rooster products on this site', 'rooster-lms' ) . '">' . $items . '</li>';
	}

	private static function tier_panel( array $product ): string {
		$html = '<div class="rooster-admin-tierpill__panel" id="rooster-admin-tier-panel" popover="auto">';
		if ( '' !== $product['tier']['detail'] ) {
			$html .= '<p class="rooster-admin-tierpill__detail">' . esc_html( $product['tier']['detail'] ) . '</p>';
		}
		$html .= self::status_list( self::status_rows( $product ) );
		if ( '' !== $product['tier']['action']['url'] && '' !== $product['tier']['action']['label'] ) {
			$url   = $product['tier']['action']['url'];
			$html .= '<a class="rooster-admin-tierpill__action" href="' . esc_url( $url ) . '"' . ( self::is_external( $url ) ? ' target="_blank" rel="noopener"' : '' ) . '>' . esc_html( $product['tier']['action']['label'] ) . ( self::is_external( $url ) ? '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'rooster-lms' ) . '</span>' : '' ) . '</a>';
		}
		return $html . '</div>';
	}

	private static function site_pill( array $product ): string {
		$kind  = apply_filters( 'rooster/admin/site_kind', array(), $product['slug'] );
		$label = is_array( $kind ) ? trim( (string) ( $kind['label'] ?? '' ) ) : '';
		if ( '' === $label || strlen( $label ) > 40 ) {
			return '<li class="rooster-admin-topbar__item"><a class="rooster-admin-site-pill" href="' . esc_url( home_url( '/' ) ) . '" target="_blank" rel="noopener" data-ra-tip="' . esc_attr__( 'View the site in a new tab', 'rooster-lms' ) . '"><span class="rooster-admin-site-pill__dot" aria-hidden="true"></span>' . esc_html__( 'Site', 'rooster-lms' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'rooster-lms' ) . '</span></a></li>';
		}
		$title       = trim( (string) ( $kind['title'] ?? '' ) );
		$description = trim( (string) ( $kind['description'] ?? '' ) );
		$source      = (string) ( $kind['source'] ?? '' );
		$url         = (string) ( $kind['url'] ?? '' );
		$change      = trim( (string) ( $kind['change'] ?? '' ) );
		$key         = sanitize_html_class( (string) ( $kind['key'] ?? '' ) );
		$sentence    = 'detected' === $source ? __( 'Detected automatically.', 'rooster-lms' ) : ( 'set' === $source ? __( 'You set this yourself.', 'rooster-lms' ) : '' );
		$panel       = '<div class="rooster-admin-tierpill__panel rooster-admin-sitekind__panel" id="rooster-admin-site-panel" popover="auto">'
			. '<p class="rooster-admin-sitekind__title">' . esc_html( '' !== $title ? $title : $label ) . '</p>'
			. ( '' !== $description || '' !== $sentence ? '<p class="rooster-admin-tierpill__detail">' . esc_html( trim( $description . ' ' . $sentence ) ) . '</p>' : '' )
			. '<a class="rooster-admin-tierpill__action" href="' . esc_url( home_url( '/' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'View the site', 'rooster-lms' ) . Icons::ui( 'external', 13 ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'rooster-lms' ) . '</span></a>'
			. ( '' !== $url ? '<a class="rooster-admin-tierpill__action" href="' . esc_url( $url ) . '"' . ( self::is_external( $url ) ? ' target="_blank" rel="noopener"' : '' ) . '>' . esc_html( '' !== $change ? $change : __( 'Change', 'rooster-lms' ) ) . ( self::is_external( $url ) ? '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'rooster-lms' ) . '</span>' : '' ) . '</a>' : '' )
			. '</div>';
		return '<li class="rooster-admin-topbar__item rooster-admin-sitekind' . ( '' !== $key ? ' is-' . $key : '' ) . '" data-ra-popover="">'
			. '<button type="button" class="rooster-admin-site-pill is-kind" aria-expanded="false" aria-controls="rooster-admin-site-panel" popovertarget="rooster-admin-site-panel"><span class="rooster-admin-site-pill__dot" aria-hidden="true"></span>' . esc_html( $label ) . '</button>'
			. $panel . '</li>';
	}

	public static function status_list( array $rows ): string {
		if ( array() === $rows ) {
			return '';
		}
		$html = '<dl class="rooster-admin-status">';
		foreach ( $rows as $row ) {
			$html .= '<div class="rooster-admin-status__row is-' . esc_attr( $row['state'] ) . '" data-ra-status="' . esc_attr( $row['id'] ) . '"><dt>' . esc_html( $row['name'] ) . '</dt><dd><span class="rooster-admin-status__dot" aria-hidden="true"></span><span class="rooster-admin-status__text">' . esc_html( $row['detail'] ) . '</span>';
			if ( 'on' !== $row['state'] && '' !== $row['url'] ) {
				/* translators: 1: the action, e.g. "Fix" or "Activate", 2: the row's name. */
				$label = sprintf( __( '%1$s: %2$s', 'rooster-lms' ), $row['fix'], $row['name'] );
				$html .= ' <a class="rooster-admin-status__fix" href="' . esc_url( $row['url'] ) . '" aria-label="' . esc_attr( $label ) . '">' . esc_html( $row['fix'] ) . ' <span aria-hidden="true">→</span></a>';
			}
			$html .= '</dd></div>';
		}
		return $html . '</dl>';
	}

	private static function menubar( Registry $registry, array $product, array $visible, array $selected ): string {
		$slug    = $product['slug'];
		$menu    = Registry::listed( $registry->visible( $slug, Registry::MENU_KINDS ) );
		$here    = $registry->menu_current( $menu, $visible );
		$section = $registry->current_section( $slug, $visible );
		$on_home = Registry::current_page() === $product['home']['slug'];
		$html    = '<nav class="rooster-admin-menubar" aria-label="' . esc_attr( $product['name'] ) . '"><div class="rooster-admin-menubar__pills">';
		if ( $product['home']['enabled'] && $registry->any_visible( $slug ) ) {
			$html .= '<a class="rooster-admin-pill is-home' . ( $on_home ? ' is-active' : '' ) . '" href="' . esc_url( $registry->home_url( $slug ) ) . '"' . ( $on_home ? ' aria-current="page"' : '' ) . '>' . Icons::ui( 'home', 16 ) . self::text( esc_html__( 'Home', 'rooster-lms' ) ) . '</a>';
		}
		$by   = $registry->by_section( $menu, $slug );
		$lens = Personas::sections( $product, $by, $selected, $section );
		foreach ( $lens['core'] as $key ) {
			$def     = $product['sections'][ $key ];
			$entries = $by[ $key ];
			$active  = $key === $section;
			$shown_for = $active && array() === array_filter( $entries, static fn( array $e ): bool => Personas::matches( $product, (array) $e['audiences'], $selected ) ) ? array() : $selected;
			$id        = 'rooster-admin-menu-' . $key;
			$foot      = $product['home']['enabled'] ? '<a class="rooster-admin-dropdown__foot" href="' . esc_url( $registry->home_url( $slug ) . '#rooster-admin-home-' . $key ) . '">' . esc_html__( 'All of this section on Home', 'rooster-lms' ) . Icons::ui( 'chevron', 14 ) . '</a>' : '';
			$html     .= '<div class="rooster-admin-pillgroup ' . esc_attr( self::sec_class( $slug, $key ) ) . '" data-ra-popover="hover">'
				. '<button type="button" class="rooster-admin-pill' . ( $active ? ' is-active' : '' ) . '" aria-expanded="false" aria-controls="' . esc_attr( $id ) . '" popovertarget="' . esc_attr( $id ) . '"' . ( $active ? ' aria-current="true"' : '' ) . '>' . Icons::svg( $def['icon'], 16 ) . self::text( esc_html( $def['short'] ) ) . Icons::ui( 'caret', 12 ) . '</button>';
			if ( array() !== $def['groups'] ) {
				$html .= self::grouped_panel( $registry, $product, $key, $entries, $shown_for, $here, $foot );
			} else {
				$html .= '<div class="rooster-admin-dropdown" id="' . esc_attr( $id ) . '" popover="auto"><p class="rooster-admin-dropdown__head">' . esc_html( $def['label'] ) . '</p><ul class="rooster-admin-dropdown__list">'
					. self::list( $registry, $product, $entries, $shown_for, $here, $id ) . '</ul>' . $foot . '</div>';
			}
			$html .= '</div>';
		}
		$html .= self::folded( $product, $lens['folded'], $by, $here );
		$html .= '</div><div class="rooster-admin-menubar__tools">' . self::lens( $product, $visible, $selected ) . self::tools( $slug );
		$ai    = self::ai_chat_url( $slug, $section );
		if ( '' !== $ai ) {
			$html .= '<a class="rooster-admin-pill is-icon is-ai" href="' . esc_url( $ai ) . '"' . ( self::is_external( $ai ) ? ' target="_blank" rel="noopener"' : '' ) . ' aria-label="' . ( self::is_external( $ai ) ? esc_attr__( 'Ask AI (opens in a new tab)', 'rooster-lms' ) : esc_attr__( 'Ask AI', 'rooster-lms' ) ) . '" data-ra-tip="' . esc_attr__( 'Ask AI', 'rooster-lms' ) . '">' . Icons::ui( 'sparkle', 16 ) . self::text( esc_html__( 'Ask AI', 'rooster-lms' ) ) . '</a>';
		}
		/* translators: %s: the product's name. */
		$search = sprintf( __( 'Search %s (Ctrl+K)', 'rooster-lms' ), $product['name'] );
		$html  .= '<button type="button" class="rooster-admin-pill is-search" data-ra-palette="" aria-keyshortcuts="Control+K Meta+K" aria-label="' . esc_attr( $search ) . '">' . Icons::ui( 'search', 15 ) . '<kbd>' . esc_html_x( 'Ctrl+K', 'keyboard shortcut', 'rooster-lms' ) . '</kbd></button>';
		return $html . '</div></nav>';
	}

	private static function item( array $product, array $entry, bool $is_current, bool $foreign = false ): string {
		return '<a class="rooster-admin-dropdown__item' . ( $is_current ? ' is-current' : '' ) . ( $foreign ? ' is-foreign' : '' ) . '" href="' . esc_url( (string) $entry['url'] ) . '"' . ( $is_current && ! $foreign ? ' aria-current="page"' : '' ) . '>'
			. Icons::entry( $entry, $product, 16 ) . '<span class="rooster-admin-dropdown__title">' . esc_html( (string) $entry['title'] ) . '</span>' . self::badge( $entry ) . '</a>';
	}

	private static function list( Registry $registry, array $product, array $entries, array $choice, string $here, string $prefix ): string {
		$html = '';
		foreach ( $registry->tree( $entries ) as $i => $node ) {
			$html .= self::node( $product, $node, $choice, $here, $prefix . '-' . $i );
		}
		return $html;
	}

	private static function node( array $product, array $node, array $choice, string $here, string $id ): string {
		$entry = $node['entry'];
		$attrs = $node['foreign'] ? '' : self::audience_attrs( $product, $entry, $choice );
		if ( array() === $node['children'] ) {
			return '<li' . $attrs . '>' . self::item( $product, $entry, $entry['id'] === $here ) . '</li>';
		}
		$sub  = '';
		$open = $entry['id'] === $here;
		$n    = 0;
		foreach ( $node['children'] as $j => $child ) {
			$sub  .= self::node( $product, $child, $choice, $here, $id . '-' . $j );
			$open  = $open || self::holds( $child, $here );
			$n    += self::size( $child );
		}
		/* translators: %s: how many destinations a menu item holds. */
		$label = sprintf( _n( '%s item', '%s items', $n, 'rooster-lms' ), number_format_i18n( $n ) );
		return '<li class="rooster-admin-dropdown__node"' . $attrs . '><div class="rooster-admin-dropdown__row">' . self::item( $product, $entry, $entry['id'] === $here, $node['foreign'] )
			. '<button type="button" class="rooster-admin-dropdown__toggle" aria-expanded="' . ( $open ? 'true' : 'false' ) . '" aria-controls="' . esc_attr( $id ) . '" aria-label="' . esc_attr( $label ) . '" data-ra-toggle=""><span class="rooster-admin-dropdown__count">' . esc_html( number_format_i18n( $n ) ) . '</span>' . Icons::ui( 'caret', 12 ) . '</button></div>'
			. '<ul class="rooster-admin-dropdown__sub" id="' . esc_attr( $id ) . '"' . ( $open ? '' : ' hidden' ) . '>' . $sub . '</ul></li>';
	}

	private static function holds( array $node, string $id ): bool {
		if ( $node['entry']['id'] === $id ) {
			return true;
		}
		foreach ( $node['children'] as $child ) {
			if ( self::holds( $child, $id ) ) {
				return true;
			}
		}
		return false;
	}

	private static function size( array $node ): int {
		$n = 1;
		foreach ( $node['children'] as $child ) {
			$n += self::size( $child );
		}
		return $n;
	}

	private static function grouped_panel( Registry $registry, array $product, string $key, array $entries, array $choice, string $here, string $foot ): string {
		$names = $product['sections'][ $key ]['groups'];
		$shown = count( array_filter( $entries, static fn( array $e ): bool => Personas::matches( $product, (array) $e['audiences'], $choice ) ) );
		$cols  = '';
		$used  = 0;
		foreach ( $registry->stacks( $product['slug'], $key, $entries ) as $stack ) {
			$groups = '';
			$filled = false;
			foreach ( $stack as $group => $members ) {
				if ( array() === $members ) {
					continue;
				}
				$any = false;
				foreach ( $members as $entry ) {
					$any = $any || Personas::matches( $product, (array) $entry['audiences'], $choice );
				}
				$head  = 'rooster-admin-menu-' . $key . '-' . $group;
				$items = self::list( $registry, $product, $members, $choice, $here, $head );
				$filled  = $filled || $any;
				$groups .= '<div class="rooster-admin-dropdown__col" data-ra-group="' . esc_attr( $group ) . '" role="group" aria-labelledby="' . esc_attr( $head ) . '"' . ( $any ? '' : ' hidden' ) . '><p class="rooster-admin-dropdown__head" id="' . esc_attr( $head ) . '">' . esc_html( $names[ $group ] ?? $group ) . '</p><ul class="rooster-admin-dropdown__list">' . $items . '</ul></div>';
			}
			if ( '' === $groups ) {
				continue;
			}
			$used += $filled ? 1 : 0;
			$cols .= '<div class="rooster-admin-dropdown__stack"' . ( $filled ? '' : ' hidden' ) . '>' . $groups . '</div>';
		}
		$wide  = $shown > self::LIST_MAX && $used > 1;
		$panel = $wide ? ' is-wide is-cols-' . min( self::MAX_COLS, $used ) : '';
		return '<div class="rooster-admin-dropdown' . $panel . '" id="rooster-admin-menu-' . esc_attr( $key ) . '" data-ra-list-max="' . esc_attr( (string) self::LIST_MAX ) . '" popover="auto">'
			. '<div class="rooster-admin-dropdown__cols' . ( $wide ? '' : ' is-stacked' ) . '">' . $cols . '</div>' . $foot . '</div>';
	}

	private static function folded( array $product, array $folded, array $by, string $here ): string {
		if ( array() === $folded ) {
			return '';
		}
		$count = 0;
		$lists = '';
		foreach ( $folded as $key ) {
			$def = $product['sections'][ $key ];
			$count += count( $by[ $key ] );
			$lists .= '<p class="rooster-admin-dropdown__head ' . esc_attr( self::sec_class( $product['slug'], $key ) ) . '">' . Icons::svg( $def['icon'], 14 ) . esc_html( $def['label'] ) . '</p><ul class="rooster-admin-dropdown__list">'
				. self::list( Library::registry(), $product, $by[ $key ], array(), $here, 'rooster-admin-menu-rest-' . $key ) . '</ul>';
		}
		/* translators: %s: number of functions. */
		$label = sprintf( __( 'Everything else (%s)', 'rooster-lms' ), number_format_i18n( $count ) );
		return '<div class="rooster-admin-pillgroup rooster-admin-rest" data-ra-popover="hover">'
			. '<button type="button" class="rooster-admin-pill is-rest" aria-expanded="false" aria-controls="rooster-admin-menu-rest" popovertarget="rooster-admin-menu-rest" data-ra-tip="' . esc_attr__( 'The sections without a function for the roles chosen under "For:"', 'rooster-lms' ) . '">' . self::text( esc_html( $label ) ) . Icons::ui( 'caret', 12 ) . '</button>'
			. '<div class="rooster-admin-dropdown rooster-admin-rest__menu" id="rooster-admin-menu-rest" popover="auto">' . $lists . '</div></div>';
	}

	private static function lens( array $product, array $visible, array $selected ): string {
		$personas = $product['audiences'];
		if ( array() === $personas ) {
			return '';
		}
		$names = array();
		$dots  = '';
		foreach ( $selected as $key ) {
			$names[] = $personas[ $key ]['label'];
			$dots   .= '<span class="rooster-admin-persona-dot ' . esc_attr( self::persona_class( $product['slug'], $key ) ) . '" aria-hidden="true"></span>';
		}
		/* translators: %s: comma-separated persona names. */
		$text = array() === $names ? __( 'For: everyone', 'rooster-lms' ) : sprintf( __( 'For: %s', 'rooster-lms' ), implode( _x( ', ', 'between persona names', 'rooster-lms' ), $names ) );
		$html = '<div class="rooster-admin-pillgroup rooster-admin-lens" data-ra-popover="">'
			. '<button type="button" class="rooster-admin-pill rooster-admin-lens__pill" aria-expanded="false" aria-controls="rooster-admin-lens-menu" popovertarget="rooster-admin-lens-menu" data-ra-tip="' . esc_attr__( 'Show the functions of these roles only', 'rooster-lms' ) . '"><span class="rooster-admin-lens__dots">' . $dots . '</span><span class="rooster-admin-lens__text">' . esc_html( $text ) . '</span>' . Icons::ui( 'caret', 12 ) . '</button>'
			. '<div class="rooster-admin-dropdown rooster-admin-lens__menu" id="rooster-admin-lens-menu" popover="auto"><form class="rooster-admin-lens__form"><fieldset><legend class="rooster-admin-lens__head">' . esc_html__( 'Showing for', 'rooster-lms' ) . '</legend>';
		foreach ( $personas as $key => $persona ) {
			$desc  = 'rooster-admin-lens-desc-' . sanitize_key( (string) $key );
			$html .= '<label class="rooster-admin-lens__opt is-tip-start" data-ra-tip="' . esc_attr( $persona['sentence'] ) . '"><input type="checkbox" name="audiences[]" value="' . esc_attr( $key ) . '" aria-describedby="' . esc_attr( $desc ) . '"' . checked( in_array( $key, $selected, true ), true, false ) . ' /><span class="rooster-admin-persona-dot ' . esc_attr( self::persona_class( $product['slug'], $key ) ) . '" aria-hidden="true"></span><span class="rooster-admin-lens__label">' . esc_html( $persona['label'] ) . '</span><span class="screen-reader-text" id="' . esc_attr( $desc ) . '">' . esc_html( $persona['sentence'] ) . '</span></label>';
		}
		$html .= '</fieldset><div class="rooster-admin-lens__foot">'
			/* translators: %s: number of functions. */
			. '<button type="button" class="rooster-admin-button rooster-admin-button--ghost" data-ra-lens-all="">' . esc_html( sprintf( __( 'Everything (%s)', 'rooster-lms' ), number_format_i18n( count( Registry::listed( $visible ) ) ) ) ) . '</button>'
			. '<button type="submit" class="rooster-admin-button rooster-admin-button--primary">' . esc_html__( 'Apply', 'rooster-lms' ) . '</button>'
			. '</div></form></div></div>';
		return $html;
	}

	public static function persona_class( string $product, string $key ): string {
		return 'rooster-admin-persona-' . sanitize_html_class( $product ) . '--' . sanitize_html_class( $key );
	}

	private static function pins( Registry $registry, array $product, array $visible ): string {
		$html = '';
		foreach ( self::pinned( $product['slug'], $visible ) as $entry ) {
			$html .= self::pin_chip( $product, $entry );
		}
		return '<div class="rooster-admin-pins' . ( '' === $html ? ' is-empty' : '' ) . '" role="list" aria-label="' . esc_attr__( 'Pinned', 'rooster-lms' ) . '">' . $html . '</div>';
	}

	public static function pinned( string $product, array $visible ): array {
		$out = array();
		foreach ( (array) Prefs::get( get_current_user_id(), Prefs::PINS, $product, array() ) as $id ) {
			if ( is_string( $id ) && isset( $visible[ $id ] ) ) {
				$out[] = $visible[ $id ];
			}
		}
		return $out;
	}

	public static function is_pinned( array $entry ): bool {
		return in_array( $entry['id'], (array) Prefs::get( get_current_user_id(), Prefs::PINS, (string) $entry['product'], array() ), true );
	}

	public static function pin_chip( array $product, array $entry ): string {
		$text = self::chip_label( $entry );
		/* translators: %s: the pinned item's title. */
		$unpin = sprintf( __( 'Unpin "%s"', 'rooster-lms' ), $text );
		return '<span data-kind="' . esc_attr( self::kind_code( $entry ) ) . '" class="rooster-admin-pin-chip ' . esc_attr( self::sec_class( $product['slug'], (string) $entry['section'] ) ) . '" role="listitem" data-id="' . esc_attr( (string) $entry['id'] ) . '"><a href="' . esc_url( (string) $entry['url'] ) . '">' . Icons::entry( $entry, $product, 14 ) . '<span class="rooster-admin-pin-chip__text">' . esc_html( $text ) . '</span></a><button type="button" class="rooster-admin-pin-chip__x" data-ra-unpin="' . esc_attr( (string) $entry['id'] ) . '" aria-label="' . esc_attr( $unpin ) . '">' . Icons::ui( 'close', 12 ) . '</button></span>';
	}

	public static function chip_label( array $entry ): string {
		$title = (string) $entry['title'];
		$page  = (string) ( $entry['page'] ?? '' );
		if ( Registry::PAGE === $entry['kind'] || '' === $page ) {
			return $title;
		}
		/* translators: A pinned card, tab or setting of the menu bar. 1: the page's title, 2: the item's title. */
		return sprintf( _x( '%1$s: %2$s', 'pinned card, tab or setting', 'rooster-lms' ), $page, $title );
	}

	public static function kind_code( array $entry ): string {
		return match ( (string) $entry['kind'] ) {
			Registry::CARD => 'c',
			Registry::TAB => 't',
			Registry::SETTING => 's',
			default => 'p',
		};
	}

	public static function pin_button( array $entry ): string {
		if ( ! $entry['available'] || ! $entry['pin'] ) {
			return '';
		}
		$pinned = self::is_pinned( $entry );
		$title  = (string) $entry['title'];
		/* translators: %s: item title. */
		$pin = sprintf( __( 'Pin "%s" to the menu bar', 'rooster-lms' ), $title );
		/* translators: %s: item title. */
		$unpin = sprintf( __( 'Unpin "%s" from the menu bar', 'rooster-lms' ), $title );
		return '<button type="button" class="rooster-admin-pinbtn is-tip-end' . ( $pinned ? ' is-on' : '' ) . '" data-ra-pin="' . esc_attr( (string) $entry['id'] ) . '" aria-pressed="' . ( $pinned ? 'true' : 'false' ) . '" aria-label="' . esc_attr( $pinned ? $unpin : $pin ) . '" data-label-pin="' . esc_attr( $pin ) . '" data-label-unpin="' . esc_attr( $unpin ) . '" data-ra-tip="' . esc_attr( $pinned ? $unpin : $pin ) . '">' . Icons::ui( 'pin', 15 ) . '</button>';
	}

	public static function board_words(): array {
		return Board::words();
	}

	public static function card_key( string $dom ): string {
		return 1 === preg_match( '/^[a-z0-9][a-z0-9_-]{0,54}$/', $dom ) ? 'card/' . $dom : '';
	}

	public static function card_dismissed( string $key ): bool {
		return '' !== $key && in_array( $key, (array) Prefs::get( get_current_user_id(), Prefs::HINTS, null, array() ), true );
	}

	public static function dismiss_button( string $title ): string {
		/* translators: %s: the card's title. */
		$label = sprintf( __( 'Hide the card "%s"', 'rooster-lms' ), $title );
		return '<button type="button" class="rooster-admin-card__dismiss is-tip-end" data-ra-card-dismiss="" aria-label="' . esc_attr( $label ) . '" data-ra-tip="' . esc_attr__( 'Hide this card', 'rooster-lms' ) . '">' . Icons::ui( 'close', 16 ) . '</button>';
	}

	public static function audience_attrs( array $product, array $entry, array $selected ): string {
		return ' data-audiences="' . esc_attr( implode( ' ', (array) $entry['audiences'] ) ) . '"' . ( Personas::matches( $product, (array) $entry['audiences'], $selected ) ? '' : ' hidden' );
	}

	public static function badge( array $entry ): string {
		if ( $entry['available'] || '' === $entry['badge'] ) {
			return '';
		}
		return '<span class="rooster-admin-tier is-tip-start" data-ra-tip="' . esc_attr__( 'Not active on this site', 'rooster-lms' ) . '">' . esc_html( $entry['badge'] ) . '</span>';
	}

	public static function palette(): void {
		$registry = Library::registry();
		if ( null === $registry || '' === $registry->current_product() ) {
			return;
		}
		Markup::out( self::palette_html( (string) $registry->product( $registry->current_product() )['name'] ) );
	}

	public static function speculation_rules(): void {
		$registry = Library::registry();
		if ( null === $registry ) {
			return;
		}
		$product = $registry->current_product();
		if ( '' === $product ) {
			return;
		}
		$rules = self::speculation_rules_of( $registry, $product );
		if ( null !== $rules ) {
			wp_print_inline_script_tag( (string) wp_json_encode( $rules ), array( 'type' => 'speculationrules' ) );
		}
	}

	public static function prefetch_exclude( string $product ): string {
		$selector = '.row-actions a, .rooster-admin-table__actions a, form a, [data-ra-no-prefetch], [data-ra-no-prefetch] a';
		$filtered = apply_filters( 'rooster/admin/prefetch_exclude', $selector, $product );
		return is_string( $filtered ) && '' !== trim( $filtered ) ? $filtered : $selector;
	}

	public static function speculation_rules_of( Registry $registry, string $product ): ?array {
		$admin    = (string) wp_parse_url( admin_url(), PHP_URL_PATH );
		$patterns = array();
		foreach ( $registry->visible( $product, array( Registry::PAGE, Registry::TAB ) ) as $entry ) {
			if ( ! $entry['available'] || '' === $entry['path'] || self::is_external( (string) $entry['url'] ) ) {
				continue;
			}
			$key = (string) ( $entry['args']['page'] ?? ( $entry['args']['post_type'] ?? '' ) );
			$arg = isset( $entry['args']['page'] ) ? 'page' : ( isset( $entry['args']['post_type'] ) ? 'post_type' : '' );
			$id  = $entry['path'] . '|' . $arg . '|' . $key;
			if ( isset( $patterns[ $id ] ) || 1 !== preg_match( '/^[a-z0-9_-]*$/', $key ) ) {
				continue;
			}
			$pattern = array( 'pathname' => $admin . $entry['path'] );
			if ( '' !== $arg ) {
				$pattern['search'] = '*' . $arg . '=' . $key . '*';
			}
			$patterns[ $id ] = $pattern;
		}
		if ( array() === $patterns ) {
			return null;
		}
		return array(
			'prefetch' => array(
				array(
					'source'    => 'document',
					'where'     => array(
						'and' => array(
							array( 'href_matches' => array_values( $patterns ) ),
							array(
								'not' => array(
									'href_matches' => array(
										array( 'search' => '*action=*' ),
										array( 'search' => '*_wpnonce=*' ),
									),
								),
							),
							array( 'not' => array( 'selector_matches' => self::prefetch_exclude( $product ) ) ),
						),
					),
					'eagerness' => 'moderate',
				),
			),
		);
	}

	public static function palette_html( string $name ): string {
		/* translators: %s: the product's name. */
		$label = sprintf( __( 'Search %s', 'rooster-lms' ), $name );
		return '<dialog class="rooster-admin-palette rooster-admin" id="rooster-admin-palette" aria-labelledby="rooster-admin-palette-label"><div class="rooster-admin-palette__box">'
			. '<div class="rooster-admin-palette__head">' . Icons::ui( 'search', 18 )
			. '<label class="screen-reader-text" id="rooster-admin-palette-label" for="rooster-admin-palette-input">' . esc_html( $label ) . '</label>'
			. '<input type="text" id="rooster-admin-palette-input" class="rooster-admin-palette__input" role="combobox" aria-expanded="true" aria-controls="rooster-admin-palette-list" aria-autocomplete="list" autocomplete="off" spellcheck="false" placeholder="' . esc_attr__( 'Search pages, tabs, cards and settings…', 'rooster-lms' ) . '" />'
			. '<kbd>' . esc_html_x( 'Esc', 'keyboard key', 'rooster-lms' ) . '</kbd></div>'
			. '<ul class="rooster-admin-palette__list" id="rooster-admin-palette-list" role="listbox" aria-label="' . esc_attr__( 'Results', 'rooster-lms' ) . '"></ul>'
			. '<p class="rooster-admin-palette__empty" hidden>' . esc_html__( 'No match. Try another word.', 'rooster-lms' ) . '</p>'
			. '<p class="rooster-admin-palette__foot"><span><kbd>↑</kbd><kbd>↓</kbd> ' . esc_html__( 'to move', 'rooster-lms' ) . '</span><span><kbd>' . esc_html_x( 'Enter', 'keyboard key', 'rooster-lms' ) . '</kbd> ' . esc_html__( 'to open', 'rooster-lms' ) . '</span><span><kbd>' . esc_html_x( 'Esc', 'keyboard key', 'rooster-lms' ) . '</kbd> ' . esc_html__( 'to close', 'rooster-lms' ) . '</span></p>'
			. '<p class="screen-reader-text" aria-live="polite" id="rooster-admin-palette-status"></p></div></dialog>';
	}

	public static function script_data( Registry $registry ): array {
		$current  = $registry->current_product();
		$product  = $registry->product( $current ) ?? array( 'audiences' => array(), 'slug' => '' );
		$selected = Personas::selected( get_current_user_id(), $product );
		$admin    = admin_url();
		$entries  = array();
		$sections = array();
		$groups   = array();
		$names    = array();
		foreach ( $registry->products() as $slug => $p ) {
			$names[ $slug ] = $p['name'];
			foreach ( $p['sections'] as $key => $section ) {
				$sections[ $slug . '--' . $key ] = $section['label'];
				foreach ( $section['groups'] as $g => $label ) {
					$groups[ $slug . '--' . $key . '--' . $g ] = $label;
				}
			}
		}
		foreach ( $registry->visible( null ) as $entry ) {
			$own = $entry['product'] === $current;
			if ( ! $own && Registry::PAGE !== $entry['kind'] ) {
				continue;
			}
			$url = remove_query_arg( Request::VIEW_ARG, (string) $entry['url'] );
			$row = array(
				'id' => (string) $entry['id'],
				't'  => (string) $entry['title'],
				'd'  => (string) $entry['description'],
				's'  => (string) $entry['section'],
				'pr' => (string) $entry['product'],
				'u'  => str_starts_with( $url, $admin ) ? substr( $url, strlen( $admin ) ) : $url,
				'v'  => $entry['available'] ? 1 : 0,
				'k'  => implode( ' ', (array) $entry['keywords'] ),
				'i'  => Icons::of_entry( $entry, $registry->product( $entry['product'] ) ),
				'kd' => self::kind_code( $entry ),
			);
			if ( ! $entry['available'] ) {
				$row['b'] = (string) $entry['badge'];
			}
			if ( ! $entry['pin'] ) {
				$row['np'] = 1;
			}
			if ( '' !== $entry['group'] ) {
				$row['g'] = (string) $entry['group'];
			}
			if ( $own && array() !== $selected && Personas::matches( $product, (array) $entry['audiences'], $selected ) ) {
				$row['m'] = 1;
			}
			if ( '' !== $entry['page'] ) {
				$row['c'] = (string) $entry['page'];
			}
			$entries[] = $row;
		}
		$personas = array();
		$all      = array();
		foreach ( $product['audiences'] as $key => $persona ) {
			$personas[ $key ] = $persona['label'];
			if ( $persona['all'] ) {
				$all[] = $key;
			}
		}
		return array(
			'rest'     => esc_url_raw( rest_url( Rest::NAMESPACE . Rest::ROUTE ) ),
			'nonce'    => wp_create_nonce( 'wp_rest' ),
			'user'     => get_current_user_id(),
			'feedback' => array(
				'rest'   => esc_url_raw( rest_url( Rest::NAMESPACE . Feedback::ROUTE ) ),
				'screen' => Feedback::screen(),
			),
			'product'  => $current,
			'products' => $names,
			'entries'  => $entries,
			'sections' => $sections,
			'groups'   => $groups,
			'personas' => $personas,
			'all'      => $all,
			'pins'     => array_values( array_filter( (array) Prefs::get( get_current_user_id(), Prefs::PINS, $current, array() ), 'is_string' ) ),
			'panels'   => array_values( array_filter( (array) Prefs::get( get_current_user_id(), Prefs::PANELS, $current, array() ), 'is_string' ) ),
			'hints'    => array_values( array_filter( (array) Prefs::get( get_current_user_id(), Prefs::HINTS, null, array() ), 'is_string' ) ),
			'maxPins'  => self::MAX_PINS,
			'l10n'     => array(
				'everyone' => __( 'For: everyone', 'rooster-lms' ),
				'theme'    => self::theme_labels(),
				'tooShort' => __( 'Please add a short message first.', 'rooster-lms' ),
				'sendFailed' => __( 'Could not send. Please try again.', 'rooster-lms' ),
				/* translators: %s: comma-separated persona names. */
				'for'      => __( 'For: %s', 'rooster-lms' ),
				'sep'      => _x( ', ', 'between persona names', 'rooster-lms' ),
				/* translators: %s: the pinned item's title. */
				'unpin'    => __( 'Unpin "%s"', 'rooster-lms' ),
				'failed'   => __( 'That was not saved. Try again.', 'rooster-lms' ),
				'ui'       => array(
					'dismiss'       => __( 'Dismiss', 'rooster-lms' ),
					'close'         => __( 'Close', 'rooster-lms' ),
					'cancel'        => __( 'Cancel', 'rooster-lms' ),
					'confirm'       => __( 'Confirm', 'rooster-lms' ),
					/* translators: %s: the word to type. */
					'typeToConfirm' => __( 'Type %s to confirm', 'rooster-lms' ),
					'newTab'        => __( '(opens in a new tab)', 'rooster-lms' ),
					'yes'           => __( 'Yes', 'rooster-lms' ),
					'no'            => __( 'No', 'rooster-lms' ),
					'nothing'       => __( 'Nothing here yet.', 'rooster-lms' ),
					'table'         => __( 'Table', 'rooster-lms' ),
					/* translators: %s: the table's caption. */
					'region'        => __( 'Scrollable table: %s', 'rooster-lms' ),
					'progress'      => __( 'Progress', 'rooster-lms' ),
					'sortBy'        => __( 'Sort by', 'rooster-lms' ),
					'actions'       => __( 'Actions', 'rooster-lms' ),
				),
				'tooMany'  => __( 'The menu bar holds 32 pins. Unpin one first.', 'rooster-lms' ),
				'card'     => array(
					/* translators: %s: the card's title. */
					'hidden' => __( '"%s" is hidden.', 'rooster-lms' ),
					/* translators: %s: the card's title. */
					'back'   => __( '"%s" is hidden. Reset layout brings it back.', 'rooster-lms' ),
					'undo'   => __( 'Undo', 'rooster-lms' ),
					/* translators: %s: the card's title. */
					'shown'  => __( '"%s" is shown again.', 'rooster-lms' ),
				),
				'select'   => array(
					'search'    => __( 'Search…', 'rooster-lms' ),
					'choose'    => __( 'Choose…', 'rooster-lms' ),
					'noResults' => __( 'No results', 'rooster-lms' ),
					'searching' => __( 'Searching…', 'rooster-lms' ),
					/* translators: %d: a number of characters. */
					'typeMore'  => __( 'Type at least %d characters to search', 'rooster-lms' ),
					/* translators: %d: a number of options. */
					'more'      => __( '%d more: type to narrow the list', 'rooster-lms' ),
					/* translators: %s: the chosen option's label. */
					'remove'    => __( 'Remove %s', 'rooster-lms' ),
					'clear'     => __( 'Clear', 'rooster-lms' ),
					/* translators: %d: a number of options. */
					'selectAll' => __( 'Select all shown (%d)', 'rooster-lms' ),
					/* translators: %d: a number of options. */
					'selected'  => __( '%d selected', 'rooster-lms' ),
					'separator' => _x( ', ', 'between chosen labels', 'rooster-lms' ),
					'error'     => __( 'The search failed. Try again.', 'rooster-lms' ),
				),
				/* translators: %d: number of results. */
				'results'  => __( '%d results', 'rooster-lms' ),
				'noResult' => __( 'No match. Try another word.', 'rooster-lms' ),
				'board'    => self::board_words(),
				/* translators: A pinned card, tab or setting of the menu bar. 1: the page's title, 2: the item's title. */
				'chip'     => _x( '%1$s: %2$s', 'pinned card, tab or setting', 'rooster-lms' ),
				/* translators: A card, tab or setting in the search results. 1: the page's title, 2: the item's title. */
				'crumb'    => _x( '%1$s › %2$s', 'search result of a card, tab or setting', 'rooster-lms' ),
				/* translators: 1: a product's name, 2: a section's name (a palette result of another product). */
				'inOther'  => _x( '%1$s · %2$s', 'palette result of another product', 'rooster-lms' ),
			),
		);
	}
}
