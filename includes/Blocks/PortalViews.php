<?php

namespace RoosterLMS\Blocks;

use RoosterLMS\I18n\Format;

defined( 'ABSPATH' ) || exit;

final class PortalViews {

	public static function current( string $arg, array $keys ): string {
		$asked = Request::key( $arg );
		return in_array( $asked, $keys, true ) ? $asked : (string) ( $keys[0] ?? '' );
	}

	public static function html( string $arg, array $views, string $current, string $label, array $drop = array() ): string {
		if ( array() === $views ) {
			return '';
		}
		$first = (string) array_key_first( $views );
		$items = '';
		foreach ( $views as $key => $view ) {
			$key    = (string) $key;
			$url    = $key === $first ? Request::url( array(), array_merge( array( $arg ), $drop ) ) : Request::url( array( $arg => $key ), $drop );
			$on     = $key === $current;
			$items .= '<li data-view="' . esc_attr( $key ) . '"><a href="' . esc_url( $url ) . '"' . ( $on ? ' aria-current="page"' : '' ) . '>'
				. esc_html( (string) $view['label'] ) . ' <span class="count">(' . esc_html( Format::number( max( 0, (int) $view['count'] ) ) ) . ')</span></a></li>';
		}
		return '<nav class="rooster-lms-tabs rooster-lms-org-portal__views rooster-lms-portal-views" aria-label="' . esc_attr( $label ) . '"><ul>' . $items . '</ul></nav>';
	}
}
