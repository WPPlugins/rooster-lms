<?php

namespace Rooster\Admin;

defined( 'ABSPATH' ) || exit;

final class Library {

	public const VERSION = '0.104.1';

	public const HANDLE = 'rooster-admin-chrome';

	public const VIEW_HANDLE = 'rooster-admin-view';

	public const ENGINE_WHERE_A_TABLE_IS = '0.101.0';

	private static string $dir = '';

	private static string $url = '';

	private static ?Registry $registry = null;

	public static function boot( string $dir, string $url = '' ): void {
		if ( null !== self::$registry || ( wp_doing_ajax() && ! is_user_logged_in() ) ) {
			return;
		}
		self::registry_boot( $dir, $url );
		add_action( 'admin_menu', array( HomePage::class, 'admin_menu' ), 9 );
		add_action( 'admin_menu', array( SettingsScreen::class, 'admin_menu' ), 9 );
		add_action( 'admin_enqueue_scripts', array( HomePage::class, 'enqueue_menu_css' ) );
		add_filter( 'custom_menu_order', array( HomePage::class, 'custom_menu_order' ) );
		add_filter( 'menu_order', array( HomePage::class, 'menu_order' ), 100 );
		add_action( 'admin_head', array( self::class, 'early_scheme' ), 0 );
		add_action( 'in_admin_header', array( Chrome::class, 'print' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ), 20 );
		add_action( 'admin_footer', array( Chrome::class, 'palette' ) );
		add_action( 'admin_footer', array( Chrome::class, 'dialogs' ) );
		add_action( 'admin_footer', array( Chrome::class, 'speculation_rules' ) );
		add_action( 'admin_footer', array( Icons::class, 'print_sprite' ), 99 );
		add_filter( 'admin_body_class', array( self::class, 'body_class' ) );
		add_action( 'admin_bar_menu', array( Toolbar::class, 'add' ), 41 );
		add_action( 'admin_enqueue_scripts', array( Toolbar::class, 'style' ) );
		foreach ( array( 'activated_plugin', 'deactivated_plugin', 'switch_theme' ) as $hook ) {
			add_action( $hook, array( Toolbar::class, 'forget' ) );
		}
		add_filter( 'admin_body_class', array( Guidance::class, 'body_class' ) );
		add_action( 'admin_enqueue_scripts', array( Guidance::class, 'enqueue' ), 21 );
		foreach ( array( 'admin_notices', 'network_admin_notices', 'user_admin_notices' ) as $hook ) {
			add_action( $hook, array( Notices::class, 'hold' ), PHP_INT_MIN );
		}
		add_action( 'all_admin_notices', array( Notices::class, 'hold' ), PHP_INT_MAX );
		add_action( 'in_admin_footer', array( Notices::class, 'finish' ), PHP_INT_MIN );
	}

	public static function rest( string $dir, string $url = '' ): void {
		self::$dir = rtrim( str_replace( '\\', '/', $dir ), '/' );
		self::$url = rtrim( $url, '/' );
		require_once self::$dir . '/includes/Prefs.php';
		require_once self::$dir . '/includes/Rest.php';
		Rest::routes();
	}

	public static function builders( string $dir, string $url = '' ): void {
		if ( '' === self::$dir ) {
			self::$dir = rtrim( str_replace( '\\', '/', $dir ), '/' );
			self::$url = '' !== $url ? rtrim( $url, '/' ) : self::url_of( self::$dir );
		}
		foreach ( array( 'Colour', 'Markup', 'Icons', 'Prefs', 'Request', 'Ui', 'Fields', 'States', 'Guidance', 'Filters', 'Export' ) as $class ) {
			require_once self::$dir . '/includes/' . $class . '.php';
		}
		self::front_sprite();
	}

	public static function front_sprite(): void {
		if ( Icons::storefront() && ! has_action( 'wp_footer', array( Icons::class, 'print_front_sprite' ) ) ) {
			add_action( 'wp_footer', array( Icons::class, 'print_front_sprite' ), 99 );
		}
	}

	public static function ensure_registry(): Registry {
		if ( null === self::$registry ) {
			self::registry_boot( self::$dir, self::$url );
		}
		return self::$registry;
	}

	private static function registry_boot( string $dir, string $url ): void {
		self::$dir = rtrim( str_replace( '\\', '/', $dir ), '/' );
		self::$url = '' !== $url ? rtrim( $url, '/' ) : self::url_of( self::$dir );
		foreach ( array( 'Colour', 'Markup', 'Icons', 'Prefs', 'Request', 'Personas', 'Registry', 'Chrome', 'HomePage', 'SettingsScreen', 'Toolbar', 'Rest', 'Feedback', 'Welcome', 'Ui', 'Board', 'Fields', 'States', 'Guidance', 'Filters', 'Export', 'Notices' ) as $class ) {
			require_once self::$dir . '/includes/' . $class . '.php';
		}
		require_once self::$dir . '/includes/helpers.php';
		require_once self::$dir . '/includes/adapters/RoosterLms.php';
		require_once self::$dir . '/includes/adapters/RoosterOne.php';
		Adapters\RoosterLms::register();
		self::$registry = new Registry();
		do_action( 'rooster/admin/register', self::$registry );
	}

	public static function registry(): ?Registry {
		return self::$registry;
	}

	private static string $front_product = '';

	public static function front_product( string $slug ): void {
		self::$front_product = sanitize_key( $slug );
	}

	public static function product(): string {
		$product = null !== self::$registry ? self::$registry->current_product() : '';
		return '' !== $product ? $product : self::$front_product;
	}

	public static function rebuild(): ?Registry {
		if ( null === self::$registry ) {
			return null;
		}
		self::$registry = new Registry();
		do_action( 'rooster/admin/register', self::$registry );
		Prefs::forget();
		return self::$registry;
	}

	public static function booted(): bool {
		return null !== self::$registry;
	}

	public static function dir(): string {
		return self::$dir;
	}

	public static function url(): string {
		return self::$url;
	}

	public static function asset( string $path ): string {
		return self::$url . '/' . ltrim( $path, '/' );
	}

	public static function url_of( string $dir ): string {
		$dir    = rtrim( wp_normalize_path( $dir ), '/' );
		$real   = rtrim( wp_normalize_path( (string) realpath( $dir ) ), '/' );
		$themes = array(
			array( get_stylesheet_directory(), get_stylesheet_directory_uri() ),
			array( get_template_directory(), get_template_directory_uri() ),
		);
		foreach ( $themes as [ $root, $url ] ) {
			$url = rtrim( $url, '/' );
			foreach ( array_unique( array( rtrim( wp_normalize_path( $root ), '/' ), rtrim( wp_normalize_path( (string) realpath( $root ) ), '/' ) ) ) as $candidate ) {
				foreach ( array( $dir, $real ) as $path ) {
					if ( '' !== $candidate && '' !== $path && str_starts_with( $path . '/', $candidate . '/' ) ) {
						return $url . substr( $path, strlen( $candidate ) );
					}
				}
			}
		}
		return rtrim( plugins_url( '', $dir . '/rooster-admin.php' ), '/' );
	}

	public static function body_class( $classes ): string {
		$classes = is_string( $classes ) ? $classes : '';
		$product = self::$registry ? self::$registry->current_product() : '';
		if ( '' === $product ) {
			return $classes;
		}
		$theme = Prefs::theme( get_current_user_id() );
		return $classes . ' rooster-admin-has-chrome rooster-admin-product-' . sanitize_html_class( $product ) . ( 'dark' === $theme ? ' rooster-admin-dark' : ( 'auto' === $theme ? ' rooster-admin-scheme-auto' : '' ) );
	}

	public static function early_scheme(): void {
		if ( null === self::$registry || '' === self::$registry->current_product() ) {
			return;
		}
		$theme = Prefs::theme( get_current_user_id() );
		if ( 'dark' === $theme || 'auto' === $theme ) {
			printf( '<meta name="color-scheme" content="%s" />' . "\n", esc_attr( 'dark' === $theme ? 'dark' : 'light dark' ) );
		}
	}

	public static function scheme_css( string $theme ): string {
		if ( 'dark' === $theme ) {
			return 'html{background:#09090b}';
		}
		return 'auto' === $theme ? '@media (prefers-color-scheme: dark){html{background:#09090b}}' : '';
	}

	public static function rooster_page(): bool {
		if ( null === self::$registry ) {
			return false;
		}
		if ( '' !== self::$registry->current_product() ) {
			return true;
		}
		$page = isset( $GLOBALS['plugin_page'] ) && is_string( $GLOBALS['plugin_page'] ) ? $GLOBALS['plugin_page'] : '';
		return '' !== $page && in_array( $page, Request::pages( self::$registry ), true );
	}

	public static function suffix(): string {
		return defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? '' : '.min';
	}

	public static function enqueue(): void {
		$registry = self::$registry;
		if ( null === $registry ) {
			return;
		}
		self::register_assets();
		$view = Request::view_data( $registry );
		$signs = (bool) apply_filters( 'rooster_admin_view_script', self::rooster_page(), function_exists( 'get_current_screen' ) ? get_current_screen() : null );
		$data  = 'var roosterAdminView = ' . wp_json_encode( $view, JSON_HEX_TAG | JSON_HEX_AMP ) . ';';
		if ( '' === $registry->current_product() ) {
			if ( $signs ) {
				wp_enqueue_script( self::VIEW_HANDLE );
				wp_add_inline_script( self::VIEW_HANDLE, $data, 'before' );
			}
			return;
		}
		wp_enqueue_style( self::HANDLE, self::asset( 'assets/chrome' . self::suffix() . '.css' ), array(), self::VERSION );
		wp_add_inline_style( self::HANDLE, wp_strip_all_tags( Colour::css( $registry ) ) );
		$canvas = self::scheme_css( Prefs::theme( get_current_user_id() ) );
		if ( '' !== $canvas ) {
			wp_add_inline_style( self::HANDLE, $canvas );
		}
		$slug = $registry->current_product();
		$file = 'assets/adopt-' . $slug . self::suffix() . '.css';
		if ( is_file( self::$dir . '/' . $file ) ) {
			wp_enqueue_style( self::HANDLE . '-' . $slug, self::asset( $file ), array( self::HANDLE ), self::VERSION );
		}
		if ( SettingsScreen::is_current() ) {
			wp_enqueue_style( 'wp-color-picker' );
			wp_enqueue_script( 'wp-color-picker' );
			$chrome = wp_scripts()->query( self::HANDLE );
			if ( $chrome && ! in_array( 'wp-color-picker', $chrome->deps, true ) ) {
				$chrome->deps[] = 'wp-color-picker';
			}
		}
		wp_enqueue_script( self::HANDLE );
		if ( $signs ) {
			wp_add_inline_script( self::HANDLE, $data, 'before' );
		}
		wp_add_inline_script( self::HANDLE, 'var roosterAdminChrome = ' . wp_json_encode( Chrome::script_data( $registry ), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
		if ( self::engine_everywhere() ) {
			wp_enqueue_script( 'rooster-admin-table' );
		}
		wp_enqueue_script(
			'rooster-admin-select',
			self::asset( 'assets/select' . self::suffix() . '.js' ),
			array( self::HANDLE ),
			self::VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	public static function engine_everywhere(): bool {
		foreach ( array( 'rooster_admin_candidates', 'rooster_admin_copies' ) as $list ) {
			foreach ( is_array( $GLOBALS[ $list ] ?? null ) ? $GLOBALS[ $list ] : array() as $copy ) {
				$version = is_array( $copy ) ? (string) ( $copy[0] ?? '' ) : (string) $copy;
				if ( 1 === preg_match( '/^\d+\.\d+\.\d+/', $version ) && version_compare( $version, self::ENGINE_WHERE_A_TABLE_IS, '<' ) ) {
					return true;
				}
			}
		}
		return false;
	}

	public static function table_engine(): void {
		if ( ! is_admin() ) {
			return;
		}
		if ( null !== self::$registry ) {
			self::register_assets();
		}
		wp_enqueue_script( 'rooster-admin-table' );
	}

	private static function register_assets(): void {
		if ( wp_script_is( 'rooster-admin-table', 'registered' ) ) {
			return;
		}
		wp_register_style( self::HANDLE, self::asset( 'assets/chrome' . self::suffix() . '.css' ), array(), self::VERSION );
		wp_register_script(
			self::HANDLE,
			self::asset( 'assets/chrome' . self::suffix() . '.js' ),
			array(),
			self::VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_register_script(
			self::VIEW_HANDLE,
			self::asset( 'assets/view' . self::suffix() . '.js' ),
			array(),
			self::VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_register_script(
			'rooster-admin-table',
			self::asset( 'assets/table' . self::suffix() . '.js' ),
			array(),
			self::VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_register_script(
			'rooster-admin-table-twin',
			self::asset( 'assets/table-twin' . self::suffix() . '.js' ),
			array( self::HANDLE, 'rooster-admin-table' ),
			self::VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_register_script(
			'rooster-admin-table-edit',
			self::asset( 'assets/table-edit' . self::suffix() . '.js' ),
			array( 'rooster-admin-table' ),
			self::VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_register_script(
			'rooster-admin-table-local',
			self::asset( 'assets/table-local' . self::suffix() . '.js' ),
			array( 'rooster-admin-table' ),
			self::VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_register_script(
			'rooster-admin-table-totals',
			self::asset( 'assets/table-totals' . self::suffix() . '.js' ),
			array( 'rooster-admin-table-local' ),
			self::VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_register_script(
			'rooster-admin-table-counts',
			self::asset( 'assets/table-counts' . self::suffix() . '.js' ),
			array( 'rooster-admin-table-local' ),
			self::VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_register_style( Filters::HANDLE, self::asset( 'assets/filters' . self::suffix() . '.css' ), array( self::HANDLE ), self::VERSION );
		wp_register_style( 'rooster-admin-table-cards', self::asset( 'assets/table-cards' . self::suffix() . '.css' ), array( self::HANDLE ), self::VERSION );
		wp_register_style( 'rooster-admin-timeline', self::asset( 'assets/timeline' . self::suffix() . '.css' ), array( self::HANDLE ), self::VERSION );
		wp_register_script(
			Filters::HANDLE,
			self::asset( 'assets/filters' . self::suffix() . '.js' ),
			array(),
			self::VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_register_script(
			'rooster-admin-board',
			self::asset( 'assets/board' . self::suffix() . '.js' ),
			array( self::HANDLE ),
			self::VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_register_script(
			'rooster-admin-table-size',
			self::asset( 'assets/table-size' . self::suffix() . '.js' ),
			array(),
			self::VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_register_script(
			'rooster-admin-panel',
			self::asset( 'assets/panel' . self::suffix() . '.js' ),
			array( self::HANDLE ),
			self::VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_register_script(
			'rooster-admin-windows',
			self::asset( 'assets/windows' . self::suffix() . '.js' ),
			array( self::HANDLE ),
			self::VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_register_style( 'rooster-admin-row-menu', self::asset( 'assets/row-menu' . self::suffix() . '.css' ), array( self::HANDLE ), self::VERSION );
		wp_register_script(
			'rooster-admin-row-menu',
			self::asset( 'assets/row-menu' . self::suffix() . '.js' ),
			array(),
			self::VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_register_style( 'rooster-admin-picker', self::asset( 'assets/picker' . self::suffix() . '.css' ), array( self::HANDLE ), self::VERSION );
		wp_register_script(
			'rooster-admin-picker',
			self::asset( 'assets/picker' . self::suffix() . '.js' ),
			array( self::HANDLE ),
			self::VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_register_script(
			'rooster-admin-fields',
			self::asset( 'assets/fields' . self::suffix() . '.js' ),
			array( self::HANDLE ),
			self::VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		foreach ( array( 'tab-panels' => array( self::HANDLE ), 'chips' => array( self::HANDLE ), 'schema-form' => array( self::HANDLE, 'rooster-admin-tab-panels', 'rooster-admin-chips' ), 'repeater' => array( self::HANDLE ) ) as $part => $deps ) {
			wp_register_style( 'rooster-admin-' . $part, self::asset( 'assets/' . $part . self::suffix() . '.css' ), array( self::HANDLE ), self::VERSION );
			wp_register_script(
				'rooster-admin-' . $part,
				self::asset( 'assets/' . $part . self::suffix() . '.js' ),
				$deps,
				self::VERSION,
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);
		}
		wp_add_inline_script( 'rooster-admin-tab-panels', 'window.roosterAdminTabsL10n = ' . wp_json_encode( array( 'attention' => __( 'needs attention', 'rooster-lms' ) ), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
		wp_add_inline_script( 'rooster-admin-chips', 'window.roosterAdminChipsL10n = ' . wp_json_encode( self::chips_words(), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
		wp_add_inline_script( 'rooster-admin-schema-form', 'window.roosterAdminSchemaFormL10n = ' . wp_json_encode( self::schema_form_words(), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
		require_once dirname( __DIR__ ) . '/table-engine.php';
		wp_add_inline_script( 'rooster-admin-table-edit', 'window.roosterTableEditLabels = ' . wp_json_encode( rooster_table_edit_labels() ) . ';', 'before' );
		wp_add_inline_script( Filters::HANDLE, 'window.roosterTableFiltersConf = ' . wp_json_encode( rooster_table_filters_conf() ) . ';', 'before' );
	}

	public static function off_chrome(): bool {
		return is_admin() && ! wp_doing_ajax() && did_action( 'admin_enqueue_scripts' ) > 0 && null !== self::$registry && '' === self::$registry->current_product();
	}

	public static function table_assets( array $parts = array(), array $icons = array() ): void {
		if ( ! self::island_style() ) {
			return;
		}
		wp_enqueue_script( 'rooster-admin-table' );
		$handles = array(
			'local'    => 'rooster-admin-table-local',
			'edit'     => 'rooster-admin-table-edit',
			'move'     => 'rooster-admin-board',
			'filters'  => Filters::HANDLE,
			'counts'   => 'rooster-admin-table-counts',
			'totals'   => 'rooster-admin-table-totals',
			'cards'    => 'rooster-admin-table-cards',
			'twin'     => 'rooster-admin-table-twin',
			'row-menu' => 'rooster-admin-row-menu',
			'picker'   => 'rooster-admin-picker',
		);
		foreach ( array_intersect_key( $handles, array_flip( $parts ) ) as $part => $handle ) {
			if ( 'cards' === $part ) {
				wp_enqueue_style( $handle );
				continue;
			}
			wp_enqueue_script( $handle );
			if ( in_array( $part, array( 'filters', 'row-menu', 'picker' ), true ) ) {
				wp_enqueue_style( $handle );
			}
		}
		if ( in_array( 'twin', $parts, true ) ) {
			Icons::need( array( 'chevron-down', 'check', 'minus' ) );
		}
		if ( in_array( 'row-menu', $parts, true ) ) {
			Icons::need( array( 'ellipsis-vertical' ) );
		}
		if ( in_array( 'picker', $parts, true ) ) {
			Icons::need( array( 'chevron-right', 'x', 'search' ) );
		}
		Icons::need( $icons );
		if ( in_array( 'move', $parts, true ) && '' === self::$registry->current_product() && ! self::$board_words ) {
			self::$board_words = true;
			wp_add_inline_script( 'rooster-admin-board', 'window.roosterAdminBoardWords = ' . wp_json_encode( Chrome::board_words() ) . ';', 'before' );
		}
	}

	public static function part( string $part ): void {
		if ( ! in_array( $part, array( 'tab-panels', 'chips', 'schema-form', 'repeater' ), true ) || ! self::island_style() ) {
			return;
		}
		wp_enqueue_script( 'rooster-admin-' . $part );
		wp_enqueue_style( 'rooster-admin-' . $part );
	}

	public static function schema_form_assets( array $icons = array() ): void {
		if ( ! self::island_style() ) {
			return;
		}
		States::enqueue();
		foreach ( array( 'tab-panels', 'chips', 'schema-form' ) as $part ) {
			self::part( $part );
		}
		Icons::need( array_merge( array( 'chevron-down', 'x', 'circle-alert', 'braces' ), $icons ) );
	}

	public static function chips_words(): array {
		return array(
			/* translators: %s: the value a chip holds. */
			'remove'  => __( 'Remove %s', 'rooster-lms' ),
			/* translators: %s: the values added, joined by commas. */
			'added'   => __( 'Added %s', 'rooster-lms' ),
			/* translators: %s: the value removed. */
			'removed' => __( 'Removed %s', 'rooster-lms' ),
			/* translators: %s: the value that is already a chip. */
			'already' => __( 'Already in the list: %s', 'rooster-lms' ),
			/* translators: 1: the most chips allowed, 2: what they are, in the plural ("keywords"). */
			'upTo'    => __( 'Up to %1$d %2$s', 'rooster-lms' ),
			'item'    => __( 'item', 'rooster-lms' ),
			'items'   => __( 'items', 'rooster-lms' ),
		);
	}

	public static function schema_form_words(): array {
		return array(
			'none'         => __( '—', 'rooster-lms' ),
			/* translators: %d: an item's place in its list, from 1. */
			'item'         => __( 'item %d', 'rooster-lms' ),
			'hasError'     => __( 'has an error', 'rooster-lms' ),
			/* translators: %s: the parser's message. */
			'notJson'      => __( 'Not valid JSON: %s', 'rooster-lms' ),
			'unsaved'      => __( 'Unsaved', 'rooster-lms' ),
			'discardTitle' => __( 'Discard the changes?', 'rooster-lms' ),
			'discardBody'  => __( 'The changes you made are not saved.', 'rooster-lms' ),
			'discard'      => __( 'Discard changes', 'rooster-lms' ),
			'keep'         => __( 'Keep editing', 'rooster-lms' ),
		);
	}

	public static function picker_assets(): void {
		if ( ! self::island_style() ) {
			return;
		}
		wp_enqueue_script( 'rooster-admin-picker' );
		wp_enqueue_style( 'rooster-admin-picker' );
		Icons::need( array( 'chevron-right', 'x', 'search' ) );
	}

	public static function island_style(): bool {
		if ( null === self::$registry || ! is_admin() ) {
			return false;
		}
		self::register_assets();
		wp_enqueue_style( self::HANDLE );
		return true;
	}

	private static bool $board_words = false;
}
