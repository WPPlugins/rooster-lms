<?php

namespace RoosterLMS\UI;

use RoosterLMS\I18n\Format;

defined( 'ABSPATH' ) || exit;

final class Pager {

	public static function with_summary( int $page, int $per_page, int $shown, int $total, callable $url ): string {
		$pages = max( 1, (int) ceil( $total / max( 1, $per_page ) ) );
		if ( $pages <= 1 ) {
			return '';
		}
		Assets::enqueue_styles();
		$first = ( max( 1, $page ) - 1 ) * $per_page + 1;
		/* translators: 1: first row number, 2: last row number, 3: number of rows. */
		$summary = sprintf( __( 'Showing %1$s–%2$s of %3$s', 'rooster-lms' ), Format::number( $first ), Format::number( $first + max( 0, $shown - 1 ) ), Format::number( $total ) );
		if ( Ui::kit_markup() ) {
			return '<div class="rooster-admin-table__footer"><div role="status" data-rl-table-summary="1">' . esc_html( $summary ) . '</div>' . self::offset( $page, $pages, $url ) . '</div>';
		}
		return '<div class="rooster-lms rooster-lms-list-pages"><p class="rooster-lms-table__summary" role="status">' . esc_html( $summary ) . '</p>' . self::offset( $page, $pages, $url ) . '</div>';
	}

	public static function clamp( int $requested, int $per_page, int $total ): int {
		return max( 1, min( max( 1, $requested ), (int) ceil( max( 0, $total ) / max( 1, $per_page ) ) ) );
	}

	public static function offset( int $page, int $pages, callable $url ): string {
		$pages = max( 1, $pages );
		$page  = max( 1, min( $pages, $page ) );
		if ( 1 === $pages ) {
			return '';
		}
		if ( Ui::kit_markup() ) {
			return self::kit_offset( $page, $pages, $url );
		}
		$items   = array();
		$items[] = self::step( '«', __( 'First page', 'rooster-lms' ), $page > 1 ? (string) $url( 1 ) : '' );
		$items[] = self::step( '‹', __( 'Previous page', 'rooster-lms' ), $page > 1 ? (string) $url( $page - 1 ) : '' );
		$shown   = array_unique( array( 1, $page - 1, $page, $page + 1, $pages ) );
		$shown   = array_values( array_filter( $shown, static fn( int $n ): bool => $n >= 1 && $n <= $pages ) );
		sort( $shown );
		$last = 0;
		foreach ( $shown as $n ) {
			if ( $n - $last > 1 ) {
				$items[] = '<li><span class="rooster-lms-table__page rooster-lms-table__page--gap" aria-hidden="true">…</span></li>';
			}
			$label = Format::number( $n );
			if ( $n === $page ) {
				/* translators: %s: page number. */
				$items[] = '<li><a class="rooster-lms-table__page" href="' . esc_url( (string) $url( $n ) ) . '" aria-current="page" aria-label="' . esc_attr( sprintf( __( 'Page %s', 'rooster-lms' ), $label ) ) . '">' . esc_html( $label ) . '</a></li>';
			} else {
				/* translators: %s: page number. */
				$items[] = '<li><a class="rooster-lms-table__page" href="' . esc_url( (string) $url( $n ) ) . '" aria-label="' . esc_attr( sprintf( __( 'Page %s', 'rooster-lms' ), $label ) ) . '">' . esc_html( $label ) . '</a></li>';
			}
			$last = $n;
		}
		$items[] = self::step( '›', __( 'Next page', 'rooster-lms' ), $page < $pages ? (string) $url( $page + 1 ) : '' );
		$items[] = self::step( '»', __( 'Last page', 'rooster-lms' ), $page < $pages ? (string) $url( $pages ) : '' );
		return self::nav( implode( '', $items ) );
	}

	public static function steps( string $prev_url, string $next_url ): string {
		if ( '' === $prev_url && '' === $next_url ) {
			return '';
		}
		if ( Ui::kit_markup() ) {
			return self::kit_links(
				array(
					array( __( 'Previous page', 'rooster-lms' ), $prev_url, 'prev', '' ),
					array( __( 'Next page', 'rooster-lms' ), $next_url, 'next', '' ),
				)
			);
		}

		return self::nav( self::step( '‹', __( 'Previous page', 'rooster-lms' ), $prev_url ) . self::step( '›', __( 'Next page', 'rooster-lms' ), $next_url ) );
	}

	public static function keyset( string $first_url, string $more_url, string $first, string $more ): string {
		if ( Ui::kit_markup() ) {
			$links = array();
			if ( '' !== $first_url ) {
				$links[] = array( $first, $first_url, 'first', 'first' );
			}
			if ( '' !== $more_url ) {
				$links[] = array( $more, $more_url, 'more', 'more' );
			}
			return array() === $links ? '' : self::kit_links( $links );
		}
		$items = '';
		if ( '' !== $first_url ) {
			$items .= '<li><a class="rooster-lms-table__page rooster-lms-button rooster-lms-button--outline rooster-lms-button--sm" href="' . esc_url( $first_url ) . '" data-rl-page="first">' . esc_html( $first ) . '</a></li>';
		}
		if ( '' !== $more_url ) {
			$items .= '<li><a class="rooster-lms-table__page rooster-lms-button rooster-lms-button--outline rooster-lms-button--sm" href="' . esc_url( $more_url ) . '" data-rl-page="more">' . esc_html( $more ) . '</a></li>';
		}
		return '' === $items ? '' : self::nav( $items );
	}

	private static function step( string $glyph, string $label, string $url ): string {
		if ( '' === $url ) {
			return '<li><span class="rooster-lms-table__page" aria-disabled="true" aria-label="' . esc_attr( $label ) . '">' . esc_html( $glyph ) . '</span></li>';
		}
		return '<li><a class="rooster-lms-table__page" href="' . esc_url( $url ) . '" aria-label="' . esc_attr( $label ) . '">' . esc_html( $glyph ) . '</a></li>';
	}

	private static function nav( string $items ): string {
		return '<nav class="rooster-lms-table__pager" aria-label="' . esc_attr__( 'Pages', 'rooster-lms' ) . '"><ul>' . $items . '</ul></nav>';
	}

	private static function kit_offset( int $page, int $pages, callable $url ): string {
		$link   = static fn( int $n, string $label, string $class = '', bool $current = false, string $name = '' ): string => '<li><a class="rooster-admin-pager__link' . ( $current ? ' is-current' : '' ) . ( '' !== $class ? ' ' . $class : '' ) . '" href="' . esc_url( (string) $url( $n ) ) . '" data-ra-page="' . $n . '"' . ( '' !== $name ? ' aria-label="' . esc_attr( $name ) . '"' : '' ) . ( $current ? ' aria-current="page"' : '' ) . '>' . $label . '</a></li>';
		$html   = '<nav class="rooster-admin-pager" aria-label="' . esc_attr__( 'Pages', 'rooster-lms' ) . '"><ul class="rooster-admin-pager__list">';
		$html  .= $page > 1 ? $link( $page - 1, self::chevron() . '<span class="screen-reader-text">' . esc_html__( 'Previous page', 'rooster-lms' ) . '</span>', 'is-prev' ) : '';
		$window = array_values( array_unique( array_filter( array( 1, $page - 1, $page, $page + 1, $pages ), static fn( int $n ): bool => $n >= 1 && $n <= $pages ) ) );
		sort( $window );
		$last = 0;
		foreach ( $window as $n ) {
			if ( $n - $last > 1 ) {
				$html .= '<li class="rooster-admin-pager__gap" aria-hidden="true">…</li>';
			}
			/* translators: %s: page number. */
			$html .= $link( $n, esc_html( Format::number( $n ) ), '', $n === $page, sprintf( __( 'Page %s', 'rooster-lms' ), Format::number( $n ) ) );
			$last  = $n;
		}
		$html .= $page < $pages ? $link( $page + 1, '<span class="screen-reader-text">' . esc_html__( 'Next page', 'rooster-lms' ) . '</span>' . self::chevron(), 'is-next' ) : '';
		return $html . '</ul></nav>';
	}

	private static function kit_links( array $links ): string {
		$html = '<nav class="rooster-admin-pager" aria-label="' . esc_attr__( 'Pages', 'rooster-lms' ) . '"><ul class="rooster-admin-pager__list">';
		foreach ( $links as list( $label, $url, $kind, $hook ) ) {
			$inner = 'prev' === $kind ? self::chevron() . '<span class="screen-reader-text">' . esc_html( $label ) . '</span>'
				: ( 'next' === $kind ? '<span class="screen-reader-text">' . esc_html( $label ) . '</span>' . self::chevron() : esc_html( $label ) );
			$open  = 'class="rooster-admin-pager__link is-' . esc_attr( $kind ) . '"' . ( '' !== $hook ? ' data-rl-page="' . esc_attr( $hook ) . '"' : '' );
			$html .= '' === $url
				? '<li><span ' . $open . ' aria-disabled="true" aria-label="' . esc_attr( $label ) . '">' . $inner . '</span></li>'
				: '<li><a ' . $open . ' href="' . esc_url( $url ) . '" aria-label="' . esc_attr( $label ) . '">' . $inner . '</a></li>';
		}
		return $html . '</ul></nav>';
	}

	public static function chevron(): string {
		return '<svg class="rooster-admin-ico" width="14" height="14" viewbox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="m9 18 6-6-6-6" /></svg>';
	}
}
