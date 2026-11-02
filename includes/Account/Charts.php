<?php

namespace RoosterLMS\Account;

use RoosterLMS\I18n\Format;

defined( 'ABSPATH' ) || exit;

final class Charts {

	private static int $count = 0;

	public static function line( string $title, array $labels, array $series ): string {
		++self::$count;
		$id     = 'rooster-lms-chart-' . self::$count;
		$width  = 640;
		$height = 220;
		$left   = 40;
		$right  = 12;
		$top    = 12;
		$bottom = 28;
		$n      = count( $labels );
		$max    = 0;
		foreach ( $series as $one ) {
			$max = max( $max, ...array_merge( array( 0 ), array_map( 'intval', $one['values'] ) ) );
		}
		$ceiling = self::nice( $max );
		$plot_w  = $width - $left - $right;
		$plot_h  = $height - $top - $bottom;
		$x       = static fn( int $i ): float => $left + ( $n <= 1 ? $plot_w / 2 : $plot_w * $i / ( $n - 1 ) );
		$y       = static fn( int $v ): float => $top + $plot_h - ( $ceiling > 0 ? $plot_h * $v / $ceiling : 0 );
		$svg     = '';
		foreach ( array( 0, (int) ( $ceiling / 2 ), $ceiling ) as $tick ) {
			$ty   = round( $y( $tick ), 1 );
			$svg .= '<line class="rooster-lms-chart__grid" x1="' . $left . '" x2="' . ( $width - $right ) . '" y1="' . $ty . '" y2="' . $ty . '"/>'
				. '<text class="rooster-lms-chart__tick" x="' . ( $left - 6 ) . '" y="' . ( $ty + 4 ) . '" text-anchor="end">' . esc_html( Format::number( $tick ) ) . '</text>';
		}
		$step = max( 1, (int) ceil( $n / 7 ) );
		for ( $i = 0; $i < $n; $i += $step ) {
			$svg .= '<text class="' . self::x_tick( intdiv( $i, $step ) ) . '" x="' . round( $x( $i ), 1 ) . '" y="' . ( $height - 8 ) . '" text-anchor="middle">' . esc_html( $labels[ $i ] ) . '</text>';
		}
		foreach ( array_values( $series ) as $s => $one ) {
			$points = array();
			$marks  = '';
			foreach ( array_values( $one['values'] ) as $i => $value ) {
				$px       = round( $x( $i ), 1 );
				$py       = round( $y( (int) $value ), 1 );
				$points[] = $px . ',' . $py;
				$marks .= '<g class="rooster-lms-chart__point"><circle class="rooster-lms-chart__hit" cx="' . $px . '" cy="' . $py . '" r="9"/>'
					. '<circle class="rooster-lms-chart__dot" cx="' . $px . '" cy="' . $py . '" r="3"/>'
					. '<title>' . esc_html( $one['label'] . ' · ' . ( $labels[ $i ] ?? '' ) . ': ' . Format::number( (int) $value ) ) . '</title></g>';
			}
			$svg .= '<g class="rooster-lms-chart__series rooster-lms-chart__series--' . ( $s + 1 ) . '">'
				. '<polyline class="rooster-lms-chart__line" points="' . esc_attr( implode( ' ', $points ) ) . '"/>' . $marks . '</g>';
		}
		$summary = array();
		foreach ( $series as $one ) {
			/* translators: 1: series name, 2: total. */
			$summary[] = sprintf( __( '%1$s: %2$s in total', 'rooster-lms' ), $one['label'], Format::number( array_sum( array_map( 'intval', $one['values'] ) ) ) );
		}
		return '<figure class="rooster-lms-chart rooster-lms-chart--line">'
			. '<figcaption class="rooster-lms-chart__caption">' . esc_html( $title ) . '</figcaption>'
			. self::legend( array_map( static fn( array $o ): string => (string) $o['label'], $series ) )
			. '<svg class="rooster-lms-chart__svg" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-labelledby="' . esc_attr( $id ) . '-t ' . esc_attr( $id ) . '-d">'
			. '<title id="' . esc_attr( $id ) . '-t">' . esc_html( $title ) . '</title><desc id="' . esc_attr( $id ) . '-d">' . esc_html( implode( '; ', $summary ) ) . '</desc>'
			. $svg . '</svg>'
			. self::table( $title, __( 'Period', 'rooster-lms' ), $labels, $series ) . '</figure>';
	}

	public static function bars( string $title, array $labels, array $values, int $tone = 1 ): string {
		++self::$count;
		$id      = 'rooster-lms-chart-' . self::$count;
		$width   = 640;
		$height  = 200;
		$left    = 40;
		$right   = 12;
		$top     = 12;
		$bottom  = 28;
		$labels  = array_values( $labels );
		$values  = array_values( array_map( 'intval', $values ) );
		$n       = max( 1, count( $labels ) );
		$ceiling = self::nice( max( 0, ...array_merge( array( 0 ), $values ) ) );
		$plot_w  = $width - $left - $right;
		$plot_h  = $height - $top - $bottom;
		$band    = $plot_w / $n;
		$gap     = max( 2.0, $band * 0.25 );
		$bar_w   = max( 1.0, min( 40.0, $band - $gap ) );
		$base    = $top + $plot_h;
		$y       = static fn( int $v ): float => $base - ( $ceiling > 0 ? $plot_h * $v / $ceiling : 0 );
		$svg     = '';
		foreach ( array( 0, (int) ( $ceiling / 2 ), $ceiling ) as $tick ) {
			$ty   = round( $y( $tick ), 1 );
			$svg .= '<line class="rooster-lms-chart__grid" x1="' . $left . '" x2="' . ( $width - $right ) . '" y1="' . $ty . '" y2="' . $ty . '"/>'
				. '<text class="rooster-lms-chart__tick" x="' . ( $left - 6 ) . '" y="' . ( $ty + 4 ) . '" text-anchor="end">' . esc_html( Format::number( $tick ) ) . '</text>';
		}
		$step = max( 1, (int) ceil( $n / 7 ) );
		for ( $i = 0; $i < count( $labels ); $i += $step ) {
			$svg .= '<text class="' . self::x_tick( intdiv( $i, $step ) ) . '" x="' . round( $left + $band * ( $i + 0.5 ), 1 ) . '" y="' . ( $height - 8 ) . '" text-anchor="middle">' . esc_html( (string) $labels[ $i ] ) . '</text>';
		}
		foreach ( $labels as $i => $label ) {
			$value = $values[ $i ] ?? 0;
			$x     = $left + $band * $i + ( $band - $bar_w ) / 2;
			$tip   = '<title>' . esc_html( $label . ': ' . Format::number( $value ) ) . '</title>';
			$col   = '<g class="rooster-lms-chart__column"><rect class="rooster-lms-chart__band" x="' . round( $left + $band * $i, 1 ) . '" y="' . $top . '" width="' . round( $band, 1 ) . '" height="' . $plot_h . '">' . $tip . '</rect>';
			if ( $value > 0 ) {
				$h    = max( 1.0, $base - $y( $value ) );
				$r    = min( 4.0, $bar_w / 2, $h );
				$path = 'M' . round( $x, 1 ) . ' ' . $base . 'V' . round( $base - $h + $r, 1 )
					. 'Q' . round( $x, 1 ) . ' ' . round( $base - $h, 1 ) . ' ' . round( $x + $r, 1 ) . ' ' . round( $base - $h, 1 )
					. 'H' . round( $x + $bar_w - $r, 1 )
					. 'Q' . round( $x + $bar_w, 1 ) . ' ' . round( $base - $h, 1 ) . ' ' . round( $x + $bar_w, 1 ) . ' ' . round( $base - $h + $r, 1 )
					. 'V' . $base . 'Z';
				$col .= '<path class="rooster-lms-chart__bar" d="' . esc_attr( $path ) . '">' . $tip . '</path>';
			}
			$svg .= $col . '</g>';
		}
		$svg .= '<line class="rooster-lms-chart__axis" x1="' . $left . '" x2="' . ( $width - $right ) . '" y1="' . $base . '" y2="' . $base . '"/>';
		/* translators: 1: series name, 2: total. */
		$summary = sprintf( __( '%1$s: %2$s in total', 'rooster-lms' ), $title, Format::number( array_sum( $values ) ) );
		$series  = array(
			array(
				'label'  => $title,
				'values' => $values,
			),
		);
		return '<figure class="rooster-lms-chart rooster-lms-chart--bars rooster-lms-chart--tone-' . (int) max( 1, min( 3, $tone ) ) . '">'
			. '<figcaption class="rooster-lms-chart__caption">' . esc_html( $title ) . '</figcaption>'
			. '<svg class="rooster-lms-chart__svg" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-labelledby="' . esc_attr( $id ) . '-t ' . esc_attr( $id ) . '-d">'
			. '<title id="' . esc_attr( $id ) . '-t">' . esc_html( $title ) . '</title><desc id="' . esc_attr( $id ) . '-d">' . esc_html( $summary ) . '</desc>'
			. $svg . '</svg>'
			. self::table( $title, __( 'Period', 'rooster-lms' ), $labels, $series ) . '</figure>';
	}

	public static function donut( string $title, array $slices ): string {
		++self::$count;
		$id    = 'rooster-lms-chart-' . self::$count;
		$total = array_sum( array_map( static fn( array $s ): int => max( 0, (int) $s['value'] ), $slices ) );
		$r     = 15.915494;
		$svg   = '<circle class="rooster-lms-chart__track" cx="21" cy="21" r="' . $r . '"/>';
		$start = 0.0;
		$items = '';
		foreach ( $slices as $slice ) {
			$value = max( 0, (int) $slice['value'] );
			$share = $total > 0 ? 100 * $value / $total : 0;
			$text  = $slice['label'] . ': ' . Format::number( $value ) . ' (' . Format::percent( (int) round( $share ) ) . ')';
			if ( $share > 0 ) {
				$len  = max( 0.01, $share - ( count( $slices ) > 1 && $share < 100 ? 0.6 : 0 ) );
				$svg .= '<circle class="rooster-lms-chart__slice rooster-lms-chart__slice--' . esc_attr( $slice['tone'] ) . '" cx="21" cy="21" r="' . $r . '" stroke-dasharray="' . round( $len, 3 ) . ' ' . round( 100 - $len, 3 ) . '" stroke-dashoffset="' . round( 25 - $start, 3 ) . '"><title>' . esc_html( $text ) . '</title></circle>';
			}
			$start += $share;
			$items .= '<li><span class="rooster-lms-chart__key rooster-lms-chart__key--' . esc_attr( $slice['tone'] ) . '" aria-hidden="true"></span>' . esc_html( $text ) . '</li>';
		}
		$svg .= '<text class="rooster-lms-chart__total" x="21" y="23" text-anchor="middle">' . esc_html( Format::number( $total ) ) . '</text>';
		return '<figure class="rooster-lms-chart rooster-lms-chart--donut">'
			. '<figcaption class="rooster-lms-chart__caption">' . esc_html( $title ) . '</figcaption>'
			. '<div class="rooster-lms-chart__donut"><svg class="rooster-lms-chart__svg" viewBox="0 0 42 42" role="img" aria-labelledby="' . esc_attr( $id ) . '-t ' . esc_attr( $id ) . '-d">'
			. '<title id="' . esc_attr( $id ) . '-t">' . esc_html( $title ) . '</title><desc id="' . esc_attr( $id ) . '-d">' . esc_html( wp_strip_all_tags( implode( '; ', array_map( static fn( array $s ): string => $s['label'] . ': ' . Format::number( (int) $s['value'] ), $slices ) ) ) ) . '</desc>'
			. $svg . '</svg><ul class="rooster-lms-chart__legend rooster-lms-chart__legend--list">' . $items . '</ul></div></figure>';
	}

	private static function legend( array $names ): string {
		if ( count( $names ) < 2 ) {
			return '';
		}
		$html = '';
		foreach ( array_values( $names ) as $i => $name ) {
			$html .= '<li><span class="rooster-lms-chart__key rooster-lms-chart__key--' . ( $i + 1 ) . '" aria-hidden="true"></span>' . esc_html( $name ) . '</li>';
		}
		return '<ul class="rooster-lms-chart__legend" aria-hidden="true">' . $html . '</ul>';
	}

	private static function table( string $title, string $head, array $labels, array $series ): string {
		$thead = '<th scope="col">' . esc_html( $head ) . '</th>';
		foreach ( $series as $one ) {
			$thead .= '<th scope="col">' . esc_html( $one['label'] ) . '</th>';
		}
		$rows = '';
		foreach ( $labels as $i => $label ) {
			$rows .= '<tr><th scope="row">' . esc_html( $label ) . '</th>';
			foreach ( $series as $one ) {
				$rows .= '<td>' . esc_html( Format::number( (int) ( array_values( $one['values'] )[ $i ] ?? 0 ) ) ) . '</td>';
			}
			$rows .= '</tr>';
		}
		return '<table class="screen-reader-text" data-ra-legacy-table="a chart\'s figures for screen readers"><caption>' . esc_html( $title ) . '</caption><thead><tr>' . $thead . '</tr></thead><tbody>' . $rows . '</tbody></table>';
	}

	private static function x_tick( int $k ): string {
		return 'rooster-lms-chart__tick rooster-lms-chart__tick--x' . ( 1 === $k % 2 ? ' rooster-lms-chart__tick--alt' : '' );
	}

	public static function nice( int $max ): int {
		if ( $max <= 4 ) {
			return 4;
		}
		$power = (int) pow( 10, (int) floor( log10( $max ) ) );
		foreach ( array( 1, 2, 5, 10 ) as $m ) {
			if ( $m * $power >= $max ) {
				return $m * $power;
			}
		}
		return 10 * $power;
	}
}
