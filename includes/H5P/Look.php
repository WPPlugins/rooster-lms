<?php

namespace RoosterLMS\H5P;

use RoosterLMS\Core\Settings;
use RoosterLMS\UI\Theme;
use RoosterLMS\UI\Tokens;

defined( 'ABSPATH' ) || exit;

final class Look {

	public const CORE  = 'rooster-lms-h5p-core';
	public const TYPE  = 'rooster-lms-h5p-look-';
	public const SCOPE = '.rooster-lms-h5p,.rooster-lms-quiz__widget,.h5p-confirmation-dialog-background';

	public const CHOICES = array(
		'h5p_look'    => array( 'rooster', 'theme', 'compact' ),
		'h5p_corners' => array( 'preset', 'square', 'soft', 'round' ),
		'h5p_density' => array( 'preset', 'comfortable', 'compact' ),
		'h5p_buttons' => array( 'preset', 'filled', 'outline' ),
	);

	public const TYPES = array(
		'H5P.ArithmeticQuiz'    => 'arithmeticquiz',
		'H5P.BranchingScenario' => 'branchingscenario',
		'H5P.Crossword'         => 'crossword',
		'H5P.Dictation'         => 'dictation',
		'H5P.FindTheWords'      => 'findthewords',
		'H5P.ImagePair'         => 'imagepair',
		'H5P.ImageSequencing'   => 'imagesequencing',
		'H5P.PersonalityQuiz'   => 'personalityquiz',
		'H5P.SortParagraphs'    => 'sortparagraphs',
		'H5P.Timeline'          => 'timeline',
	);

	private const CORNERS = array(
		'square' => array(
			'--rl-h5p-r-button'  => '0',
			'--rl-h5p-r-control' => '0',
			'--rl-h5p-r-card'    => '0',
			'--rl-h5p-r-panel'   => '0',
			'--rl-h5p-r-media'   => '0',
			'--rl-h5p-r-chip'    => '0',
		),
		'round'  => array(
			'--rl-h5p-r-button'  => '999px',
			'--rl-h5p-r-control' => '1rem',
			'--rl-h5p-r-card'    => '1.5rem',
			'--rl-h5p-r-panel'   => '1.5rem',
			'--rl-h5p-r-media'   => '1rem',
			'--rl-h5p-r-chip'    => '999px',
		),
	);

	public static function choices(): array {
		$look    = self::setting( 'h5p_look' );
		$corners = self::setting( 'h5p_corners' );
		$density = self::setting( 'h5p_density' );
		$buttons = self::setting( 'h5p_buttons' );
		$out     = array(
			'look'    => $look,
			'corners' => 'preset' === $corners ? ( 'theme' === $look ? 'theme' : 'soft' ) : $corners,
			'density' => 'preset' === $density ? ( 'compact' === $look ? 'compact' : 'comfortable' ) : $density,
			'buttons' => 'preset' === $buttons ? 'filled' : $buttons,
		);
		if ( Theme::designs() ) {
			$out['corners'] = 'theme' === $look ? 'theme' : 'soft';
			$out['buttons'] = 'filled';
		}
		return $out;
	}

	public static function properties(): array {
		$c   = self::choices();
		$out = array();
		if ( 'theme' === $c['look'] ) {
			$primary                  = Tokens::theme_primary();
			$out['--rl-h5p-cta']      = 'var(--wp--preset--color--primary,var(--wp--preset--color--accent-1,var(--wp--preset--color--accent,var(--rl-primary))))';
			$out['--rl-h5p-cta-fg']   = '' !== $primary ? Tokens::readable_on( $primary ) : 'var(--rl-primary-fg)';
			$out['--rl-h5p-fg']       = 'var(--wp--preset--color--fg,var(--wp--preset--color--contrast,var(--rl-card-fg)))';
			$out['--rl-h5p-bg']       = 'var(--wp--preset--color--bg,var(--wp--preset--color--base,var(--rl-card)))';
			$out['--rl-h5p-subtle']   = 'var(--wp--preset--color--subtle,color-mix(in srgb,var(--rl-h5p-fg) 5%,var(--rl-h5p-bg)))';
			$out['--rl-h5p-line']     = 'var(--wp--preset--color--line,color-mix(in srgb,var(--rl-h5p-fg) 12%,var(--rl-h5p-bg)))';
			$out['--rl-h5p-font']     = 'inherit';
			$out['--rl-h5p-frame']    = '0';
			$out['--rl-h5p-frame-bg'] = 'transparent';
		}
		$fix = self::cta_fix();
		if ( '' !== $fix ) {
			$out['--rl-h5p-cta'] = $fix;
		}
		$ink = self::ink_fix();
		if ( '' !== $ink ) {
			$out['--rl-h5p-cta-ink'] = $ink;
		}
		if ( 'theme' === $c['corners'] ) {
			foreach ( array( 'button', 'control', 'card', 'panel', 'media', 'chip' ) as $role ) {
				$out[ '--rl-h5p-r-' . $role ] = 'var(--wp--custom--rooster--shape--' . $role . ',var(--rl-shape-' . $role . '))';
			}
		} elseif ( isset( self::CORNERS[ $c['corners'] ] ) ) {
			$out = array_merge( $out, self::CORNERS[ $c['corners'] ] );
		}
		if ( 'compact' === $c['density'] ) {
			$out['--rl-h5p-density'] = '0.75';
		}
		if ( 'outline' === $c['buttons'] ) {
			$out['--rl-h5p-btn-bg']   = 'transparent';
			$out['--rl-h5p-btn-fg']   = 'var(--rl-h5p-cta-ink)';
			$out['--rl-h5p-btn-line'] = 'var(--rl-h5p-cta-ink)';
		}
		$out   = apply_filters( 'rooster_lms_h5p_look', $out, $c );
		$clean = array();
		foreach ( is_array( $out ) ? $out : array() as $name => $value ) {
			$name  = (string) $name;
			$value = is_scalar( $value ) ? trim( (string) $value ) : '';
			if ( 1 === preg_match( '/^--rl-h5p-[a-z0-9-]+$/', $name ) && '' !== $value && 1 !== preg_match( '/[;{}<>\\\\]|\/\*/', $value ) ) {
				$clean[ $name ] = $value;
			}
		}
		return $clean;
	}

	public static function cta_fix(): string {
		$base = self::cta_base();
		$rgb  = self::channels( $base );
		if ( null === $rgb ) {
			return '';
		}
		$light = '#fff' === Tokens::readable_on( $base );
		$text  = $light ? array( 255, 255, 255 ) : array( 30, 30, 30 );
		if ( self::contrast( $rgb, $text ) >= 4.5 ) {
			return '';
		}
		for ( $step = 1; $step <= 20; $step++ ) {
			$mix = array_map( static fn( int $v ): int => (int) round( $light ? $v * ( 1 - $step * 0.03 ) : $v + ( 255 - $v ) * $step * 0.03 ), $rgb );
			if ( self::contrast( $mix, $text ) >= 4.5 ) {
				return vsprintf( '#%02x%02x%02x', $mix );
			}
		}
		return '';
	}

	public static function ink_fix(): string {
		$rgb = self::channels( self::cta_base() );
		if ( null === $rgb ) {
			return '';
		}
		$white = array( 255, 255, 255 );
		$sheet = array_map( static fn( int $v ): int => (int) round( $v * 0.78 + 9 * 0.22 ), $rgb );
		if ( self::contrast( $sheet, $white ) >= 4.5 ) {
			return '';
		}
		for ( $step = 1; $step <= 30; $step++ ) {
			$mix = array_map( static fn( int $v ): int => (int) round( $v * ( 1 - $step * 0.03 ) ), $rgb );
			if ( self::contrast( $mix, $white ) >= 4.5 ) {
				return vsprintf( '#%02x%02x%02x', $mix );
			}
		}
		return '';
	}

	private static function cta_base(): string {
		if ( Theme::designs() ) {
			return '';
		}
		$setting = (string) Settings::get( 'ui_primary' );
		if ( 'theme' === self::setting( 'h5p_look' ) || 'theme' === $setting ) {
			return Tokens::theme_primary();
		}
		return 'rooster' === $setting ? Tokens::DEFAULT_PRIMARY : (string) sanitize_hex_color( $setting );
	}

	public static function contrast( array $a, array $b ): float {
		$lum = static function ( array $c ): float {
			$l = array_map( static fn( int $v ): float => $v / 255 <= 0.03928 ? $v / 255 / 12.92 : ( ( $v / 255 + 0.055 ) / 1.055 ) ** 2.4, $c );
			return 0.2126 * $l[0] + 0.7152 * $l[1] + 0.0722 * $l[2];
		};
		$x   = $lum( $a );
		$y   = $lum( $b );
		return ( max( $x, $y ) + 0.05 ) / ( min( $x, $y ) + 0.05 );
	}

	private static function channels( string $hex ): ?array {
		$hex = ltrim( trim( $hex ), '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		if ( 6 !== strlen( $hex ) || ! ctype_xdigit( $hex ) ) {
			return null;
		}
		return array( (int) hexdec( substr( $hex, 0, 2 ) ), (int) hexdec( substr( $hex, 2, 2 ) ), (int) hexdec( substr( $hex, 4, 2 ) ) );
	}

	public static function inline_css(): string {
		$css = '';
		foreach ( self::properties() as $name => $value ) {
			$css .= $name . ':' . $value . ';';
		}
		return '' === $css ? '' : self::SCOPE . '{' . rtrim( $css, ';' ) . '}';
	}

	public static function density(): string {
		return 'compact' === self::choices()['density'] ? 'medium' : 'large';
	}

	public static function register( string $look_handle, array $look_deps ): void {
		self::register_file( self::CORE, 'assets/css/h5p-core.css', array() );
		self::register_file( $look_handle, 'assets/css/h5p-rooster-one.css', array_merge( array( self::CORE ), $look_deps ) );
	}

	public static function enqueue_types( array $names ): void {
		foreach ( array_intersect_key( self::TYPES, array_flip( $names ) ) as $file ) {
			$handle = self::TYPE . $file;
			if ( ! wp_style_is( $handle, 'registered' ) ) {
				self::register_file( $handle, 'assets/css/h5p/' . $file . '.css', array( Player::STYLE ) );
			}
			wp_enqueue_style( $handle );
		}
	}

	private static function register_file( string $handle, string $file, array $deps ): void {
		$path  = ROOSTER_LMS_DIR . $file;
		$mtime = @filemtime( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing file only loses the suffix.
		wp_register_style( $handle, plugins_url( $file, ROOSTER_LMS_FILE ), $deps, ROOSTER_LMS_VERSION . ( false === $mtime ? '' : '.' . $mtime ) );
		if ( is_readable( $path ) ) {
			wp_style_add_data( $handle, 'path', $path );
		}
	}

	private static function setting( string $key ): string {
		$value = (string) Settings::get( $key );
		return in_array( $value, self::CHOICES[ $key ], true ) ? $value : self::CHOICES[ $key ][0];
	}
}
