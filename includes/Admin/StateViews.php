<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\UI\TableViews;

defined( 'ABSPATH' ) || exit;

final class StateViews {

	public static function html( string $url, string $arg, array $views, string $current ): string {
		if ( array() === $views ) {
			return '';
		}
		$keys    = array_map( 'strval', array_keys( $views ) );
		$current = in_array( $current, $keys, true ) ? $current : $keys[0];
		$base    = remove_query_arg( array( $arg, 'paged' ), $url );
		$last    = count( $keys ) - 1;
		$html    = '';
		foreach ( $keys as $i => $key ) {
			$view  = $views[ $key ];
			$link  = 0 === $i ? $base : add_query_arg( $arg, rawurlencode( $key ), $base );
			$html .= '<li class="' . esc_attr( sanitize_html_class( $key ) ) . '"><a href="' . esc_url( $link ) . '"' . ( $key === $current ? ' class="current" aria-current="page"' : '' ) . '>'
				. esc_html( (string) ( $view['label'] ?? $key ) )
				. ' <span class="count">(' . esc_html( number_format_i18n( max( 0, (int) ( $view['count'] ?? 0 ) ) ) ) . ')</span></a>'
				. ( $i < $last ? ' |' : '' ) . '</li>';
		}
		return '<ul class="subsubsub rooster-lms-views">' . $html . '</ul><br class="clear" />';
	}

	public static function pills( string $url, string $arg, array $views, string $current, string $label = '' ): string {
		return self::table( $url, $arg, $views, $current, $label )->html();
	}

	public static function table( string $url, string $arg, array $views, string $current, string $label = '' ): TableViews {
		return new TableViews( $arg, $views, $current, $url, $label );
	}

	public static function counts( string $table, string $column = 'state', string|SqlPart $where = '', array $args = array() ): array {
		$where = $where instanceof SqlPart ? $where : SqlPart::of( $where, $args );
		$rows  = Db::rows( SqlPart::of( 'SELECT %i AS s, COUNT(*) AS n FROM %i', $column, $table )->add( $where->is_empty() ? '' : SqlPart::of( ' WHERE ' )->add( $where ) )->add( ' GROUP BY %i', $column ) );
		$out  = array();
		foreach ( $rows as $row ) {
			$state         = is_numeric( $row['s'] ) ? (int) $row['s'] : (string) $row['s'];
			$out[ $state ] = (int) $row['n'];
		}
		return $out;
	}
}
