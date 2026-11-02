<?php

namespace Rooster\Admin;

defined( 'ABSPATH' ) || exit;

final class Welcome {

	public const DIALOG_ID = 'rooster-admin-welcome';

	public static function spec( array $product ): array {
		$spec = is_array( $product['welcome'] ?? null ) ? $product['welcome'] : array();
		$name = (string) $product['name'];
		$intro = is_array( $spec['intro'] ?? null ) ? $spec['intro'] : array();
		$caution = is_array( $spec['caution'] ?? null ) ? $spec['caution'] : array();
		return array(
			'hero'    => '' !== (string) ( $spec['hero'] ?? '' ) ? (string) $spec['hero'] : __( 'Thank you!', 'rooster-lms' ),
			/* translators: %s: the product's name. */
			'title'   => '' !== (string) ( $spec['title'] ?? '' ) ? (string) $spec['title'] : sprintf( __( 'Thank you for installing %s', 'rooster-lms' ), $name ),
			'intro'   => array() !== $intro ? $intro : (array) $product['intro'],
			'punch'   => '' !== (string) ( $spec['punch'] ?? '' ) ? (string) $spec['punch'] : (string) $product['strapline'],
			'caution' => array(
				'title' => (string) ( $caution['title'] ?? '' ),
				'body'  => (string) ( $caution['body'] ?? '' ),
			),
			'blocks'  => is_array( $spec['blocks'] ?? null ) ? $spec['blocks'] : array(),
		);
	}

	public static function applies( array $product ): bool {
		$spec = self::spec( $product );
		return array() !== $spec['intro'] || '' !== $spec['punch'] || '' !== $spec['caution']['body'] || array() !== $spec['blocks'];
	}

	public static function button(): string {
		$label = __( 'Read the welcome again', 'rooster-lms' );
		return '<li class="rooster-admin-topbar__item"><button type="button" class="rooster-admin-iconlink is-welcome" data-ra-welcome="" aria-label="' . esc_attr( $label ) . '" data-ra-tip="' . esc_attr( $label ) . '">' . Icons::ui( 'welcome' ) . '</button></li>';
	}

	public static function offered( int $user, string $product ): bool {
		return is_array( Prefs::get( $user, Prefs::WELCOMED, $product ) );
	}

	public static function offer( int $user, string $product ): bool {
		return Prefs::set( $user, Prefs::WELCOMED, array( 'at' => time() ), $product );
	}

	public static function dialog( Registry $registry, array $product, bool $autoopen ): string {
		$spec    = self::spec( $product );
		$id      = self::DIALOG_ID;
		$name    = (string) $product['name'];
		$version = (string) $product['version'];
		$wide    = array() !== $spec['blocks'] || '' !== $spec['caution']['body'];
		$tags    = array(
			'strong' => array(),
			'em'     => array(),
			'a'      => array( 'href' => array() ),
		);
		$html    = '<dialog class="rooster-admin-dialog rooster-admin-welcome' . ( $wide ? ' is-wide' : '' ) . '" id="' . esc_attr( $id ) . '" aria-labelledby="' . esc_attr( $id ) . '-title"' . ( $autoopen ? ' data-ra-autoopen="1"' : '' ) . '>'
			. '<div class="rooster-admin-dialog__header rooster-admin-welcome__head">'
			. '<p class="rooster-admin-welcome__eyebrow">' . esc_html( $name ) . ( '' !== $version ? ' <span>v' . esc_html( $version ) . '</span>' : '' ) . '</p>'
			. '<button type="button" class="rooster-admin-dialog__x" data-ra-dialog-close="" aria-label="' . esc_attr__( 'Close', 'rooster-lms' ) . '">' . Icons::ui( 'close', 16 ) . '</button></div>'
			. '<div class="rooster-admin-dialog__body rooster-admin-welcome__body">'
			. '<div class="rooster-admin-welcome__hero"><img class="rooster-admin-welcome__logo" src="' . esc_url( (string) $product['logo'] ) . '" alt="" />'
			. '<h2 class="rooster-admin-welcome__hero-title" id="' . esc_attr( $id ) . '-title"><span class="rooster-admin-welcome__heart" aria-hidden="true">&#10084;</span>' . esc_html( $spec['hero'] ) . '</h2></div>'
			. '<p class="rooster-admin-welcome__title">' . esc_html( $spec['title'] ) . '</p>';
		foreach ( $spec['intro'] as $paragraph ) {
			$html .= '<p class="rooster-admin-welcome__intro">' . wp_kses( (string) $paragraph, $tags ) . '</p>';
		}
		if ( '' !== $spec['punch'] ) {
			$html .= '<p class="rooster-admin-welcome__punch">' . esc_html( $spec['punch'] ) . '</p>';
		}
		if ( '' !== $spec['caution']['body'] ) {
			$html .= '<div class="rooster-admin-welcome__caution">'
				. ( '' !== $spec['caution']['title'] ? '<p class="rooster-admin-welcome__caution-title">' . esc_html( $spec['caution']['title'] ) . '</p>' : '' )
				. '<p>' . wp_kses( $spec['caution']['body'], $tags ) . '</p></div>';
		}
		foreach ( $spec['blocks'] as $block ) {
			if ( ! is_array( $block ) || '' === (string) ( $block['title'] ?? '' ) ) {
				continue;
			}
			$html .= '<details class="rooster-admin-welcome__fold"><summary class="rooster-admin-welcome__fold-summary"><span class="rooster-admin-welcome__fold-title">' . esc_html( (string) $block['title'] ) . '</span>'
				. ( '' !== (string) ( $block['lede'] ?? '' ) ? '<span class="rooster-admin-welcome__fold-lede">' . esc_html( (string) $block['lede'] ) . '</span>' : '' )
				. '</summary><div class="rooster-admin-welcome__fold-body">';
			foreach ( is_array( $block['body'] ?? null ) ? $block['body'] : array() as $paragraph ) {
				$html .= '<p>' . wp_kses( (string) $paragraph, $tags ) . '</p>';
			}
			$html .= '</div></details>';
		}
		/* translators: %s: the product's name. */
		$html .= '<p class="rooster-admin-welcome__around">' . wp_kses( sprintf( __( 'Press <strong>Ctrl+K</strong> on any %s screen to jump straight to a page, tab, card or setting. The Home page lists every destination with what you can do there, and the brand bar reopens this welcome whenever you like.', 'rooster-lms' ), esc_html( $name ) ), $tags ) . '</p>'
			. '</div><div class="rooster-admin-dialog__footer rooster-admin-welcome__foot">';
		if ( '' !== (string) $product['links']['manual'] ) {
			$html .= '<a class="rooster-admin-button" href="' . esc_url( (string) $product['links']['manual'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Read the manual', 'rooster-lms' ) . Icons::ui( 'external', 14 ) . '</a>';
		}
		$home = $registry->home_url( (string) $product['slug'] );
		if ( '' !== $home && (string) ( $GLOBALS['plugin_page'] ?? '' ) !== (string) ( $product['home']['slug'] ?? '' ) ) {
			$html .= '<a class="rooster-admin-button" href="' . esc_url( $home ) . '">' . esc_html__( 'Open the Home page', 'rooster-lms' ) . '</a>';
		}
		$html .= '<button type="button" class="rooster-admin-button rooster-admin-button--primary" data-ra-dialog-close="">' . esc_html__( 'Let\'s go', 'rooster-lms' ) . '</button></div>';
		return $html . '</dialog>';
	}
}
