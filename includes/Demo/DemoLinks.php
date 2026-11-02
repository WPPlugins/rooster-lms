<?php

namespace RoosterLMS\Demo;

use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class DemoLinks {

	public const SHORTCODE = 'rooster_lms_demo_links';

	public static function register(): void {
		add_action( 'init', static fn() => add_shortcode( self::SHORTCODE, array( self::class, 'render' ) ) );
	}

	public static function render( $atts = array() ): string {
		unset( $atts );
		if ( ! Demo::installed() ) {
			return '';
		}
		$record = Demo::record();
		$post   = (int) $record['course_post'];
		$html = '<div class="rooster-lms rooster-lms-demo-links"' . \RoosterLMS\Blocks\Markup::ui_attr( 'demo-links' ) . '><p><a href="' . esc_url( (string) get_permalink( $post ) ) . '">' . esc_html( get_the_title( $post ) ) . '</a></p>'
			. ( DemoDock::page() > 0 ? '' : do_shortcode( '[rooster_lms_course_outline course="' . $post . '"]' ) );
		if ( current_user_can( 'manage_options' ) ) {
			$html .= '<h3>' . esc_html__( 'For administrators', 'rooster-lms' ) . '</h3><ul class="rooster-lms-demo-links__admin">';
			foreach ( self::admin_links( $record ) as $link ) {
				$html .= '<li><a href="' . esc_url( $link[1] ) . '">' . esc_html( $link[0] ) . '</a></li>';
			}
			$html .= '</ul>';
		}
		return $html . '</div>';
	}

	public static function admin_links( array $record ): array {
		$course = (int) $record['course'];
		$out    = array(
			array( __( 'Rooster LMS Home, with the demo card', 'rooster-lms' ), admin_url( 'admin.php?page=rooster-lms-home#rooster-lms-demo' ) ),
			array( __( 'The demo course in the Designer', 'rooster-lms' ), admin_url( 'admin.php?page=rooster-lms-course&course=' . $course ) ),
		);
		$units  = array_map( 'intval', (array) ( $record['quizzes'] ?? array() ) );
		foreach ( Services::unit_repo()->get_many( $units ) as $unit_id => $unit ) {
			$out[] = array(
				/* translators: %s: a quiz's title. */
				sprintf( __( 'Quiz "%s" in the Questions designer', 'rooster-lms' ), get_the_title( (int) $unit->home_post_id ) ),
				admin_url( 'admin.php?page=rooster-lms-question-banks&tab=questions&quiz=' . (int) $unit_id ),
			);
		}
		$out[] = array( __( 'Interactive content (H5P)', 'rooster-lms' ), admin_url( 'admin.php?page=rooster-lms-h5p' ) );
		$out[] = array( __( 'The feedback report of the demo course (its end-of-course feedback form)', 'rooster-lms' ), admin_url( 'admin.php?page=rooster-lms-feedback-report&course=' . $course ) );
		if ( \RoosterLMS\Admin\Home\Registry::plugin_active( \RoosterLMS\Admin\Home\Registry::PRO ) ) {
			$out[] = array( __( 'Rooster LMS Pro: the answers per interactive question (Engagement)', 'rooster-lms' ), admin_url( 'admin.php?page=rooster-lms-pro-engagement&tab=interactions' ) );
		}
		return $out;
	}
}
