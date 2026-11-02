<?php

namespace RoosterLMS\UI\Admin;

use RoosterLMS\Admin\Home\Registry;
use RoosterLMS\UI\Assets;
use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class Page {

	private static bool $open = false;

	private static string $board = '';

	public static function screen( callable $render ): \Closure {
		return static function () use ( $render ): void {
			if ( \RoosterLMS\UI\Ui::chrome() && method_exists( '\Rooster\Admin\Board', 'page' ) ) {
				\Rooster\Admin\Board::page( $render );
				return;
			}
			$render();
		};
	}

	public static function open( string $page, array $opts = array() ): void {
		echo wp_kses( self::open_html( $page, $opts ), Kses::admin() );
		$key = false !== ( $opts['board'] ?? true ) ? self::board_key( $page, $opts ) : '';
		if ( '' !== $key && \Rooster\Admin\Board::start( $key ) ) {
			self::$board = $key;
		}
	}

	private static function board_key( string $page, array $opts ): string {
		if ( ! \RoosterLMS\UI\Ui::chrome() || ! method_exists( '\Rooster\Admin\Board', 'start' ) || '' !== self::$board ) {
			return '';
		}
		$entry = is_string( $opts['entry'] ?? null ) ? $opts['entry'] : '';
		$key   = 'rooster-lms/' . Registry::dashed( $page ) . ( '' !== $entry && $entry !== $page ? '/' . Registry::dashed( $entry ) : '' );
		$key   = strtolower( (string) preg_replace( '/[^a-z0-9_.\/-]+/i', '-', $key ) );
		return 1 === preg_match( '/^[a-z0-9][a-z0-9_.\/-]{0,119}$/', $key ) ? $key : '';
	}

	public static function on_board(): bool {
		return '' !== self::$board;
	}

	public static function end_board(): void {
		if ( '' !== self::$board ) {
			self::$board = '';
			\Rooster\Admin\Board::end();
		}
	}

	public static function open_html( string $page, array $opts = array() ): string {
		Assets::enqueue_admin();
		Card::reset();
		self::$open = true;
		$row        = Registry::get( $page );
		$row        = null !== $row && Registry::PAGE === $row['kind'] ? $row : null;
		if ( null === $row ) {
			/* translators: %s: the page key, e.g. "live". */
			_doing_it_wrong( self::class . '::open', esc_html( sprintf( __( 'No registry row for page "%s".', 'rooster-lms' ), $page ) ), '1.0.0' );
		}
		$page_title = null !== $row ? (string) $row['title'] : ( function_exists( 'get_admin_page_title' ) ? (string) get_admin_page_title() : '' );
		$entry  = is_string( $opts['entry'] ?? null ) && '' !== $opts['entry'] ? Registry::get( $opts['entry'] ) : null;
		$entry  = null !== $entry ? $entry : $row;
		$record = is_string( $opts['record'] ?? null ) ? $opts['record'] : '';
		$title  = '' !== $record ? $record : ( null !== $entry ? (string) $entry['title'] : $page_title );
		$desc   = is_string( $opts['desc'] ?? null ) ? $opts['desc'] : ( null !== $entry ? (string) $entry['desc'] : '' );
		$key    = Registry::dashed( $page );
		$head   = 'rooster-lms-page-' . $key;
		$meta   = (string) ( $opts['meta'] ?? '' );
		$wants  = isset( $opts['pin'] ) ? (bool) $opts['pin'] : '' === $record;
		$pin    = null !== $row && $wants ? Pin::button_html( 'page', $page, $head . '-title' ) : '';
		$aside  = (string) ( $opts['aside'] ?? '' );
		$tools  = $aside . (string) ( $opts['actions'] ?? '' ) . $pin;
		$slug    = null !== $row ? (string) ( $row['slug'] ?? '' ) : '';
		$section = '' !== $slug && isset( \RoosterLMS\Admin\AdminMenuSections::ranks()[ $slug ] ) ? \RoosterLMS\Admin\AdminMenuSections::section_of( $slug ) : '';
		$classes = array( 'wrap', 'rooster-admin', 'rooster-admin-adopt' );
		if ( '' !== $section && class_exists( \Rooster\Admin\Chrome::class ) ) {
			$classes[] = \Rooster\Admin\Chrome::sec_class( \RoosterLMS\Admin\Home\HomeModule::PRODUCT, $section );
		}
		$classes[] = 'rooster-lms-admin';
		$classes[] = 'rooster-lms-page-' . $key;
		$wrap    = '<div class="' . esc_attr( Card::classes( $classes, (string) ( $opts['class'] ?? '' ) ) ) . '" data-rl-page="' . esc_attr( $page ) . '"' . ( '' !== $section ? ' data-rl-section="' . esc_attr( $section ) . '"' : '' ) . '>';
		if ( \RoosterLMS\UI\Ui::kit_markup() ) {
			return $wrap . \Rooster\Admin\Ui::pagehead(
				$title,
				array(
					'id'          => $head,
					'icon'        => '' !== $record ? '' : \Rooster\Admin\Ui::screen_icon(),
					'meta'        => $meta,
					'description' => $desc,
					'aside'       => $aside,
					'actions'     => (string) ( $opts['actions'] ?? '' ),
					'pin'         => $pin,
					'record'      => '' !== $record,
				)
			) . '<hr class="wp-header-end" />';
		}
		$html    = $wrap
			. '<div class="rooster-lms-pagehead' . ( '' !== $record ? ' is-record' : '' ) . ( '' !== $aside ? ' has-aside' : '' ) . '" id="' . esc_attr( $head ) . '"><div class="rooster-lms-pagehead__main">';
		$html   .= '<h1 class="rooster-lms-pagehead__title" id="' . esc_attr( $head . '-title' ) . '">' . esc_html( $title ) . ( '' !== $meta ? '<span class="rooster-lms-pagehead__meta">' . $meta . '</span>' : '' ) . '</h1>'
			. ( '' !== $desc ? '<p class="rooster-lms-pagehead__desc">' . esc_html( $desc ) . '</p>' : '' ) . '</div>'
			. ( '' !== $tools ? '<div class="rooster-lms-pagehead__tools">' . $tools . '</div>' : '' ) . '</div>'
			. '<hr class="wp-header-end" />';
		return $html;
	}

	public static function close(): void {
		echo wp_kses( self::close_html(), Kses::admin() );
	}

	public static function close_html(): string {
		if ( Card::depth() > 0 || ! self::$open ) {
			_doing_it_wrong( self::class . '::close', esc_html__( 'Page::close() with cards still open, or without Page::open().', 'rooster-lms' ), '1.0.0' );
			return '';
		}
		self::end_board();
		self::$open = false;
		return '</div>';
	}

	public static function reset(): void {
		if ( '' !== self::$board ) {
			\RoosterLMS\UI\Output::capture( array( self::class, 'end_board' ) );
		}
		self::$open = false;
		Card::reset();
	}
}
