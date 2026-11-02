<?php

namespace RoosterLMS\CourseBuilder\Portal;

use RoosterLMS\CourseBuilder\Script;
use RoosterLMS\UI\Assets;

defined( 'ABSPATH' ) || exit;

final class StyleShield {

	public const LAYER = 'rooster-lms-designer';

	public const SHIELD = 'rooster-lms-designer-shield';

	public const STYLE_ID = self::SHIELD . '-inline-css';

	public const BODY_CLASS = 'rooster-lms-designer-portal';

	public const SCOPES = array( '.rl-course-builder--portal', '.rl-ob-menu-layer', '.rl-cef-host' );

	public const MEDIA_SCOPES = array( '.media-modal', '.media-modal-backdrop', '.uploader-window', '.components-modal__screen-overlay' );

	public const MEDIA_STYLES = array( 'dashicons', 'buttons', 'mediaelement', 'wp-mediaelement', 'imgareaselect', 'media-views' );

	public const WEIGHT = ':not(#rl-shield#rl-shield#rl-shield)';

	public const IMPORTANT_TAGS = array( 'button', 'input', 'select', 'textarea', 'a', 'label', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'table', 'th', 'td', 'fieldset', 'legend', 'summary', 'img' );

	public const IMPORTANT_PROPS = array( 'background', 'border', 'border-radius', 'box-shadow', 'outline', 'color', 'font', 'letter-spacing', 'word-spacing', 'text-transform', 'text-decoration', 'text-shadow', 'text-align', 'text-indent', 'padding', 'margin', 'list-style', 'content' );

	private static bool $active = false;

	private static array $layered = array();

	public static function activate(): void {
		if ( self::$active ) {
			return;
		}
		self::$active = true;
		add_action( 'wp_print_styles', array( self::class, 'layer' ) );
		add_action( 'wp_print_footer_scripts', array( self::class, 'layer' ), 9 );
		add_filter( 'body_class', array( self::class, 'body_class' ) );
		add_filter( 'styles_inline_size_limit', '__return_zero', PHP_INT_MAX );
	}

	public static function reset(): void {
		self::$active  = false;
		self::$layered = array();
		remove_action( 'wp_print_styles', array( self::class, 'layer' ) );
		remove_action( 'wp_print_footer_scripts', array( self::class, 'layer' ), 9 );
		remove_filter( 'body_class', array( self::class, 'body_class' ) );
	}

	public static function active(): bool {
		return self::$active;
	}

	public static function handles(): array {
		$handles = apply_filters( 'rooster_lms_designer_portal_styles', array_merge( array_map( static fn( string $part ): string => 'rooster-lms-ui-' . $part, Assets::KIT ), array( Script::HANDLE ), self::MEDIA_STYLES ) );
		return array_values( array_unique( array_filter( is_array( $handles ) ? $handles : array(), static fn( $h ): bool => is_string( $h ) && '' !== $h ) ) );
	}

	public static function layer(): void {
		$styles = wp_styles();
		foreach ( self::handles() as $handle ) {
			if ( isset( self::$layered[ $handle ] ) || ! wp_style_is( $handle, 'enqueued' ) || wp_style_is( $handle, 'done' ) ) {
				continue;
			}
			$rules = array();
			foreach ( self::hrefs( $styles, $handle ) as $href ) {
				$rules[] = self::import( $href, (string) ( $styles->registered[ $handle ]->args ?? 'all' ) );
			}
			if ( array() === $rules ) {
				continue;
			}
			self::$layered[ $handle ] = true;
			$after                    = $styles->get_data( $handle, 'after' );
			if ( is_array( $after ) && array() !== $after ) {
				$styles->add_data( $handle, 'after', array_merge( array( wp_strip_all_tags( implode( "\n", $rules ) ) ), $after ) );
			} else {
				wp_add_inline_style( $handle, wp_strip_all_tags( implode( "\n", $rules ) ) );
			}
		}
		if ( isset( self::$layered[ Script::HANDLE ] ) && ! wp_style_is( self::SHIELD, 'registered' ) ) {
			wp_register_style( self::SHIELD, false, array( Script::HANDLE ), ROOSTER_LMS_VERSION );
			wp_add_inline_style( self::SHIELD, wp_strip_all_tags( self::css() ) );
			wp_enqueue_style( self::SHIELD );
		}
	}

	private static function hrefs( \WP_Styles $styles, string $handle ): array {
		$obj = $styles->registered[ $handle ] ?? null;
		if ( null === $obj || ! is_string( $obj->src ) || '' === $obj->src || ! empty( $obj->extra['conditional'] ) ) {
			return array();
		}
		$ver  = null === $obj->ver ? '' : ( $obj->ver ? $obj->ver : $styles->default_version );
		$rtl  = 'rtl' === $styles->text_direction ? ( $obj->extra['rtl'] ?? false ) : false;
		$urls = array();
		if ( 'replace' !== $rtl ) {
			$urls[] = $styles->_css_href( $obj->src, $obj->ver, $handle );
		}
		if ( $rtl ) {
			$suffix = (string) ( $obj->extra['suffix'] ?? '' );
			$urls[] = is_bool( $rtl ) || 'replace' === $rtl
				? str_replace( $suffix . '.css', '-rtl' . $suffix . '.css', $styles->_css_href( $obj->src, $ver, $handle . '-rtl' ) )
				: $styles->_css_href( (string) $rtl, $ver, $handle . '-rtl' );
		}
		return array_values( array_filter( $urls, static fn( $url ): bool => is_string( $url ) && '' !== $url ) );
	}

	public static function import( string $href, string $media ): string {
		$url   = str_replace( array( '"', '\\', "\n", "\r" ), '', esc_url_raw( str_replace( array( '&#038;', '&amp;' ), '&', $href ) ) );
		$media = '' !== $media && 'all' !== $media ? ' ' . preg_replace( '/[^a-z0-9 ():,.\-]/i', '', $media ) : '';
		return '@import url("' . $url . '") layer(' . self::LAYER . ')' . $media . ';';
	}

	public static function body_class( $classes ) {
		if ( is_array( $classes ) ) {
			$classes[] = self::BODY_CLASS;
		}
		return $classes;
	}

	public static function css(): string {
		$scope = ':where(' . implode( ', ', array_merge( self::SCOPES, self::MEDIA_SCOPES ) ) . ')';
		$any   = $scope . ' :where(:not(svg *))' . self::WEIGHT;
		$rules = array(
			$scope . self::WEIGHT . ', ' . $scope . ' :where(:not(iframe, svg *))' . self::WEIGHT . '{all:revert-layer}',
		);
		foreach ( array( '::before', '::after', '::placeholder', '::marker', '::backdrop' ) as $pseudo ) {
			$rules[] = $scope . self::WEIGHT . $pseudo . ', ' . $any . $pseudo . '{all:revert-layer}';
		}
		$tags      = $scope . ' :where(' . implode( ', ', self::IMPORTANT_TAGS ) . ')';
		$important = implode( ';', array_map( static fn( string $p ): string => $p . ':revert-layer!important', self::IMPORTANT_PROPS ) );
		$rules[]   = $tags . self::WEIGHT . '{' . $important . '}';
		$rules[] = $tags . self::WEIGHT . '::before, ' . $tags . self::WEIGHT . '::after{' . $important . '}';
		return implode( "\n", $rules );
	}
}
