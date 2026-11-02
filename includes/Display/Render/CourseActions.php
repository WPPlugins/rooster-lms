<?php

namespace RoosterLMS\Display\Render;

use RoosterLMS\Blocks\Context;
use RoosterLMS\Display\View;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class CourseActions {

	public const NAME      = 'course-actions';
	public const SHORTCODE = 'rooster_lms_course_actions';

	public const SHORTCODE_ATTRS = array(
		'course'        => array( 'coursePost', 'int' ),
		'show_wishlist' => array( 'showWishlist', 'bool' ),
		'show_share'    => array( 'showShare', 'bool' ),
	);

	public static function attributes( array $raw ): array {
		return array(
			'coursePost'   => View::course_post( $raw ),
			'showWishlist' => View::flag( $raw, 'showWishlist', true ),
			'showShare'    => View::flag( $raw, 'showShare', true ),
		);
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$a      = self::attributes( $attributes );
		$id     = Context::course_id( $a, $block );
		$viewer = get_current_user_id();
		if ( $id <= 0 || ! Services::gate()->can_view_course( $viewer, $id )->allowed ) {
			return View::editor_empty( self::NAME, $block, __( 'The wishlist and share links show on a course page.', 'rooster-lms' ) );
		}
		$post  = (int) ( Services::course_repo()->get( $id )->home_post_id ?? 0 );
		$title = $post > 0 ? wp_strip_all_tags( get_the_title( $post ) ) : '';
		$html  = '';
		if ( $a['showWishlist'] && $viewer > 0 ) {
			$saved = Services::wishlist()->has( $viewer, $id );
			$see   = \RoosterLMS\Account\AccountUrls::has_page() ? \RoosterLMS\Account\AccountUrls::url( 'saved', \RoosterLMS\Account\AccountMode::LEARNER->value ) : '';
			$html .= '<span class="rooster-lms-course-actions__item rooster-lms-course-actions__wishlist' . ( $saved ? ' is-saved' : '' ) . '" data-rl-wishlist-wrap="' . esc_attr( (string) $id ) . '">' . View::heart( $id, $saved, $title )
				. '<span class="rooster-lms-course-actions__label" data-rl-when="unsaved" aria-hidden="true"' . ( $saved ? ' hidden' : '' ) . '>' . esc_html_x( 'Wishlist', 'the course page button', 'rooster-lms' ) . '</span>'
				. ( '' !== $see
					? '<a class="rooster-lms-course-actions__label rooster-lms-course-actions__see" href="' . esc_url( $see ) . '" data-rl-when="saved"' . ( $saved ? '' : ' hidden' ) . '>' . esc_html__( 'See your favourites', 'rooster-lms' ) . '</a>'
					: '<span class="rooster-lms-course-actions__label" data-rl-when="saved" aria-hidden="true"' . ( $saved ? '' : ' hidden' ) . '>' . esc_html__( 'In your favourites', 'rooster-lms' ) . '</span>' )
				. '</span>';
		}
		if ( $a['showShare'] && $post > 0 ) {
			View::enqueue_script();
			$html .= '<button type="button" class="rooster-lms-course-actions__item rooster-lms-course-actions__share" data-rl-share="' . esc_url( (string) get_permalink( $post ) ) . '" data-rl-share-title="' . esc_attr( $title ) . '">'
				. '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M4 12v7a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-7"/><path d="m16 6-4-4-4 4"/><path d="M12 2v13"/></svg>'
				. '<span class="rooster-lms-course-actions__label">' . esc_html_x( 'Share', 'share the course', 'rooster-lms' ) . '</span></button>';
		}
		if ( '' === $html ) {
			return View::editor_empty( self::NAME, $block, __( 'The wishlist shows to signed-in visitors.', 'rooster-lms' ) );
		}
		View::enqueue();
		return '<div ' . \RoosterLMS\Blocks\Markup::wrapper( self::NAME, $block ) . '>' . $html . '</div>';
	}

	public static function shortcode( $atts = array() ): string {
		return \RoosterLMS\Display\DisplayModule::shortcode( self::NAME, self::SHORTCODE, self::SHORTCODE_ATTRS, $atts );
	}
}
