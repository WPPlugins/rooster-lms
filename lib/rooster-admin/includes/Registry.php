<?php

namespace Rooster\Admin;

defined( 'ABSPATH' ) || exit;

final class Registry {

	public const PAGE = 'page';

	public const LINK_KEYS = array( 'manual', 'help', 'feedback', 'chat', 'review', 'product', 'directory', 'pro' );

	public const TAB = 'tab';

	public const CARD = 'card';

	public const SETTING = 'setting';

	public const KINDS = array( self::PAGE, self::TAB, self::CARD, self::SETTING );

	public const MENU_KINDS = array( self::PAGE, self::CARD );

	public const HOME_KINDS = array( self::PAGE, self::CARD, self::SETTING );

	public const MAX = 2000;

	private const KEY = '/^[a-z0-9][a-z0-9_-]{0,39}$/';

	private const ID = '/^[a-z0-9][a-z0-9_\/.-]{0,99}$/';

	public const SLOTS = array( 'after_hero', 'before_catalogue', 'after_catalogue' );

	private array $products = array();

	private array $raw = array();

	private array $entries = array();

	private array $screens = array();

	private array $cards = array();

	private array $entity_icons = array();

	private array $problems = array();

	private bool $sealed = false;

	private ?string $current = null;

	private array $visible = array();

	private array $anchored = array();

	private array $caps = array();

	private int $caps_user = -1;

	public function register_product( array $product ): bool {
		$slug = (string) ( $product['slug'] ?? '' );
		if ( $this->sealed ) {
			$this->problems[ 'product:' . $slug ] = 'registered after seal';
			return false;
		}
		if ( 1 !== preg_match( self::KEY, $slug ) || ! is_string( $product['name'] ?? null ) || '' === $product['name'] ) {
			$this->problems[ 'product:' . $slug ] = 'a product needs a slug and a name';
			return false;
		}
		if ( isset( $this->products[ $slug ] ) ) {
			$this->problems[ 'product:' . $slug ] = 'duplicate product';
			return false;
		}
		$name     = (string) $product['name'];
		$words    = is_array( $product['words'] ?? null ) ? array_values( array_filter( array_map( 'strval', $product['words'] ) ) ) : explode( ' ', $name, 2 );
		$colour   = Colour::hex( (string) ( $product['colour'] ?? '' ), '#1e63ce' );
		$home     = is_array( $product['home'] ?? null ) ? $product['home'] : array();
		$links    = is_array( $product['links'] ?? null ) ? $product['links'] : array();
		$tier     = is_array( $product['tier'] ?? null ) ? $product['tier'] : array();
		$action   = is_array( $tier['action'] ?? null ) ? $tier['action'] : array();
		$screens  = is_array( $product['screens'] ?? null ) ? $product['screens'] : array();
		$sections = array();
		$order    = 0;
		foreach ( is_array( $product['sections'] ?? null ) ? $product['sections'] : array() as $key => $section ) {
			$key = (string) $key;
			if ( 1 !== preg_match( self::KEY, $key ) || ! is_array( $section ) ) {
				$this->problems[ 'section:' . $slug . '/' . $key ] = 'bad section key';
				continue;
			}
			$groups = array();
			foreach ( is_array( $section['groups'] ?? null ) ? $section['groups'] : array() as $g => $label ) {
				if ( 1 === preg_match( self::KEY, (string) $g ) ) {
					$groups[ (string) $g ] = (string) $label;
				}
			}
			$stacks = array();
			foreach ( is_array( $section['stacks'] ?? null ) ? $section['stacks'] : array() as $stack ) {
				$stack = array_values( array_filter( array_map( 'strval', is_array( $stack ) ? $stack : array() ), static fn( string $g ): bool => isset( $groups[ $g ] ) ) );
				if ( array() !== $stack ) {
					$stacks[] = $stack;
				}
			}
			if ( array() !== $groups && array() === $stacks ) {
				$stacks = array( array_keys( $groups ) );
			}
			$sections[ $key ] = array(
				'key'    => $key,
				'label'  => (string) ( $section['label'] ?? ucfirst( $key ) ),
				'short'  => (string) ( $section['short'] ?? ( $section['label'] ?? ucfirst( $key ) ) ),
				'colour' => Colour::hex( (string) ( $section['colour'] ?? '' ), Colour::palette( $order ) ),
				'icon'   => (string) ( $section['icon'] ?? 'layout-grid' ),
				'groups' => $groups,
				'stacks' => $stacks,
				'order'  => $order++,
			);
		}
		$audiences = array();
		$i         = 0;
		foreach ( is_array( $product['audiences'] ?? null ) ? $product['audiences'] : array() as $key => $persona ) {
			if ( 1 === preg_match( self::KEY, (string) $key ) && is_array( $persona ) ) {
				$audiences[ (string) $key ] = array(
					'label'    => (string) ( $persona['label'] ?? $key ),
					'sentence' => (string) ( $persona['sentence'] ?? '' ),
					'all'      => ! empty( $persona['all'] ),
					'colour'   => Colour::hex( (string) ( $persona['colour'] ?? '' ), Colour::palette( $i++ ) ),
				);
			}
		}
		$intro = array();
		foreach ( is_array( $product['intro'] ?? null ) ? $product['intro'] : ( is_string( $product['intro'] ?? null ) ? array( $product['intro'] ) : array() ) as $paragraph ) {
			$intro[] = (string) $paragraph;
		}
		$this->products[ $slug ] = array(
			'slug'       => $slug,
			'name'       => $name,
			'words'      => $words,
			'colour'     => $colour,
			'version'    => (string) ( $product['version'] ?? '' ),
			'logo'       => isset( $product['logo'] ) && is_string( $product['logo'] ) && '' !== $product['logo'] ? esc_url_raw( $product['logo'] ) : Library::asset( 'assets/images/rooster-logo.svg' ),
			'hero_image' => isset( $product['hero_image'] ) && is_string( $product['hero_image'] ) ? esc_url_raw( $product['hero_image'] ) : Library::asset( 'assets/images/home-hero.webp' ),
			'wordmark'   => array(
				'light' => is_string( $product['wordmark']['light'] ?? null ) ? esc_url_raw( $product['wordmark']['light'] ) : '',
				'dark'  => is_string( $product['wordmark']['dark'] ?? null ) ? esc_url_raw( $product['wordmark']['dark'] ) : '',
			),
			'word'       => self::word_style( is_array( $product['word'] ?? null ) ? $product['word'] : array() ),
			'strapline'  => (string) ( $product['strapline'] ?? '' ),
			'intro'      => $intro,
			'welcome'    => self::welcome( is_array( $product['welcome'] ?? null ) ? $product['welcome'] : array() ),
			'links'      => self::links( $links, (string) ( $product['slug'] ?? '' ) ),
			'tier'       => array(
				'label'  => (string) ( $tier['label'] ?? '' ),
				'on'     => ! empty( $tier['on'] ),
				'detail' => (string) ( $tier['detail'] ?? '' ),
				'action' => array(
					'label' => (string) ( $action['label'] ?? '' ),
					'url'   => esc_url_raw( (string) ( $action['url'] ?? '' ) ),
				),
			),
			'home'       => array(
				'parent'     => (string) ( $home['parent'] ?? '' ),
				'slug'       => 1 === preg_match( self::KEY, (string) ( $home['slug'] ?? '' ) ) ? (string) $home['slug'] : $slug . '-home',
				'capability' => (string) ( $home['capability'] ?? 'read' ),
				'title'      => (string) ( $home['title'] ?? $name ),
				'menu_title' => (string) ( $home['menu_title'] ?? __( 'Home', 'rooster-lms' ) ),
				'menu_icon'  => (string) ( $home['menu_icon'] ?? 'dashicons-admin-generic' ),
				'position'   => isset( $home['position'] ) && is_numeric( $home['position'] ) ? $home['position'] + 0 : null,
				'after'      => (string) ( $home['after'] ?? '' ),
				'enabled'    => ! isset( $home['enabled'] ) || ! empty( $home['enabled'] ),
			),
			'sections'   => $sections,
			'audiences'  => $audiences,
			'screens'    => array(
				'pages' => array_values( array_map( 'strval', is_array( $screens['pages'] ?? null ) ? $screens['pages'] : array() ) ),
				'ids'   => array_values( array_map( 'strval', is_array( $screens['ids'] ?? null ) ? $screens['ids'] : array() ) ),
				'hooks' => array_values( array_map( 'strval', is_array( $screens['hooks'] ?? null ) ? $screens['hooks'] : array() ) ),
			),
			'order'      => count( $this->products ),
		);
		return true;
	}

	public function register_entries( array $entries ): int {
		if ( $this->sealed ) {
			$this->problems['entries'] = 'registered after seal';
			return 0;
		}
		$n = 0;
		foreach ( $entries as $entry ) {
			if ( is_array( $entry ) ) {
				$this->raw[] = $entry;
				++$n;
			}
		}
		return $n;
	}

	public function register_settings_screen( array $screen ): bool {
		$slug    = (string) ( $screen['slug'] ?? '' );
		$product = (string) ( $screen['product'] ?? '' );
		if ( $this->sealed ) {
			$this->problems[ 'screen:' . $slug ] = 'registered after seal';
			return false;
		}
		if ( 1 !== preg_match( self::KEY, $slug ) || ! isset( $this->products[ $product ] ) || ! is_array( $screen['groups'] ?? null ) || ! is_string( $screen['option'] ?? null ) ) {
			$this->problems[ 'screen:' . $slug ] = 'a settings screen needs a slug, a registered product, an option and groups';
			return false;
		}
		if ( isset( $this->screens[ $slug ] ) ) {
			$this->problems[ 'screen:' . $slug ] = 'duplicate screen';
			return false;
		}
		$groups = array();
		foreach ( $screen['groups'] as $key => $group ) {
			$key = (string) $key;
			if ( 1 !== preg_match( self::KEY, $key ) || ! is_array( $group ) || ! is_array( $group['fields'] ?? null ) ) {
				$this->problems[ 'group:' . $slug . '/' . $key ] = 'a group needs a key and fields';
				continue;
			}
			$fields = array();
			foreach ( $group['fields'] as $name => $field ) {
				$name = (string) $name;
				if ( 1 !== preg_match( self::KEY, $name ) || ! is_array( $field ) || ! is_string( $field['label'] ?? null ) ) {
					$this->problems[ 'field:' . $slug . '/' . $key . '/' . $name ] = 'a field needs a key and a label';
					continue;
				}
				$fields[ $name ] = array(
					'type'     => in_array( $field['type'] ?? '', SettingsScreen::TYPES, true ) ? (string) $field['type'] : 'text',
					'label'    => $field['label'],
					'help'     => (string) ( $field['help'] ?? '' ),
					'options'  => is_array( $field['options'] ?? null ) ? $field['options'] : array(),
					'default'  => $field['default'] ?? null,
					'icon'     => (string) ( $field['icon'] ?? '' ),
					'keywords' => $this->list( $field['keywords'] ?? array() ),
					'render'   => is_callable( $field['render'] ?? null ) ? $field['render'] : null,
					'sanitize' => is_callable( $field['sanitize'] ?? null ) ? $field['sanitize'] : null,
					'rows'     => isset( $field['rows'] ) ? max( 2, (int) $field['rows'] ) : 4,
				);
			}
			$groups[ $key ] = array(
				'key'         => $key,
				'post'        => 1 === preg_match( self::KEY, (string) ( $group['post'] ?? '' ) ) ? (string) $group['post'] : $key,
				'title'       => (string) ( $group['title'] ?? ucfirst( $key ) ),
				'description' => (string) ( $group['description'] ?? '' ),
				'section'     => (string) ( $group['section'] ?? ( $screen['section'] ?? '' ) ),
				'group'       => (string) ( $group['group'] ?? '' ),

				'icon'        => (string) ( $group['icon'] ?? ( $screen['icon'] ?? 'settings' ) ),
				'keywords'    => $this->list( $group['keywords'] ?? array() ),
				'audiences'   => $this->list( $group['audiences'] ?? ( $screen['audiences'] ?? array() ) ),
				'fields'      => $fields,
			);
		}
		$extra = array();
		foreach ( is_array( $screen['extra'] ?? null ) ? $screen['extra'] : array() as $key => $tab ) {
			$key = (string) $key;
			if ( 1 !== preg_match( self::KEY, $key ) || ! is_array( $tab ) || ! is_callable( $tab['render'] ?? null ) || isset( $groups[ $key ] ) ) {
				$this->problems[ 'extra:' . $slug . '/' . $key ] = 'an extra tab needs a key of its own and a render callable';
				continue;
			}
			$extra[ $key ] = array(
				'key'         => $key,
				'title'       => (string) ( $tab['title'] ?? ucfirst( $key ) ),
				'card_title'  => (string) ( $tab['card_title'] ?? '' ),
				'description' => (string) ( $tab['description'] ?? '' ),
				'section'     => (string) ( $tab['section'] ?? ( $screen['section'] ?? '' ) ),
				'icon'        => (string) ( $tab['icon'] ?? ( $screen['icon'] ?? 'settings' ) ),
				'keywords'    => $this->list( $tab['keywords'] ?? array() ),
				'capability'  => (string) ( $tab['capability'] ?? ( $screen['capability'] ?? 'manage_options' ) ),
				'group'       => (string) ( $tab['group'] ?? ( $screen['group'] ?? '' ) ),
				'audiences'   => $this->list( $tab['audiences'] ?? ( $screen['audiences'] ?? array() ) ),
				'render'      => $tab['render'],
			);
		}
		$this->screens[ $slug ] = array(
			'slug'         => $slug,
			'product'      => $product,
			'parent'       => (string) ( $screen['parent'] ?? '' ),
			'title'        => (string) ( $screen['title'] ?? $this->products[ $product ]['name'] ),
			'menu_title'   => (string) ( $screen['menu_title'] ?? ( $screen['title'] ?? $this->products[ $product ]['name'] ) ),
			'capability'   => (string) ( $screen['capability'] ?? 'manage_options' ),
			'option'       => (string) $screen['option'],
			'option_group' => (string) ( $screen['option_group'] ?? $screen['option'] ),
			'value'        => is_callable( $screen['value'] ?? null ) ? $screen['value'] : null,
			'section'      => (string) ( $screen['section'] ?? '' ),
			'icon'         => (string) ( $screen['icon'] ?? 'settings' ),
			'group'        => (string) ( $screen['group'] ?? '' ),
			'audiences'    => $this->list( $screen['audiences'] ?? array() ),
			'intro'        => (string) ( $screen['intro'] ?? '' ),
			'register'     => ! empty( $screen['register'] ),
			'sanitize'     => is_callable( $screen['sanitize'] ?? null ) ? $screen['sanitize'] : null,
			'groups'       => $groups,
			'extra'        => $extra,
			'menu'         => ! isset( $screen['menu'] ) || ! empty( $screen['menu'] ),
		);
		return true;
	}

	public function register_home_card( string $product, string $slot, $html, int $order = 10 ): bool {
		if ( $this->sealed || ! isset( $this->products[ $product ] ) || ! in_array( $slot, self::SLOTS, true ) || ( ! is_string( $html ) && ! is_callable( $html ) ) ) {
			$this->problems[ 'card:' . $product . '/' . $slot ] = 'a Home card needs a registered product, a slot and HTML or a callable';
			return false;
		}
		$this->cards[ $product ][ $slot ][] = array( $order, $html );
		return true;
	}

	private static function welcome( array $welcome ): array {
		$list    = static function ( $value ): array {
			$items = is_array( $value ) ? $value : ( is_string( $value ) && '' !== $value ? array( $value ) : array() );
			return array_values( array_filter( array_map( static fn( $item ): string => is_scalar( $item ) ? (string) $item : '', $items ), static fn( string $item ): bool => '' !== $item ) );
		};
		$caution = is_array( $welcome['caution'] ?? null ) ? $welcome['caution'] : array( 'body' => $welcome['caution'] ?? '' );
		$blocks  = array();
		foreach ( is_array( $welcome['blocks'] ?? null ) ? $welcome['blocks'] : array() as $block ) {
			if ( ! is_array( $block ) || '' === (string) ( $block['title'] ?? '' ) ) {
				continue;
			}
			$blocks[] = array(
				'title' => (string) $block['title'],
				'lede'  => (string) ( $block['lede'] ?? '' ),
				'body'  => $list( $block['body'] ?? array() ),
			);
		}
		return array(
			'hero'    => (string) ( $welcome['hero'] ?? '' ),
			'title'   => (string) ( $welcome['title'] ?? '' ),
			'intro'   => $list( $welcome['intro'] ?? array() ),
			'punch'   => (string) ( $welcome['punch'] ?? '' ),
			'caution' => array(
				'title' => (string) ( $caution['title'] ?? '' ),
				'body'  => is_scalar( $caution['body'] ?? null ) ? (string) $caution['body'] : '',
			),
			'blocks'  => $blocks,
		);
	}

	private static function links( array $links, string $slug ): array {
		$out = array();
		foreach ( self::LINK_KEYS as $key ) {
			$out[ $key ] = esc_url_raw( (string) ( $links[ $key ] ?? '' ) );
		}
		$filtered = apply_filters( 'rooster/admin/links', $out, $slug );
		foreach ( self::LINK_KEYS as $key ) {
			if ( is_array( $filtered ) && is_string( $filtered[ $key ] ?? null ) ) {
				$out[ $key ] = esc_url_raw( $filtered[ $key ] );
			}
		}
		return $out;
	}

	private static function word_style( array $word ): array {
		$gradient = array();
		foreach ( (array) ( $word['gradient'] ?? array() ) as $hex ) {
			if ( is_string( $hex ) && 1 === preg_match( '/^#[0-9a-fA-F]{6}$/', $hex ) ) {
				$gradient[] = strtolower( $hex );
			}
		}
		return array(
			'style'    => 'outline' === (string) ( $word['style'] ?? '' ) ? 'outline' : '',
			'gradient' => 2 === count( $gradient ) ? $gradient : array(),
		);
	}

	public function register_entity_icons( string $product, array $icons ): int {
		if ( 1 !== preg_match( self::KEY, $product ) ) {
			return 0;
		}
		$n = 0;
		foreach ( $icons as $entity => $icon ) {
			$entity = str_replace( '_', '-', strtolower( (string) $entity ) );
			if ( 1 !== preg_match( '/^[a-z0-9][a-z0-9-]{0,59}$/', $entity ) || ! is_string( $icon ) || 1 !== preg_match( '/^[a-z0-9-]{1,60}$/', $icon ) ) {
				continue;
			}
			$this->entity_icons[ $product . '/' . $entity ] = $icon;
			++$n;
		}
		return $n;
	}

	public function entity_icon( string $key ): string {
		return $this->entity_icons[ str_replace( '_', '-', strtolower( $key ) ) ] ?? '';
	}

	public function problems(): array {
		return $this->problems;
	}

	private function ready(): void {
		if ( ! $this->sealed ) {
			$this->seal();
		}
	}

	public function seal(): void {
		if ( $this->sealed ) {
			return;
		}
		$this->sealed = true;
		foreach ( $this->screens as $screen ) {
			foreach ( SettingsScreen::entries_of( $screen, $this ) as $entry ) {
				$this->raw[] = $entry;
			}
		}
		$rows = apply_filters( 'rooster/admin/catalogue', $this->raw, $this );
		$this->raw = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$entry = $this->validate( $row );
			if ( null === $entry ) {
				continue;
			}
			if ( isset( $this->entries[ $entry['id'] ] ) ) {
				$this->problems[ $entry['id'] ] = 'duplicate id';
				continue;
			}
			if ( count( $this->entries ) >= self::MAX ) {
				$this->problems[ $entry['id'] ] = 'over MAX';
				continue;
			}
			$this->entries[ $entry['id'] ] = $entry;
		}
		foreach ( $this->entries as $id => &$entry ) {
			if ( '' === $entry['parent'] ) {
				continue;
			}
			if ( $entry['parent'] === $id || ! isset( $this->entries[ $entry['parent'] ] ) ) {
				$this->problems[ $id ] = 'unknown parent';
				$entry['parent']       = '';
				continue;
			}
			if ( '' === $entry['page'] ) {
				$entry['page'] = (string) $this->entries[ $entry['parent'] ]['title'];
			}
		}
		unset( $entry );
		foreach ( $this->entries as &$entry ) {
			$groups = $this->products[ $entry['product'] ]['sections'][ $entry['section'] ]['groups'] ?? array();
			if ( '' !== $entry['group'] || array() === $groups ) {
				continue;
			}
			$up = (string) $entry['parent'];
			for ( $depth = 0; '' !== $up && isset( $this->entries[ $up ] ) && $depth < 4; $depth++ ) {
				$above = $this->entries[ $up ];
				if ( $above['section'] !== $entry['section'] ) {
					break;
				}
				if ( '' !== $above['group'] ) {
					$entry['group'] = (string) $above['group'];
					break;
				}
				$up = (string) $above['parent'];
			}
			if ( '' === $entry['group'] ) {
				$entry['group'] = (string) array_key_last( $groups );
			}
		}
		unset( $entry );
		$key    = Icons::cache_key( $this->entries );
		$cached = Icons::cached( $key );
		if ( null !== $cached ) {
			foreach ( $cached as $id => $icon ) {
				if ( isset( $this->entries[ $id ] ) ) {
					$this->entries[ $id ]['icon'] = $icon;
				}
			}
		}
		foreach ( $this->entries as &$entry ) {
			if ( null !== $cached ) {
				break;
			}
			if ( '' === $entry['parent'] ) {
				if ( '' === $entry['icon'] ) {
					$entry['icon'] = Icons::guess( $entry['title'], $entry['description'] );
				}
				continue;
			}
			$above = array();
			$up    = $entry['parent'];
			for ( $depth = 0; '' !== $up && isset( $this->entries[ $up ] ) && $depth < 4; $depth++ ) {
				$above[] = (string) $this->entries[ $up ]['icon'];
				$up      = (string) $this->entries[ $up ]['parent'];
			}
			if ( '' === $entry['icon'] || in_array( $entry['icon'], $above, true ) ) {
				$own           = Icons::guess( $entry['title'], $entry['description'], (string) ( $above[ count( $above ) - 1 ] ?? '' ) );
				$entry['icon'] = '' !== $own ? $own : (string) $above[0];
			}
		}
		unset( $entry );
		if ( null === $cached ) {
			Icons::remember( $key, array_map( static fn( array $e ): string => (string) $e['icon'], $this->entries ) );
		}
		$order = 0;
		foreach ( $this->entries as &$entry ) {
			$entry['order'] = $order++;
		}
		unset( $entry );
		uasort(
			$this->entries,
			function ( array $a, array $b ): int {
				return ( $this->products[ $a['product'] ]['order'] <=> $this->products[ $b['product'] ]['order'] )
					?: ( $this->section_order( $a ) <=> $this->section_order( $b ) )
					?: ( $a['order'] <=> $b['order'] );
			}
		);
	}

	private function section_order( array $entry ): int {
		return $this->products[ $entry['product'] ]['sections'][ $entry['section'] ]['order'] ?? 999;
	}

	private function validate( array $row ): ?array {
		$id      = (string) ( $row['id'] ?? '' );
		$product = (string) ( $row['product'] ?? '' );
		if ( 1 !== preg_match( self::ID, $id ) ) {
			$this->problems[ 'row:' . substr( $id, 0, 60 ) ] = 'bad id';
			return null;
		}
		if ( ! isset( $this->products[ $product ] ) ) {
			$this->problems[ $id ] = 'unknown product';
			return null;
		}
		$kind = (string) ( $row['kind'] ?? self::PAGE );
		if ( ! in_array( $kind, self::KINDS, true ) ) {
			$this->problems[ $id ] = 'bad kind';
			return null;
		}
		$title = (string) ( $row['title'] ?? '' );
		$url   = esc_url_raw( (string) ( $row['url'] ?? '' ) );
		if ( '' === $title || '' === $url ) {
			$this->problems[ $id ] = 'a title and a URL are required';
			return null;
		}
		$sections = $this->products[ $product ]['sections'];
		$section  = (string) ( $row['section'] ?? '' );
		if ( ! isset( $sections[ $section ] ) ) {
			$this->problems[ $id ] = 'unknown section';
			return null;
		}
		$group = (string) ( $row['group'] ?? '' );
		if ( '' !== $group && ! isset( $sections[ $section ]['groups'][ $group ] ) ) {
			$group = '';
		}
		$parts = wp_parse_url( $url );
		$args  = array();
		if ( is_array( $parts ) && isset( $parts['query'] ) ) {
			parse_str( (string) $parts['query'], $args );
		}
		$audiences = array_values( array_intersect( array_keys( $this->products[ $product ]['audiences'] ), $this->list( $row['audiences'] ?? array() ) ) );
		$path      = is_array( $parts ) && isset( $parts['path'] ) ? basename( (string) $parts['path'] ) : '';
		$args      = array_map( 'strval', array_filter( $args, 'is_scalar' ) );
		$available = ! isset( $row['available'] ) || ! empty( $row['available'] );
		$owns      = $this->owns( $row['owns'] ?? array(), $path, $args, $id );
		if ( $available && in_array( $path, array( 'edit-tags.php', 'term.php' ), true ) && '' !== (string) ( $args['taxonomy'] ?? '' ) && ! taxonomy_exists( (string) $args['taxonomy'] ) ) {
			$available = false;
		}
		if ( $available && in_array( $path, array( 'edit.php', 'post-new.php' ), true ) && '' !== (string) ( $args['post_type'] ?? '' ) && ! post_type_exists( (string) $args['post_type'] ) ) {
			$available = false;
		}
		return array(
			'id'           => $id,
			'kind'         => $kind,
			'product'      => $product,
			'section'      => $section,
			'group'        => $group,
			'title'        => $title,
			'description'  => (string) ( $row['description'] ?? '' ),
			'url'          => Request::view_url( $url ),
			'icon'         => (string) ( $row['icon'] ?? '' ),
			'capabilities' => $this->list( $row['capabilities'] ?? array() ),
			'audiences'    => $audiences,
			'keywords'     => $this->list( $row['keywords'] ?? array() ),
			'pin'          => ! isset( $row['pin'] ) || ! empty( $row['pin'] ),
			'available'    => $available,
			'badge'        => (string) ( $row['badge'] ?? '' ),
			'page'         => (string) ( $row['page'] ?? '' ),
			'parent'       => (string) ( $row['parent'] ?? '' ),
			'current'      => ! isset( $row['current'] ) || ! empty( $row['current'] ),
			'listed'       => ! isset( $row['listed'] ) || ! empty( $row['listed'] ),
			'path'         => $path,
			'args'         => $args,
			'anchor'       => is_array( $parts ) ? (string) ( $parts['fragment'] ?? '' ) : '',
			'owns'         => $owns,
		);
	}

	private function owns( $owns, string $path, array $args, string $id ): array {
		$out = array();
		foreach ( is_array( $owns ) ? $owns : array( $owns ) as $item ) {
			if ( is_array( $item ) ) {
				$own = $args;
				foreach ( $item as $name => $value ) {
					if ( null === $value ) {
						unset( $own[ (string) $name ] );
					} elseif ( is_scalar( $value ) ) {
						$own[ (string) $name ] = (string) $value;
					}
				}
				$file = $path;
			} elseif ( is_string( $item ) && '' !== $item ) {
				$parts = wp_parse_url( $item );
				$own   = array();
				if ( is_array( $parts ) && isset( $parts['query'] ) ) {
					parse_str( (string) $parts['query'], $own );
				}
				$own  = array_map( 'strval', array_filter( $own, 'is_scalar' ) );
				$file = is_array( $parts ) && isset( $parts['path'] ) ? basename( (string) $parts['path'] ) : '';
			} else {
				continue;
			}
			if ( array() === $own || '' === $file ) {
				$this->problems[ $id ] = 'an owned screen names no argument';
				continue;
			}
			$out[] = array(
				'path' => $file,
				'args' => $own,
			);
		}
		return $out;
	}

	private function list( $value ): array {
		if ( is_string( $value ) ) {
			$value = preg_split( '/[,\s]+/', $value ) ?: array();
		}
		if ( ! is_array( $value ) ) {
			return array();
		}
		return array_values( array_unique( array_filter( array_map( static fn( $v ): string => is_scalar( $v ) ? trim( (string) $v ) : '', $value ), 'strlen' ) ) );
	}

	public function sealed(): bool {
		return $this->sealed;
	}

	public function products(): array {
		return $this->products;
	}

	public function product( string $slug ): ?array {
		return $this->products[ $slug ] ?? null;
	}

	public function screens(): array {
		return $this->screens;
	}

	public function home_cards( string $product, string $slot ): array {
		$cards = $this->cards[ $product ][ $slot ] ?? array();
		usort( $cards, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );
		return array_map( static fn( array $card ) => $card[1], $cards );
	}

	public function entries( ?string $product = null, array $kinds = self::KINDS ): array {
		$this->ready();
		$out = array();
		foreach ( $this->entries as $id => $entry ) {
			if ( ( null === $product || $entry['product'] === $product ) && in_array( $entry['kind'], $kinds, true ) ) {
				$out[ $id ] = $entry;
			}
		}
		return $out;
	}

	public function get( string $id ): ?array {
		$this->ready();
		return $this->entries[ $id ] ?? null;
	}

	public function anchored( string $id ): ?array {
		if ( '' === $id ) {
			return null;
		}
		$current = $this->current_product();
		$memo    = get_current_user_id() . '|' . $current;
		if ( ! isset( $this->anchored[ $memo ] ) ) {
			$index = array();
			foreach ( $this->visible( null ) as $entry ) {
				if ( $entry['product'] !== $current && self::PAGE !== $entry['kind'] ) {
					continue;
				}
				$url = (string) $entry['url'];
				$at  = strrpos( $url, '#' );
				if ( false !== $at && $at + 1 < strlen( $url ) ) {
					$index[ substr( $url, $at + 1 ) ] ??= $entry;
				}
			}
			$this->anchored[ $memo ] = $index;
		}
		return $this->anchored[ $memo ][ $id ] ?? null;
	}

	public function visible( ?string $product = null, array $kinds = self::KINDS ): array {
		$user = get_current_user_id();
		$memo = $user . '|' . ( $product ?? '*' ) . '|' . implode( ',', $kinds );
		if ( isset( $this->visible[ $memo ] ) ) {
			return $this->visible[ $memo ];
		}
		$all = $user . '|*|' . implode( ',', self::KINDS );
		if ( ! isset( $this->visible[ $all ] ) ) {
			$out = array();
			foreach ( $this->entries() as $id => $entry ) {
				if ( ! $entry['available'] ) {
					if ( ! $entry['listed'] ) {
						continue;
					}
					if ( self::PAGE === $entry['kind'] && ( array() === $entry['capabilities'] || $this->can_open_home( (string) $entry['product'] ) ) ) {
						$out[ $id ] = $entry;
					}
					continue;
				}
				if ( $this->allowed( $entry ) ) {
					$out[ $id ] = $entry;
				}
			}
			$this->visible[ $all ] = $out;
		}
		$out = array();
		foreach ( $this->visible[ $all ] as $id => $entry ) {
			if ( ( null === $product || $entry['product'] === $product ) && in_array( $entry['kind'], $kinds, true ) ) {
				$out[ $id ] = $entry;
			}
		}
		$this->visible[ $memo ] = $out;
		return $out;
	}

	public static function listed( array $entries ): array {
		return array_filter( $entries, static fn( array $entry ): bool => ! empty( $entry['listed'] ) );
	}

	private function can_open_home( string $product ): bool {
		$cap = (string) ( $this->products[ $product ]['home']['capability'] ?? 'read' );
		return $this->allowed( array( 'capabilities' => array( $cap ) ) );
	}

	public function allowed( array $entry ): bool {
		if ( array() === $entry['capabilities'] ) {
			return true;
		}
		$user = get_current_user_id();
		if ( $user !== $this->caps_user ) {
			$this->caps      = array();
			$this->caps_user = $user;
		}
		foreach ( $entry['capabilities'] as $cap ) {
			if ( ! isset( $this->caps[ $cap ] ) ) {
				$this->caps[ $cap ] = self::can( $cap );
			}
			if ( $this->caps[ $cap ] ) {
				return true;
			}
		}
		return false;
	}

	public static function can( string $spec ): bool {
		if ( str_contains( $spec, '|' ) ) {
			foreach ( explode( '|', $spec ) as $one ) {
				if ( '' !== $one && self::can( $one ) ) {
					return true;
				}
			}
			return false;
		}
		$parts = explode( ':', $spec, 3 );
		if ( 3 === count( $parts ) && 'post_type' === $parts[0] ) {
			$object = get_post_type_object( $parts[1] );
			$cap    = null !== $object ? (string) ( $object->cap->{$parts[2]} ?? '' ) : '';
			return '' !== $cap && current_user_can( $cap ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the post type's own capability.
		}
		if ( 3 === count( $parts ) && 'taxonomy' === $parts[0] ) {
			$object = get_taxonomy( $parts[1] );
			$cap    = false !== $object ? (string) ( $object->cap->{$parts[2]} ?? '' ) : '';
			return '' !== $cap && current_user_can( $cap ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the taxonomy's own capability.
		}
		$own = apply_filters( 'rooster/admin/capability', null, $spec );
		if ( is_bool( $own ) ) {
			return $own;
		}
		return current_user_can( $spec ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the product's own capability.
	}

	public function any_visible( string $product ): bool {
		foreach ( $this->visible( $product ) as $entry ) {
			if ( $entry['available'] ) {
				return true;
			}
		}
		return false;
	}

	public function by_section( array $entries, string $product ): array {
		$out = array();
		foreach ( $this->products[ $product ]['sections'] ?? array() as $key => $section ) {
			$out[ $key ] = array();
		}
		foreach ( $entries as $entry ) {
			if ( $entry['product'] === $product ) {
				$out[ $entry['section'] ][] = $entry;
			}
		}
		return array_filter( $out );
	}

	public function by_group( string $product, string $section, array $entries ): array {
		$def = $this->products[ $product ]['sections'][ $section ] ?? null;
		if ( null === $def || array() === $def['groups'] ) {
			return array( '' => array_values( $entries ) );
		}
		$out = array();
		foreach ( array_merge( ...$def['stacks'] ) as $group ) {
			$out[ $group ] = array();
		}
		foreach ( $entries as $entry ) {
			$out[ $entry['group'] ][] = $entry;
		}
		return $out;
	}

	public function stacks( string $product, string $section, array $entries ): array {
		$def = $this->products[ $product ]['sections'][ $section ] ?? null;
		if ( null === $def || array() === $def['groups'] ) {
			return array();
		}
		$by  = $this->by_group( $product, $section, $entries );
		$out = array();
		foreach ( $def['stacks'] as $stack ) {
			$groups = array();
			foreach ( $stack as $group ) {
				$groups[ $group ] = $by[ $group ] ?? array();
			}
			$out[] = $groups;
		}
		return $out;
	}

	public function tree( array $entries ): array {
		$pool = array();
		foreach ( $entries as $entry ) {
			$pool[ $entry['id'] ] = $entry;
		}
		$nodes = array();
		foreach ( $pool as $id => $entry ) {
			$nodes[ $id ] = array(
				'entry'    => $entry,
				'children' => array(),
				'foreign'  => false,
			);
		}
		$top = array();
		foreach ( $pool as $id => $entry ) {
			$parent = (string) $entry['parent'];
			if ( '' === $parent || ! isset( $nodes[ $parent ] ) ) {
				$top[] = $id;
				continue;
			}
			$nodes[ $parent ]['children'][] = $id;
		}
		$build = function ( string $id ) use ( &$build, &$nodes ): array {
			$node = $nodes[ $id ];
			$node['children'] = array_map( $build, $node['children'] );
			return $node;
		};
		return array_map( $build, $top );
	}

	public function page_count( array $entries ): int {
		$pages = array();
		foreach ( $entries as $entry ) {
			$pages[ $entry['path'] . '?' . http_build_query( $entry['args'] ) ] = true;
		}
		return count( $pages );
	}

	public function home_url( string $product ): string {
		$home = $this->products[ $product ]['home'] ?? null;
		if ( null === $home ) {
			return admin_url();
		}
		return self::page_url( $home['parent'], $home['slug'] );
	}

	public static function page_url( string $parent, string $slug ): string {
		$file = str_ends_with( $parent, '.php' ) ? $parent : 'admin.php';
		return admin_url( add_query_arg( 'page', $slug, $file ) );
	}

	public static function current_page(): string {
		return (string) ( $GLOBALS['plugin_page'] ?? '' );
	}

	private static function request_arg( string $name, ?array $address = null ): ?string {
		$core = array(
			'page'      => 'plugin_page',
			'post_type' => 'typenow',
			'taxonomy'  => 'taxnow',
		);
		if ( isset( $core[ $name ] ) ) {
			$value = (string) ( $GLOBALS[ $core[ $name ] ] ?? '' );
			return '' === $value ? null : $value;
		}
		if ( null !== $address ) {
			return $address[ $name ] ?? null;
		}
		return Request::text( $name );
	}

	public function current_product(): string {
		if ( null !== $this->current ) {
			return $this->current;
		}
		if ( ! is_admin() || wp_doing_ajax() ) {
			return '';
		}
		$page   = self::current_page();
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null !== $screen && $screen->is_block_editor() ) {
			$this->current = '';
			return '';
		}
		$found = '';
		if ( '' !== $page ) {
			foreach ( $this->products as $slug => $product ) {
				if ( $product['home']['slug'] === $page || in_array( $page, $product['screens']['pages'], true ) ) {
					$found = $slug;
					break;
				}
			}
			if ( '' === $found ) {
				foreach ( $this->screens as $slug => $settings ) {
					if ( $slug === $page ) {
						$found = $settings['product'];
						break;
					}
				}
			}
		}
		if ( '' === $found && null !== $screen ) {
			$hook = (string) ( $GLOBALS['hook_suffix'] ?? '' );
			foreach ( $this->products as $slug => $product ) {
				if ( in_array( $screen->id, $product['screens']['ids'], true ) || ( '' !== $hook && in_array( $hook, $product['screens']['hooks'], true ) ) ) {
					$found = $slug;
					break;
				}
			}
		}
		if ( '' === $found ) {
			$answer = apply_filters( 'rooster/admin/current_product', '', $screen );
			if ( is_string( $answer ) && isset( $this->products[ $answer ] ) ) {
				$found = $answer;
			}
		}
		if ( '' !== $found || null !== $screen ) {
			$this->current = $found;
		}
		return $found;
	}

	public function forget(): void {
		$this->current   = null;
		$this->visible   = array();
		$this->anchored  = array();
		$this->caps      = array();
		$this->caps_user = -1;
	}

	private function matched( array $visible, bool $addresses ): string {
		$now     = (string) ( $GLOBALS['pagenow'] ?? '' );
		$address = Request::view_ok() ? null : Request::address();
		$seen    = array();
		$carries = static function ( array $args ) use ( &$seen, $address ): bool {
			foreach ( $args as $name => $value ) {
				$name = (string) $name;
				if ( ! array_key_exists( $name, $seen ) ) {
					$seen[ $name ] = self::request_arg( $name, $address );
				}
				if ( $seen[ $name ] !== $value ) {
					return false;
				}
			}
			return true;
		};
		$best = '';
		$most = -1;
		foreach ( $visible as $id => $entry ) {
			if ( ! $entry['available'] || ! $entry['current'] || '' !== $entry['anchor'] ) {
				continue;
			}
			$score = $addresses && $entry['path'] === $now && $carries( $entry['args'] ) ? 2 * count( $entry['args'] ) + 1 : -1;
			foreach ( $entry['owns'] ?? array() as $own ) {
				if ( 2 * count( $own['args'] ) > $score && $own['path'] === $now && $carries( $own['args'] ) ) {
					$score = 2 * count( $own['args'] );
				}
			}
			if ( $score > $most ) {
				$best = (string) $id;
				$most = $score;
			}
		}
		return $best;
	}

	public function current_id( array $visible ): string {
		if ( $this->is_home( self::current_page() ) ) {
			return '';
		}
		$best = $this->matched( $visible, true );
		$best = (string) apply_filters( 'rooster/admin/current_id', $best, $visible );
		return isset( $visible[ $best ] ) ? $best : '';
	}

	public function menu_current( array $menu, array $visible ): string {
		$id = $this->current_id( $visible );
		for ( $depth = 0; '' !== $id && ! isset( $menu[ $id ] ) && $depth < 5; $depth++ ) {
			$id = (string) ( $visible[ $id ]['parent'] ?? '' );
		}
		if ( '' !== $id && isset( $menu[ $id ] ) ) {
			return $id;
		}
		return $this->is_home( self::current_page() ) ? '' : $this->matched( $menu, false );
	}

	private function is_home( string $page ): bool {
		foreach ( $this->products as $product ) {
			if ( $page === $product['home']['slug'] ) {
				return true;
			}
		}
		return false;
	}

	public function current_section( string $product, array $visible ): string {
		$page = self::current_page();
		if ( '' !== $page && $page === ( $this->products[ $product ]['home']['slug'] ?? '' ) ) {
			return '';
		}
		$id = $this->current_id( $visible );
		if ( '' !== $id ) {
			return (string) $visible[ $id ]['section'];
		}
		if ( '' === $page ) {
			return '';
		}
		$now      = (string) ( $GLOBALS['pagenow'] ?? '' );
		$sections = array();
		foreach ( $visible as $entry ) {
			if ( '' === $entry['anchor'] && $entry['path'] === $now && ( $entry['args']['page'] ?? '' ) === $page ) {
				$sections[ (string) $entry['section'] ] = true;
			}
		}
		return 1 === count( $sections ) ? (string) array_key_first( $sections ) : '';
	}
}
