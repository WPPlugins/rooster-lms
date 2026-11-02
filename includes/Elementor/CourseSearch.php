<?php

namespace RoosterLMS\Elementor;

use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\I18n\Switcher;

defined( 'ABSPATH' ) || exit;

final class CourseSearch {

	public const MODES = array( 'field', 'icon' );

	private static int $count = 0;

	public static function render( array $settings ): string {
		++self::$count;
		$id          = 'rooster-lms-course-search-' . self::$count;
		$mode        = isset( $settings['mode'] ) && in_array( $settings['mode'], self::MODES, true ) ? (string) $settings['mode'] : 'field';
		$placeholder = isset( $settings['placeholder'] ) && is_scalar( $settings['placeholder'] ) && '' !== trim( (string) $settings['placeholder'] )
			? sanitize_text_field( (string) $settings['placeholder'] )
			: __( 'Search courses…', 'rooster-lms' );
		$suggest     = ! isset( $settings['suggestions'] ) || 'yes' === $settings['suggestions'] || true === $settings['suggestions'];
		$limit       = isset( $settings['suggestionCount'] ) && is_numeric( $settings['suggestionCount'] ) ? max( 1, min( 10, (int) $settings['suggestionCount'] ) ) : 5;
		$page    = AccountLinks::page_url( $settings['resultsPage'] ?? 0 );
		$action  = '' !== $page ? $page : home_url( '/' );
		$name    = '' !== $page ? 'search' : 's';
		$results = '' !== $page ? $page : add_query_arg(
			array(
				's'         => '',
				'post_type' => PostTypes::COURSE,
			),
			$action
		);
		$current = '' !== $page ? \RoosterLMS\Blocks\Request::search() : get_search_query();
		$input   = '<input class="rooster-lms-input rooster-lms-course-search__input" type="search" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" maxlength="100" autocomplete="off" placeholder="' . esc_attr( $placeholder ) . '" value="' . esc_attr( $current ) . '"'
			. ( $suggest ? ' role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="' . esc_attr( $id ) . '-list"' : '' ) . '>';
		$form    = '<form class="rooster-lms-course-search__form" role="search" method="get" action="' . esc_url( $action ) . '">'
			. '<label class="screen-reader-text" for="' . esc_attr( $id ) . '">' . esc_html__( 'Search courses', 'rooster-lms' ) . '</label>'
			. $input
			. ( '' === $page ? '<input type="hidden" name="post_type" value="' . esc_attr( PostTypes::COURSE ) . '">' : '' )
			. '<button type="submit" class="rooster-lms-button wp-element-button rooster-lms-course-search__submit">'
			. self::icon( 'search' ) . '<span class="rooster-lms-course-search__submit-text">' . esc_html__( 'Search', 'rooster-lms' ) . '</span></button>'
			. '</form>'
			. ( $suggest ? '<ul class="rooster-lms-course-search__list" id="' . esc_attr( $id ) . '-list" role="listbox" aria-label="' . esc_attr__( 'Suggested courses', 'rooster-lms' ) . '" hidden></ul><p class="screen-reader-text" aria-live="polite" data-rl-status></p>' : '' );
		$data    = ' data-rl-search data-mode="' . esc_attr( $mode ) . '" data-lang="' . esc_attr( Switcher::current() ) . '"'
			. ( $suggest ? ' data-suggest="' . esc_url( rest_url( 'rooster-lms/v1/course-suggestions' ) ) . '" data-limit="' . esc_attr( (string) $limit ) . '"' : '' );
		if ( $suggest && is_user_logged_in() ) {
			Interactivity::no_page_cache();
			$data .= ' data-nonce="' . esc_attr( wp_create_nonce( 'wp_rest' ) ) . '"';
		}
		if ( 'icon' !== $mode ) {
			return '<div class="rooster-lms rooster-lms-course-search rooster-lms-course-search--field"' . $data . '>' . $form . '</div>';
		}
		$label = __( 'Search courses', 'rooster-lms' );
		return '<div class="rooster-lms rooster-lms-course-search rooster-lms-course-search--icon"' . $data . '>'
			. '<a class="rooster-lms-icon-button rooster-lms-course-search__open" href="' . esc_url( $results ) . '" role="button" aria-expanded="false" aria-controls="' . esc_attr( $id ) . '-panel">'
			. self::icon( 'search' ) . '<span class="screen-reader-text">' . esc_html( $label ) . '</span></a>'
			. '<div class="rooster-lms-course-search__panel" id="' . esc_attr( $id ) . '-panel" role="dialog" aria-modal="true" aria-label="' . esc_attr( $label ) . '" hidden>'
			. '<div class="rooster-lms-course-search__box">' . $form
			. '<button type="button" class="rooster-lms-course-search__close">' . self::icon( 'close' ) . '<span class="screen-reader-text">' . esc_html__( 'Close the search', 'rooster-lms' ) . '</span></button>'
			. '</div></div></div>';
	}

	public static function icon( string $name ): string {
		$paths = array(
			'search' => '<circle cx="10.5" cy="10.5" r="7"/><path d="m20.5 20.5-4.9-4.9"/>',
			'close'  => '<path d="M6 6l12 12M18 6 6 18"/>',
			'user'   => '<circle cx="12" cy="8" r="4"/><path d="M4 21c0-4.4 3.6-7 8-7s8 2.6 8 7"/>',
		);
		return '<svg class="rooster-lms-icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
			. ( $paths[ $name ] ?? '' ) . '</svg>';
	}
}
