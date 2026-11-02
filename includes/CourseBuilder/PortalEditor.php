<?php

namespace RoosterLMS\CourseBuilder;

use RoosterLMS\Admin\CategoryTreePage;

defined( 'ABSPATH' ) || exit;

final class PortalEditor {

	public const HANDLE = 'rooster-lms-portal-content-editor';

	public const ENTRY = 'portal-content-editor';

	public const GLOBAL_NAME = 'roosterLmsPortalEditor';

	public const SCRIPTS = array( 'wp-block-editor', 'wp-block-library', 'wp-blocks', 'wp-format-library', 'wp-api-fetch', 'wp-data', 'wp-element', 'wp-i18n', 'wp-components', 'wp-core-data', 'wp-blob' );

	public const STYLES = array( 'wp-components', 'wp-block-editor', 'wp-block-library', 'wp-block-library-theme', 'wp-edit-blocks', 'wp-format-library' );

	public const ADMIN_STYLES = array( 'common', 'forms', 'wp-reset-editor-styles' );

	public const BLOCKS = array(
		'core/paragraph',
		'core/heading',
		'core/list',
		'core/list-item',
		'core/image',
		'core/video',
		'core/audio',
		'core/file',
		'core/embed',
		'core/table',
		'core/quote',
		'core/buttons',
		'core/button',
		'core/columns',
		'core/column',
		'rooster-lms/lesson-media',
		'rooster-lms/live-lesson',
		'rooster-lms/mark-complete',
		'rooster-lms/lesson-qa',
		'rooster-lms/course-files',
		'rooster-lms/faq',
		'rooster-lms/quiz',
		'rooster-lms/assignment',
		'rooster-lms/h5p',
	);

	private static bool $prepared = false;

	public static function blocks(): array {
		$blocks = apply_filters( 'rooster_lms_portal_editor_blocks', self::BLOCKS );
		return array_values( array_unique( array_filter( (array) $blocks, static fn( $b ): bool => is_string( $b ) && 1 === preg_match( '#^[a-z0-9-]+/[a-z0-9-]+$#', $b ) ) ) );
	}

	public static function register(): string {
		if ( wp_script_is( self::HANDLE, 'registered' ) ) {
			return self::HANDLE;
		}
		$dir  = CategoryTreePage::build_dir();
		$root = untrailingslashit( wp_normalize_path( ROOSTER_LMS_DIR ) );
		if ( '' === $dir || ! str_starts_with( $dir . '/', $root . '/' ) || ! is_readable( $dir . '/' . self::ENTRY . '.js' ) || ! is_readable( $dir . '/' . self::ENTRY . '.asset.php' ) ) {
			return '';
		}
		$meta    = include $dir . '/' . self::ENTRY . '.asset.php';
		$meta    = is_array( $meta ) ? $meta : array();
		$version = is_string( $meta['version'] ?? null ) ? $meta['version'] : ROOSTER_LMS_VERSION;
		$deps    = array_values( array_unique( array_merge( self::SCRIPTS, self::block_scripts(), array_filter( (array) ( $meta['dependencies'] ?? array() ), 'is_string' ) ) ) );
		$url     = plugins_url( ltrim( substr( $dir, strlen( $root ) ), '/' ) . '/', ROOSTER_LMS_FILE );
		wp_register_script( self::HANDLE, $url . self::ENTRY . '.js', $deps, $version, array( 'in_footer' => true ) );
		wp_set_script_translations( self::HANDLE, 'rooster-lms', ROOSTER_LMS_DIR . 'languages' );
		$styles = array_values( array_unique( array_merge( self::STYLES, self::block_styles() ) ) );
		if ( is_readable( $dir . '/' . self::ENTRY . '.css' ) ) {
			wp_register_style( self::HANDLE, $url . self::ENTRY . '.css', $styles, $version );
			wp_style_add_data( self::HANDLE, 'rtl', 'replace' );
		} else {
			wp_register_style( self::HANDLE, false, $styles, $version );
		}
		return self::HANDLE;
	}

	private static function block_scripts(): array {
		$out = array();
		foreach ( self::our_blocks() as $type ) {
			foreach ( (array) $type->editor_script_handles as $handle ) {
				$out[] = (string) $handle;
			}
		}
		return $out;
	}

	private static function block_styles(): array {
		$out = array();
		foreach ( self::our_blocks() as $type ) {
			foreach ( array_merge( (array) $type->style_handles, (array) $type->editor_style_handles ) as $handle ) {
				$out[] = (string) $handle;
			}
		}
		return $out;
	}

	private static function our_blocks(): array {
		$registry = \WP_Block_Type_Registry::get_instance();
		$out      = array();
		foreach ( self::blocks() as $name ) {
			if ( str_starts_with( $name, 'rooster-lms/' ) && $registry->is_registered( $name ) ) {
				$type = $registry->get_registered( $name );
				if ( $type instanceof \WP_Block_Type ) {
					$out[] = $type;
				}
			}
		}
		return $out;
	}

	public static function prepare(): bool {
		if ( '' === self::register() ) {
			return false;
		}
		if ( ! self::$prepared ) {
			self::$prepared = true;
			wp_enqueue_script_module( '@wordpress/latex-to-mathml/loader' );
			if ( current_user_can( 'upload_files' ) && ! did_action( 'wp_enqueue_media' ) ) {
				wp_enqueue_media();
			}
			add_action( is_admin() ? 'admin_print_footer_scripts' : 'wp_print_footer_scripts', array( self::class, 'print_manifest' ), 100 );
		}
		return true;
	}

	public static function print_manifest(): void {
		wp_print_inline_script_tag( 'window.' . self::GLOBAL_NAME . ' = ' . wp_json_encode( self::manifest(), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', array( 'id' => self::HANDLE . '-manifest' ) );
	}

	public static function manifest(): array {
		self::register();
		return array(
			'handle'  => self::HANDLE,
			'scripts' => self::script_list(),
			'styles'  => self::style_list(),
			'blocks'  => self::blocks(),
			'frame'   => self::frame_styles(),
		);
	}

	public static function frame_styles(): array {
		$probe        = clone wp_styles();
		$probe->to_do = array();
		$probe->done  = array();
		$probe->all_deps( array( self::HANDLE ) );
		$out = array();
		foreach ( array_map( 'strval', $probe->to_do ) as $handle ) {
			if ( isset( wp_styles()->registered[ $handle ] ) && ( is_admin() || ! in_array( $handle, self::ADMIN_STYLES, true ) ) ) {
				$out[] = $handle;
			}
		}
		return $out;
	}

	public static function closure( \WP_Dependencies $deps, string $handle ): array {
		$probe        = clone $deps;
		$probe->to_do = array();
		$probe->done  = array();
		$probe->all_deps( array( $handle ) );
		return array_values( array_diff( array_map( 'strval', $probe->to_do ), array_map( 'strval', (array) $deps->done ) ) );
	}

	private static function src( \WP_Dependencies $deps, string $src, $ver ): string {
		if ( ! preg_match( '|^(https?:)?//|', $src ) && ! ( $deps->content_url && str_starts_with( $src, $deps->content_url ) ) ) {
			$src = $deps->base_url . $src;
		}
		if ( null !== $ver ) {
			$ver = '' === $ver || false === $ver ? $deps->default_version : $ver;
			if ( is_scalar( $ver ) && '' !== (string) $ver ) {
				$src = add_query_arg( 'ver', rawurlencode( (string) $ver ), $src );
			}
		}
		return $src;
	}

	private static function script_list(): array {
		$scripts = wp_scripts();
		$out     = array();
		foreach ( self::closure( $scripts, self::HANDLE ) as $handle ) {
			$item = $scripts->registered[ $handle ] ?? null;
			if ( null === $item ) {
				continue;
			}
			$before = array_filter(
				array(
					(string) $scripts->print_extra_script( $handle, false ),
					(string) $scripts->print_translations( $handle, false ),
					$scripts->get_inline_script_data( $handle, 'before' ),
				)
			);
			$src    = is_string( $item->src ) && '' !== $item->src ? self::src( $scripts, $item->src, $item->ver ) : '';
			$out[]  = array(
				'handle' => $handle,
				'src'    => '' === $src ? '' : (string) apply_filters( 'script_loader_src', $src, $handle ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's filter.
				'before' => implode( "\n", $before ),
				'after'  => $scripts->get_inline_script_data( $handle, 'after' ) . ( 'wp-blocks' === $handle ? '
' . self::categories_js() : '' ),
			);
		}
		if ( ! in_array( 'wp-blocks', array_column( $out, 'handle' ), true ) ) {
			array_unshift(
				$out,
				array(
					'handle' => self::HANDLE . '-categories',
					'src'    => '',
					'before' => '',
					'after'  => self::categories_js(),
				)
			);
		}
		return $out;
	}

	private static function categories_js(): string {
		$categories = get_block_categories( new \WP_Block_Editor_Context( array( 'name' => 'rooster-lms/portal-editor' ) ) );
		return '( function ( b, c, d ) { if ( ! b ) { return; } if ( b.setCategories ) { var have = b.getCategories ? b.getCategories() : []; var names = have.map( function ( x ) { return x.slug; } ); b.setCategories( have.concat( c.filter( function ( x ) { return names.indexOf( x.slug ) < 0; } ) ) ); } if ( b.unstable__bootstrapServerSideBlockDefinitions ) { b.unstable__bootstrapServerSideBlockDefinitions( d ); } } )( window.wp && window.wp.blocks, ' . wp_json_encode( $categories, JSON_HEX_TAG | JSON_HEX_AMP ) . ', ' . wp_json_encode( (object) self::server_definitions(), JSON_HEX_TAG | JSON_HEX_AMP ) . ' );';
	}

	public static function server_definitions(): array {
		$fields = array(
			'api_version'      => 'apiVersion',
			'title'            => 'title',
			'description'      => 'description',
			'icon'             => 'icon',
			'attributes'       => 'attributes',
			'provides_context' => 'providesContext',
			'uses_context'     => 'usesContext',
			'supports'         => 'supports',
			'category'         => 'category',
			'styles'           => 'styles',
			'textdomain'       => 'textdomain',
			'parent'           => 'parent',
			'ancestor'         => 'ancestor',
			'keywords'         => 'keywords',
			'example'          => 'example',
			'variations'       => 'variations',
		);
		$out    = array();
		foreach ( self::our_blocks() as $type ) {
			foreach ( $fields as $field => $key ) {
				if ( isset( $type->{ $field } ) ) {
					$out[ $type->name ][ $key ] = $type->{ $field };
				}
			}
		}
		return $out;
	}

	private static function style_list(): array {
		$styles = wp_styles();
		$out    = array();
		foreach ( self::closure( $styles, self::HANDLE ) as $handle ) {
			$item = $styles->registered[ $handle ] ?? null;
			if ( null === $item || ( ! is_admin() && in_array( $handle, self::ADMIN_STYLES, true ) ) ) {
				continue;
			}
			$href = '';
			if ( is_string( $item->src ) && '' !== $item->src ) {
				$src = $item->src;
				$rtl = $item->extra['rtl'] ?? false;
				if ( is_rtl() && 'replace' === $rtl ) {
					$suffix = (string) ( $item->extra['suffix'] ?? '' );
					$src    = str_replace( "{$suffix}.css", "-rtl{$suffix}.css", $src );
				}
				$href = (string) apply_filters( 'style_loader_src', self::src( $styles, $src, $item->ver ), $handle ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's filter.
			}
			$inline = $styles->get_data( $handle, 'after' );
			$out[]  = array(
				'handle' => $handle,
				'href'   => $href,
				'inline' => is_array( $inline ) ? implode( "\n", array_map( 'strval', $inline ) ) : '',
			);
		}
		return $out;
	}

	public static function settings( \WP_Post $post, int $user_id ): array {
		$context  = new \WP_Block_Editor_Context( array( 'post' => $post ) );
		$settings = get_block_editor_settings( array(), $context );
		$keep     = array( 'alignWide', 'colors', 'gradients', 'fontSizes', 'imageSizes', 'imageDefaultSize', 'imageDimensions', 'maxWidth', 'styles', '__experimentalFeatures', 'disableCustomColors', 'disableCustomFontSizes', 'disableCustomGradients', 'enableCustomLineHeight', 'enableCustomSpacing', 'enableCustomUnits', 'isRTL', 'maxUploadFileSize', 'allowedMimeTypes', 'titlePlaceholder', 'bodyPlaceholder' );
		$out      = array_intersect_key( $settings, array_flip( $keep ) );
		if ( ! user_can( $user_id, 'upload_files' ) ) {
			unset( $out['allowedMimeTypes'] );
		}
		return array(
			'settings'   => $out,
			'categories' => get_block_categories( $context ),
			'blocks'     => self::blocks(),
			'can_upload' => user_can( $user_id, 'upload_files' ),
		);
	}
}
