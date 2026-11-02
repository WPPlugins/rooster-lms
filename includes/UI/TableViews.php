<?php

namespace RoosterLMS\UI;

defined( 'ABSPATH' ) || exit;

final class TableViews {

	public function __construct(
		public readonly string $arg,
		public readonly array $items,
		public readonly string $current,
		public readonly string $url,
		public readonly string $label = ''
	) {}

	public function current_key(): string {
		$keys = array_map( 'strval', array_keys( $this->items ) );
		if ( array() === $keys ) {
			return '';
		}
		return in_array( $this->current, $keys, true ) ? $this->current : $keys[0];
	}

	public function html(): string {
		if ( array() === $this->items ) {
			return '';
		}
		$current = $this->current_key();
		$base    = remove_query_arg( array( $this->arg, 'paged' ), $this->url );
		$html    = '';
		foreach ( array_map( 'strval', array_keys( $this->items ) ) as $i => $key ) {
			$view  = $this->items[ $key ];
			$count = max( 0, (int) ( $view['count'] ?? 0 ) );
			$link  = 0 === $i ? $base : add_query_arg( $this->arg, rawurlencode( $key ), $base );
			$html .= '<li><a class="rooster-lms-table__view' . ( 0 === $count ? ' is-empty' : '' ) . '" href="' . esc_url( $link ) . '"' . ( $key === $current ? ' aria-current="page"' : '' ) . '>'
				. esc_html( (string) ( $view['label'] ?? $key ) ) . '<span class="rooster-lms-table__view-count">' . esc_html( \RoosterLMS\I18n\Format::number( $count ) ) . '</span></a></li>';
		}
		$label = '' !== $this->label ? $this->label : __( 'Status', 'rooster-lms' );
		return '<nav class="rooster-lms-table__views" aria-label="' . esc_attr( $label ) . '"><ul class="rooster-lms-table__views-list">' . $html . '</ul></nav>';
	}
}
