<?php

namespace RoosterLMS\UI;

defined( 'ABSPATH' ) || exit;

final class Kses {

	private const NOSCRIPT_OPEN = '<noscript>';

	private const NOSCRIPT_CLOSE = '</noscript>';

	private const GLOBAL_ATTRIBUTES = array( 'class', 'id', 'style', 'title', 'role', 'hidden', 'tabindex', 'lang', 'dir', 'inert', 'draggable', 'data-*' );

	private const ARIA = array(
		'aria-activedescendant',
		'aria-atomic',
		'aria-autocomplete',
		'aria-busy',
		'aria-checked',
		'aria-controls',
		'aria-current',
		'aria-describedby',
		'aria-details',
		'aria-disabled',
		'aria-expanded',
		'aria-haspopup',
		'aria-hidden',
		'aria-invalid',
		'aria-keyshortcuts',
		'aria-label',
		'aria-labelledby',
		'aria-level',
		'aria-live',
		'aria-modal',
		'aria-multiline',
		'aria-multiselectable',
		'aria-orientation',
		'aria-posinset',
		'aria-pressed',
		'aria-readonly',
		'aria-relevant',
		'aria-required',
		'aria-selected',
		'aria-setsize',
		'aria-sort',
		'aria-valuemax',
		'aria-valuemin',
		'aria-valuenow',
		'aria-valuetext',
	);

	private const SVG_PAINT = array( 'fill', 'fill-opacity', 'fill-rule', 'clip-rule', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'stroke-dasharray', 'stroke-dashoffset', 'stroke-opacity', 'opacity', 'transform', 'vector-effect', 'shape-rendering' );

	private const TAGS = array(
		'a'        => array( 'href', 'target', 'rel', 'download', 'hreflang', 'type', 'referrerpolicy' ),
		'button'   => array( 'type', 'name', 'value', 'disabled', 'form', 'formaction', 'formenctype', 'formmethod', 'formnovalidate', 'formtarget', 'autofocus' ),
		'col'      => array( 'span' ),
		'colgroup' => array( 'span' ),
		'datalist' => array(),
		'details'  => array( 'open', 'name' ),
		'dialog'   => array( 'open' ),
		'fieldset' => array( 'disabled', 'form', 'name' ),
		'form'     => array( 'action', 'method', 'enctype', 'novalidate', 'target', 'name', 'autocomplete', 'accept-charset' ),
		'img'      => array( 'src', 'alt', 'width', 'height', 'loading', 'decoding', 'fetchpriority', 'srcset', 'sizes' ),
		'input'    => array( 'type', 'name', 'value', 'checked', 'disabled', 'readonly', 'required', 'multiple', 'min', 'max', 'step', 'pattern', 'placeholder', 'form', 'list', 'maxlength', 'minlength', 'size', 'accept', 'autocomplete', 'autofocus', 'inputmode', 'spellcheck', 'formnovalidate' ),
		'label'    => array( 'for', 'form' ),
		'legend'   => array(),
		'li'       => array( 'value' ),
		'meter'    => array( 'min', 'max', 'low', 'high', 'optimum', 'value' ),
		'noscript' => array(),
		'ol'       => array( 'start', 'reversed', 'type' ),
		'optgroup' => array( 'label', 'disabled' ),
		'option'   => array( 'value', 'selected', 'disabled', 'label' ),
		'progress' => array( 'max', 'value' ),
		'select'   => array( 'name', 'multiple', 'disabled', 'required', 'size', 'form', 'autocomplete', 'autofocus' ),
		'summary'  => array(),
		'table'    => array( 'border', 'cellpadding', 'cellspacing' ),
		'td'       => array( 'colspan', 'rowspan', 'headers', 'valign', 'align' ),
		'template' => array(),
		'textarea' => array( 'name', 'rows', 'cols', 'maxlength', 'minlength', 'placeholder', 'readonly', 'required', 'disabled', 'form', 'wrap', 'autocomplete', 'spellcheck' ),
		'th'       => array( 'colspan', 'rowspan', 'headers', 'scope', 'abbr', 'valign', 'align' ),
		'time'     => array( 'datetime' ),
		'audio'    => array( 'src', 'controls', 'controlslist', 'preload', 'muted', 'loop' ),
		'video'    => array( 'src', 'poster', 'controls', 'controlslist', 'playsinline', 'preload', 'muted', 'loop', 'width', 'height' ),
		'source'   => array( 'src', 'type', 'srcset', 'sizes', 'media' ),
		'track'    => array( 'src', 'kind', 'srclang', 'label', 'default' ),
	);

	private const SVG_TAGS = array(
		'svg'      => array( 'xmlns', 'viewbox', 'width', 'height', 'focusable', 'preserveaspectratio' ),
		'g'        => array(),
		'path'     => array( 'd', 'pathlength' ),
		'circle'   => array( 'cx', 'cy', 'r', 'pathlength' ),
		'ellipse'  => array( 'cx', 'cy', 'rx', 'ry', 'pathlength' ),
		'rect'     => array( 'x', 'y', 'width', 'height', 'rx', 'ry' ),
		'line'     => array( 'x1', 'y1', 'x2', 'y2' ),
		'polyline' => array( 'points' ),
		'polygon'  => array( 'points' ),
		'text'     => array( 'x', 'y', 'dx', 'dy', 'text-anchor', 'dominant-baseline', 'font-size', 'font-weight' ),
		'tspan'    => array( 'x', 'y', 'dx', 'dy', 'text-anchor', 'dominant-baseline', 'font-size', 'font-weight' ),
		'title'    => array(),
		'desc'     => array(),
		'defs'     => array(),
		'symbol'   => array( 'viewbox', 'preserveaspectratio' ),
		'use'      => array( 'href', 'x', 'y', 'width', 'height' ),
	);

	private const FRONT_TAGS = array(
		'iframe' => array( 'src', 'name', 'width', 'height', 'loading', 'referrerpolicy', 'allow', 'allowfullscreen', 'sandbox' ),
	);

	private static array $lists = array();

	public static function admin(): array {
		if ( ! isset( self::$lists['admin'] ) ) {
			self::$lists['admin'] = self::build( array() );
		}
		return self::$lists['admin'];
	}

	public static function front(): array {
		if ( ! isset( self::$lists['front'] ) ) {
			self::$lists['front'] = self::build( self::FRONT_TAGS );
		}
		return self::$lists['front'];
	}

	public static function current(): array {
		return is_admin() ? self::admin() : self::front();
	}

	public static function out( string $html, array $allowed ): void {
		foreach ( self::parts( $html ) as $part ) {
			if ( self::NOSCRIPT_OPEN === $part ) {
				echo '<noscript>';
			} elseif ( self::NOSCRIPT_CLOSE === $part ) {
				echo '</noscript>';
			} else {
				echo wp_kses( $part, $allowed );
			}
		}
	}

	public static function clean( string $html, array $allowed ): string {
		$out = '';
		foreach ( self::parts( $html ) as $part ) {
			$out .= self::NOSCRIPT_OPEN === $part || self::NOSCRIPT_CLOSE === $part ? $part : wp_kses( $part, $allowed );
		}
		return $out;
	}

	private static function parts( string $html ): array {
		if ( false === strpos( $html, self::NOSCRIPT_OPEN ) ) {
			return array( $html );
		}
		$parts = preg_split( '#(<noscript>|</noscript>)#', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		return is_array( $parts ) ? $parts : array( $html );
	}

	public static function reset(): void {
		self::$lists = array();
	}

	private static function build( array $extra ): array {
		$common = array_fill_keys( array_merge( self::GLOBAL_ATTRIBUTES, self::ARIA ), true );
		$list   = array();
		foreach ( wp_kses_allowed_html( 'post' ) as $tag => $attributes ) {
			$list[ $tag ] = ( is_array( $attributes ) ? $attributes : array() ) + $common;
		}
		$add = self::TAGS + $extra;
		foreach ( self::SVG_TAGS as $tag => $attributes ) {
			$add[ $tag ] = array_merge( $attributes, self::SVG_PAINT );
		}
		foreach ( $add as $tag => $attributes ) {
			$list[ $tag ] = array_fill_keys( $attributes, true ) + ( $list[ $tag ] ?? array() ) + $common;
		}
		unset( $list['script'], $list['style'] );
		foreach ( $list as $tag => $attributes ) {
			foreach ( array_keys( $attributes ) as $name ) {
				if ( 1 === preg_match( '/^on[a-z]/', (string) $name ) || 'srcdoc' === $name ) {
					unset( $list[ $tag ][ $name ] );
				}
			}
		}
		return $list;
	}
}
