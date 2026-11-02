<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

final class Zones {

	public const SHAPES = array( 'rect', 'circle', 'polygon' );

	public const MAX = 30;

	public const MAX_POINTS = 32;

	public const MAX_CLICKS = 30;

	public static function clean( $shape, $coords ): ?array {
		if ( ! is_string( $shape ) || ! in_array( $shape, self::SHAPES, true ) || ! is_array( $coords ) ) {
			return null;
		}
		$n = array();
		foreach ( array_values( $coords ) as $value ) {
			if ( ! is_numeric( $value ) || ! is_finite( (float) $value ) ) {
				return null;
			}
			$n[] = max( 0.0, min( 1.0, (float) $value ) );
		}
		if ( 'rect' === $shape ) {
			if ( 4 !== count( $n ) ) {
				return null;
			}
			$w = min( $n[2], 1.0 - $n[0] );
			$h = min( $n[3], 1.0 - $n[1] );
			$n = array( $n[0], $n[1], $w, $h );
			if ( self::round( $w ) <= 0.0 || self::round( $h ) <= 0.0 ) {
				return null;
			}
		} elseif ( 'circle' === $shape ) {
			if ( 4 !== count( $n ) || self::round( $n[2] ) <= 0.0 || self::round( $n[3] ) <= 0.0 ) {
				return null;
			}
		} else {
			$count = count( $n );
			if ( 0 !== $count % 2 || $count < 6 || $count > 2 * self::MAX_POINTS ) {
				return null;
			}
			if ( abs( self::area( array_map( array( self::class, 'round' ), $n ) ) ) <= 1e-8 ) {
				return null;
			}
		}
		return array(
			'shape'  => $shape,
			'coords' => array_map( array( self::class, 'round' ), $n ),
		);
	}

	public static function contains( array $zone, float $x, float $y ): bool {
		$c = array_values( (array) ( $zone['coords'] ?? array() ) );
		switch ( $zone['shape'] ?? '' ) {
			case 'rect':
				return count( $c ) === 4 && $x >= $c[0] - 1e-9 && $x <= $c[0] + $c[2] + 1e-9 && $y >= $c[1] - 1e-9 && $y <= $c[1] + $c[3] + 1e-9;
			case 'circle':
				if ( count( $c ) !== 4 || $c[2] <= 0 || $c[3] <= 0 ) {
					return false;
				}
				$dx = ( $x - $c[0] ) / $c[2];
				$dy = ( $y - $c[1] ) / $c[3];
				return $dx * $dx + $dy * $dy <= 1.0 + 1e-9;
			case 'polygon':
				$count  = intdiv( count( $c ), 2 );
				$inside = false;
				for ( $i = 0, $j = $count - 1; $i < $count; $j = $i++ ) {
					$xi = (float) $c[ 2 * $i ];
					$yi = (float) $c[ 2 * $i + 1 ];
					$xj = (float) $c[ 2 * $j ];
					$yj = (float) $c[ 2 * $j + 1 ];
					if ( ( $yi > $y ) !== ( $yj > $y ) && $x < ( $xj - $xi ) * ( $y - $yi ) / ( $yj - $yi ) + $xi ) {
						$inside = ! $inside;
					}
				}
				return $inside;
		}
		return false;
	}

	public static function inside_point( array $zone ): array {
		$c = array_values( (array) ( $zone['coords'] ?? array() ) );
		if ( 'rect' === ( $zone['shape'] ?? '' ) && 4 === count( $c ) ) {
			return self::point( $c[0] + $c[2] / 2, $c[1] + $c[3] / 2 );
		}
		if ( 'circle' === ( $zone['shape'] ?? '' ) && 4 === count( $c ) ) {
			return self::point( $c[0], $c[1] );
		}
		$count = intdiv( count( $c ), 2 );
		if ( $count < 3 ) {
			return self::point( (float) ( $c[0] ?? 0 ), (float) ( $c[1] ?? 0 ) );
		}
		$area = self::area( $c );
		$cx   = 0.0;
		$cy   = 0.0;
		for ( $i = 0, $j = $count - 1; $i < $count; $j = $i++ ) {
			$cross = $c[ 2 * $j ] * $c[ 2 * $i + 1 ] - $c[ 2 * $i ] * $c[ 2 * $j + 1 ];
			$cx   += ( $c[ 2 * $j ] + $c[ 2 * $i ] ) * $cross;
			$cy   += ( $c[ 2 * $j + 1 ] + $c[ 2 * $i + 1 ] ) * $cross;
		}
		if ( abs( $area ) > 1e-12 ) {
			$centre = self::point( $cx / ( 6 * $area ), $cy / ( 6 * $area ) );
			if ( self::contains( $zone, $centre['x'], $centre['y'] ) ) {
				return $centre;
			}
		}
		$ys = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$ys[] = (float) $c[ 2 * $i + 1 ];
		}
		$y     = ( min( $ys ) + max( $ys ) ) / 2;
		$cross = array();
		for ( $i = 0, $j = $count - 1; $i < $count; $j = $i++ ) {
			$yi = (float) $c[ 2 * $i + 1 ];
			$yj = (float) $c[ 2 * $j + 1 ];
			if ( ( $yi > $y ) !== ( $yj > $y ) ) {
				$cross[] = ( $c[ 2 * $j ] - $c[ 2 * $i ] ) * ( $y - $yi ) / ( $yj - $yi ) + $c[ 2 * $i ];
			}
		}
		sort( $cross );
		if ( count( $cross ) >= 2 ) {
			$mid = self::point( ( $cross[0] + $cross[1] ) / 2, $y );
			if ( self::contains( $zone, $mid['x'], $mid['y'] ) ) {
				return $mid;
			}
		}
		return self::point( (float) $c[0], (float) $c[1] );
	}

	public static function hit( array $zones, float $x, float $y ): string {
		$found = '';
		foreach ( $zones as $zone ) {
			if ( self::contains( $zone, $x, $y ) ) {
				$found = (string) ( $zone['uuid'] ?? '' );
			}
		}
		return $found;
	}

	public static function points( $points ): ?array {
		if ( is_string( $points ) ) {
			$points = '' === trim( $points ) ? array() : explode( ';', $points );
		}
		if ( ! is_array( $points ) ) {
			return null;
		}
		$out = array();
		foreach ( array_values( $points ) as $p ) {
			if ( is_string( $p ) && 1 === preg_match( '/^\s*([0-9.eE+-]+)\s*,\s*([0-9.eE+-]+)\s*$/', $p, $m ) ) {
				$p = array(
					'x' => $m[1],
					'y' => $m[2],
				);
			}
			if ( ! is_array( $p ) || ! is_numeric( $p['x'] ?? null ) || ! is_numeric( $p['y'] ?? null ) ) {
				return null;
			}
			$x = (float) $p['x'];
			$y = (float) $p['y'];
			if ( ! is_finite( $x ) || ! is_finite( $y ) || $x < 0 || $x > 1 || $y < 0 || $y > 1 ) {
				return null;
			}
			$out[] = self::point( $x, $y );
		}
		return count( $out ) > self::MAX_CLICKS ? null : $out;
	}

	public static function list( $zones ): array {
		$out = array();
		foreach ( is_array( $zones ) ? $zones : array() as $zone ) {
			$clean = is_array( $zone ) ? self::clean( $zone['shape'] ?? null, $zone['coords'] ?? null ) : null;
			if ( null !== $clean && is_string( $zone['uuid'] ?? null ) && '' !== $zone['uuid'] ) {
				$out[] = array( 'uuid' => (string) $zone['uuid'] ) + $clean;
			}
		}
		return $out;
	}

	public static function svg( array $zone, string $attrs = '' ): string {
		$c = array_map( static fn( $v ): string => (string) round( (float) $v * 1000, 1 ), array_values( (array) ( $zone['coords'] ?? array() ) ) );
		switch ( $zone['shape'] ?? '' ) {
			case 'rect':
				return '<rect x="' . esc_attr( $c[0] ) . '" y="' . esc_attr( $c[1] ) . '" width="' . esc_attr( $c[2] ) . '" height="' . esc_attr( $c[3] ) . '"' . $attrs . '/>';
			case 'circle':
				return '<ellipse cx="' . esc_attr( $c[0] ) . '" cy="' . esc_attr( $c[1] ) . '" rx="' . esc_attr( $c[2] ) . '" ry="' . esc_attr( $c[3] ) . '"' . $attrs . '/>';
			case 'polygon':
				$points = array();
				$count  = count( $c );
				for ( $i = 0; $i + 1 < $count; $i += 2 ) {
					$points[] = $c[ $i ] . ',' . $c[ $i + 1 ];
				}
				return '<polygon points="' . esc_attr( implode( ' ', $points ) ) . '"' . $attrs . '/>';
		}
		return '';
	}

	private static function area( array $c ): float {
		$count = intdiv( count( $c ), 2 );
		$sum   = 0.0;
		for ( $i = 0, $j = $count - 1; $i < $count; $j = $i++ ) {
			$sum += $c[ 2 * $j ] * $c[ 2 * $i + 1 ] - $c[ 2 * $i ] * $c[ 2 * $j + 1 ];
		}
		return $sum / 2;
	}

	private static function point( float $x, float $y ): array {
		return array(
			'x' => self::round( max( 0.0, min( 1.0, $x ) ) ),
			'y' => self::round( max( 0.0, min( 1.0, $y ) ) ),
		);
	}

	public static function round( $value ): float {
		return round( (float) $value, 4 );
	}
}
