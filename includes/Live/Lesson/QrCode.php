<?php

namespace RoosterLMS\Live\Lesson;

defined( 'ABSPATH' ) || exit;

final class QrCode {

	private const BLOCKS = array(
		1  => array( 10, 1, 16, 0, 0 ),
		2  => array( 16, 1, 28, 0, 0 ),
		3  => array( 26, 1, 44, 0, 0 ),
		4  => array( 18, 2, 32, 0, 0 ),
		5  => array( 24, 2, 43, 0, 0 ),
		6  => array( 16, 4, 27, 0, 0 ),
		7  => array( 18, 4, 31, 0, 0 ),
		8  => array( 22, 2, 38, 2, 39 ),
		9  => array( 22, 3, 36, 2, 37 ),
		10 => array( 26, 4, 43, 1, 44 ),
		11 => array( 30, 1, 50, 4, 51 ),
		12 => array( 22, 6, 36, 2, 37 ),
		13 => array( 22, 8, 37, 1, 38 ),
		14 => array( 24, 4, 40, 5, 41 ),
		15 => array( 24, 5, 41, 5, 42 ),
		16 => array( 28, 7, 45, 3, 46 ),
		17 => array( 28, 10, 46, 1, 47 ),
		18 => array( 26, 9, 43, 4, 44 ),
		19 => array( 26, 3, 44, 11, 45 ),
		20 => array( 26, 3, 41, 13, 42 ),
	);

	private const ALIGN = array(
		1  => array(),
		2  => array( 6, 18 ),
		3  => array( 6, 22 ),
		4  => array( 6, 26 ),
		5  => array( 6, 30 ),
		6  => array( 6, 34 ),
		7  => array( 6, 22, 38 ),
		8  => array( 6, 24, 42 ),
		9  => array( 6, 26, 46 ),
		10 => array( 6, 28, 50 ),
		11 => array( 6, 30, 54 ),
		12 => array( 6, 32, 58 ),
		13 => array( 6, 34, 62 ),
		14 => array( 6, 26, 46, 66 ),
		15 => array( 6, 26, 48, 70 ),
		16 => array( 6, 26, 50, 74 ),
		17 => array( 6, 30, 54, 78 ),
		18 => array( 6, 30, 56, 82 ),
		19 => array( 6, 30, 58, 86 ),
		20 => array( 6, 34, 62, 90 ),
	);

	private array $m = array();

	private array $func = array();

	private int $size = 0;

	public static function svg( string $text, string $title = '' ): string {
		$matrix = self::matrix( $text );
		$n      = count( $matrix );
		$side   = $n + 8;
		$path   = '';
		foreach ( $matrix as $y => $row ) {
			foreach ( $row as $x => $dark ) {
				if ( $dark ) {
					$path .= 'M' . ( $x + 4 ) . ' ' . ( $y + 4 ) . 'h1v1h-1z';
				}
			}
		}
		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $side . ' ' . $side . '" shape-rendering="crispEdges" role="img" class="rooster-lms-qr"'
			. ( '' !== $title ? ' aria-label="' . esc_attr( $title ) . '"' : '' ) . '>'
			. ( '' !== $title ? '<title>' . esc_html( $title ) . '</title>' : '' )
			. '<rect width="' . $side . '" height="' . $side . '" fill="#fff"/><path d="' . $path . '" fill="#000"/></svg>';
	}

	public static function matrix( string $text, int $mask = -1, int $min = 1 ): array {
		$version = 0;
		$len     = strlen( $text );
		foreach ( self::BLOCKS as $v => $b ) {
			$capacity = $b[1] * $b[2] + $b[3] * $b[4];
			$header   = 4 + ( $v < 10 ? 8 : 16 );
			if ( $v >= $min && $header + 8 * $len <= 8 * $capacity ) {
				$version = $v;
				break;
			}
		}
		if ( 0 === $version ) {
			throw new \InvalidArgumentException( 'QR code: text too long.' );
		}
		$qr = new self();
		return $qr->build( $version, self::codewords( $text, $version ), $mask );
	}

	private static function codewords( string $text, int $version ): array {
		list( $ec, $b1, $d1, $b2, $d2 ) = self::BLOCKS[ $version ];
		$capacity                       = $b1 * $d1 + $b2 * $d2;
		$bits                           = '0100' . str_pad( decbin( strlen( $text ) ), $version < 10 ? 8 : 16, '0', STR_PAD_LEFT );
		foreach ( str_split( $text ) as $ch ) {
			if ( '' !== $ch ) {
				$bits .= str_pad( decbin( ord( $ch ) ), 8, '0', STR_PAD_LEFT );
			}
		}
		$bits .= str_repeat( '0', min( 4, 8 * $capacity - strlen( $bits ) ) );
		if ( 0 !== strlen( $bits ) % 8 ) {
			$bits .= str_repeat( '0', 8 - strlen( $bits ) % 8 );
		}
		$data = array();
		foreach ( str_split( $bits, 8 ) as $byte ) {
			$data[] = (int) bindec( $byte );
		}
		$have = count( $data );
		for ( $pad = 0; $have < $capacity; ++$pad, ++$have ) {
			$data[] = 0 === $pad % 2 ? 0xEC : 0x11;
		}
		$blocks = array();
		$at     = 0;
		$sizes  = array_merge( array_fill( 0, $b1, $d1 ), array_fill( 0, $b2, $d2 ) );
		$div    = self::divisor( $ec );
		foreach ( $sizes as $n ) {
			$chunk    = array_slice( $data, $at, $n );
			$at      += $n;
			$blocks[] = array( $chunk, self::remainder( $chunk, $div ) );
		}
		$out = array();
		$max = max( $sizes );
		for ( $i = 0; $i < $max; ++$i ) {
			foreach ( $blocks as $block ) {
				if ( $i < count( $block[0] ) ) {
					$out[] = $block[0][ $i ];
				}
			}
		}
		for ( $i = 0; $i < $ec; ++$i ) {
			foreach ( $blocks as $block ) {
				$out[] = $block[1][ $i ];
			}
		}
		return $out;
	}

	private function build( int $version, array $words, int $mask ): array {
		$this->size = 17 + 4 * $version;
		$row        = array_fill( 0, $this->size, false );
		$this->m    = array_fill( 0, $this->size, $row );
		$this->func = array_fill( 0, $this->size, $row );
		for ( $i = 0; $i < $this->size; ++$i ) {
			$this->set( 6, $i, 0 === $i % 2 );
			$this->set( $i, 6, 0 === $i % 2 );
		}
		foreach ( array( array( 3, 3 ), array( $this->size - 4, 3 ), array( 3, $this->size - 4 ) ) as $c ) {
			$this->finder( $c[0], $c[1] );
		}
		$align = self::ALIGN[ $version ];
		$last  = count( $align ) - 1;
		foreach ( $align as $i => $x ) {
			foreach ( $align as $j => $y ) {
				if ( ( 0 === $i && 0 === $j ) || ( 0 === $i && $last === $j ) || ( $last === $i && 0 === $j ) ) {
					continue;
				}
				for ( $dy = -2; $dy <= 2; ++$dy ) {
					for ( $dx = -2; $dx <= 2; ++$dx ) {
						$ring = max( abs( $dx ), abs( $dy ) );
						$this->set( $x + $dx, $y + $dy, 1 !== $ring );
					}
				}
			}
		}
		$this->format( 0 );
		$this->version( $version );
		$this->place( $words );
		if ( $mask < 0 || $mask > 7 ) {
			$best = PHP_INT_MAX;
			for ( $k = 0; $k < 8; ++$k ) {
				$this->apply( $k );
				$this->format( $k );
				$score = $this->penalty();
				if ( $score < $best ) {
					$best = $score;
					$mask = $k;
				}
				$this->apply( $k );
			}
		}
		$this->apply( $mask );
		$this->format( $mask );
		return array_map( 'array_values', array_values( $this->m ) );
	}

	private function set( int $x, int $y, bool $dark ): void {
		$this->m[ $y ][ $x ]    = $dark;
		$this->func[ $y ][ $x ] = true;
	}

	private function finder( int $x, int $y ): void {
		for ( $dy = -4; $dy <= 4; ++$dy ) {
			for ( $dx = -4; $dx <= 4; ++$dx ) {
				$d  = max( abs( $dx ), abs( $dy ) );
				$xx = $x + $dx;
				$yy = $y + $dy;
				if ( $xx >= 0 && $xx < $this->size && $yy >= 0 && $yy < $this->size ) {
					$this->set( $xx, $yy, 2 !== $d && 4 !== $d );
				}
			}
		}
	}

	private function format( int $mask ): void {
		$data = $mask;
		$rem  = $data;
		for ( $i = 0; $i < 10; ++$i ) {
			$rem = ( $rem << 1 ) ^ ( ( $rem >> 9 ) * 0x537 );
		}
		$bits = ( ( $data << 10 ) | $rem ) ^ 0x5412;
		$bit  = static fn( int $i ): bool => 1 === ( ( $bits >> $i ) & 1 );
		for ( $i = 0; $i <= 5; ++$i ) {
			$this->set( 8, $i, $bit( $i ) );
		}
		$this->set( 8, 7, $bit( 6 ) );
		$this->set( 8, 8, $bit( 7 ) );
		$this->set( 7, 8, $bit( 8 ) );
		for ( $i = 9; $i < 15; ++$i ) {
			$this->set( 14 - $i, 8, $bit( $i ) );
		}
		for ( $i = 0; $i < 8; ++$i ) {
			$this->set( $this->size - 1 - $i, 8, $bit( $i ) );
		}
		for ( $i = 8; $i < 15; ++$i ) {
			$this->set( 8, $this->size - 15 + $i, $bit( $i ) );
		}
		$this->set( 8, $this->size - 8, true );
	}

	private function version( int $version ): void {
		if ( $version < 7 ) {
			return;
		}
		$rem = $version;
		for ( $i = 0; $i < 12; ++$i ) {
			$rem = ( $rem << 1 ) ^ ( ( $rem >> 11 ) * 0x1F25 );
		}
		$bits = ( $version << 12 ) | $rem;
		for ( $i = 0; $i < 18; ++$i ) {
			$dark = 1 === ( ( $bits >> $i ) & 1 );
			$a    = $this->size - 11 + $i % 3;
			$b    = intdiv( $i, 3 );
			$this->set( $a, $b, $dark );
			$this->set( $b, $a, $dark );
		}
	}

	private function place( array $words ): void {
		$total = 8 * count( $words );
		$i     = 0;
		for ( $right = $this->size - 1; $right >= 1; $right -= 2 ) {
			if ( 6 === $right ) {
				$right = 5;
			}
			for ( $vert = 0; $vert < $this->size; ++$vert ) {
				for ( $j = 0; $j < 2; ++$j ) {
					$x  = $right - $j;
					$up = 0 === ( ( $right + 1 ) & 2 );
					$y  = $up ? $this->size - 1 - $vert : $vert;
					if ( ! $this->func[ $y ][ $x ] && $i < $total ) {
						$this->m[ $y ][ $x ] = 1 === ( ( $words[ $i >> 3 ] >> ( 7 - ( $i & 7 ) ) ) & 1 );
						++$i;
					}
				}
			}
		}
	}

	private function apply( int $mask ): void {
		for ( $y = 0; $y < $this->size; ++$y ) {
			for ( $x = 0; $x < $this->size; ++$x ) {
				if ( $this->func[ $y ][ $x ] ) {
					continue;
				}
				switch ( $mask ) {
					case 0:
						$flip = 0 === ( $x + $y ) % 2;
						break;
					case 1:
						$flip = 0 === $y % 2;
						break;
					case 2:
						$flip = 0 === $x % 3;
						break;
					case 3:
						$flip = 0 === ( $x + $y ) % 3;
						break;
					case 4:
						$flip = 0 === ( intdiv( $x, 3 ) + intdiv( $y, 2 ) ) % 2;
						break;
					case 5:
						$flip = 0 === ( $x * $y ) % 2 + ( $x * $y ) % 3;
						break;
					case 6:
						$flip = 0 === ( ( $x * $y ) % 2 + ( $x * $y ) % 3 ) % 2;
						break;
					default:
						$flip = 0 === ( ( $x + $y ) % 2 + ( $x * $y ) % 3 ) % 2;
				}
				if ( $flip ) {
					$this->m[ $y ][ $x ] = ! $this->m[ $y ][ $x ];
				}
			}
		}
	}

	private function penalty(): int {
		$n     = $this->size;
		$score = 0;
		$dark  = 0;
		for ( $pass = 0; $pass < 2; ++$pass ) {
			for ( $a = 0; $a < $n; ++$a ) {
				$line = array();
				for ( $b = 0; $b < $n; ++$b ) {
					$line[] = 0 === $pass ? $this->m[ $a ][ $b ] : $this->m[ $b ][ $a ];
				}
				$run = 1;
				for ( $b = 1; $b <= $n; ++$b ) {
					if ( $b < $n && $line[ $b ] === $line[ $b - 1 ] ) {
						++$run;
						continue;
					}
					if ( $run >= 5 ) {
						$score += $run - 2;
					}
					$run = 1;
				}
				$text   = implode( '', array_map( static fn( bool $d ): string => $d ? '1' : '0', $line ) );
				$score += 40 * ( substr_count( $text, '10111010000' ) + substr_count( $text, '00001011101' ) );
			}
		}
		for ( $y = 0; $y < $n; ++$y ) {
			for ( $x = 0; $x < $n; ++$x ) {
				if ( $this->m[ $y ][ $x ] ) {
					++$dark;
				}
				if ( $x < $n - 1 && $y < $n - 1 ) {
					$c = $this->m[ $y ][ $x ];
					if ( $c === $this->m[ $y ][ $x + 1 ] && $c === $this->m[ $y + 1 ][ $x ] && $c === $this->m[ $y + 1 ][ $x + 1 ] ) {
						$score += 3;
					}
				}
			}
		}
		$score += 10 * intdiv( abs( $dark * 20 - $n * $n * 10 ), $n * $n );
		return $score;
	}

	private static function divisor( int $degree ): array {
		$result                = array_fill( 0, $degree, 0 );
		$result[ $degree - 1 ] = 1;
		$root                  = 1;
		for ( $i = 0; $i < $degree; ++$i ) {
			for ( $j = 0; $j < $degree; ++$j ) {
				$result[ $j ] = self::mul( $result[ $j ], $root );
				if ( $j + 1 < $degree ) {
					$result[ $j ] ^= $result[ $j + 1 ];
				}
			}
			$root = self::mul( $root, 0x02 );
		}
		return $result;
	}

	private static function remainder( array $data, array $divisor ): array {
		$result = array_fill( 0, count( $divisor ), 0 );
		foreach ( $data as $b ) {
			$factor   = $b ^ array_shift( $result );
			$result[] = 0;
			foreach ( $divisor as $i => $coef ) {
				$result[ $i ] ^= self::mul( $coef, $factor );
			}
		}
		return $result;
	}

	private static function mul( int $x, int $y ): int {
		$z = 0;
		for ( $i = 7; $i >= 0; --$i ) {
			$z  = ( $z << 1 ) ^ ( ( $z >> 7 ) * 0x11D );
			$z ^= ( ( $y >> $i ) & 1 ) * $x;
		}
		return $z & 0xFF;
	}
}
