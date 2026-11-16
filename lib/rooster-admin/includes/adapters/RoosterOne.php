<?php

namespace Rooster\Admin\Adapters;

use Rooster\Admin\Prefs;
use Rooster\Admin\Registry;

defined( 'ABSPATH' ) || exit;

final class RoosterOne {

	public const PRODUCT = 'rooster-one';

	private const ONE_REGISTRY = '\AIEO_Capability_Registry';
	private const ONE_DMM      = '\AIEO_DMM';
	private const ONE_PERSONAS = '\AIEO_Personas';

	private const COLOUR = '#1e63ce';

	private const PINS_META   = 'aieo_welcome_pins';
	private const CARD_PREFIX = 'card__';
	private const TAB_PREFIX  = 'tab__';

	private const PERSONAS_META    = 'aieo_personas';
	private const PERSONAS_AT_META = 'aieo_personas_at';
	private const LAYOUT_METAS     = array( 'aieo_welcome_group_order', 'aieo_welcome_card_cols' );

	private const HOME_GROUP = 'home';
	private const HOME_LABEL = 'Start';

	private const FALLBACK_SECTION = 'tools';

	public const INDEX_PAGE = 'welcome';

	public static function registry_present(): bool {
		return class_exists( self::ONE_REGISTRY ) && class_exists( self::ONE_DMM ) && defined( 'AIEO_CAPABILITY' );
	}

	public static function id_of_row( string $id ): string {
		$id = str_replace( ':', '/', trim( $id ) );
		return '' === $id || 1 !== preg_match( '/^[a-z0-9][a-z0-9_\/.-]{0,99}$/', $id ) ? '' : self::PRODUCT . '/' . $id;
	}

	public static function id_of( string $old, ?array $rows = null ): string {
		$old = trim( $old );
		if ( str_starts_with( $old, self::CARD_PREFIX ) ) {
			$rest = substr( $old, strlen( self::CARD_PREFIX ) );
			$at   = strrpos( $rest, '__' );
			if ( false === $at || 0 === $at ) {
				return '';
			}
			$page   = substr( $rest, 0, $at );
			$anchor = substr( $rest, $at + 2 );
			$rows   = $rows ?? self::rows();
			foreach ( $rows as $id => $row ) {
				if ( 'tool' === (string) ( $row['kind'] ?? '' ) && $page === (string) ( $row['page'] ?? '' ) ) {
					$url = (string) ( $row['url'] ?? '' );
					if ( str_ends_with( $url, '#' . $anchor ) || str_ends_with( $url, '#aieo-card-' . $anchor ) ) {
						return self::id_of_row( (string) $id );
					}
				}
			}
			return '';
		}
		if ( str_starts_with( $old, self::TAB_PREFIX ) ) {
			$rest = substr( $old, strlen( self::TAB_PREFIX ) );
			$at   = strrpos( $rest, '__' );
			if ( false === $at || 0 === $at ) {
				return '';
			}
			return self::id_of_row( 'tab:' . substr( $rest, 0, $at ) . ':' . substr( $rest, $at + 2 ) );
		}
		return 1 === preg_match( '/^[a-z0-9][a-z0-9_-]{0,60}$/', $old ) ? self::id_of_row( $old ) : '';
	}

	private static function rows(): array {
		return self::registry_present() ? (array) call_user_func( array( self::ONE_REGISTRY, 'all' ) ) : array();
	}

	private static function welcome(): array {
		if ( ! class_exists( 'AIEO_Forms' ) || ! method_exists( 'AIEO_Forms', 'definitions' ) ) {
			return array();
		}
		$defs = \AIEO_Forms::definitions();
		$form = is_array( $defs['forms']['welcome'] ?? null ) ? $defs['forms']['welcome'] : array();
		if ( array() === $form ) {
			return array();
		}
		$blocks = array();
		foreach ( is_array( $form['blocks'] ?? null ) ? $form['blocks'] : array() as $block ) {
			if ( ! is_array( $block ) || '' === (string) ( $block['x'] ?? '' ) ) {
				continue;
			}
			$blocks[] = array(
				'title' => (string) $block['x'],
				'lede'  => (string) ( $block['lede'] ?? '' ),
				'body'  => is_array( $block['body'] ?? null ) ? $block['body'] : array(),
			);
		}
		return array(
			'hero'    => (string) ( $form['hero'] ?? '' ),
			'title'   => (string) ( $form['title'] ?? '' ),
			'intro'   => array_values( array_filter( array( (string) ( $form['intro'] ?? '' ), (string) ( $form['intro_tail'] ?? '' ) ) ) ),
			'punch'   => (string) ( $form['punch'] ?? '' ),
			'caution' => is_array( $form['caution'] ?? null ) ? $form['caution'] : array(),
			'blocks'  => $blocks,
		);
	}

	private static function pro_active(): bool {
		return self::registry_present() && 'free' !== (string) call_user_func( array( self::ONE_REGISTRY, 'site_tier' ) );
	}

	public static function product(): array {
		$dmm    = self::registry_present() ? call_user_func( array( self::ONE_DMM, 'instance' ) ) : null;
		$groups = null !== $dmm ? (array) $dmm->get_group_definitions() : array();
		$within = null !== $dmm && method_exists( $dmm, 'get_section_definitions' ) ? (array) $dmm->get_section_definitions() : array();
		usort( $groups, static fn ( $a, $b ): int => (int) ( $a['priority'] ?? 0 ) <=> (int) ( $b['priority'] ?? 0 ) );
		$sections = array();
		foreach ( $groups as $group ) {
			$id = (string) ( $group['id'] ?? '' );
			if ( '' === $id ) {
				continue;
			}
			$named  = array();
			$stacks = array();
			foreach ( (array) ( $within[ $id ] ?? array() ) as $column ) {
				$key = is_array( $column ) ? (string) ( $column['id'] ?? '' ) : '';
				if ( '' === $key ) {
					continue;
				}
				$named[ $key ] = wp_specialchars_decode( (string) ( $column['label'] ?? $key ), ENT_QUOTES );
				if ( ! empty( $column['stacks'] ) && array() !== $stacks ) {
					$stacks[ count( $stacks ) - 1 ][] = $key;
				} else {
					$stacks[] = array( $key );
				}
			}
			$colour          = (string) ( $group['colour'] ?? $group['color'] ?? '' );
			$sections[ $id ] = array(
				'label'  => self::HOME_GROUP === $id ? self::HOME_LABEL : wp_specialchars_decode( (string) ( $group['label'] ?? $id ), ENT_QUOTES ),
				'colour' => 1 === preg_match( '/^#[0-9a-fA-F]{6}$/', $colour ) ? strtolower( $colour ) : '#a1a1aa',
				'icon'   => '' !== (string) ( $group['icon'] ?? '' ) ? (string) $group['icon'] : 'layout-grid',
				'groups' => $named,
				'stacks' => $stacks,
			);
		}
		if ( ! isset( $sections[ self::FALLBACK_SECTION ] ) ) {
			$sections[ self::FALLBACK_SECTION ] = array(
				'label'  => 'Tools',
				'colour' => '#a1a1aa',
				'icon'   => 'wrench',
			);
		}
		$pro = self::pro_active();
		return array(
			'slug'      => self::PRODUCT,
			'name'      => 'Rooster One',
			'words'     => array( 'Rooster', 'One' ),
			'colour'    => self::COLOUR,
			'version'   => defined( 'AIEO_VERSION' ) ? (string) AIEO_VERSION : '',
			'strapline' => __( 'The e-shop Manager: catalogue, pricing, storefront, SEO, insights and promotion on one page.', 'rooster-lms' ),
			'welcome'   => self::welcome(),
			'links'     => array(
				'manual'   => 'https://rooster.systems/category/en/documentation/rooster-one/',
				'help'     => 'https://rooster.systems/help-and-support/',
				'feedback' => 'https://rooster.systems/help-and-support/feedback/',
				'chat'     => 'https://invite.viber.com/?g2=AQBLYG4uDl%2B7a1bwZ7%2FJ%2Bw6MeguHY3TT2Id2N%2FwfC%2F%2FnzlWGnVxA0eJPIk8L%2F4B%2B',
				'review'   => 'https://wordpress.org/support/plugin/ai-eshop-optimizer/reviews/#new-post',
				'product'  => 'https://rooster.systems/',
				'directory' => 'https://wordpress.org/plugins/ai-eshop-optimizer/',
				'pro'      => 'https://rooster.systems/',
			),
			'tier'      => array(
				'label'  => $pro ? _x( 'Pro', 'the tier pill', 'rooster-lms' ) : _x( 'Free', 'the tier pill', 'rooster-lms' ),
				'on'     => $pro,
				'detail' => '',
			),
			'home'      => array(
				'parent'     => 'ai-eshop-optimizer',
				'slug'       => 'rooster-one-home',
				'capability' => defined( 'AIEO_CAPABILITY' ) ? (string) AIEO_CAPABILITY : 'manage_options',
			),
			'sections'  => $sections,
			'audiences' => self::audiences(),
			'screens'   => array(
				'pages' => array( 'ai-eshop-dmm', 'ai-eshop-optimizer', 'ai-eshop-chat' ),
				'ids'   => array(),
			),
		);
	}

	public static function audiences(): array {
		if ( ! class_exists( self::ONE_PERSONAS ) ) {
			return array();
		}
		$out = array();
		foreach ( (array) call_user_func( array( self::ONE_PERSONAS, 'defs' ) ) as $code => $persona ) {
			$out[ (string) $code ] = array(
				'label'    => wp_specialchars_decode( (string) ( $persona['label'] ?? $code ), ENT_QUOTES ),
				'sentence' => wp_specialchars_decode( (string) ( $persona['sentence'] ?? '' ), ENT_QUOTES ),
				'all'      => in_array( '*', (array) ( $persona['likely'] ?? array() ), true ),
			);
		}
		return $out;
	}

	public static function in_nav( string $page_id ): bool {
		if ( '' === $page_id || ! self::registry_present() ) {
			return true;
		}
		$module = call_user_func( array( call_user_func( array( self::ONE_DMM, 'instance' ) ), 'get_module' ), $page_id );
		return ! ( is_object( $module ) && method_exists( $module, 'appears_in_nav' ) ) || (bool) $module->appears_in_nav();
	}

	public static function audiences_of( string $id, string $group, string $section ): array {
		$sets = self::persona_sets();
		if ( array() === $sets['codes'] ) {
			return array();
		}
		if ( in_array( $group, $sets['never_demoted'], true ) ) {
			return $sets['codes'];
		}
		$gs     = '' !== $section ? $group . '/' . $section : '';
		$mapped = ( '' !== $id && isset( $sets['mapped_ids'][ $id ] ) ) || ( '' !== $group && isset( $sets['mapped'][ $group ] ) ) || ( '' !== $gs && isset( $sets['mapped'][ $gs ] ) );
		if ( ! $mapped ) {
			return $sets['codes'];
		}
		$for = array();
		foreach ( $sets['codes'] as $code ) {
			$d = $sets['defs'][ $code ];
			if ( $d['all'] || ( '' !== $id && isset( $d['ids'][ $id ] ) ) || ( '' !== $group && isset( $d['targets'][ $group ] ) ) || ( '' !== $gs && isset( $d['targets'][ $gs ] ) ) ) {
				$for[] = $code;
			}
		}
		return $for;
	}

	private static function persona_sets(): array {
		static $sets = null;
		if ( null !== $sets ) {
			return $sets;
		}
		$sets = array(
			'codes'         => array(),
			'defs'          => array(),
			'mapped'        => array(),
			'mapped_ids'    => array(),
			'never_demoted' => class_exists( self::ONE_PERSONAS ) && defined( self::ONE_PERSONAS . '::NEVER_DEMOTED' ) ? array_map( 'strval', (array) constant( self::ONE_PERSONAS . '::NEVER_DEMOTED' ) ) : array( 'home', 'tools', 'setup' ),
		);
		if ( ! class_exists( self::ONE_PERSONAS ) ) {
			return $sets;
		}
		foreach ( (array) call_user_func( array( self::ONE_PERSONAS, 'defs' ) ) as $code => $d ) {
			$code    = (string) $code;
			$targets = array();
			$all     = false;
			foreach ( array_merge( (array) ( $d['core'] ?? array() ), (array) ( $d['likely'] ?? array() ) ) as $t ) {
				$t = (string) $t;
				if ( '*' === $t ) {
					$all = true;
				} elseif ( '' !== $t ) {
					$targets[ $t ]          = true;
					$sets['mapped'][ $t ] = true;
				}
			}
			$ids = array();
			foreach ( (array) ( $d['ids'] ?? array() ) as $i ) {
				$i = (string) $i;
				if ( '' !== $i ) {
					$ids[ $i ]                = true;
					$sets['mapped_ids'][ $i ] = true;
				}
			}
			$sets['codes'][]        = $code;
			$sets['defs'][ $code ] = array(
				'all'     => $all,
				'ids'     => $ids,
				'targets' => $targets,
			);
		}
		return $sets;
	}

	public static function map_row( array $row, bool $pro_active, string $capability, string $section = '', array $audiences = array(), bool $listed = true ): ?array {
		$kind = array( 'page' => 'page', 'tab' => 'tab', 'tool' => 'card' )[ (string) ( $row['kind'] ?? '' ) ] ?? '';
		$id   = self::id_of_row( (string) ( $row['id'] ?? '' ) );
		if ( '' === $kind || '' === $id ) {
			return null;
		}
		$available = 'pro' !== (string) ( $row['tier'] ?? 'free' ) || $pro_active;
		$group     = (string) ( $row['group'] ?? '' );
		return array(
			'id'           => $id,
			'kind'         => $kind,
			'product'      => self::PRODUCT,
			'section'      => '' !== $group ? $group : self::FALLBACK_SECTION,
			'group'        => '' !== $section ? $section : (string) ( $row['section'] ?? '' ),
			'title'        => (string) ( $row['label'] ?? $row['id'] ),
			'description'  => (string) ( $row['description'] ?? '' ),
			'url'          => (string) ( $row['url'] ?? '' ),
			'icon'         => (string) ( $row['icon'] ?? '' ),
			'capabilities' => array( $capability ),
			'keywords'     => array_values( array_filter( explode( ' ', (string) ( $row['keywords'] ?? '' ) ) ) ),
			'audiences'    => $audiences,
			'listed'       => $listed,
			'available'    => $available,
			'badge'        => $available ? '' : 'Pro',
			'parent'       => 'page' !== $kind ? self::id_of_row( (string) ( $row['page'] ?? '' ) ) : '',
			'owns'         => is_array( $row['owns'] ?? null ) ? $row['owns'] : array(),
		);
	}

	public static function entries(): array {
		$pro    = self::pro_active();
		$cap    = defined( 'AIEO_CAPABILITY' ) ? (string) AIEO_CAPABILITY : 'manage_options';
		$rows   = self::rows();
		$in_nav = array();
		$out    = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$kind = (string) ( $row['kind'] ?? '' );
			$page = 'page' === $kind ? (string) ( $row['id'] ?? '' ) : (string) ( $row['page'] ?? '' );
			if ( self::INDEX_PAGE === $page ) {
				continue;
			}
			if ( ! isset( $in_nav[ $page ] ) ) {
				$in_nav[ $page ] = self::in_nav( $page );
			}
			$above        = is_array( $rows[ $page ] ?? null ) ? $rows[ $page ] : array();
			$group        = self::group_alias( '' !== (string) ( $row['group'] ?? '' ) ? (string) $row['group'] : (string) ( $above['group'] ?? '' ) );
			$section      = '' !== (string) ( $row['section'] ?? '' ) ? (string) $row['section'] : (string) ( $above['section'] ?? '' );
			$row['group'] = $group;
			$entry        = self::map_row( $row, $pro, $cap, $section, self::audiences_of( (string) ( $row['id'] ?? '' ), $group, $section ), $in_nav[ $page ] );
			if ( null !== $entry ) {
				$out[] = $entry;
			}
		}
		foreach ( self::link_entries( $pro, $cap ) as $entry ) {
			$out[] = $entry;
		}
		return self::with_pages( $out );
	}

	public static function group_alias( string $group ): string {
		if ( '' === $group || ! self::registry_present() ) {
			return $group;
		}
		$dmm = call_user_func( array( self::ONE_DMM, 'instance' ) );
		return method_exists( $dmm, 'resolve_group_alias' ) ? (string) $dmm->resolve_group_alias( $group ) : $group;
	}

	public static function with_pages( array $rows ): array {
		$ids = array_fill_keys( array_map( static fn( array $row ): string => (string) $row['id'], $rows ), true );
		return array_values( array_filter( $rows, static fn( array $row ): bool => Registry::PAGE === $row['kind'] || isset( $ids[ (string) $row['parent'] ] ) ) );
	}

	private static function link_entries( bool $pro_active, string $capability ): array {
		if ( ! self::registry_present() ) {
			return array();
		}
		$dmm = call_user_func( array( self::ONE_DMM, 'instance' ) );
		if ( ! method_exists( $dmm, 'get_nav_link_items' ) ) {
			return array();
		}
		$out = array();
		foreach ( (array) $dmm->get_nav_link_items() as $item ) {
			if ( ! is_array( $item ) || '' === (string) ( $item['id'] ?? '' ) || '' === (string) ( $item['url'] ?? '' ) ) {
				continue;
			}
			$id    = (string) $item['id'];
			$group = self::group_alias( (string) ( $item['group'] ?? '' ) );
			$entry = self::map_row(
				array(
					'id'          => $id,
					'label'       => wp_specialchars_decode( (string) ( $item['label'] ?? $id ), ENT_QUOTES ),
					'kind'        => 'page',
					'page'        => '',
					'group'       => $group,
					'tier'        => 'free',
					'url'         => (string) $item['url'],
					'description' => '',
					'icon'        => (string) ( $item['icon'] ?? '' ),
				),
				$pro_active,
				$capability,
				(string) ( $item['section'] ?? '' ),
				self::audiences_of( $id, $group, (string) ( $item['section'] ?? '' ) )
			);
			if ( null !== $entry ) {
				$out[] = $entry;
			}
		}
		return $out;
	}

	public static function migrate_pins( int $user_id ): array {
		if ( $user_id <= 0 || ! self::registry_present() ) {
			return array();
		}
		$old = get_user_meta( $user_id, self::PINS_META, true );
		if ( ! is_array( $old ) || array() === $old ) {
			return array();
		}
		$rows = self::rows();
		$pins = Prefs::migrate( $user_id, self::PRODUCT, array_values( array_filter( $old, 'is_string' ) ), static fn ( string $token ): string => self::id_of( $token, $rows ) );
		delete_user_meta( $user_id, self::PINS_META );
		return $pins;
	}

	public static function migrate_prefs( int $user_id ): void {
		if ( $user_id <= 0 || ! self::registry_present() ) {
			return;
		}
		self::migrate_pins( $user_id );
		if ( (int) get_user_meta( $user_id, self::PERSONAS_AT_META, true ) > 0 ) {
			$codes = get_user_meta( $user_id, self::PERSONAS_META, true );
			if ( is_array( $codes ) && array() !== $codes ) {
				$registry = \Rooster\Admin\Library::registry();
				$product  = null !== $registry ? $registry->product( self::PRODUCT ) : null;
				$clean    = null !== $product ? \Rooster\Admin\Personas::clean( $product, array_values( array_filter( $codes, 'is_string' ) ) ) : array();
				if ( array() !== $clean && array() === (array) Prefs::get( $user_id, Prefs::AUDIENCES, self::PRODUCT, array() ) ) {
					Prefs::set( $user_id, Prefs::AUDIENCES, $clean, self::PRODUCT );
				}
			}
			delete_user_meta( $user_id, self::PERSONAS_META );
			delete_user_meta( $user_id, self::PERSONAS_AT_META );
		}
		foreach ( self::LAYOUT_METAS as $meta ) {
			if ( '' !== (string) get_user_meta( $user_id, $meta, true ) ) {
				delete_user_meta( $user_id, $meta );
			}
		}
	}

	public static function register_product( Registry $registry ): void {
		if ( ! self::registry_present() ) {
			return;
		}
		$registry->register_product( self::product() );
		$registry->register_entries( self::entries() );
	}
}
