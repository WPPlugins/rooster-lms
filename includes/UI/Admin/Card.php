<?php

namespace RoosterLMS\UI\Admin;

use RoosterLMS\Admin\Home\Chrome;
use RoosterLMS\Admin\Home\Registry;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class Card {

	private static array $stack = array();

	public static function open( string $page, string $card, array $opts = array() ): void {
		echo wp_kses( self::open_html( $page, $card, $opts ), Kses::admin() );
	}

	public static function open_html( string $page, string $card, array $opts = array() ): string {
		Page::first_card();
		$id  = Registry::card_id( $page, $card );
		$row = Registry::get( $id );
		if ( null === $row ) {
			/* translators: %s: the card's page key and card key, e.g. "live.sessions". */
			_doing_it_wrong( self::class . '::open', esc_html( sprintf( __( 'No registry row for card "%s".', 'rooster-lms' ), $page . '.' . $card ) ), '1.0.0' );
		}
		$dom   = self::dom_id( $page, $card );
		$title = is_string( $opts['title'] ?? null ) && '' !== $opts['title'] ? $opts['title'] : ( null !== $row ? (string) $row['title'] : ucfirst( str_replace( '_', ' ', $card ) ) );
		$level = 3 === (int) ( $opts['level'] ?? 2 ) ? 3 : 2;
		$meta  = (string) ( $opts['meta'] ?? '' );
		$desc  = null !== $row ? (string) $row['desc'] : '';
		$pin   = null !== $row && false !== ( $opts['pin'] ?? true ) && ! empty( $row['pin'] ) ? Pin::button_html( 'card', $id, $dom . '-title' ) : '';
		$tools = (string) ( $opts['actions'] ?? '' ) . $pin;
		$body  = array( 'rooster-lms-card__body' );
		if ( ! empty( $opts['host'] ) ) {
			$body[] = 'is-hosted';
		}
		if ( ! empty( $opts['flush'] ) ) {
			$body[] = 'is-flush';
		}
		self::$stack[] = 'body';
		if ( self::kit() ) {
			$entry = Chrome::is_ours() && class_exists( '\Rooster\Admin\Adapters\RoosterLms' ) ? \Rooster\Admin\Adapters\RoosterLms::id_of( $id ) : '';
			return rooster_admin_card_open_html(
				$entry,
				$title,
				array_intersect_key( $opts, array_flip( array( 'col', 'span', 'min', 'movable' ) ) ) + array(
					'icon'        => '',
					'dom_id'      => $dom,
					'level'       => $level,
					'meta'        => $meta,
					'description' => $desc,
					'tools'       => (string) ( $opts['actions'] ?? '' ),
					'pin'         => '' !== $pin ? $pin : false,
					'attrs'       => array( 'data-rl-card' => $id ),
					'flush'       => ! empty( $opts['flush'] ),
					'hosted'      => ! empty( $opts['host'] ),
					'class'       => trim( (string) ( $opts['class'] ?? '' ) ),
					'body_class'  => trim( ( ! empty( $opts['flush'] ) ? 'is-flush ' : '' ) . (string) ( $opts['body_class'] ?? '' ) ),
				)
			);
		}
		return '<section class="' . esc_attr( self::classes( array( 'rooster-lms-card', 'rooster-lms-card--section' ), (string) ( $opts['class'] ?? '' ) ) ) . '" id="' . esc_attr( $dom ) . '" data-rl-card="' . esc_attr( $id ) . '" aria-labelledby="' . esc_attr( $dom . '-title' ) . '">'
			. '<div class="rooster-lms-card__header"><div class="rooster-lms-card__heading">'
			. '<h' . $level . ' class="rooster-lms-card__title" id="' . esc_attr( $dom . '-title' ) . '">' . esc_html( $title ) . ( '' !== $meta ? '<span class="rooster-lms-card__meta">' . $meta . '</span>' : '' ) . '</h' . $level . '>'
			. ( '' !== $desc ? '<p class="rooster-lms-card__desc">' . esc_html( $desc ) . '</p>' : '' ) . '</div>'
			. ( '' !== $tools ? '<div class="rooster-lms-card__tools">' . $tools . '</div>' : '' ) . '</div>'
			. '<div class="' . esc_attr( self::classes( $body, (string) ( $opts['body_class'] ?? '' ) ) ) . '">';
	}

	public static function desc( string $text ): void {
		echo wp_kses( self::desc_html( $text ), Kses::admin() );
	}

	public static function desc_html( string $text ): string {
		return '<p class="' . ( self::kit() ? 'rooster-admin-card__desc' : 'rooster-lms-card__desc' ) . '">' . esc_html( $text ) . '</p>';
	}

	public static function empty_state( string $title, string $text = '', string $action_html = '' ): void {
		echo wp_kses( self::empty_state_html( $title, $text, $action_html ), Kses::admin() );
	}

	public static function empty_state_html( string $title, string $text = '', string $action_html = '' ): string {
		return Ui::empty_state( $title, $text, $action_html );
	}

	public static function rows( array $rows ): void {
		echo wp_kses( self::rows_html( $rows ), Kses::admin() );
	}

	public static function rows_html( array $rows ): string {
		$html = '';
		foreach ( $rows as $row ) {
			if ( is_array( $row ) ) {
				$help  = $row[2] ?? '';
				$html .= Field::row( (string) ( $row[0] ?? '' ), (string) ( $row[1] ?? '' ), is_array( $help ) ? $help : (string) $help, (array) ( $row[3] ?? array() ) );
			} else {
				$html .= (string) $row;
			}
		}
		return '<div class="' . ( self::kit() ? 'rooster-admin-fields' : 'rooster-lms-fields' ) . '">' . $html . '</div>';
	}

	public static function footer( array $opts = array() ): void {
		echo wp_kses( self::footer_html( $opts ), Kses::admin() );
	}

	public static function footer_html( array $opts = array() ): string {
		$last = count( self::$stack ) - 1;
		if ( $last < 0 || 'body' !== self::$stack[ $last ] ) {
			_doing_it_wrong( self::class . '::footer', esc_html__( 'Card::footer() needs an open card body.', 'rooster-lms' ), '1.0.0' );
			return '';
		}
		self::$stack[ $last ] = 'footer';
		return self::kit() ? rooster_admin_card_footer_html( $opts ) : '</div><div class="rooster-lms-card__footer">';
	}

	public static function note( string $text ): void {
		echo wp_kses( self::note_html( $text ), Kses::admin() );
	}

	public static function note_rich( string $html ): void {
		echo wp_kses( str_replace( '%%NOTE%%', $html, self::note_html( '%%NOTE%%' ) ), Kses::admin() );
	}

	public static function note_html( string $text ): string {
		if ( 'footer' !== ( self::$stack[ count( self::$stack ) - 1 ] ?? '' ) ) {
			_doing_it_wrong( self::class . '::note', esc_html__( 'Card::note() belongs in a card footer (Card::footer()).', 'rooster-lms' ), '1.0.0' );
		}
		return '<p class="' . ( self::kit() ? 'rooster-admin-card__note' : 'rooster-lms-card__note' ) . '">' . esc_html( $text ) . '</p>';
	}

	public static function close(): void {
		echo wp_kses( self::close_html(), Kses::admin() );
	}

	public static function close_html(): string {
		if ( array() === self::$stack ) {
			_doing_it_wrong( self::class . '::close', esc_html__( 'Card::close() without an open card.', 'rooster-lms' ), '1.0.0' );
			return '';
		}
		array_pop( self::$stack );
		return '</div></section>';
	}

	private static function kit(): bool {
		return Ui::kit_markup() && function_exists( 'rooster_admin_card_footer_html' );
	}

	public static function dom_id( string $page, string $card ): string {
		return Registry::card_dom_id( $page, $card );
	}

	public static function depth(): int {
		return count( self::$stack );
	}

	public static function reset(): void {
		self::$stack = array();
	}

	public static function classes( array $fixed, string $extra ): string {
		foreach ( preg_split( '/\s+/', $extra, -1, PREG_SPLIT_NO_EMPTY ) as $class ) {
			$class = sanitize_html_class( $class );
			if ( '' !== $class ) {
				$fixed[] = $class;
			}
		}
		return implode( ' ', array_unique( $fixed ) );
	}
}
