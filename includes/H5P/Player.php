<?php

namespace RoosterLMS\H5P;

use RoosterLMS\Data\Db;
use RoosterLMS\Rest\Controller;
use RoosterLMS\UI\Assets;

defined( 'ABSPATH' ) || exit;

final class Player {

	public const SCRIPT  = 'rooster-lms-h5p-player';
	public const STYLE   = 'rooster-lms-h5p-theme';
	public const WIDGETS = 'rooster-lms-h5p-widgets';

	public const DEFER = array(
		'in_footer' => true,
		'strategy'  => 'defer',
	);

	private const UI_BACK_COMPAT = '(function(){if(window.jQuery){window.jQuery.uiBackCompat=true;return;}var j;Object.defineProperty(window,"jQuery",{configurable:true,enumerable:true,get:function(){return j;},set:function(v){j=v;if(v&&v.fn){v.uiBackCompat=true;}}});})();';

	public const JQUERY_UI = array( 'jquery-ui-core', 'jquery-ui-mouse', 'jquery-ui-draggable', 'jquery-ui-droppable', 'jquery-ui-sortable', 'jquery-ui-resizable', 'jquery-ui-selectable', 'jquery-ui-slider', 'jquery-ui-tooltip', 'jquery-ui-dialog', 'jquery-touch-punch' );

	public const IFRAME_ONLY = array();

	public const RUNTIME_SHEETS = array(
		'TimelineJS' => array( 'css/timeline.css' ),
	);

	private static bool $look_printed = false;

	private static array $contents = array();

	private static array $rooster = array();

	private static array $directories = array();

	private static string $last_core = '';

	private static bool $hooked = false;

	private static bool $widgets = false;

	public static function hooks(): void {
		if ( self::$hooked ) {
			return;
		}
		self::$hooked = true;
		add_action( 'init', array( self::class, 'register_assets' ), 20 );
		add_action( 'wp_print_footer_scripts', array( self::class, 'print_integration' ), 1 );
		add_action( 'admin_print_footer_scripts', array( self::class, 'print_integration' ), 1 );
		add_filter( 'rooster/performance/delay_keep', array( self::class, 'keep_undelayed' ) );
		add_filter( 'rooster/used_css/whole_links', array( self::class, 'whole_links' ) );
		add_filter( 'rooster/used_css/mount_attributes', array( self::class, 'widget_not_a_mount' ) );
		add_filter( 'rooster/used_css/safelist', array( self::class, 'h5p_classes' ) );
	}

	public static function widget_not_a_mount( $attributes ): array {
		return array_values( array_diff( array_map( 'strval', (array) $attributes ), array( 'data-rl-widget' ) ) );
	}

	public static function h5p_classes( $patterns ): array {
		$patterns   = array_values( (array) $patterns );
		$patterns[] = '/^h5p-/';
		return array_values( array_unique( $patterns ) );
	}

	public static function whole_links( $ids ): array {
		$ids   = array_values( array_map( 'strval', (array) $ids ) );
		$ids[] = 'rooster-lms-h5p';
		return array_values( array_unique( $ids ) );
	}

	public static function keep_undelayed( $roots ): array {
		$roots = array_values( array_map( 'strval', (array) $roots ) );
		foreach ( (array) wp_scripts()->queue as $handle ) {
			if ( str_starts_with( (string) $handle, 'rooster-lms-h5p-' ) ) {
				$roots[] = (string) $handle;
			}
		}
		return $roots;
	}

	public static function register_assets(): void {
		$asset_file = ROOSTER_LMS_DIR . 'build/h5p/player.asset.php';
		$asset      = file_exists( $asset_file ) ? (array) include $asset_file : array();
		$version    = (string) ( $asset['version'] ?? ROOSTER_LMS_VERSION );
		wp_register_script( self::SCRIPT, plugins_url( 'build/h5p/player.js', ROOSTER_LMS_FILE ), (array) ( $asset['dependencies'] ?? array() ), $version, self::DEFER );
		$widgets_file  = ROOSTER_LMS_DIR . 'build/h5p/widgets.asset.php';
		$widgets_asset = file_exists( $widgets_file ) ? (array) include $widgets_file : array();
		wp_register_script( self::WIDGETS, plugins_url( 'build/h5p/widgets.js', ROOSTER_LMS_FILE ), (array) ( $widgets_asset['dependencies'] ?? array() ), (string) ( $widgets_asset['version'] ?? ROOSTER_LMS_VERSION ), self::DEFER );
		Look::register( self::STYLE, array( Assets::UI_BUTTON ) );
	}

	public static function core_styles(): array {
		return array( plugins_url( 'assets/css/h5p-core.css', ROOSTER_LMS_FILE ) );
	}

	public static function content( int $content_id ): ?array {
		$row = Db::row( 'SELECT c.id, c.title, c.parameters, c.filtered, c.params_hash, c.embed_type, c.disable, c.authors, c.source, c.year_from, c.year_to, c.license, c.license_version, c.license_extras, c.author_comments, c.changes, c.default_language, c.a11y_title, c.language, l.name, l.major_version, l.minor_version, l.fullscreen, l.embed_types FROM %i c JOIN %i l ON l.id = c.library_id WHERE c.id = %d AND c.archived_at IS NULL', Db::table( 'h5p_contents' ), Db::table( 'h5p_libraries' ), $content_id );
		return null === $row ? null : $row;
	}

	public static function dependencies( int $content_id ): array {
		$out = array();
		foreach ( Db::rows( "SELECT l.name, l.major_version, l.minor_version, l.preloaded_js, l.preloaded_css FROM %i cl JOIN %i l ON l.id = cl.library_id WHERE cl.content_id = %d AND cl.dependency_type = 'preloaded' ORDER BY cl.weight, l.id", Db::table( 'h5p_contents_libraries' ), Db::table( 'h5p_libraries' ), $content_id ) as $row ) {
			$out[] = array(
				'folder' => Paths::library_folder( (string) $row['name'], (int) $row['major_version'], (int) $row['minor_version'] ),
				'name'   => (string) $row['name'],
				'js'     => self::files( (string) $row['preloaded_js'] ),
				'css'    => self::files( (string) $row['preloaded_css'] ),
			);
		}
		return $out;
	}

	public static function assets( int $content_id ): array {
		$scripts = array();
		$styles  = array();
		$base    = Paths::url( 'libraries' ) . '/';
		foreach ( self::dependencies( $content_id ) as $dependency ) {
			foreach ( $dependency['js'] as $file ) {
				$scripts[] = $base . $dependency['folder'] . '/' . $file;
			}
			foreach ( $dependency['css'] as $file ) {
				$styles[] = $base . $dependency['folder'] . '/' . $file;
			}
		}
		return array(
			'scripts' => $scripts,
			'styles'  => $styles,
		);
	}

	public static function core_assets(): array {
		if ( ! Loader::load_core() ) {
			return array(
				'scripts' => array(),
				'styles'  => array(),
			);
		}
		$url = Loader::url( 'core' );
		return array(
			'scripts' => array_map( static fn( string $f ): string => 'js/jquery.js' === $f ? self::jquery_shim() : $url . $f, \H5PCore::$scripts ),
			'styles'  => array_map( static fn( string $f ): string => $url . $f, \H5PCore::$styles ),
		);
	}

	public static function jquery_shim(): string {
		return plugins_url( 'assets/h5p/h5p-wp-bridge.js', ROOSTER_LMS_FILE ) . '?ver=' . rawurlencode( Loader::PLUGIN_VERSION );
	}

	public static function markup( int $content_id, array $options = array() ): string {
		$row = self::content( $content_id );
		if ( null === $row || ! Engine::available() ) {
			return '';
		}
		$user_id = (int) ( $options['user_id'] ?? get_current_user_id() );
		$post    = ! empty( $options['post'] ) && $user_id > 0;
		$unit_id = (int) ( $options['unit_id'] ?? 0 );
		$item_id = (int) ( $options['item_id'] ?? 0 );
		$cycle   = (int) ( $options['cycle'] ?? 0 );
		$mode    = in_array( $options['mode'] ?? 'unit', array( 'block', 'question', 'review' ), true ) ? (string) $options['mode'] : 'unit';
		$post    = $post && in_array( $mode, array( 'unit', 'block' ), true );
		$display = (array) ( $options['display'] ?? array() );
		$assets  = self::urls( self::dependencies( $content_id ) );
		$scripts = $assets[0];
		$styles  = $assets[1];
		$state   = $post && ! empty( $options['resume'] ) ? UserData::preload( $content_id, $user_id, $unit_id, $cycle ) : array();
		if ( is_string( $options['state'] ?? null ) && '' !== $options['state'] ) {
			$state = array( 0 => array( 'state' => (string) $options['state'] ) );
		}
		if ( '' === (string) $row['filtered'] && Contents::refilter( $content_id ) ) {
			$row['filtered'] = (string) Db::value( 'SELECT filtered FROM %i WHERE id = %d', Db::table( 'h5p_contents' ), $content_id );
		}
		$json = '' !== (string) $row['filtered'] ? (string) $row['filtered'] : (string) $row['parameters'];
		$pinned = is_array( $options['pinned'] ?? null ) ? $options['pinned'] : array();
		if ( is_string( $pinned['params'] ?? null ) && '' !== $pinned['params'] && (string) ( $pinned['library'] ?? '' ) === $row['name'] . ' ' . (int) $row['major_version'] . '.' . (int) $row['minor_version'] ) {
			$json = $pinned['params'];
		}
		if ( 'question' === $mode ) {
			$json = self::locked( $json );
		}
		$type   = get_post_type_object( \RoosterLMS\Content\PostTypes::LESSON );
		$export = ! empty( $display['download'] ) && null !== $type && current_user_can( (string) $type->cap->edit_posts ) ? \RoosterLMS\Rest\DownloadRoute::url( 'h5p_export', '/h5p/contents/' . $content_id . '/export' ) : ''; // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the lesson type's own capability.

		self::$contents[ $content_id ] = array(
			'library'         => $row['name'] . ' ' . (int) $row['major_version'] . '.' . (int) $row['minor_version'],
			'jsonContent'     => $json,
			'fullScreen'      => (int) $row['fullscreen'],
			'exportUrl'       => $export,
			'embedCode'       => '',
			'resizeCode'      => '',
			'title'           => (string) $row['title'],
			'displayOptions'  => array(
				'frame'     => ! empty( $display['frame'] ),
				'export'    => '' !== $export,
				'embed'     => false,
				'copyright' => ! empty( $display['copyright'] ),
				'icon'      => false,
				'copy'      => false,
			),
			'contentUserData' => array() === $state ? array( array( 'state' => false ) ) : self::user_data_entries( $state ),
			'metadata'        => self::metadata( $row ),
			'scripts'         => $scripts,
			'styles'          => $styles,
			'url'             => Paths::url(),
		);
		self::$rooster[ $content_id ]  = array(
			'unit'  => $unit_id,
			'item'  => $item_id,
			'cycle' => $cycle,
			'mode'  => $mode,
			'post'  => $post,
			'token' => $post ? PlayerToken::make(
				array(
					'u' => $user_id,
					'n' => $unit_id,
					'i' => $item_id,
					'c' => $cycle,
					'k' => $content_id,
					'm' => $mode,
				)
			) : '',
			'url'   => $post ? rest_url( Controller::NAMESPACE . '/units/' . $unit_id . '/h5p/results' ) : '',
			'state' => $post && ! empty( $options['resume'] ) ? self::state_url( $unit_id, $item_id, $cycle, $content_id, $mode, $user_id ) : '',
			'field' => 'question' === $mode ? (string) ( $options['field'] ?? '' ) : '',
		);
		self::enqueue( $scripts, $styles );
		$iframe = in_array( (string) $row['name'], self::IFRAME_ONLY, true );
		$attrs  = ' data-content-id="' . (int) $content_id . '"';
		$inner  = $iframe
			? '<div class="h5p-iframe-wrapper"><iframe id="h5p-iframe-' . (int) $content_id . '" class="h5p-iframe"' . $attrs . ' style="height:1px" frameborder="0" scrolling="no" title="' . esc_attr( (string) $row['title'] ) . '"></iframe></div>'
			: '<div class="h5p-content"' . $attrs . '></div>';
		$entry = in_array( $mode, array( 'question', 'review' ), true )
			? wp_get_inline_script_tag(
				(string) wp_json_encode(
					array(
						'id'          => $content_id,
						'content'     => self::$contents[ $content_id ],
						'rooster'     => self::$rooster[ $content_id ],
						'directories' => self::$directories,
					),
					JSON_HEX_TAG | JSON_HEX_AMP
				),
				array(
					'type'  => 'application/json',
					'class' => 'rooster-lms-h5p-entry',
				)
			)
			: '';
		return '<div class="rooster-lms rooster-lms-h5p" data-rooster-h5p="' . (int) $content_id . '" data-mode="' . esc_attr( $mode ) . '"' . Stage::attributes( $content_id ) . \RoosterLMS\Blocks\Markup::ui_attr( 'h5p' ) . '>' . $inner . $entry . '</div>';
	}

	public static function render( int $content_id, int $user_id, string $lang, array $display = array() ): string {
		unset( $lang );
		$display['user_id'] = $user_id;
		return self::markup( $content_id, $display );
	}

	private static function state_url( int $unit_id, int $item_id, int $cycle, int $content_id, string $mode, int $user_id ): string {
		$token = PlayerToken::make(
			array(
				'u' => $user_id,
				'n' => $unit_id,
				'i' => $item_id,
				'c' => $cycle,
				'm' => $mode,
			)
		);
		unset( $content_id );
		$base = rest_url( Controller::NAMESPACE . '/units/' . $unit_id . '/h5p/state' );
		return $base . ( str_contains( $base, '?' ) ? '&' : '?' ) . 'content=:contentId&data_type=:dataType&sub=:subContentId&item=' . $item_id . '&cycle=' . $cycle . '&token=' . rawurlencode( $token );
	}

	public static function locked( string $json ): string {
		$params = json_decode( $json, true );
		if ( ! is_array( $params ) ) {
			return $json;
		}
		$params['behaviour'] = is_array( $params['behaviour'] ?? null ) ? $params['behaviour'] : array();
		$walk                = static function ( array $node ) use ( &$walk ): array {
			foreach ( $node as $key => $value ) {
				if ( is_array( $value ) ) {
					$node[ $key ] = $walk( $value );
				}
			}
			if ( isset( $node['behaviour'] ) && is_array( $node['behaviour'] ) ) {
				foreach ( array( 'enableRetry', 'enableSolutionsButton', 'enableSolution' ) as $flag ) {
					$node['behaviour'][ $flag ] = false;
				}
			}
			return $node;
		};
		return (string) wp_json_encode( $walk( $params ), Text::JSON_FLAGS );
	}

	public static function enqueue_contents( array $content_ids ): void {
		foreach ( self::dependencies_of( $content_ids ) as $dependencies ) {
			list( $scripts, $styles ) = self::urls( $dependencies );
			self::enqueue( $scripts, $styles );
			self::$widgets = true;
		}
	}

	public static function dependencies_of( array $content_ids ): array {
		$ids = array_values( array_filter( array_unique( array_map( 'intval', $content_ids ) ), static fn( int $id ): bool => $id > 0 ) );
		if ( array() === $ids ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT cl.content_id, l.name, l.major_version, l.minor_version, l.preloaded_js, l.preloaded_css FROM %i cl JOIN %i l ON l.id = cl.library_id WHERE cl.content_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ") AND cl.dependency_type = 'preloaded' ORDER BY cl.content_id, cl.weight, l.id", array_merge( array( Db::table( 'h5p_contents_libraries' ), Db::table( 'h5p_libraries' ) ), $ids ) ) as $row ) {
			$out[ (int) $row['content_id'] ][] = array(
				'folder' => Paths::library_folder( (string) $row['name'], (int) $row['major_version'], (int) $row['minor_version'] ),
				'name'   => (string) $row['name'],
				'js'     => self::files( (string) $row['preloaded_js'] ),
				'css'    => self::files( (string) $row['preloaded_css'] ),
			);
		}
		return $out;
	}

	public static function enqueue_libraries( array $dependencies, bool $widgets = false ): void {
		list( $scripts, $styles ) = self::urls( $dependencies );
		self::enqueue( $scripts, $styles );
		if ( $widgets ) {
			self::$widgets = true;
			self::enqueue_after_core( self::WIDGETS );
		}
	}

	private static function urls( array $dependencies ): array {
		$base    = Paths::url( 'libraries' ) . '/';
		$scripts = array();
		$styles  = array();
		foreach ( $dependencies as $dependency ) {
			self::$directories[ $dependency['name'] ] = $dependency['folder'];
			foreach ( $dependency['js'] as $file ) {
				$scripts[] = $base . $dependency['folder'] . '/' . $file;
			}
			foreach ( $dependency['css'] as $file ) {
				$styles[] = $base . $dependency['folder'] . '/' . $file;
			}
		}
		return array( $scripts, $styles );
	}

	private static function enqueue( array $scripts, array $styles ): void {
		$core = self::core_assets();
		$prev = array();
		foreach ( $core['scripts'] as $url ) {
			$handle = 'rooster-lms-h5p-core-' . substr( md5( $url ), 0, 10 );
			if ( ! wp_script_is( $handle, 'registered' ) ) {
				wp_register_script( $handle, $url, self::jquery_shim() === $url ? array( 'jquery' ) : $prev, Loader::PLUGIN_VERSION, self::DEFER );
			}
			wp_enqueue_script( $handle );
			$prev = array( $handle );
		}
		self::$last_core = $prev[0] ?? '';
		foreach ( $scripts as $url ) {
			$handle = 'rooster-lms-h5p-lib-' . substr( md5( $url ), 0, 10 );
			if ( ! wp_script_is( $handle, 'registered' ) ) {
				$deps = $prev;
				if ( str_contains( $url, '/jQuery.ui-' ) ) {
					$deps = array_merge( $prev, self::JQUERY_UI );
					self::defer_jquery_ui();
				}
				wp_register_script( $handle, $url, $deps, null, self::DEFER ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- the library folder is versioned.
			}
			wp_enqueue_script( $handle );
		}
		foreach ( $styles as $url ) {
			$handle = 'rooster-lms-h5p-lib-' . substr( md5( $url ), 0, 10 );
			if ( ! wp_style_is( $handle, 'registered' ) ) {
				wp_register_style( $handle, $url, array(), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- the library folder is versioned.
			}
			wp_enqueue_style( $handle );
		}
		if ( ! wp_style_is( self::STYLE, 'registered' ) ) {
			self::register_assets();
		}
		if ( ! self::$look_printed ) {
			self::$look_printed = true;
			$css                = Look::inline_css();
			if ( '' !== $css ) {
				wp_add_inline_style( self::STYLE, wp_strip_all_tags( $css ) );
			}
		}
		wp_enqueue_style( self::STYLE );
		Look::enqueue_types( array_keys( self::$directories ) );
		self::enqueue_after_core( self::SCRIPT );
	}

	private static function defer_jquery_ui(): void {
		$scripts = wp_scripts();
		$walk    = static function ( string $handle ) use ( &$walk, $scripts ): void {
			if ( 'jquery' === $handle || 'jquery-core' === $handle || 'jquery-migrate' === $handle || ! isset( $scripts->registered[ $handle ] ) || $scripts->get_data( $handle, 'strategy' ) ) {
				return;
			}
			$scripts->add_data( $handle, 'strategy', 'defer' );
			foreach ( (array) $scripts->registered[ $handle ]->deps as $dep ) {
				$walk( (string) $dep );
			}
		};
		foreach ( self::JQUERY_UI as $handle ) {
			$walk( $handle );
		}
		$before = $scripts->registered['jquery-ui-core']->extra['before'] ?? null;
		if ( is_array( $before ) ) {
			$scripts->registered['jquery-ui-core']->extra['before'] = array_map(
				static fn( $code ) => is_string( $code ) && 'jQuery.uiBackCompat = true;' === trim( $code ) ? self::UI_BACK_COMPAT : $code,
				$before
			);
		}
	}

	private static function enqueue_after_core( string $handle ): void {
		if ( ! wp_script_is( $handle, 'registered' ) ) {
			return;
		}
		if ( '' !== self::$last_core ) {
			wp_scripts()->registered[ $handle ]->deps = array_values( array_unique( array_merge( wp_scripts()->registered[ $handle ]->deps, array( self::$last_core ) ) ) );
		}
		wp_enqueue_script( $handle );
	}

	public static function integration(): array {
		$user_id = get_current_user_id();
		$core    = self::core_assets();
		$host    = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$out     = array(
			'baseUrl'                => home_url(),
			'url'                    => Paths::url(),
			'siteUrl'                => home_url(),
			'postUserStatistics'     => false,
			'ajax'                   => array(
				'setFinished'     => '',
				'contentUserData' => '',
			),
			'saveFreq'               => false,
			'theme'                  => array( 'density' => Look::density() ),
			'l10n'                   => array( 'H5P' => self::l10n() ),
			'hubIsEnabled'           => false,
			'reportingIsEnabled'     => false,
			'libraryConfig'          => null,
			'crossorigin'            => null,
			'crossoriginCacheBuster' => null,
			'pluginCacheBuster'      => '?v=' . Loader::PLUGIN_VERSION,
			'libraryUrl'             => Loader::url( 'core' ) . 'js',
			'core'                   => $core,
			'loadedJs'               => array(),
			'loadedCss'              => array(),
			'libraryDirectories'     => self::$directories,
			'contents'               => array(),
			'rooster'                => array(
				'nonce'    => wp_create_nonce( 'wp_rest' ),
				'rest'     => rest_url( Controller::NAMESPACE . '/' ),
				'contents' => array(),
			),
		);
		$layered = self::runtime_copies();
		if ( array() !== $layered ) {
			$out['rooster']['layered'] = $layered;
		}
		$out['rooster']['stage'] = Stage::config();
		if ( $user_id > 0 ) {
			$out['user'] = array(
				'name' => 'learner-' . $user_id,
				'mail' => 'learner-' . $user_id . '@' . ( '' !== $host ? $host : 'localhost' ),
			);
		}
		$save = false;
		foreach ( self::$contents as $id => $entry ) {
			$out['contents'][ 'cid-' . $id ]            = $entry;
			$out['rooster']['contents'][ 'cid-' . $id ] = self::$rooster[ $id ];
			if ( '' !== (string) self::$rooster[ $id ]['state'] ) {
				$save                           = true;
				$out['ajax']['contentUserData'] = (string) self::$rooster[ $id ]['state'];
			}
		}
		if ( $save ) {
			$out['saveFreq'] = 30;
		}
		return $out;
	}

	public static function runtime_copies(): array {
		if ( ! \RoosterLMS\UI\Assets::layered() ) {
			return array();
		}
		$out = array();
		foreach ( array_intersect_key( self::RUNTIME_SHEETS, self::$directories ) as $name => $files ) {
			foreach ( $files as $file ) {
				$path = self::$directories[ $name ] . '/' . $file;
				$key  = Bundle::build( array( $path ), 'css', true );
				if ( '' !== $key ) {
					$out[ Paths::url( 'libraries' ) . '/' . $path ] = Paths::url( Bundle::DIR ) . '/' . $key . '.css';
				}
			}
		}
		return $out;
	}

	public static function print_integration(): void {
		if ( array() === self::$contents && ! self::$widgets ) {
			return;
		}
		if ( is_admin() && Editor::prints() ) {
			return;
		}
		wp_print_inline_script_tag( self::start_code() . 'window.H5PIntegration = ' . wp_json_encode( self::integration(), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', array( 'id' => 'rooster-lms-h5p-integration' ) );
	}

	public static function start_code(): string {
		return '(function(){var h=window.H5P=window.H5P||{};h.preventInit=true;document.addEventListener("DOMContentLoaded",function(){h.rlParsed=true;if(typeof h.init==="function"){h.init(document.body);}else{h.preventInit=false;}});})();';
	}

	public static function reset(): void {
		self::$contents     = array();
		self::$rooster      = array();
		self::$directories  = array();
		self::$widgets      = false;
		self::$look_printed = false;
	}

	public static function has_widgets(): bool {
		return self::$widgets;
	}

	public static function directories(): array {
		return self::$directories;
	}

	public static function registered(): array {
		return self::$rooster;
	}

	public static function files( string $csv ): array {
		$out = array();
		foreach ( explode( ',', $csv ) as $file ) {
			$file = trim( $file );
			if ( '' !== $file && 1 === preg_match( '#^[A-Za-z0-9_./-]+$#', $file ) && ! str_contains( $file, '..' ) ) {
				$out[] = $file;
			}
		}
		return $out;
	}

	private static function user_data_entries( array $state ): array {
		$max = max( array_keys( $state ) );
		$out = array();
		for ( $i = 0; $i <= $max; $i++ ) {
			$out[ $i ] = $state[ $i ] ?? array( 'state' => false );
		}
		return $out;
	}

	private static function metadata( array $row ): array {
		$out = array( 'title' => (string) $row['title'] );
		foreach ( array( 'license', 'license_version', 'license_extras', 'source', 'year_from', 'year_to', 'author_comments', 'default_language', 'a11y_title' ) as $key ) {
			if ( null !== $row[ $key ] && '' !== (string) $row[ $key ] ) {
				$camel         = lcfirst( str_replace( ' ', '', ucwords( str_replace( '_', ' ', $key ) ) ) );
				$out[ $camel ] = is_numeric( $row[ $key ] ) ? (int) $row[ $key ] : (string) $row[ $key ];
			}
		}
		foreach ( array( 'authors', 'changes' ) as $key ) {
			$decoded = null === $row[ $key ] ? null : json_decode( (string) $row[ $key ], true );
			if ( is_array( $decoded ) ) {
				$out[ $key ] = $decoded;
			}
		}
		return $out;
	}

	public static function l10n(): array {
		return array(
			'fullscreen'                    => __( 'Fullscreen', 'rooster-lms' ),
			'disableFullscreen'             => __( 'Disable fullscreen', 'rooster-lms' ),
			'download'                      => __( 'Download', 'rooster-lms' ),
			'copyrights'                    => __( 'Rights of use', 'rooster-lms' ),
			'embed'                         => __( 'Embed', 'rooster-lms' ),
			'size'                          => __( 'Size', 'rooster-lms' ),
			'showAdvanced'                  => __( 'Show advanced', 'rooster-lms' ),
			'hideAdvanced'                  => __( 'Hide advanced', 'rooster-lms' ),
			'advancedHelp'                  => __( 'Include this script on your website if you want dynamic sizing of the embedded content:', 'rooster-lms' ),
			'copyrightInformation'          => __( 'Rights of use', 'rooster-lms' ),
			'close'                         => __( 'Close', 'rooster-lms' ),
			'title'                         => __( 'Title', 'rooster-lms' ),
			'author'                        => __( 'Author', 'rooster-lms' ),
			'year'                          => __( 'Year', 'rooster-lms' ),
			'source'                        => __( 'Source', 'rooster-lms' ),
			'license'                       => __( 'License', 'rooster-lms' ),
			'thumbnail'                     => __( 'Thumbnail', 'rooster-lms' ),
			'noCopyrights'                  => __( 'No copyright information available for this content.', 'rooster-lms' ),
			'reuse'                         => __( 'Reuse', 'rooster-lms' ),
			'reuseContent'                  => __( 'Reuse Content', 'rooster-lms' ),
			'reuseDescription'              => __( 'Reuse this content.', 'rooster-lms' ),
			'downloadDescription'           => __( 'Download this content as a H5P file.', 'rooster-lms' ),
			'copyrightsDescription'         => __( 'View copyright information for this content.', 'rooster-lms' ),
			'embedDescription'              => __( 'View the embed code for this content.', 'rooster-lms' ),
			'h5pDescription'                => __( 'Visit H5P.org to check out more cool content.', 'rooster-lms' ),
			'contentChanged'                => __( 'This content has changed since you last used it.', 'rooster-lms' ),
			'startingOver'                  => __( "You'll be starting over.", 'rooster-lms' ),
			'by'                            => __( 'by', 'rooster-lms' ),
			'showMore'                      => __( 'Show more', 'rooster-lms' ),
			'showLess'                      => __( 'Show less', 'rooster-lms' ),
			'subLevel'                      => __( 'Sublevel', 'rooster-lms' ),
			'confirmDialogHeader'           => __( 'Confirm action', 'rooster-lms' ),
			'confirmDialogBody'             => __( 'Please confirm that you wish to proceed. This action is not reversible.', 'rooster-lms' ),
			'cancelLabel'                   => __( 'Cancel', 'rooster-lms' ),
			'confirmLabel'                  => __( 'Confirm', 'rooster-lms' ),
			'licenseU'                      => __( 'Undisclosed', 'rooster-lms' ),
			'licenseCCBY'                   => __( 'Attribution', 'rooster-lms' ),
			'licenseCCBYSA'                 => __( 'Attribution-ShareAlike', 'rooster-lms' ),
			'licenseCCBYND'                 => __( 'Attribution-NoDerivs', 'rooster-lms' ),
			'licenseCCBYNC'                 => __( 'Attribution-NonCommercial', 'rooster-lms' ),
			'licenseCCBYNCSA'               => __( 'Attribution-NonCommercial-ShareAlike', 'rooster-lms' ),
			'licenseCCBYNCND'               => __( 'Attribution-NonCommercial-NoDerivs', 'rooster-lms' ),
			'licenseCC40'                   => __( '4.0 International', 'rooster-lms' ),
			'licenseCC30'                   => __( '3.0 Unported', 'rooster-lms' ),
			'licenseCC25'                   => __( '2.5 Generic', 'rooster-lms' ),
			'licenseCC20'                   => __( '2.0 Generic', 'rooster-lms' ),
			'licenseCC10'                   => __( '1.0 Generic', 'rooster-lms' ),
			'licenseGPL'                    => __( 'General Public License', 'rooster-lms' ),
			'licenseV3'                     => __( 'Version 3', 'rooster-lms' ),
			'licenseV2'                     => __( 'Version 2', 'rooster-lms' ),
			'licenseV1'                     => __( 'Version 1', 'rooster-lms' ),
			'licensePD'                     => __( 'Public Domain', 'rooster-lms' ),
			'licenseCC010'                  => __( 'CC0 1.0 Universal (CC0 1.0) Public Domain Dedication', 'rooster-lms' ),
			'licensePDM'                    => __( 'Public Domain Mark', 'rooster-lms' ),
			'licenseC'                      => __( 'Copyright', 'rooster-lms' ),
			'contentType'                   => __( 'Content Type', 'rooster-lms' ),
			'licenseExtras'                 => __( 'License Extras', 'rooster-lms' ),
			'changes'                       => __( 'Changelog', 'rooster-lms' ),
			'contentCopied'                 => __( 'Content is copied to the clipboard', 'rooster-lms' ),
			'connectionLost'                => __( 'Connection lost. Results will be stored and sent when you regain connection.', 'rooster-lms' ),
			'connectionReestablished'       => __( 'Connection reestablished.', 'rooster-lms' ),
			'resubmitScores'                => __( 'Attempting to submit stored results.', 'rooster-lms' ),
			'offlineDialogHeader'           => __( 'Your connection to the server was lost', 'rooster-lms' ),
			'offlineDialogBody'             => __( 'We were unable to send information about your completion of this task. Please check your internet connection.', 'rooster-lms' ),
			'offlineDialogRetryMessage'     => __( 'Retrying in :num....', 'rooster-lms' ),
			'offlineDialogRetryButtonLabel' => __( 'Retry now', 'rooster-lms' ),
			'offlineSuccessfulSubmit'       => __( 'Successfully submitted results.', 'rooster-lms' ),
			'mainTitle'                     => __( 'Sharing <strong>:title</strong>', 'rooster-lms' ),
			'editInfoTitle'                 => __( 'Edit info for <strong>:title</strong>', 'rooster-lms' ),
		);
	}
}
