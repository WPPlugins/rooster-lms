<?php

namespace Rooster\Blocks;

defined( 'ABSPATH' ) || exit;

final class Tokens {

	public const HANDLE = 'rooster-blocks-tokens';

	public const SCOPE = 'rb-tokens';

	public const ELEMENTOR = 'body[class*="elementor-kit-"]';

	public const ZERO = 'body.wp-theme-rooster';

	public static function map(): array {
		$c = static fn( string $slug ): string => '--wp--preset--color--' . $slug;
		$f = static fn( string $slug ): string => '--wp--preset--font-size--' . $slug;
		$s = static fn( string $slug ): string => '--wp--preset--spacing--' . $slug;
		$k = static fn( string $name ): string => '--wp--custom--rooster--' . $name;
		$e = static fn( string $name ): string => '--e-global-' . $name;
		$t = static fn( string $zero, string $elementor, array $theme, string $value, string $group ): array => array(
			'zero'      => $zero,
			'elementor' => $elementor,
			'theme'     => $theme,
			'default'   => $value,
			'group'     => $group,
		);
		return array(
			'color-bg'          => $t( $c( 'bg' ), '', array( $c( 'base' ), $c( 'background' ) ), '#ffffff', 'color' ),
			'color-fg'          => $t( $c( 'fg' ), $e( 'color-text' ), array( $c( 'fg' ), $c( 'contrast' ), $c( 'foreground' ) ), '#1a1a1a', 'color' ),
			'color-muted'       => $t( $c( 'muted' ), '', array(), 'color-mix(in srgb, var(--rb-color-fg) 72%, var(--rb-color-bg))', 'color' ),
			'color-subtle'      => $t( $c( 'subtle' ), '', array(), 'color-mix(in srgb, var(--rb-color-fg) 5%, var(--rb-color-bg))', 'color' ),
			'color-line'        => $t( $c( 'line' ), '', array(), 'color-mix(in srgb, var(--rb-color-fg) 16%, var(--rb-color-bg))', 'color' ),
			'color-accent'      => $t( $c( 'accent' ), $e( 'color-primary' ), array( $c( 'accent' ), $c( 'primary' ) ), '#2563eb', 'color' ),
			'color-accent-text' => $t( $c( 'accent-text' ), '', array(), 'var(--rb-color-accent)', 'color' ),
			'color-on-accent'   => $t( $c( 'on-accent' ), '', array(), '#ffffff', 'color' ),
			'color-contrast'    => $t( $c( 'contrast' ), '', array(), 'var(--rb-color-fg)', 'color' ),
			'color-success'     => $t( $c( 'success' ), '', array(), '#1f7a4a', 'color' ),
			'color-warning'     => $t( $c( 'warning' ), '', array(), '#b8860b', 'color' ),
			'color-warning-ink' => $t( $c( 'warning-ink' ), '', array(), '#896610', 'color' ),
			'color-danger'      => $t( $c( 'danger' ), '', array(), '#c1272d', 'color' ),
			'font-body'         => $t( '--wp--preset--font-family--body', $e( 'typography-text-font-family' ), array( '--wp--preset--font-family--body' ), 'inherit', 'type' ),
			'font-heading'      => $t( '--wp--preset--font-family--heading', $e( 'typography-primary-font-family' ), array( '--wp--preset--font-family--heading' ), 'inherit', 'type' ),
			'weight-heading'    => $t( '', $e( 'typography-primary-font-weight' ), array(), '600', 'type' ),
			'leading-body'      => $t( $k( 'leading--body' ), $e( 'typography-text-line-height' ), array(), '1.5', 'type' ),
			'leading-heading'   => $t( $k( 'leading--heading' ), $e( 'typography-primary-line-height' ), array(), '1.15', 'type' ),
			'text-sm'           => $t( $f( 'sm' ), '', array( $f( 'sm' ), $f( 'small' ) ), '0.875rem', 'type' ),
			'text-md'           => $t( $f( 'md' ), $e( 'typography-text-font-size' ), array( $f( 'md' ), $f( 'medium' ) ), '1rem', 'type' ),
			'text-lg'           => $t( $f( 'lg' ), '', array( $f( 'lg' ), $f( 'large' ) ), '1.125rem', 'type' ),
			'text-xl'           => $t( $f( 'xl' ), '', array( $f( 'xl' ), $f( 'x-large' ) ), '1.5rem', 'type' ),
			'text-2xl'          => $t( $f( '2-xl' ), $e( 'typography-primary-font-size' ), array( $f( '2-xl' ), $f( 'xx-large' ) ), '2rem', 'type' ),
			'space-1'           => $t( $s( '1' ), '', array(), '0.25rem', 'space' ),
			'space-2'           => $t( $s( '2' ), '', array(), '0.5rem', 'space' ),
			'space-3'           => $t( $s( '3' ), '', array(), '0.75rem', 'space' ),
			'space-4'           => $t( $s( '4' ), '', array(), '1rem', 'space' ),
			'space-5'           => $t( $s( '5' ), '', array(), '1.5rem', 'space' ),
			'space-6'           => $t( $s( '6' ), '', array(), '2rem', 'space' ),
			'space-7'           => $t( $s( '7' ), '', array(), '3rem', 'space' ),
			'space-8'           => $t( $s( '8' ), '', array(), '4rem', 'space' ),
			'space-9'           => $t( $s( '9' ), '', array(), '6rem', 'space' ),
			'radius'            => $t( $k( 'shape--card' ), '', array(), '0.5rem', 'shape' ),
			'radius-button'     => $t( $k( 'shape--button' ), '', array(), '0.375rem', 'shape' ),
			'radius-control'    => $t( $k( 'shape--control' ), '', array(), '0.375rem', 'shape' ),
			'radius-chip'       => $t( $k( 'shape--chip' ), '', array(), '999px', 'shape' ),
			'radius-media'      => $t( $k( 'shape--media' ), '', array(), '0.375rem', 'shape' ),
			'focus-ring'        => $t( $k( 'focus-ring' ), '', array(), '0 0 0 3px color-mix(in srgb, var(--rb-color-accent) 35%, transparent)', 'shape' ),
		);
	}

	public static function scoped( array $token ): bool {
		return '' !== $token['elementor'] && str_starts_with( $token['zero'], '--wp--preset--' );
	}

	public static function chain( array $steps, string $last ): string {
		$steps = array_values( array_unique( array_filter( $steps, static fn( $step ): bool => '' !== $step ) ) );
		$out   = $last;
		foreach ( array_reverse( $steps ) as $step ) {
			$out = 'var(' . $step . ', ' . $out . ')';
		}
		return $out;
	}

	public static function rules(): array {
		$out = array(
			'base'      => array(),
			'elementor' => array(),
			'zero'      => array(),
		);
		foreach ( self::map() as $name => $token ) {
			$var = '--rb-' . $name;
			if ( ! self::scoped( $token ) ) {
				$out['base'][ $var ] = self::chain( array_merge( array( $token['zero'], $token['elementor'] ), $token['theme'] ), $token['default'] );
				continue;
			}
			$out['base'][ $var ]      = self::chain( $token['theme'], $token['default'] );
			$out['elementor'][ $var ] = self::chain( array_merge( array( $token['elementor'] ), $token['theme'] ), $token['default'] );
			$out['zero'][ $var ]      = self::chain( array_merge( array( $token['zero'], $token['elementor'] ), $token['theme'] ), $token['default'] );
		}
		return $out;
	}

	public static function sheet(): string {
		$selectors = array(
			'base'      => ':where(.' . self::SCOPE . ')',
			'elementor' => ':where(' . self::ELEMENTOR . ') :where(.' . self::SCOPE . ')',
			'zero'      => ':where(' . self::ZERO . ') :where(.' . self::SCOPE . ')',
		);
		$css = "/*\n * Rooster blocks: the token layer (generated from includes/Tokens.php by tools/blocks-tokens.php; never edit).\n"
			. " * Each --rb-* token resolves to Rooster Zero's preset, else Elementor's kit global on an Elementor page, else a\n"
			. " * block theme's preset, else the package's default. A block reads the tokens on its root, class ." . self::SCOPE . ".\n */\n";
		foreach ( self::rules() as $rule => $declarations ) {
			if ( array() === $declarations ) {
				continue;
			}
			$css .= $selectors[ $rule ] . " {\n";
			foreach ( $declarations as $var => $value ) {
				$css .= "\t" . $var . ': ' . $value . ";\n";
			}
			$css .= "}\n";
		}
		return $css;
	}

	public static function register(): bool {
		if ( wp_style_is( self::HANDLE, 'registered' ) ) {
			return true;
		}
		$url = Library::url();
		if ( '' === $url ) {
			return false;
		}
		return wp_register_style( self::HANDLE, $url . '/assets/tokens.css', array(), Library::VERSION );
	}

	public static function enqueue(): void {
		if ( self::register() ) {
			wp_enqueue_style( self::HANDLE );
		}
	}
}
