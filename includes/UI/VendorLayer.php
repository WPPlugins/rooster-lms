<?php

namespace RoosterLMS\UI;

defined( 'ABSPATH' ) || exit;

final class VendorLayer {

	public const NAME = 'rooster.vendor';

	public const VERSION = '1';

	private const GROUPS = array( 'media', 'supports', 'container', 'layer', 'scope', 'document', 'starting-style' );

	public static function wrap( string $css ): string {
		list( $normal, $important ) = self::split( self::strip( $css ) );
		return ( '' !== trim( $normal ) ? '@layer ' . self::NAME . '{' . $normal . '}' : '' ) . $important;
	}

	private static function strip( string $css ): string {
		$out = '';
		$len = strlen( $css );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $css[ $i ];
			if ( '"' === $c || "'" === $c ) {
				$end  = self::string_end( $css, $i );
				$out .= substr( $css, $i, $end - $i + 1 );
				$i    = $end;
				continue;
			}
			if ( '/' === $c && '*' === ( $css[ $i + 1 ] ?? '' ) ) {
				$close = strpos( $css, '*/', $i + 2 );
				$i     = false === $close ? $len : $close + 1;
				continue;
			}
			$out .= $c;
		}
		return $out;
	}

	private static function string_end( string $css, int $start ): int {
		$quote = $css[ $start ];
		$len   = strlen( $css );
		for ( $i = $start + 1; $i < $len; $i++ ) {
			if ( '\\' === $css[ $i ] ) {
				++$i;
				continue;
			}
			if ( $quote === $css[ $i ] ) {
				return $i;
			}
		}
		return $len - 1;
	}

	private static function block_end( string $css, int $open ): int {
		$depth = 0;
		$len   = strlen( $css );
		for ( $i = $open; $i < $len; $i++ ) {
			$c = $css[ $i ];
			if ( '"' === $c || "'" === $c ) {
				$i = self::string_end( $css, $i );
				continue;
			}
			if ( '{' === $c ) {
				++$depth;
			} elseif ( '}' === $c && 0 === --$depth ) {
				return $i;
			}
		}
		return $len - 1;
	}

	public static function units( string $css ): array {
		$units = array();
		$len   = strlen( $css );
		$i     = 0;
		while ( $i < $len ) {
			$start = $i;
			$paren = 0;
			while ( $i < $len ) {
				$c = $css[ $i ];
				if ( '"' === $c || "'" === $c ) {
					$i = self::string_end( $css, $i ) + 1;
					continue;
				}
				if ( '(' === $c ) {
					++$paren;
				} elseif ( ')' === $c ) {
					--$paren;
				} elseif ( 0 === $paren && ( '{' === $c || ';' === $c || '}' === $c ) ) {
					break;
				}
				++$i;
			}
			$prelude = trim( substr( $css, $start, $i - $start ) );
			if ( $i >= $len || ';' === $css[ $i ] || '}' === $css[ $i ] ) {
				if ( '' !== $prelude ) {
					$units[] = array( $prelude, null );
				}
				++$i;
				continue;
			}
			$end     = self::block_end( $css, $i );
			$units[] = array( $prelude, substr( $css, $i + 1, $end - $i - 1 ) );
			$i       = $end + 1;
		}
		return $units;
	}

	private static function split( string $css ): array {
		$normal    = '';
		$important = '';
		foreach ( self::units( $css ) as list( $prelude, $body ) ) {
			if ( null === $body ) {
				if ( 1 !== preg_match( '/^@(charset|import)\b/i', $prelude ) ) {
					$normal .= $prelude . ';';
				}
				continue;
			}
			if ( str_starts_with( $prelude, '@' ) ) {
				$name = strtolower( (string) preg_replace( '/^@(-[a-z]+-)?([a-z-]+).*$/s', '$2', $prelude ) );
				if ( in_array( $name, self::GROUPS, true ) ) {
					list( $n, $imp ) = self::split( $body );
					$normal         .= '' !== trim( $n ) ? $prelude . '{' . $n . '}' : '';
					$important      .= '' !== trim( $imp ) ? $prelude . '{' . $imp . '}' : '';
				} else {
					$normal .= $prelude . '{' . $body . '}';
				}
				continue;
			}
			if ( self::nests( $body ) ) {
				$normal .= $prelude . '{' . $body . '}';
				continue;
			}
			$norm = array();
			$imp  = array();
			foreach ( self::declarations( $body ) as $declaration ) {
				if ( 1 === preg_match( '/![\t\n\f\r ]*important[\t\n\f\r ]*$/i', $declaration ) ) {
					$imp[] = $declaration;
				} else {
					$norm[] = $declaration;
				}
			}
			if ( array() !== $norm ) {
				$normal .= $prelude . '{' . implode( ';', $norm ) . '}';
			}
			if ( array() !== $imp ) {
				$important .= $prelude . '{' . implode( ';', $imp ) . '}';
			}
		}
		return array( $normal, $important );
	}

	private static function nests( string $body ): bool {
		$len = strlen( $body );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $body[ $i ];
			if ( '"' === $c || "'" === $c ) {
				$i = self::string_end( $body, $i );
				continue;
			}
			if ( '{' === $c ) {
				return true;
			}
		}
		return false;
	}

	private static function declarations( string $body ): array {
		$out   = array();
		$start = 0;
		$paren = 0;
		$len   = strlen( $body );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $body[ $i ];
			if ( '"' === $c || "'" === $c ) {
				$i = self::string_end( $body, $i );
				continue;
			}
			if ( '(' === $c ) {
				++$paren;
			} elseif ( ')' === $c ) {
				--$paren;
			} elseif ( ';' === $c && 0 === $paren ) {
				$out[] = trim( substr( $body, $start, $i - $start ) );
				$start = $i + 1;
			}
		}
		$out[] = trim( substr( $body, $start ) );
		return array_values( array_filter( $out, static fn( string $d ): bool => '' !== $d ) );
	}
}
