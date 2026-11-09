<?php

namespace Rooster\Admin;

defined( 'ABSPATH' ) || exit;

final class Notices {

	private const IDLE = 0;

	private const HOLDING = 1;

	private const PLACING = 2;

	private const DONE = 3;

	private static $state = self::IDLE;

	private static $level = 0;

	private static $notices = '';

	public static function hold(): void {
		if ( ! doing_action( 'all_admin_notices' ) ) {
			if ( self::IDLE === self::$state && '' !== Library::product() ) {
				self::$state = self::DONE;
				if ( ob_start() ) {
					self::$level = ob_get_level();
					self::$state = self::HOLDING;
				}
			}
			return;
		}
		if ( self::HOLDING !== self::$state ) {
			return;
		}
		self::$state = self::DONE;
		if ( ob_get_level() !== self::$level ) {
			return;
		}
		$notices = (string) ob_get_clean();
		$cut     = self::cut( $notices, true );
		if ( null === $cut || ( '' === $cut['core'] && '' === $cut['kit'] ) ) {
			echo $notices; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- what WordPress and the plugins printed on the notices' hooks, unchanged.
			return;
		}
		self::$notices = $notices;
		if ( ob_start( array( self::class, 'place' ) ) ) {
			self::$level = ob_get_level();
			self::$state = self::PLACING;
			return;
		}
		self::$notices = '';
		echo $notices; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- as above.
	}

	public static function finish(): void {
		if ( self::PLACING === self::$state && ob_get_level() === self::$level ) {
			ob_end_flush();
		}
	}

	public static function place( string $buffer, int $phase ): string {
		if ( self::PLACING !== self::$state ) {
			return $buffer;
		}
		if ( 0 !== ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) ) {
			if ( 0 !== ( $phase & PHP_OUTPUT_HANDLER_FINAL ) ) {
				self::$state = self::DONE;
			}
			return '';
		}
		self::$state   = self::DONE;
		$notices       = self::$notices;
		self::$notices = '';
		return self::arrange( $notices, $buffer );
	}

	public static function arrange( string $notices, string $page ): string {
		$mark = self::mark( $page );
		$cut  = null !== $mark ? self::cut( $notices, $mark['kit'] ) : null;
		if ( null === $cut ) {
			return $notices . $page;
		}
		return $cut['stay'] . substr( $page, 0, $mark['at'] ) . $cut['core'] . $cut['kit'] . substr( $page, $mark['at'] );
	}

	private static function mark( string $page ): ?array {
		$ends = false !== strpos( $page, 'wp-header-end' );
		if ( ! $ends && ( 1 !== preg_match( '/<h[12][\s>]/i', $page ) || 1 !== preg_match( '/\sclass\s*=\s*["\']?(?:[^"\'>]*\s)?wrap[\s"\'>]/i', $page ) ) ) {
			return null;
		}
		$scan    = self::scanner( $page );
		$divs    = 0;
		$wrap    = 0;
		$heading = null;
		while ( $scan->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$tag = (string) $scan->get_tag();
			if ( 'DIV' === $tag ) {
				if ( $scan->is_tag_closer() ) {
					$wrap = $wrap === $divs ? 0 : $wrap;
					--$divs;
					continue;
				}
				++$divs;
				$wrap = 0 === $wrap && true === $scan->has_class( 'wrap' ) ? $divs : $wrap;
			}
			if ( $scan->is_tag_closer() ) {
				continue;
			}
			if ( true === $scan->has_class( 'wp-header-end' ) ) {
				$at = self::after( $scan, $tag );
				return null !== $at ? array( 'at' => $at, 'kit' => 0 !== $wrap ) : null;
			}
			if ( null === $heading && 0 !== $wrap && ( 'H1' === $tag || 'H2' === $tag ) ) {
				$heading = self::after( $scan, $tag );
				if ( ! $ends ) {
					break;
				}
			}
		}
		return null !== $heading ? array( 'at' => $heading, 'kit' => false ) : null;
	}

	private static function after( $scan, string $tag ): ?int {
		$span = $scan->span();
		if ( \WP_HTML_Processor::is_void( $tag ) ) {
			return $span[1];
		}
		$depth = 1;
		while ( $scan->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			if ( $tag !== $scan->get_tag() ) {
				continue;
			}
			$depth += $scan->is_tag_closer() ? -1 : 1;
			if ( 0 === $depth ) {
				return $scan->span()[1];
			}
		}
		return null;
	}

	private static function cut( string $notices, bool $kit ): ?array {
		$scan  = self::scanner( $notices );
		$cuts  = array();
		$divs  = 0;
		$open  = null;
		$after = null;
		while ( $scan->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$tag  = (string) $scan->get_tag();
			$span = $scan->span();
			if ( null !== $after ) {
				$joins = 'SCRIPT' === $tag && ! $scan->is_tag_closer() && '' === trim( substr( $notices, $cuts[ $after ][1], $span[0] - $cuts[ $after ][1] ) ) && null === $scan->get_attribute( 'src' );
				$after = null;
				if ( $joins ) {
					$cuts[ count( $cuts ) - 1 ][1] = self::close_of( $scan, $notices );
					continue;
				}
			}
			if ( 'DIV' !== $tag ) {
				continue;
			}
			if ( $scan->is_tag_closer() ) {
				if ( null !== $open && $divs === $open[1] ) {
					$cuts[] = array( $open[0], $span[1], $open[2] );
					$after  = count( $cuts ) - 1;
					$open   = null;
				}
				--$divs;
				continue;
			}
			++$divs;
			if ( null !== $open ) {
				continue;
			}
			if ( ( $scan->has_class( 'notice' ) || $scan->has_class( 'updated' ) || $scan->has_class( 'error' ) ) && ! $scan->has_class( 'inline' ) && ! $scan->has_class( 'below-h2' ) ) {
				$open = array( $span[0], $divs, 'core' );
			} elseif ( $kit && 1 === $divs && $scan->has_class( 'rooster-admin-notice' ) ) {
				$open = array( $span[0], $divs, 'kit' );
			}
		}
		if ( null !== $open ) {
			return null;
		}
		$out  = array(
			'stay' => '',
			'core' => '',
			'kit'  => '',
		);
		$from = 0;
		foreach ( $cuts as $cut ) {
			$out['stay']    .= substr( $notices, $from, $cut[0] - $from );
			$out[ $cut[2] ] .= substr( $notices, $cut[0], $cut[1] - $cut[0] );
			$from            = $cut[1];
		}
		$out['stay'] .= substr( $notices, $from );
		return $out;
	}

	private static function close_of( $scan, string $notices ): int {
		$span  = $scan->span();
		$close = stripos( $notices, '</script', $span[0] + 7 );
		$end   = false !== $close ? strpos( $notices, '>', $close ) : false;
		return false !== $end ? $end + 1 : strlen( $notices );
	}

	private static function scanner( string $html ): object {
		return new class( $html ) extends \WP_HTML_Tag_Processor {
			public function span(): array {
				$this->set_bookmark( 'here' );
				$span = $this->bookmarks['here'];
				return array( $span->start, $span->start + $span->length );
			}
		};
	}
}
