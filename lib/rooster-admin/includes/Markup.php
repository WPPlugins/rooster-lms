<?php

namespace Rooster\Admin;

defined( 'ABSPATH' ) || exit;

final class Markup {

	private const NOSCRIPT_OPEN  = '<noscript>';
	private const NOSCRIPT_CLOSE = '</noscript>';

	private const GLOBAL_ATTRS = array( 'class', 'id', 'hidden', 'role', 'tabindex', 'title', 'lang', 'dir', 'data-*', 'draggable', 'aria-label', 'aria-labelledby', 'aria-describedby', 'aria-description', 'aria-hidden', 'aria-expanded', 'aria-controls', 'aria-current', 'aria-haspopup', 'aria-live', 'aria-atomic', 'aria-pressed', 'aria-selected', 'aria-checked', 'aria-disabled', 'aria-modal', 'aria-autocomplete', 'aria-activedescendant', 'aria-keyshortcuts', 'aria-busy', 'aria-orientation', 'aria-roledescription', 'aria-sort', 'aria-invalid', 'aria-required', 'aria-errormessage', 'aria-valuenow', 'aria-valuemin', 'aria-valuemax', 'aria-valuetext', 'aria-multiselectable', 'aria-readonly', 'inert', 'popover', 'popovertarget', 'popovertargetaction' );

	private const EXTRA = array(
		'form'     => array( 'action', 'method', 'novalidate', 'autocomplete', 'name', 'target' ),
		'input'    => array( 'type', 'name', 'value', 'checked', 'disabled', 'readonly', 'required', 'placeholder', 'autocomplete', 'autofocus', 'spellcheck', 'maxlength', 'minlength', 'min', 'max', 'step', 'size', 'pattern', 'inputmode', 'list', 'form', 'multiple', 'accept' ),
		'select'   => array( 'name', 'disabled', 'required', 'multiple', 'size', 'form', 'autocomplete' ),
		'option'   => array( 'value', 'selected', 'disabled', 'label' ),
		'optgroup' => array( 'label', 'disabled' ),
		'textarea' => array( 'name', 'rows', 'cols', 'disabled', 'readonly', 'required', 'placeholder', 'maxlength', 'spellcheck', 'autocomplete', 'form' ),
		'button'   => array( 'type', 'name', 'value', 'disabled', 'form', 'formaction', 'formmethod', 'formnovalidate' ),
		'label'    => array( 'for', 'form' ),
		'fieldset' => array( 'disabled', 'form', 'name' ),
		'legend'   => array(),
		'output'   => array( 'for', 'form', 'name' ),
		'details'  => array( 'open', 'name' ),
		'summary'  => array(),
		'dialog'   => array( 'open' ),
		'kbd'      => array(),
		'img'      => array( 'decoding', 'fetchpriority', 'srcset', 'sizes' ),
		'template' => array(),
		'noscript' => array(),
		'time'     => array( 'datetime' ),
		'meter'    => array( 'value', 'min', 'max', 'low', 'high', 'optimum' ),
		'progress' => array( 'value', 'max' ),
		'svg'      => array( 'width', 'height', 'viewbox', 'fill', 'focusable', 'xmlns', 'preserveaspectratio', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin' ),
		'symbol'   => array( 'viewbox', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'preserveaspectratio' ),
		'use'      => array( 'href', 'xlink:href', 'x', 'y', 'width', 'height' ),
		'g'        => array( 'fill', 'stroke', 'stroke-width', 'transform' ),
		'path'     => array( 'd', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'fill-rule', 'clip-rule', 'transform', 'opacity' ),
		'circle'   => array( 'cx', 'cy', 'r', 'fill', 'stroke', 'stroke-width', 'opacity', 'stroke-dasharray', 'stroke-dashoffset', 'stroke-linecap', 'transform' ),
		'text'     => array( 'x', 'y', 'dx', 'dy', 'text-anchor', 'dominant-baseline', 'transform', 'fill', 'font-size', 'font-weight' ),
		'tspan'    => array( 'x', 'y', 'dx', 'dy' ),
		'title'    => array(),
		'desc'     => array(),
		'ellipse'  => array( 'cx', 'cy', 'rx', 'ry', 'fill', 'stroke', 'stroke-width', 'opacity' ),
		'rect'     => array( 'x', 'y', 'width', 'height', 'rx', 'ry', 'fill', 'stroke', 'stroke-width', 'opacity', 'transform' ),
		'line'     => array( 'x1', 'y1', 'x2', 'y2', 'stroke', 'stroke-width', 'stroke-linecap' ),
		'polyline' => array( 'points', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin' ),
		'polygon'  => array( 'points', 'fill', 'stroke', 'stroke-width', 'stroke-linejoin' ),
	);

	private static ?array $allowed = null;

	public static function allowed(): array {
		if ( null !== self::$allowed ) {
			return self::$allowed;
		}
		$allowed = wp_kses_allowed_html( 'post' );
		foreach ( self::EXTRA as $tag => $attrs ) {
			$allowed[ $tag ] = array_merge( $allowed[ $tag ] ?? array(), array_fill_keys( $attrs, true ) );
		}
		$global = array_fill_keys( self::GLOBAL_ATTRS, true );
		foreach ( $allowed as $tag => $attrs ) {
			$allowed[ $tag ] = array_merge( is_array( $attrs ) ? $attrs : array(), $global );
		}
		unset( $allowed['script'], $allowed['style'], $allowed['iframe'], $allowed['object'], $allowed['embed'] );
		self::$allowed = $allowed;
		return $allowed;
	}

	public static function out( string $html ): void {
		foreach ( self::parts( $html ) as $part ) {
			if ( self::NOSCRIPT_OPEN === $part ) {
				echo '<noscript>';
			} elseif ( self::NOSCRIPT_CLOSE === $part ) {
				echo '</noscript>';
			} else {
				echo wp_kses( $part, self::allowed() );
			}
		}
	}

	public static function clean( string $html ): string {
		$clean = '';
		foreach ( self::parts( $html ) as $part ) {
			$clean .= self::NOSCRIPT_OPEN === $part || self::NOSCRIPT_CLOSE === $part ? $part : wp_kses( $part, self::allowed() );
		}
		return $clean;
	}

	private static function parts( string $html ): array {
		if ( false === strpos( $html, self::NOSCRIPT_OPEN ) ) {
			return array( $html );
		}
		$parts = preg_split( '#(<noscript>|</noscript>)#', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		return is_array( $parts ) ? $parts : array( $html );
	}
}
