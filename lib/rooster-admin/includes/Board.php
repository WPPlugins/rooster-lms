<?php

namespace Rooster\Admin;

defined( 'ABSPATH' ) || exit;

final class Board {

	public const THRESHOLDS = array( 45, 50, 55, 60, 65, 69, 75, 80, 90, 100, 120 );

	public const DEFAULT_AT = array(
		2 => 69,
		3 => 90,
	);

	public const GAP = 1.25;

	public const MAX_BYTES = Prefs::LIMITS[ Prefs::BOARDS ];

	public const MAX_BANDS = 40;
	public const MAX_CARDS = 80;

	public const KEY_PATTERN  = '/^[a-z0-9][a-z0-9_.\/-]{0,119}$/';
	public const CARD_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_:.-]{0,119}$/';

	private static array $stack = array();

	private static array $head_reset = array();

	private static array $problems = array();

	private static int $bands = 0;

	private static bool $dialog = false;

	private static ?array $page = null;

	public static function capture( string $key, array $opts, callable $render ): void {
		self::$stack[] = array(
			'key'   => $key,
			'opts'  => $opts,
			'bands' => array(),
			'band'  => null,
		);

		$i = count( self::$stack ) - 1;
		ob_start();
		try {
			$render();
			if ( is_array( self::$stack[ $i ]['band'] ) ) {
				self::band_close();
			}
		} catch ( \Throwable $e ) {
			ob_end_clean();
			array_splice( self::$stack, $i );
			throw $e;
		}
		$rest = (string) ob_get_clean();
		self::loose( $i, $rest );
		$board = array_pop( self::$stack );
		$opts  = (array) $board['opts'];
		if ( isset( $board['head'] ) ) {
			$opts['head'] = (string) $board['head'];
		}
		echo self::render( (string) $board['key'], $board['bands'], $opts ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the board's markup escaped here; the cards are the product's own escaped output, echoed as it printed them.
	}

	public static function page( callable $render ): void {
		$outer      = self::$page;
		self::$page = array( 'board' => -1 );

		$level = count( self::$stack );
		ob_start();
		try {
			$render();
			self::end();
		} catch ( \Throwable $e ) {
			ob_end_clean();
			self::$page = $outer;
			array_splice( self::$stack, $level );
			throw $e;
		}
		ob_end_flush();
		self::$page = $outer;
	}

	public static function start( string $key, array $opts = array() ): bool {
		if ( null === self::$page || self::$page['board'] >= 0 ) {
			return false;
		}
		if ( ob_get_level() > 0 ) {
			ob_flush();
		}
		self::$stack[] = array(
			'key'   => $key,
			'opts'  => $opts,
			'bands' => array(),
			'band'  => null,
		);

		self::$page['board'] = count( self::$stack ) - 1;
		return true;
	}

	public static function end(): void {
		if ( null === self::$page || self::$page['board'] < 0 ) {
			return;
		}
		$i = self::$page['board'];
		if ( is_array( self::$stack[ $i ]['band'] ) ) {
			self::band_close();
		}
		self::loose( $i, self::take() );
		$board               = array_pop( self::$stack );
		self::$page['board'] = -1;
		$opts                = (array) $board['opts'];
		if ( isset( $board['head'] ) ) {
			$opts['head'] = (string) $board['head'];
		}
		echo self::render( (string) $board['key'], $board['bands'], $opts ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the board's markup escaped here; the cards are the product's own escaped output, echoed as it printed them.
	}

	public static function open( string $key, array $opts = array() ): void {
		unset( $opts );
		self::$stack[] = array(
			'key'   => $key,
			'flat'  => true,
			'bands' => array(),
			'band'  => null,
		);
	}

	public static function band_open( array $opts = array() ): void {
		$i = count( self::$stack ) - 1;
		if ( $i < 0 || ! empty( self::$stack[ $i ]['flat'] ) ) {
			return;
		}
		self::loose( $i, self::take() );
		self::$stack[ $i ]['band'] = $opts;
	}

	public static function band_close(): void {
		$i = count( self::$stack ) - 1;
		if ( $i < 0 || ! empty( self::$stack[ $i ]['flat'] ) || ! is_array( self::$stack[ $i ]['band'] ) ) {
			return;
		}
		$html = self::take();
		$band = self::$stack[ $i ]['band'];
		$units = self::split( $html );
		if ( null === $units || self::unseen_only( $units ) ) {
			if ( null === $units ) {
				self::$problems[ (string) self::$stack[ $i ]['key'] ] = 'content between the cards of a band (P4): printed as it came';
			}
			$band = array( 'raw' => $html );
		} else {
			$band['cards'] = $units;
		}
		self::$stack[ $i ]['bands'][] = $band;
		self::$stack[ $i ]['band']    = null;
	}

	private static function take(): string {
		if ( ob_get_level() < 1 ) {
			return '';
		}
		$html = (string) ob_get_contents();
		ob_clean();
		return $html;
	}

	public static function close(): void {
		$i = count( self::$stack ) - 1;
		if ( $i >= 0 && ! empty( self::$stack[ $i ]['flat'] ) ) {
			array_pop( self::$stack );
		}
	}

	private static function loose( int $i, string $html ): void {
		if ( self::blank( $html ) ) {
			return;
		}
		if ( array() === self::$stack[ $i ]['bands'] && ! isset( self::$stack[ $i ]['head'] ) ) {
			$head = self::tab_head( $html );
			if ( null !== $head ) {
				self::$stack[ $i ]['head'] = $head[0];
				$html                      = $head[1];
				if ( self::blank( $html ) ) {
					return;
				}
			}
		}
		$units = self::split( $html );
		if ( null === $units || self::unseen_only( $units ) ) {
			if ( null === $units ) {
				self::$problems[ (string) self::$stack[ $i ]['key'] ] = 'content between the cards of a board (P4): printed as it came';
			}
			self::$stack[ $i ]['bands'][] = array( 'raw' => $html );
			return;
		}
		self::$stack[ $i ]['bands'][] = array( 'cards' => $units );
	}

	private static function tab_head( string $html ): ?array {
		$at = 1 === preg_match( '/^(?:\s+|<!--.*?-->)*/s', $html, $space ) ? strlen( $space[0] ) : 0;
		if ( 1 !== preg_match( '/\G<([a-zA-Z][a-zA-Z0-9-]*)\b[^>]*>/', $html, $open, 0, $at ) ) {
			return null;
		}
		$tag = strtolower( $open[1] );
		$end = self::end_of( $html, $tag, $at );
		if ( null === $end ) {
			return null;
		}
		$node = substr( $html, $at, $end - $at );
		if ( ! self::is_tabs( $node ) ) {
			if ( 'nav' === $tag || 1 !== preg_match( '#^<' . preg_quote( $open[1], '#' ) . '\b[^>]*>(.*)</' . preg_quote( $open[1], '#' ) . '\s*>$#is', $node, $inner ) ) {
				return null;
			}
			$only = trim( (string) preg_replace( '/<!--.*?-->/s', '', $inner[1] ) );
			$nav  = '' !== $only ? self::end_of( $only, 'nav', 0 ) : null;
			if ( null === $nav || strlen( $only ) !== $nav || ! self::is_tabs( $only ) ) {
				return null;
			}
		}
		return array( substr( $html, $at, $end - $at ), substr( $html, $end ) );
	}

	private static function is_tabs( string $html ): bool {
		return 1 === preg_match( '/^<nav\b[^>]*\sclass="(?:[^"]*\s)?rooster-admin-tabs(?:\s[^"]*)?"/i', $html );
	}

	public static function render( string $key, array $bands, array $opts = array() ): string {
		$bands = self::normalise( $bands );
		$saved = array_key_exists( 'saved', $opts ) ? $opts['saved'] : self::saved( $key );
		return self::html( $key, self::arrange( $bands, is_array( $saved ) ? $saved : null ), $opts );
	}

	public static function normalise( array $bands ): array {
		$out  = array();
		$seen = array();
		foreach ( array_values( $bands ) as $n => $band ) {
			if ( ! is_array( $band ) ) {
				continue;
			}
			if ( isset( $band['raw'] ) ) {
				$out[] = array(
					'raw'   => (string) $band['raw'],
					'fixed' => true,
					'key'   => '',
				);
				continue;
			}
			[ $cols, $ratio ] = self::cols( $band['cols'] ?? 1 );
			$rows             = ! empty( $band['rows'] );
			$units            = array();
			if ( isset( $band['full'] ) ) {
				foreach ( self::units( (string) $band['full'] ) as $unit ) {
					$unit['span'] = true;
					$units[]      = $unit;
				}
			} elseif ( isset( $band['columns'] ) && is_array( $band['columns'] ) ) {
				foreach ( array_values( $band['columns'] ) as $c => $column ) {
					foreach ( (array) $column as $html ) {
						foreach ( self::units( (string) $html ) as $unit ) {
							$unit['col'] = $c + 1;
							$units[]     = $unit;
						}
					}
				}
			} else {
				foreach ( (array) ( $band['cards'] ?? array() ) as $card ) {
					foreach ( is_array( $card ) ? array( $card ) : self::units( (string) $card ) as $unit ) {
						$units[] = $unit;
					}
				}
			}
			$title = (string) ( $band['title'] ?? '' );
			$base  = array(
				'title'       => $title,
				'description' => (string) ( $band['description'] ?? '' ),
				'cols'        => $cols,
				'ratio'       => $ratio,
				'rows'        => $rows,
				'fixed'       => ! empty( $band['fixed'] ),
				'min'         => (float) ( $band['min'] ?? 0 ),
				'id'          => 1 === preg_match( '/^[A-Za-z][A-Za-z0-9_-]*$/', (string) ( $band['id'] ?? '' ) ) ? (string) $band['id'] : '',
			);
			$key   = (string) ( $band['key'] ?? ( '' !== $title ? sanitize_title( $title ) : '' ) );
			$full  = isset( $band['full'] ) || ( 1 === $cols && ! $rows && 1 === count( $units ) && ! empty( $units[0]['span'] ) );
			$part = array();
			$cut  = 0;
			$push = static function ( array $cards, bool $alone ) use ( &$out, &$seen, &$cut, $base, $key, $n ): void {
				if ( array() === $cards ) {
					return;
				}
				$band = $base;
				if ( $cut > 0 ) {
					$band['title']       = '';
					$band['description'] = '';
					$band['id']          = '';
				}
				$band['cards'] = $cards;
				$band['full']  = $alone;
				if ( $alone && ! empty( $cards[0]['alone'] ) ) {
					$band['fixed'] = true;
				}
				$name          = $alone && '' !== (string) $cards[0]['key'] && ( $cut > 0 || '' === $key ) ? (string) $cards[0]['key'] : ( '' !== $key ? $key : 'band-' . ( $n + 1 ) );
				$name          = $cut > 0 && ! $alone ? $name . '-' . ( $cut + 1 ) : $name;
				while ( isset( $seen[ $name ] ) ) {
					$name .= '-x';
				}
				$seen[ $name ] = true;
				$band['key']   = $name;
				$out[]         = $band;
				++$cut;
			};
			if ( $full ) {
				$push( $units, true );
				continue;
			}
			foreach ( $units as $unit ) {
				if ( ! empty( $unit['span'] ) && ( $cols > 1 || $rows || ! empty( $unit['alone'] ) ) ) {
					$push( $part, false );
					$part = array();
					$push( array( $unit ), true );
					continue;
				}
				$part[] = $unit;
			}
			$push( $part, false );
			if ( 0 === $cut ) {
				$band          = $base;
				$band['cards'] = array();
				$band['full']  = false;
				$band['key']   = '' !== $key ? $key : 'band-' . ( $n + 1 );
				$out[]         = $band;
			}
		}
		return $out;
	}

	private static function cols( $cols ): array {
		if ( '2:1' === $cols || '1:2' === $cols ) {
			return array( 2, str_replace( ':', '-', $cols ) );
		}
		return array( max( 1, min( 3, (int) $cols ) ), '' );
	}

	public static function units( string $html ): array {
		if ( self::blank( $html ) ) {
			return array();
		}
		$parts = self::split( $html );
		if ( null === $parts ) {
			return array(
				array(
					'html'    => $html,
					'key'     => '',
					'col'     => 0,
					'span'    => false,
					'min'     => 0.0,
					'movable' => false,
					'title'   => '',
				),
			);
		}
		return $parts;
	}

	public static function split( string $html ): ?array {
		$units   = array();
		$pending = '';
		$at      = 0;
		$length  = strlen( $html );
		while ( true ) {
			if ( 1 === preg_match( '/\G(?:\s+|<!--.*?-->)+/s', $html, $space, 0, $at ) ) {
				$at += strlen( $space[0] );
			}
			if ( $at >= $length ) {
				break;
			}
			if ( 1 !== preg_match( '/\G<([a-zA-Z][a-zA-Z0-9-]*)\b[^>]*>/', $html, $open, 0, $at ) ) {
				return null;
			}
			$tag = strtolower( $open[1] );
			if ( 'div' === $tag && 1 === preg_match( '/\sclass="(?:[^"]*\s)?rooster-admin-(?:split|windows)(?:\s[^"]*)?"/', $open[0] ) ) {
				$end = self::end_of( $html, 'div', $at );
				if ( null === $end ) {
					return null;
				}
				$units[] = array(
					'html'    => substr( $html, $at, $end - $at ),
					'key'     => '',
					'col'     => 0,
					'span'    => true,
					'min'     => 0.0,
					'movable' => false,
					'title'   => '',
					'alone'   => true,
					'before'  => $pending,
				);
				$pending = '';
				$at      = $end;
				continue;
			}
			if ( 'section' === $tag && 1 === preg_match( '/\sclass="(?:[^"]*\s)?rooster-admin-card(?:\s[^"]*)?"/', $open[0] ) ) {
				$end = self::end_of( $html, 'section', $at );
				if ( null === $end ) {
					return null;
				}
				$unit           = self::unit( substr( $html, $at, $end - $at ) );
				$unit['before'] = $pending;
				$units[]        = $unit;
				$pending        = '';
				$at             = $end;
				continue;
			}
			$end = self::unseen( $html, $tag, $open[0], $at );
			if ( null === $end ) {
				return null;
			}
			$pending .= substr( $html, $at, $end - $at );
			$at       = $end;
		}
		if ( '' === $pending ) {
			return $units;
		}
		if ( array() === $units ) {
			return array( self::unseen_unit( $pending ) );
		}
		$units[ count( $units ) - 1 ]['after'] = $pending;
		return $units;
	}

	private static function unseen( string $html, string $tag, string $open, int $at ): ?int {
		if ( 'script' === $tag || 'style' === $tag ) {
			$close = stripos( $html, '</' . $tag, $at + strlen( $open ) );
			$gt    = false === $close ? false : strpos( $html, '>', $close );
			return false === $gt ? null : $gt + 1;
		}
		if ( 'link' === $tag || ( 'input' === $tag && 1 === preg_match( '/\stype\s*=\s*["\']?hidden\b/i', $open ) ) ) {
			return $at + strlen( $open );
		}
		$attrs = (string) preg_replace( '/"[^"]*"|\'[^\']*\'/', '""', $open );
		$flag  = static fn( string $name ): bool => 1 === preg_match( '/\s' . $name . '(?=[\s>\/=])/i', $attrs );
		if ( 'template' === $tag || 'noscript' === $tag || $flag( 'hidden' ) || ( 'dialog' === $tag && ! $flag( 'open' ) ) ) {
			return self::end_of( $html, $tag, $at );
		}
		return null;
	}

	private static function end_of( string $html, string $tag, int $at ): ?int {
		$pattern = '#<!--.*?-->|<(script|style)\b[^>]*>.*?</\1\s*>|<(/?)' . preg_quote( $tag, '#' ) . '\b[^>]*>#is';
		if ( ! preg_match_all( $pattern, $html, $hits, PREG_SET_ORDER | PREG_OFFSET_CAPTURE, $at ) ) {
			return null;
		}
		$depth = 0;
		foreach ( $hits as $hit ) {
			if ( ! isset( $hit[2] ) || -1 === $hit[2][1] ) {
				continue;
			}
			$depth += '/' === $hit[2][0] ? -1 : 1;
			if ( 0 === $depth ) {
				return $hit[0][1] + strlen( $hit[0][0] );
			}
		}
		return null;
	}

	private static function unseen_only( array $units ): bool {
		return 1 === count( $units ) && ! empty( $units[0]['unseen'] );
	}

	private static function unseen_unit( string $html ): array {
		return array(
			'html'    => $html,
			'key'     => '',
			'col'     => 0,
			'span'    => false,
			'min'     => 0.0,
			'movable' => false,
			'title'   => '',
			'unseen'  => true,
		);
	}

	public static function unit( string $html ): array {
		$open = 1 === preg_match( '#^\s*<section\b([^>]*)>#i', $html, $m ) ? $m[1] : '';
		$attr = static function ( string $name ) use ( $open ): ?string {
			return 1 === preg_match( '/\s' . preg_quote( $name, '/' ) . '="([^"]*)"/', $open, $a ) ? html_entity_decode( $a[1], ENT_QUOTES, 'UTF-8' ) : null;
		};
		$key   = (string) ( $attr( 'data-ra-key' ) ?? $attr( 'id' ) ?? '' );
		$title = 1 === preg_match( '#<h[23]\b[^>]*\bclass="rooster-admin-card__title"[^>]*>(.*?)</h[23]>#s', $html, $t ) ? trim( html_entity_decode( wp_strip_all_tags( $t[1] ), ENT_QUOTES, 'UTF-8' ) ) : '';
		return array(
			'html'    => $html,
			'key'     => 1 === preg_match( self::CARD_PATTERN, $key ) ? $key : '',
			'col'     => max( 0, (int) $attr( 'data-ra-col' ) ),
			'span'    => 'all' === $attr( 'data-ra-span' ),
			'min'     => max( 0.0, (float) $attr( 'data-ra-min' ) ),
			'movable' => 'false' !== $attr( 'data-ra-movable' ),
			'title'   => $title,
		);
	}

	private static function blank( string $html ): bool {
		return '' === trim( (string) preg_replace( '/<!--.*?-->/s', '', $html ) );
	}

	public static function arrange( array $bands, ?array $saved ): array {
		$order   = is_array( $saved['o'] ?? null ) ? $saved['o'] : array();
		$columns = is_array( $saved['c'] ?? null ) ? $saved['c'] : array();
		$moving = array();
		foreach ( $bands as $i => $band ) {
			if ( empty( $band['fixed'] ) ) {
				$moving[ (string) $band['key'] ] = $i;
			}
		}
		$keys = array();
		foreach ( $order as $k ) {
			if ( is_string( $k ) && isset( $moving[ $k ] ) && ! in_array( $k, $keys, true ) ) {
				$keys[] = $k;
			}
		}
		$at = 0;
		foreach ( array_keys( $moving ) as $k ) {
			$k = (string) $k;
			if ( ! in_array( $k, $keys, true ) ) {
				array_splice( $keys, min( $at, count( $keys ) ), 0, array( $k ) );
			}
			++$at;
		}
		$out  = array();
		$next = 0;
		foreach ( $bands as $band ) {
			if ( empty( $band['fixed'] ) ) {
				$band = $bands[ $moving[ $keys[ $next ] ] ];
				++$next;
			}
			if ( isset( $band['raw'] ) ) {
				$out[] = $band;
				continue;
			}
			$saved_cols      = ! empty( $band['fixed'] ) ? null : ( $columns[ (string) $band['key'] ] ?? null );
			$band['columns'] = self::place( $band['cards'], ! empty( $band['full'] ) || ! empty( $band['rows'] ) ? 1 : (int) $band['cols'], is_array( $saved_cols ) ? $saved_cols : null );
			$out[]           = $band;
		}
		return $out;
	}

	public static function place( array $units, int $cols, ?array $saved ): array {
		$cols   = max( 1, $cols );
		$out    = array_fill( 0, $cols, array() );
		$byKey  = array(); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		$placed = array();
		foreach ( $units as $i => $unit ) {
			if ( '' !== (string) $unit['key'] ) {
				$byKey[ (string) $unit['key'] ] = $i; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
			}
		}
		foreach ( array_values( (array) $saved ) as $c => $column ) {
			foreach ( is_array( $column ) ? $column : array() as $key ) {
				if ( is_string( $key ) && isset( $byKey[ $key ] ) && ! isset( $placed[ $byKey[ $key ] ] ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
					$out[ min( $c, $cols - 1 ) ][]  = $units[ $byKey[ $key ] ]; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
					$placed[ $byKey[ $key ] ] = true; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
				}
			}
		}
		foreach ( $units as $i => $unit ) {
			if ( isset( $placed[ $i ] ) ) {
				continue;
			}
			$col = (int) $unit['col'];
			if ( $col < 1 ) {
				$load = array_map( 'count', $out );
				$col  = (int) array_search( min( $load ), $load, true ) + 1;
			}
			$out[ min( $col, $cols ) - 1 ][] = $unit;
		}
		return $out;
	}

	public static function threshold( array $band ): int {
		$cols = (int) $band['cols'];
		if ( $cols < 2 || ! empty( $band['full'] ) ) {
			return 0;
		}
		$min = (float) $band['min'];
		foreach ( (array) $band['cards'] as $unit ) {
			$min = max( $min, (float) $unit['min'] );
		}
		if ( $min <= 0 ) {
			return self::DEFAULT_AT[ $cols ];
		}
		$need = ( '' !== (string) $band['ratio'] ? 3 * $min : $cols * $min ) + ( $cols - 1 ) * self::GAP;
		foreach ( self::THRESHOLDS as $at ) {
			if ( $at >= $need ) {
				return $at;
			}
		}
		return self::THRESHOLDS[ count( self::THRESHOLDS ) - 1 ];
	}

	public static function html( string $key, array $bands, array $opts = array() ): string {
		$movable = false !== ( $opts['movable'] ?? true );
		$slots   = 0;
		foreach ( $bands as $band ) {
			if ( empty( $band['fixed'] ) && ! isset( $band['raw'] ) ) {
				++$slots;
			}
		}
		$any  = false;
		$body = '';
		foreach ( $bands as $band ) {
			if ( isset( $band['raw'] ) ) {
				$body .= (string) $band['raw'];
				continue;
			}
			$free  = $movable && empty( $band['fixed'] );
			$cards = 0;
			foreach ( $band['columns'] as $column ) {
				foreach ( $column as $unit ) {
					$cards += ( '' !== (string) $unit['key'] && $unit['movable'] ) ? 1 : 0;
				}
			}
			$cols = '';
			foreach ( $band['columns'] as $c => $column ) {
				$inner = '';
				foreach ( $column as $unit ) {
					$can    = $free && '' !== (string) $unit['key'] && $unit['movable'] && ( ! empty( $band['full'] ) ? $slots > 1 : $cards > 1 );
					$any    = $any || $can;
					$inner .= self::card( $unit, $can );
				}
				$cols .= ! empty( $band['full'] ) || ! empty( $band['rows'] ) ? $inner : '<div class="rooster-admin-band__col" data-ra-col="' . ( $c + 1 ) . '">' . $inner . '</div>';
			}
			$at    = self::threshold( $band );
			$title = (string) $band['title'];
			$id    = '' !== $title ? 'rooster-admin-band-' . ( ++self::$bands ) : '';
			$tag   = '' !== $title ? 'section' : 'div';
			$class = 'rooster-admin-band' . ( (int) $band['cols'] > 1 && empty( $band['full'] ) ? ' is-cols-' . (int) $band['cols'] : '' ) . ( '' !== (string) $band['ratio'] ? ' is-ratio-' . $band['ratio'] : '' )
				. ( ! empty( $band['rows'] ) ? ' is-rows' : '' ) . ( ! empty( $band['full'] ) ? ' is-full' : '' ) . ( $at > 0 ? ' is-at-' . $at : '' );
			$body .= '<' . $tag . ( '' !== (string) ( $band['id'] ?? '' ) ? ' id="' . esc_attr( (string) $band['id'] ) . '"' : '' ) . ' class="' . esc_attr( $class ) . '" data-ra-band="' . esc_attr( (string) $band['key'] ) . '"' . ( ! $free ? ' data-ra-fixed=""' : '' ) . ( '' !== $id ? ' aria-labelledby="' . esc_attr( $id ) . '"' : '' ) . '>'
				. ( '' !== $title ? '<div class="rooster-admin-band__head"><p class="rooster-admin-band__title" id="' . esc_attr( $id ) . '">' . esc_html( $title ) . '</p>' . ( '' !== (string) $band['description'] ? '<p class="rooster-admin-band__desc">' . esc_html( (string) $band['description'] ) . '</p>' : '' ) . '</div>' : '' )
				. '<div class="' . ( ! empty( $band['full'] ) ? 'rooster-admin-band__full' : 'rooster-admin-band__grid' ) . '">' . $cols . '</div></' . $tag . '>';
		}
		$bar = '';
		if ( $any && ! isset( self::$head_reset[ $key ] ) && false !== ( $opts['reset'] ?? true ) ) {
			$bar = '<div class="rooster-admin-board__bar">' . self::reset_button( $key ) . '</div>';
		}
		if ( $any ) {
			wp_enqueue_script( 'rooster-admin-board' );
		}
		$store = 'layout' === ( $opts['store'] ?? '' ) ? ' data-ra-board-store="layout"' : '';
		$head  = '' !== (string) ( $opts['head'] ?? '' ) ? '<div class="rooster-admin-board__head">' . $opts['head'] . '</div>' : '';
		return '<div class="rooster-admin-board' . ( '' !== (string) ( $opts['class'] ?? '' ) ? ' ' . esc_attr( (string) $opts['class'] ) : '' ) . '" id="' . esc_attr( 'rooster-admin-board-' . sanitize_html_class( str_replace( '/', '-', $key ) ) ) . '" data-ra-board="' . esc_attr( $key ) . '"' . $store . '>'
			. $head . $bar . $body . '</div>' . ( $any ? self::reset_dialog() : '' );
	}

	private static function card( array $unit, bool $can ): string {
		$html = (string) $unit['html'];
		$key  = (string) $unit['key'];
		$near = array( (string) ( $unit['before'] ?? '' ), (string) ( $unit['after'] ?? '' ) );
		if ( '' === $key ) {
			return $near[0] . $html . $near[1];
		}
		if ( false === strpos( (string) strstr( $html, '>', true ), 'data-ra-key=' ) ) {
			$html = (string) preg_replace( '#^(\s*<section\b)#i', '$1 data-ra-key="' . esc_attr( $key ) . '"', $html, 1 );
		}
		if ( $can ) {
			$html = (string) preg_replace( '#(<header class="rooster-admin-card__head"[^>]*>)#', '$1' . self::grip( (string) $unit['title'] ), $html, 1 );
		}
		return $near[0] . $html . $near[1];
	}

	public static function grip( string $title ): string {
		/* translators: %s: the card's title. */
		$label = sprintf( __( 'Move the card "%s": drag it, use the arrow keys, or press Enter for the Move menu', 'rooster-lms' ), $title );
		return '<button type="button" class="rooster-admin-grip" data-ra-grip="" aria-haspopup="menu" aria-expanded="false" aria-label="' . esc_attr( $label ) . '" data-ra-tip="' . esc_attr__( 'Drag to move, or click for the Move menu', 'rooster-lms' ) . '">' . Icons::ui( 'grip', 16 ) . '</button>';
	}

	public static function reset_button( string $key, bool $head = false ): string {
		if ( $head ) {
			self::$head_reset[ $key ] = true;
		}
		return Ui::button(
			__( 'Reset layout', 'rooster-lms' ),
			array(
				'variant' => 'ghost',
				'size'    => 'sm',
				'icon'    => 'rotate-ccw',
				'class'   => 'is-tip-end',
				'attrs'   => array(
					'data-ra-board-reset' => $key,
					'data-ra-tip'         => __( 'Every card back to where the page puts it; your pins are kept', 'rooster-lms' ),
					'hidden'              => $head,
				),
			)
		);
	}

	public static function reset_dialog(): string {
		if ( self::$dialog ) {
			return '';
		}
		self::$dialog = true;
		return '<dialog class="rooster-admin-dialog rooster-admin-home__reset" id="rooster-admin-reset-dialog" aria-labelledby="rooster-admin-reset-title"><form method="dialog">'
			. '<div class="rooster-admin-dialog__header"><h2 id="rooster-admin-reset-title">' . esc_html__( 'Reset this page\'s layout?', 'rooster-lms' ) . '</h2></div>'
			. '<div class="rooster-admin-dialog__body"><p>' . esc_html__( 'Every card goes back to where the page puts it, in its own column and order. Your pinned items are kept.', 'rooster-lms' ) . '</p>'
			. '<p data-ra-reset-cards="" hidden>' . esc_html__( 'The cards you hid on this page come back too.', 'rooster-lms' ) . '</p></div>'
			. '<div class="rooster-admin-dialog__footer"><button type="submit" value="cancel" class="rooster-admin-button rooster-admin-button--secondary">' . esc_html__( 'Cancel', 'rooster-lms' ) . '</button>'
			. '<button type="submit" value="reset" class="rooster-admin-button rooster-admin-button--primary">' . esc_html__( 'Reset layout', 'rooster-lms' ) . '</button></div></form></dialog>';
	}

	public static function saved( string $key ): ?array {
		$product = Library::product();
		if ( '' === $product || get_current_user_id() <= 0 ) {
			return null;
		}
		$all = Prefs::get( get_current_user_id(), Prefs::BOARDS, $product, array() );
		return is_array( $all ) && is_array( $all[ $key ] ?? null ) ? $all[ $key ] : null;
	}

	public static function clean( $value ): ?array {
		if ( ! is_array( $value ) || array() !== array_diff( array_keys( $value ), array( 'o', 'c' ) ) ) {
			return null;
		}
		$order = $value['o'] ?? array();
		$cols  = $value['c'] ?? array();
		if ( ! is_array( $order ) || count( $order ) > self::MAX_BANDS || ! is_array( $cols ) || count( $cols ) > self::MAX_BANDS ) {
			return null;
		}
		$out = array(
			'o' => array(),
			'c' => array(),
		);
		foreach ( $order as $band ) {
			if ( ! is_string( $band ) || 1 !== preg_match( self::KEY_PATTERN, $band ) || in_array( $band, $out['o'], true ) ) {
				return null;
			}
			$out['o'][] = $band;
		}
		foreach ( $cols as $band => $columns ) {
			if ( ! is_string( $band ) || 1 !== preg_match( self::KEY_PATTERN, $band ) || ! is_array( $columns ) || count( $columns ) < 1 || count( $columns ) > 3 ) {
				return null;
			}
			$seen = array();
			$list = array();
			foreach ( array_values( $columns ) as $column ) {
				if ( ! is_array( $column ) ) {
					return null;
				}
				$keys = array();
				foreach ( $column as $card ) {
					if ( ! is_string( $card ) || 1 !== preg_match( self::CARD_PATTERN, $card ) || isset( $seen[ $card ] ) || count( $seen ) >= self::MAX_CARDS ) {
						return null;
					}
					$seen[ $card ] = true;
					$keys[]        = $card;
				}
				$list[] = $keys;
			}
			$out['c'][ $band ] = $list;
		}
		return $out;
	}

	public static function store( $boards, string $key, ?array $layout ): array {
		$boards = is_array( $boards ) ? $boards : array();
		unset( $boards[ $key ] );
		if ( null !== $layout ) {
			$boards[ $key ] = $layout;
		}
		while ( count( $boards ) > 1 && strlen( (string) wp_json_encode( $boards ) ) > self::MAX_BYTES ) {
			array_shift( $boards );
		}
		return $boards;
	}

	public static function words(): array {
		return array(
			/* translators: 1: the column, 2: the columns, 3: the card's place in its column, 4: the cards in it. */
			'column'   => __( 'Moved to column %1$s of %2$s, position %3$s of %4$s', 'rooster-lms' ),
			/* translators: 1: the card's place, 2: the cards. */
			'position' => __( 'Moved to position %1$s of %2$s', 'rooster-lms' ),
			/* translators: 1: the band's place on the page, 2: the bands that move. */
			'band'     => __( 'Moved to place %1$s of %2$s on the page', 'rooster-lms' ),
			'already'  => __( 'Already there', 'rooster-lms' ),
			/* translators: %s: the card's title. */
			'menu'     => __( 'Move "%s"', 'rooster-lms' ),
			'up'       => __( 'Move up', 'rooster-lms' ),
			'down'     => __( 'Move down', 'rooster-lms' ),
			'left'     => __( 'Move left', 'rooster-lms' ),
			'right'    => __( 'Move right', 'rooster-lms' ),
			/* translators: %s: a column's number. */
			'toColumn' => __( 'Move to column %s', 'rooster-lms' ),
			'top'      => __( 'Move to the top', 'rooster-lms' ),
			'first'    => __( 'Move to the top of the page', 'rooster-lms' ),
		);
	}

	public static function problems(): array {
		return self::$problems;
	}

	public static function forget(): void {
		self::$stack      = array();
		self::$head_reset = array();
		self::$problems   = array();
		self::$bands      = 0;
		self::$dialog     = false;
		self::$page       = null;
	}
}
