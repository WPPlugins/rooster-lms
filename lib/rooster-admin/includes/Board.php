<?php

namespace Rooster\Admin;

defined( 'ABSPATH' ) || exit;

final class Board {

	public const THRESHOLDS = array( 45, 50, 55, 60, 65, 69, 75, 80, 90, 100, 120 );

	public const DEFAULT_AT = array(
		'1:1'   => 69,
		'2:1'   => 69,
		'1:2'   => 69,
		'1:1:1' => 90,
	);

	public const LAYOUTS = array( '1', '1:1', '1:2', '2:1', '1:3', '3:1', '1:1:1', '1:2:1', '2:1:1', '1:1:2', '1:1:1:1' );

	public const LAYOUT_MIN = 16;

	public const MAX_COLS = 4;

	public const ROW_PATTERN = '/^u\.row-[1-9][0-9]?$/';
	public const MAX_ROWS    = 20;

	public const GAP = 1.25;

	public const MAX_BYTES = Prefs::LIMITS[ Prefs::BOARDS ];

	public const VALUE_BYTES = 8192;

	public const MAX_BANDS = 40;
	public const MAX_CARDS = 80;

	public const KEY_PATTERN  = '/^[a-z0-9][a-z0-9_.\/-]{0,119}$/';
	public const CARD_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_:.-]{0,119}$/';

	private static array $stack = array();

	private static array $head_reset = array();

	private static array $problems = array();

	private static int $bands = 0;

	private static bool $dialog = false;

	private static array $head_edit = array();

	private static bool $tools = false;

	private static string $arranged = '';

	private static ?array $page = null;

	public static function capture( string $key, array $opts, callable $render ): void {
		self::$stack[] = array(
			'key'   => $key,
			'opts'  => $opts,
			'bands' => array(),
			'band'  => null,
		);

		$i = count( self::$stack ) - 1;
		ob_start( array( self::class, 'emit' ) );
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
		self::loose( $i, self::take() );
		$board = array_pop( self::$stack );
		$opts  = (array) $board['opts'];
		if ( isset( $board['head'] ) ) {
			$opts['head'] = (string) $board['head'];
		}
		self::$arranged = self::render( (string) $board['key'], $board['bands'], $opts );
		ob_end_flush();
	}

	public static function from_html( string $key, string $html, array $opts = array() ): string {
		if ( self::blank( $html ) ) {
			return $html;
		}
		self::$stack[] = array(
			'key'   => $key,
			'opts'  => $opts,
			'bands' => array(),
			'band'  => null,
		);
		self::loose( count( self::$stack ) - 1, $html );
		$board = array_pop( self::$stack );
		if ( isset( $board['head'] ) ) {
			$opts['head'] = (string) $board['head'];
		}
		return self::render( $key, $board['bands'], $opts );
	}

	public static function emit( string $buffer, int $phase ): string {
		if ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) {
			return '';
		}
		$out            = self::$arranged . $buffer;
		self::$arranged = '';
		return $out;
	}

	public static function page( callable $render ): void {
		$outer      = self::$page;
		self::$page = array( 'board' => -1 );

		$level = count( self::$stack );
		ob_start( array( self::class, 'emit' ) );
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
		self::$arranged = self::render( (string) $board['key'], $board['bands'], $opts );
		if ( ob_get_level() > 0 ) {
			ob_flush();
		}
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
			$layout           = self::layout_of( $cols, $ratio );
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
				'layout'      => $layout,
				'default'     => $layout,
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
				$band['had']   = true;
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
		if ( is_string( $cols ) && in_array( $cols, self::LAYOUTS, true ) ) {
			return self::shape( $cols );
		}
		return array( max( 1, min( self::MAX_COLS, (int) $cols ) ), '' );
	}

	public static function shape( string $layout ): array {
		$parts = self::parts( $layout );
		return array( count( $parts ), count( array_unique( $parts ) ) > 1 ? implode( '-', $parts ) : '' );
	}

	public static function parts( string $layout ): array {
		return array_map( 'intval', explode( ':', $layout ) );
	}

	public static function layout_of( int $cols, string $ratio ): string {
		return '' !== $ratio ? str_replace( '-', ':', $ratio ) : implode( ':', array_fill( 0, max( 1, $cols ), '1' ) );
	}

	public static function flex( array $band ): bool {
		return ! isset( $band['raw'] ) && empty( $band['fixed'] ) && empty( $band['full'] ) && empty( $band['rows'] );
	}

	private static function holds_wide( array $band ): bool {
		foreach ( (array) ( $band['cards'] ?? array() ) as $unit ) {
			if ( ! empty( $unit['span'] ) ) {
				return true;
			}
		}
		return false;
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
			$end  = 'form' === $tag ? self::end_of( $html, 'form', $at ) : null;
			$card = null !== $end ? self::form_card( substr( $html, $at, $end - $at ) ) : null;
			if ( null !== $card ) {
				$unit           = self::unit( $card );
				$unit['html']   = substr( $html, $at, $end - $at );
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

	private static function form_card( string $form ): ?string {
		$start = strpos( $form, '>' );
		$close = strripos( $form, '</form' );
		if ( false === $start || false === $close || $close <= $start ) {
			return null;
		}
		$units = self::split( substr( $form, $start + 1, $close - $start - 1 ) );
		$cards = null === $units ? array() : array_values( array_filter( $units, static fn( array $unit ): bool => empty( $unit['unseen'] ) ) );
		if ( 1 !== count( $cards ) || ! empty( $cards[0]['alone'] ) || '' === (string) $cards[0]['key'] || 1 !== preg_match( '#^\s*<section\b#i', (string) $cards[0]['html'] ) ) {
			return null;
		}
		return (string) $cards[0]['html'];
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
		$layouts = is_array( $saved['l'] ?? null ) ? $saved['l'] : array();
		$keys = array();
		foreach ( $bands as $band ) {
			$keys[ (string) ( $band['key'] ?? '' ) ] = true;
		}
		$added = array();
		foreach ( is_array( $saved['r'] ?? null ) ? array_slice( $saved['r'], 0, self::MAX_ROWS ) : array() as $row ) {
			if ( is_string( $row ) && 1 === preg_match( self::ROW_PATTERN, $row ) && ! isset( $keys[ $row ] ) ) {
				$keys[ $row ] = true;
				$added[]      = array(
					'title'       => '',
					'description' => '',
					'cols'        => 2,
					'ratio'       => '',
					'layout'      => '1:1',
					'default'     => '',
					'rows'        => false,
					'fixed'       => false,
					'min'         => 0.0,
					'id'          => '',
					'key'         => $row,
					'cards'       => array(),
					'full'        => false,
					'person'      => true,
				);
			}
		}
		if ( $added ) {
			$first = count( $bands );
			foreach ( $bands as $i => $band ) {
				if ( empty( $band['fixed'] ) ) {
					$first = $i;
					break;
				}
			}
			array_splice( $bands, $first, 0, $added );
		}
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
			$wide = self::flex( $band ) && self::holds_wide( $band );
			if ( $wide ) {
				$band['wide'] = true;
			}
			$layout = self::flex( $band ) && ! $wide ? ( $layouts[ (string) $band['key'] ] ?? '' ) : '';
			if ( is_string( $layout ) && in_array( $layout, self::LAYOUTS, true ) ) {
				[ $band['cols'], $band['ratio'] ] = self::shape( $layout );
				$band['layout']                   = $layout;
			}
			$out[] = $band;
		}
		$pool = array();
		$n    = 0;
		foreach ( $out as $i => $band ) {
			if ( ! self::flex( $band ) ) {
				continue;
			}
			foreach ( $band['cards'] as $j => $unit ) {
				$unit['n']                = ++$n;
				$unit['min']              = max( (float) $unit['min'], (float) $band['min'] );
				$out[ $i ]['cards'][ $j ] = $unit;
				$key                      = (string) $unit['key'];
				if ( '' !== $key && ! empty( $unit['movable'] ) && empty( $unit['span'] ) && ! isset( $pool[ $key ] ) ) {
					$pool[ $key ] = $unit;
				}
			}
		}
		$placed = array();
		$filled = array();
		foreach ( $out as $i => $band ) {
			if ( ! self::flex( $band ) ) {
				continue;
			}
			$own = array();
			foreach ( $band['cards'] as $unit ) {
				$key = (string) $unit['key'];
				if ( '' !== $key && ! isset( $own[ $key ] ) && ( ! isset( $pool[ $key ] ) || $pool[ $key ]['n'] !== $unit['n'] ) ) {
					$own[ $key ] = $unit;
				}
			}
			$cols         = max( 1, (int) $band['cols'] );
			$filled[ $i ] = array_fill( 0, $cols, array() );
			$saved_cols   = $columns[ (string) $band['key'] ] ?? array();
			foreach ( array_values( is_array( $saved_cols ) ? $saved_cols : array() ) as $c => $column ) {
				foreach ( is_array( $column ) ? $column : array() as $key ) {
					if ( ! is_string( $key ) ) {
						continue;
					}
					$unit = isset( $pool[ $key ] ) && ! isset( $placed[ $pool[ $key ]['n'] ] ) ? $pool[ $key ] : null;
					$unit = null === $unit && isset( $own[ $key ] ) && ! isset( $placed[ $own[ $key ]['n'] ] ) ? $own[ $key ] : $unit;
					if ( null !== $unit ) {
						$filled[ $i ][ min( $c, $cols - 1 ) ][] = $unit;
						$placed[ $unit['n'] ]                   = true;
					}
				}
			}
		}
		foreach ( $out as $i => $band ) {
			if ( isset( $band['raw'] ) ) {
				continue;
			}
			if ( ! self::flex( $band ) ) {
				$saved_cols            = ! empty( $band['fixed'] ) ? null : ( $columns[ (string) $band['key'] ] ?? null );
				$out[ $i ]['columns'] = self::place( $band['cards'], ! empty( $band['full'] ) || ! empty( $band['rows'] ) ? 1 : (int) $band['cols'], is_array( $saved_cols ) ? $saved_cols : null );
				continue;
			}
			$rest = array();
			foreach ( $band['cards'] as $unit ) {
				if ( ! isset( $placed[ $unit['n'] ] ) ) {
					$rest[] = $unit;
				}
			}
			$out[ $i ]['columns'] = self::spread( $filled[ $i ], $rest );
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
		$rest = array();
		foreach ( $units as $i => $unit ) {
			if ( ! isset( $placed[ $i ] ) ) {
				$rest[] = $unit;
			}
		}
		return self::spread( $out, $rest );
	}

	private static function spread( array $columns, array $units ): array {
		$cols = max( 1, count( $columns ) );
		foreach ( $units as $unit ) {
			$col = (int) $unit['col'];
			if ( $col < 1 ) {
				$load = array_map( 'count', $columns );
				$col  = (int) array_search( min( $load ), $load, true ) + 1;
			}
			$columns[ min( $col, $cols ) - 1 ][] = $unit;
		}
		return $columns;
	}

	public static function threshold( array $band ): int {
		$cols = (int) $band['cols'];
		if ( $cols < 2 || ! empty( $band['full'] ) ) {
			return 0;
		}
		$layout = (string) ( $band['layout'] ?? self::layout_of( $cols, (string) $band['ratio'] ) );
		$parts  = self::parts( $layout );
		$min    = (float) $band['min'];
		$units = isset( $band['columns'] ) && is_array( $band['columns'] ) ? array_merge( array(), ...array_values( $band['columns'] ) ) : (array) $band['cards'];
		foreach ( $units as $unit ) {
			$min = max( $min, (float) $unit['min'] );
		}
		if ( $min <= 0 ) {
			if ( isset( self::DEFAULT_AT[ $layout ] ) && (string) ( $band['default'] ?? $layout ) === $layout ) {
				return self::DEFAULT_AT[ $layout ];
			}
			$min = self::LAYOUT_MIN;
		}
		$need = array_sum( $parts ) / max( 1, min( $parts ) ) * $min + ( $cols - 1 ) * self::GAP;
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
		$flex_cards = 0;
		$flex_rows  = 0;
		foreach ( $bands as $band ) {
			if ( $movable && self::flex( $band ) ) {
				++$flex_rows;
				foreach ( (array) ( $band['columns'] ?? array() ) as $column ) {
					foreach ( $column as $unit ) {
						$flex_cards += ( '' !== (string) $unit['key'] && $unit['movable'] && empty( $unit['span'] ) ) ? 1 : 0;
					}
				}
			}
		}
		$any   = false;
		$shown = false;
		$body  = '';
		foreach ( $bands as $band ) {
			if ( isset( $band['raw'] ) ) {
				$body .= (string) $band['raw'];
				continue;
			}
			$free  = $movable && empty( $band['fixed'] );
			$flex  = $free && self::flex( $band );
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
					$can    = $free && '' !== (string) $unit['key'] && $unit['movable'] && ( ! empty( $band['full'] ) ? $slots > 1 : ( $flex && empty( $unit['span'] ) ? $flex_cards > 0 : $cards > 1 ) );
					$hide   = $can && $flex && empty( $band['full'] ) && empty( $unit['span'] ) && 1 === $flex_cards && count( $band['columns'] ) < 2;
					$any    = $any || $can;
					$shown  = $shown || ( $can && ! $hide );
					$inner .= self::card( $unit, $can, $hide );
				}
				$cols .= ! empty( $band['full'] ) || ! empty( $band['rows'] ) ? $inner : '<div class="rooster-admin-band__col" data-ra-col="' . ( $c + 1 ) . '">' . $inner . '</div>';
			}
			$at    = self::threshold( $band );
			$title = (string) $band['title'];
			$id    = '' !== $title ? 'rooster-admin-band-' . ( ++self::$bands ) : '';
			$tag   = '' !== $title ? 'section' : 'div';
			$person = ! empty( $band['person'] );
			$empty  = $flex && 0 === array_sum( array_map( 'count', $band['columns'] ) ) && ( $person || ! empty( $band['had'] ) );
			$class  = 'rooster-admin-band' . ( (int) $band['cols'] > 1 && empty( $band['full'] ) ? ' is-cols-' . (int) $band['cols'] : '' ) . ( '' !== (string) $band['ratio'] ? ' is-ratio-' . $band['ratio'] : '' )
				. ( ! empty( $band['rows'] ) ? ' is-rows' : '' ) . ( ! empty( $band['full'] ) ? ' is-full' : '' ) . ( $at > 0 ? ' is-at-' . $at : '' )
				. ( $person ? ' is-person' : '' ) . ( $empty ? ' is-empty' : '' );
			$flex_attrs = $flex && $flex_cards > 0
				? ' data-ra-flex="" data-ra-layout="' . esc_attr( (string) ( $band['layout'] ?? self::layout_of( (int) $band['cols'], (string) $band['ratio'] ) ) ) . '" data-ra-default-layout="' . esc_attr( (string) ( $band['default'] ?? '' ) ) . '"'
					. ( $person ? ' data-ra-person=""' : '' ) . ( ! empty( $band['had'] ) ? ' data-ra-had=""' : '' ) . ( (float) $band['min'] > 0 ? ' data-ra-min="' . esc_attr( (string) (float) $band['min'] ) . '"' : '' )
					. ( ! empty( $band['wide'] ) ? ' data-ra-layout-fixed=""' : '' )
				: '';
			$body .= '<' . $tag . ( '' !== (string) ( $band['id'] ?? '' ) ? ' id="' . esc_attr( (string) $band['id'] ) . '"' : '' ) . ' class="' . esc_attr( $class ) . '" data-ra-band="' . esc_attr( (string) $band['key'] ) . '"' . ( ! $free ? ' data-ra-fixed=""' : '' ) . $flex_attrs . ( '' !== $id ? ' aria-labelledby="' . esc_attr( $id ) . '"' : '' ) . '>'
				. ( '' !== $title ? '<div class="rooster-admin-band__head"><p class="rooster-admin-band__title" id="' . esc_attr( $id ) . '">' . esc_html( $title ) . '</p>' . ( '' !== (string) $band['description'] ? '<p class="rooster-admin-band__desc">' . esc_html( (string) $band['description'] ) . '</p>' : '' ) . '</div>' : '' )
				. '<div class="' . ( ! empty( $band['full'] ) ? 'rooster-admin-band__full' : 'rooster-admin-band__grid' ) . '">' . $cols . '</div></' . $tag . '>';
		}
		$edit = $movable && $flex_rows > 0 && $flex_cards > 0;
		$bar  = ( $edit && ! isset( self::$head_edit[ $key ] ) ? self::edit_button( $key ) : '' )
			. ( $any && ! isset( self::$head_reset[ $key ] ) && false !== ( $opts['reset'] ?? true ) ? self::reset_button( $key, false, ! $shown ) : '' );
		$bar  = '' !== $bar ? '<div class="rooster-admin-board__bar">' . $bar . '</div>' : '';
		if ( $any ) {
			wp_enqueue_script( 'rooster-admin-board' );
		}
		$head = '' !== (string) ( $opts['head'] ?? '' ) ? '<div class="rooster-admin-board__head">' . $opts['head'] . '</div>' : '';
		$shows = trim( ( $edit && isset( self::$head_edit[ $key ] ) ? 'edit ' : '' ) . ( $shown && isset( self::$head_reset[ $key ] ) && false !== ( $opts['reset'] ?? true ) ? 'reset' : '' ) );
		return '<div class="rooster-admin-board' . ( '' !== (string) ( $opts['class'] ?? '' ) ? ' ' . esc_attr( (string) $opts['class'] ) : '' ) . '" id="' . esc_attr( 'rooster-admin-board-' . sanitize_html_class( str_replace( '/', '-', $key ) ) ) . '" data-ra-board="' . esc_attr( $key ) . '"' . ( '' !== $shows ? ' data-ra-shows="' . $shows . '"' : '' ) . '>'
			. $head . $bar . $body . '</div>' . ( $any ? self::reset_dialog() : '' ) . ( $edit ? self::tools() : '' );
	}

	private static function card( array $unit, bool $can, bool $hide = false ): string {
		$html = (string) $unit['html'];
		$key  = (string) $unit['key'];
		$near = array( (string) ( $unit['before'] ?? '' ), (string) ( $unit['after'] ?? '' ) );
		if ( '' === $key ) {
			return $near[0] . $html . $near[1];
		}
		if ( false === strpos( (string) strstr( $html, '>', true ), 'data-ra-key=' ) ) {
			$html = (string) preg_replace( '#^(\s*<(?:section|form)\b)#i', '$1 data-ra-key="' . esc_attr( $key ) . '"', $html, 1 );
		}
		$min = (float) ( $unit['min'] ?? 0 );
		if ( $min > 0 && false === strpos( (string) strstr( $html, '>', true ), 'data-ra-min=' ) ) {
			$html = (string) preg_replace( '#^(\s*<(?:section|form)\b[^>]*)>#i', '$1 data-ra-min="' . esc_attr( (string) $min ) . '">', $html, 1 );
		}
		if ( ! empty( $unit['span'] ) && 1 === preg_match( '#^\s*<form\b#i', $html ) && false === strpos( (string) strstr( $html, '>', true ), 'data-ra-span=' ) ) {
			$html = (string) preg_replace( '#^(\s*<form\b)#i', '$1 data-ra-span="all"', $html, 1 );
		}
		if ( $can ) {
			$html = (string) preg_replace( '#(<header class="rooster-admin-card__head"[^>]*>)#', '$1' . self::grip( (string) $unit['title'], $hide ), $html, 1 );
		}
		return $near[0] . $html . $near[1];
	}

	public static function grip( string $title, bool $hidden = false ): string {
		/* translators: %s: the card's title. */
		$label = sprintf( __( 'Move the card "%s": drag it, use the arrow keys, or press Enter for the Move menu', 'rooster-lms' ), $title );
		return '<button type="button" class="rooster-admin-grip" data-ra-grip="" aria-haspopup="menu" aria-expanded="false" aria-label="' . esc_attr( $label ) . '" data-ra-tip="' . esc_attr__( 'Drag to move, or click for the Move menu', 'rooster-lms' ) . '"' . ( $hidden ? ' hidden' : '' ) . '>' . Icons::ui( 'grip', 16 ) . '</button>';
	}

	public static function reset_button( string $key, bool $head = false, bool $hidden = false ): string {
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
					'hidden'              => $head || $hidden,
					'data-ra-pending'     => $head,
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
			. '<div class="rooster-admin-dialog__body"><p>' . esc_html__( 'Every card goes back to where the page puts it, in its own column and order; the rows you added go and every row takes the page\'s own layout again. Your pinned items are kept.', 'rooster-lms' ) . '</p>'
			. '<p data-ra-reset-cards="" hidden>' . esc_html__( 'The cards you hid on this page come back too.', 'rooster-lms' ) . '</p></div>'
			. '<div class="rooster-admin-dialog__footer"><button type="submit" value="cancel" class="rooster-admin-button rooster-admin-button--secondary">' . esc_html__( 'Cancel', 'rooster-lms' ) . '</button>'
			. '<button type="submit" value="reset" class="rooster-admin-button rooster-admin-button--primary">' . esc_html__( 'Reset layout', 'rooster-lms' ) . '</button></div></form></dialog>';
	}

	public static function edit_button( string $key, bool $head = false ): string {
		if ( $head ) {
			self::$head_edit[ $key ] = true;
		}
		return Ui::button(
			__( 'Edit layout', 'rooster-lms' ),
			array(
				'variant' => 'ghost',
				'size'    => 'sm',
				'icon'    => 'layout-grid',
				'class'   => 'is-tip-end',
				'attrs'   => array(
					'data-ra-board-edit' => $key,
					'aria-pressed'       => 'false',
					'data-ra-tip'        => __( 'Choose the columns of each row, add rows, move cards between them', 'rooster-lms' ),
					'hidden'             => true,
					'data-ra-pending'    => $head,
				),
			)
		);
	}

	public static function layout_names(): array {
		return array(
			'1'       => __( 'One column', 'rooster-lms' ),
			'1:1'     => __( 'Two equal columns', 'rooster-lms' ),
			'1:2'     => __( 'Two columns, the second twice as wide', 'rooster-lms' ),
			'2:1'     => __( 'Two columns, the first twice as wide', 'rooster-lms' ),
			'1:3'     => __( 'Two columns, the second three times as wide', 'rooster-lms' ),
			'3:1'     => __( 'Two columns, the first three times as wide', 'rooster-lms' ),
			'1:1:1'   => __( 'Three equal columns', 'rooster-lms' ),
			'1:2:1'   => __( 'Three columns, the middle one twice as wide', 'rooster-lms' ),
			'2:1:1'   => __( 'Three columns, the first twice as wide', 'rooster-lms' ),
			'1:1:2'   => __( 'Three columns, the last twice as wide', 'rooster-lms' ),
			'1:1:1:1' => __( 'Four equal columns', 'rooster-lms' ),
		);
	}

	public static function layout_picture( string $layout ): string {
		$bars = '';
		foreach ( self::parts( $layout ) as $part ) {
			$bars .= '<span class="is-w' . (int) $part . '"></span>';
		}
		return '<span class="rooster-admin-layoutpic" aria-hidden="true">' . $bars . '</span>';
	}

	public static function tools(): string {
		if ( self::$tools ) {
			return '';
		}
		self::$tools = true;
		$items       = '';
		foreach ( self::layout_names() as $layout => $name ) {
			$items .= '<button type="button" class="rooster-admin-layoutmenu__item" role="menuitemradio" aria-checked="false" data-ra-layout-choice="' . esc_attr( $layout ) . '" data-ra-layout-name="' . esc_attr( $name ) . '">'
				. self::layout_picture( (string) $layout ) . '<span class="rooster-admin-layoutmenu__ratio">' . esc_html( (string) $layout ) . '</span><span class="rooster-admin-layoutmenu__name">' . esc_html( $name ) . '</span></button>';
		}
		$grid = array(
			't' => self::THRESHOLDS,
			'd' => self::DEFAULT_AT,
			'm' => self::LAYOUT_MIN,
			'g' => self::GAP,
			'x' => self::MAX_ROWS,
		);
		$small = static fn( string $label, string $icon, array $attrs ): string => Ui::button(
			$label,
			array(
				'variant'   => 'ghost',
				'size'      => 'sm',
				'icon'      => $icon,
				'icon_only' => true,
				'attrs'     => $attrs,
			)
		);
		return '<template id="rooster-admin-boardgrid" data-ra-grid="' . esc_attr( (string) wp_json_encode( $grid ) ) . '">'
			. '<div class="rooster-admin-board__add" data-ra-add-bar=""><button type="button" class="rooster-admin-button rooster-admin-button--sm" data-ra-row-add="">' . Icons::svg( 'plus', 15 ) . esc_html__( 'Add a row', 'rooster-lms' ) . '</button>'
			. '<p class="rooster-admin-board__hint">' . esc_html__( 'A new row starts at the top: choose its layout, drag cards into its columns, move it where you like. Done keeps your layout; Reset layout brings back the page\'s own.', 'rooster-lms' ) . '</p></div>'
			. '<div class="rooster-admin-band__tools" data-ra-row-tools=""><span class="rooster-admin-band__label" data-ra-row-label=""></span>'
			. '<button type="button" class="rooster-admin-button rooster-admin-button--sm rooster-admin-layoutbtn" data-ra-layout-open="" aria-haspopup="menu" aria-expanded="false" aria-label="' . esc_attr__( 'Layout of this row', 'rooster-lms' ) . '"><span data-ra-layout-pic=""></span><span data-ra-layout-text=""></span></button>'
			. $small( __( 'Move this row up', 'rooster-lms' ), 'arrow-up', array( 'data-ra-row-move' => 'up' ) )
			. $small( __( 'Move this row down', 'rooster-lms' ), 'arrow-down', array( 'data-ra-row-move' => 'down' ) )
			. $small( __( 'Remove this row (its cards go to the row above)', 'rooster-lms' ), 'trash-2', array( 'data-ra-row-remove' => '' ) )
			. '</div><div data-ra-layout-items="">' . $items . '</div></template>';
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
		if ( ! is_array( $value ) || array() !== array_diff( array_keys( $value ), array( 'o', 'c', 'l', 'r' ) ) ) {
			return null;
		}
		$layouts = $value['l'] ?? array();
		$rows    = $value['r'] ?? array();
		if ( ! is_array( $layouts ) || count( $layouts ) > self::MAX_BANDS + self::MAX_ROWS || ! is_array( $rows ) || count( $rows ) > self::MAX_ROWS ) {
			return null;
		}
		$extra = array();
		foreach ( $layouts as $band => $layout ) {
			if ( ! is_string( $band ) || 1 !== preg_match( self::KEY_PATTERN, $band ) || ! is_string( $layout ) || ! in_array( $layout, self::LAYOUTS, true ) ) {
				return null;
			}
			$extra['l'][ $band ] = $layout;
		}
		foreach ( array_values( $rows ) as $row ) {
			if ( ! is_string( $row ) || 1 !== preg_match( self::ROW_PATTERN, $row ) || in_array( $row, $extra['r'] ?? array(), true ) ) {
				return null;
			}
			$extra['r'][] = $row;
		}
		$order = $value['o'] ?? array();
		$cols  = $value['c'] ?? array();
		if ( ! is_array( $order ) || count( $order ) > self::MAX_BANDS + self::MAX_ROWS || ! is_array( $cols ) || count( $cols ) > self::MAX_BANDS + self::MAX_ROWS ) {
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
			if ( ! is_string( $band ) || 1 !== preg_match( self::KEY_PATTERN, $band ) || ! is_array( $columns ) || count( $columns ) < 1 || count( $columns ) > self::MAX_COLS ) {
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
		return $out + $extra;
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
			'column'     => __( 'Moved to column %1$s of %2$s, position %3$s of %4$s', 'rooster-lms' ),
			/* translators: 1: the card's place, 2: the cards. */
			'position'   => __( 'Moved to position %1$s of %2$s', 'rooster-lms' ),
			/* translators: 1: the band's place on the page, 2: the bands that move. */
			'band'       => __( 'Moved to place %1$s of %2$s on the page', 'rooster-lms' ),
			'already'    => __( 'Already there', 'rooster-lms' ),
			/* translators: %s: the card's title. */
			'menu'       => __( 'Move "%s"', 'rooster-lms' ),
			'up'         => __( 'Move up', 'rooster-lms' ),
			'down'       => __( 'Move down', 'rooster-lms' ),
			'left'       => __( 'Move left', 'rooster-lms' ),
			'right'      => __( 'Move right', 'rooster-lms' ),
			/* translators: %s: a column's number. */
			'toColumn'   => __( 'Move to column %s', 'rooster-lms' ),
			'top'        => __( 'Move to the top', 'rooster-lms' ),
			'first'      => __( 'Move to the top of the page', 'rooster-lms' ),
			/* translators: 1: the row, 2: the rows, 3: the column, 4: the columns, 5: the card's place in its column, 6: the cards in it. */
			'rowColumn'  => __( 'Moved to row %1$s of %2$s, column %3$s of %4$s, position %5$s of %6$s', 'rooster-lms' ),
			'rowAbove'   => __( 'Move to the row above', 'rooster-lms' ),
			'rowBelow'   => __( 'Move to the row below', 'rooster-lms' ),
			'edit'       => __( 'Edit layout', 'rooster-lms' ),
			'done'       => __( 'Done', 'rooster-lms' ),
			'editing'    => __( 'Editing the layout: each row has its layout and its tools; drag cards between rows. Done to finish.', 'rooster-lms' ),
			'edited'     => __( 'Layout saved.', 'rooster-lms' ),
			/* translators: 1: the row's place, 2: the rows. */
			'row'        => __( 'Row %1$s of %2$s', 'rooster-lms' ),
			/* translators: 1: the row's place, 2: the rows, 3: its layout's name. */
			'layoutOf'   => __( 'Layout of row %1$s of %2$s: %3$s. Change it', 'rooster-lms' ),
			/* translators: %s: the row's place. */
			'layoutMenu' => __( 'Layouts for row %s', 'rooster-lms' ),
			/* translators: 1: the row's place, 2: its layout's name. */
			'layoutSet'  => __( 'Row %1$s: %2$s', 'rooster-lms' ),
			'rowAdded'   => __( 'A row was added at the top. Choose its layout, then drag cards into it.', 'rooster-lms' ),
			/* translators: 1: the row's new place, 2: the rows. */
			'rowMoved'   => __( 'The row moved to place %1$s of %2$s', 'rooster-lms' ),
			'rowRemoved' => __( 'The row was removed; its cards went to the row above.', 'rooster-lms' ),
			'rowFirst'   => __( 'The row was removed; its cards went to the row below.', 'rooster-lms' ),
			'dropHere'   => __( 'Drop a card here', 'rooster-lms' ),
			'maxRows'    => __( 'This page has as many added rows as it can take.', 'rooster-lms' ),
			'wideRow'    => __( 'This row keeps one column: a card in it needs the page\'s width.', 'rooster-lms' ),
		);
	}

	public static function problems(): array {
		return self::$problems;
	}

	public static function forget(): void {
		self::$stack      = array();
		self::$head_reset = array();
		self::$head_edit  = array();
		self::$problems   = array();
		self::$bands      = 0;
		self::$dialog     = false;
		self::$tools      = false;
		self::$page       = null;
		self::$arranged   = '';
	}
}
