<?php

namespace Rooster\Blocks;

defined( 'ABSPATH' ) || exit;

final class Kses {

	public const FILTER = 'rooster_blocks_allowed_html';

	public const ARIA = array( 'activedescendant', 'atomic', 'autocomplete', 'busy', 'checked', 'colcount', 'colindex', 'colspan', 'controls', 'current', 'describedby', 'description', 'details', 'disabled', 'errormessage', 'expanded', 'flowto', 'haspopup', 'hidden', 'invalid', 'keyshortcuts', 'label', 'labelledby', 'level', 'live', 'modal', 'multiline', 'multiselectable', 'orientation', 'owns', 'placeholder', 'posinset', 'pressed', 'readonly', 'relevant', 'required', 'roledescription', 'rowcount', 'rowindex', 'rowspan', 'selected', 'setsize', 'sort', 'valuemax', 'valuemin', 'valuenow', 'valuetext' );

	private static ?array $base = null;

	public static function allowed(): array {
		if ( null === self::$base ) {
			self::$base = self::build();
		}
		$allowed = apply_filters( 'rooster_blocks_allowed_html', self::$base );
		return is_array( $allowed ) ? $allowed : self::$base;
	}

	public static function print( string $html ): void {
		foreach ( self::parts( $html ) as list( $kind, $part ) ) {
			if ( 'script' === $kind ) {
				self::script( $part, true );
			} elseif ( 'style' === $kind ) {
				echo self::style( $part ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by style(): its tag through wp_kses(), its CSS through strip_tags(), as core prints custom CSS.
			} else {
				echo wp_kses( $part, self::allowed() );
			}
		}
	}

	public static function escape( string $html ): string {
		ob_start();
		self::print( $html );
		return (string) ob_get_clean();
	}

	public static function parts( string $html ): array {
		if ( false === stripos( $html, '<style' ) && false === stripos( $html, '<script' ) ) {
			return array( array( 'html', $html ) );
		}
		$out = array();
		foreach ( (array) preg_split( '#(<(script|style)\b[^>]*>.*?</\2\s*>)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE ) as $i => $part ) {
			$part = (string) $part;
			switch ( $i % 3 ) {
				case 0:
					if ( '' !== $part ) {
						$out[] = array( 'html', $part );
					}
					break;
				case 1:
					$out[] = array( 0 === stripos( $part, '<script' ) ? 'script' : 'style', $part );
					break;
			}
		}
		return $out;
	}

	public static function style( string $element ): string {
		if ( 1 !== preg_match( '#^<style\b([^>]*)>(.*)</style\s*>$#is', $element, $m ) ) {
			return '';
		}
		$open = wp_kses(
			'<style' . $m[1] . '>',
			array(
				'style' => array(
					'id'     => true,
					'media'  => true,
					'class'  => true,
					'nonce'  => true,
					'data-*' => true,
				),
			)
		);
		return $open . strip_tags( $m[2] ) . '</style>'; // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- core's escape of CSS in a style element (wp_custom_css_cb()); wp_strip_all_tags() would trim it.
	}

	public static function script( string $element, bool $print = false ): string {
		if ( 1 !== preg_match( '#^(<script\b[^>]*>)(.*)</script\s*>$#is', $element, $m ) ) {
			return '';
		}
		$tag = new \WP_HTML_Tag_Processor( $m[1] . '</script>' );
		if ( ! $tag->next_tag( 'script' ) || null !== $tag->get_attribute( 'src' ) ) {
			return '';
		}
		$attributes = array();
		foreach ( (array) $tag->get_attribute_names_with_prefix( '' ) as $name ) {
			$value = $tag->get_attribute( $name );
			if ( in_array( $name, array( 'id', 'type', 'nonce' ), true ) || str_starts_with( $name, 'data-' ) ) {
				$attributes[ $name ] = true === $value ? true : (string) $value;
			}
		}
		$script = rtrim( wp_get_inline_script_tag( $m[2], $attributes ), "\n" );
		if ( $print ) {
			echo $script; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core's inline-script tag (wp_get_inline_script_tag()), its attributes filtered above.
			return '';
		}
		return $script;
	}

	private static function build(): array {
		$set  = static fn( array $names ): array => array_fill_keys( $names, true );
		$draw = array( 'fill', 'fill-opacity', 'fill-rule', 'clip-rule', 'clip-path', 'mask', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'stroke-dasharray', 'stroke-dashoffset', 'stroke-miterlimit', 'stroke-opacity', 'opacity', 'transform', 'vector-effect', 'color', 'display', 'visibility' );
		$tags = array(
			'form'     => $set( array( 'action', 'method', 'enctype', 'accept-charset', 'novalidate', 'target', 'name', 'autocomplete', 'rel' ) ),
			'input'    => $set( array( 'type', 'name', 'value', 'placeholder', 'checked', 'disabled', 'readonly', 'required', 'min', 'max', 'step', 'minlength', 'maxlength', 'pattern', 'size', 'multiple', 'accept', 'autocomplete', 'autofocus', 'inputmode', 'list', 'form', 'alt', 'src', 'width', 'height', 'enterkeyhint', 'spellcheck', 'dirname' ) ),
			'select'   => $set( array( 'name', 'multiple', 'required', 'disabled', 'size', 'autocomplete', 'form' ) ),
			'option'   => $set( array( 'value', 'selected', 'disabled', 'label' ) ),
			'optgroup' => $set( array( 'label', 'disabled' ) ),
			'textarea' => $set( array( 'name', 'rows', 'cols', 'placeholder', 'required', 'disabled', 'readonly', 'maxlength', 'minlength', 'wrap', 'autocomplete', 'form', 'spellcheck' ) ),
			'button'   => $set( array( 'type', 'name', 'value', 'disabled', 'form', 'formaction', 'formmethod', 'formnovalidate', 'formtarget', 'popovertarget', 'popovertargetaction' ) ),
			'label'    => $set( array( 'for', 'form' ) ),
			'fieldset' => $set( array( 'disabled', 'name', 'form' ) ),
			'legend'   => array(),
			'datalist' => array(),
			'output'   => $set( array( 'for', 'name', 'form' ) ),
			'progress' => $set( array( 'value', 'max' ) ),
			'meter'    => $set( array( 'value', 'min', 'max', 'low', 'high', 'optimum' ) ),
			'svg'      => $set( array_merge( array( 'xmlns', 'xmlns:xlink', 'viewbox', 'width', 'height', 'x', 'y', 'focusable', 'preserveaspectratio', 'version', 'overflow' ), $draw ) ),
			'g'        => $set( $draw ),
			'path'     => $set( array_merge( array( 'd', 'pathlength' ), $draw ) ),
			'circle'   => $set( array_merge( array( 'cx', 'cy', 'r', 'pathlength' ), $draw ) ),
			'ellipse'  => $set( array_merge( array( 'cx', 'cy', 'rx', 'ry', 'pathlength' ), $draw ) ),
			'rect'     => $set( array_merge( array( 'x', 'y', 'width', 'height', 'rx', 'ry', 'pathlength' ), $draw ) ),
			'line'     => $set( array_merge( array( 'x1', 'y1', 'x2', 'y2', 'pathlength' ), $draw ) ),
			'polyline' => $set( array_merge( array( 'points', 'pathlength' ), $draw ) ),
			'polygon'  => $set( array_merge( array( 'points', 'pathlength' ), $draw ) ),
			'use'      => $set( array_merge( array( 'href', 'xlink:href', 'x', 'y', 'width', 'height' ), $draw ) ),
			'symbol'   => $set( array( 'viewbox', 'preserveaspectratio', 'width', 'height', 'x', 'y' ) ),
			'defs'     => array(),
			'title'    => array(),
			'img'      => $set( array( 'srcset', 'sizes', 'loading', 'decoding', 'fetchpriority' ) ),
			'picture'  => array(),
			'source'   => $set( array( 'src', 'srcset', 'sizes', 'type', 'media', 'width', 'height' ) ),
			'noscript' => array(),
			'template' => array(),
			'bdi'      => array(),
		);
		$global = $set( array( 'class', 'id', 'style', 'title', 'lang', 'dir', 'translate', 'role', 'hidden', 'inert', 'tabindex', 'data-*' ) );
		foreach ( self::ARIA as $aria ) {
			$global[ 'aria-' . $aria ] = true;
		}
		$out = wp_kses_allowed_html( 'post' );
		foreach ( $tags as $tag => $attributes ) {
			$out[ $tag ] = array_merge( is_array( $out[ $tag ] ?? null ) ? $out[ $tag ] : array(), $attributes );
		}
		foreach ( $out as $tag => $attributes ) {
			$out[ $tag ] = array_merge( is_array( $attributes ) ? $attributes : array(), $global );
		}
		return $out;
	}
}
