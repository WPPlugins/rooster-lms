<?php

namespace RoosterLMS\Demo;

use RoosterLMS\Core\Settings;
use RoosterLMS\UI\Assets;
use RoosterLMS\UI\Dock;

defined( 'ABSPATH' ) || exit;

final class DemoDock {

	public const CLASS_NAME = 'rooster-lms-demo-dock';

	public const ANCHOR = 'rooster-lms-demo-';

	public const STYLE = 'rooster-lms-demo-dock';

	public static function register(): void {
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_filter( 'the_content', array( self::class, 'wrap' ), 20 );
	}

	public static function page(): int {
		if ( is_admin() ) {
			return 0;
		}
		$page = (int) Settings::get( 'demo_page' );
		return $page > 0 && is_page( $page ) && Demo::installed() ? $page : 0;
	}

	public static function enqueue(): void {
		if ( self::page() <= 0 ) {
			return;
		}
		Assets::enqueue_dock();
		wp_enqueue_style( self::STYLE, plugins_url( 'assets/css/demo-dock.css', ROOSTER_LMS_FILE ), array( Assets::DOCK ), ROOSTER_LMS_VERSION );
	}

	public static function wrap( string $content ): string {
		$page = self::page();
		if ( $page <= 0 || ! is_main_query() || get_queried_object_id() !== $page || str_contains( $content, self::CLASS_NAME ) ) {
			return $content;
		}
		$anchors = array();
		$content = (string) preg_replace_callback(
			'/<h2 class="wp-block-heading">([^<]+)<\/h2>/',
			static function ( array $m ) use ( &$anchors ): string {
				$id             = self::ANCHOR . sanitize_title( html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' ) );
				$anchors[ $id ] = $m[1];
				return '<h2 class="wp-block-heading" id="' . esc_attr( $id ) . '">' . $m[1] . '</h2>';
			},
			$content
		);
		$attrs   = Dock::attributes( Dock::NAV );
		$html    = '<div class="' . esc_attr( self::CLASS_NAME . ' rooster-lms alignwide ' . $attrs['class'] ) . '"';
		foreach ( $attrs as $name => $value ) {
			if ( 'class' !== $name ) {
				$html .= ' ' . $name . '="' . esc_attr( $value ) . '"';
			}
		}
		$state = Dock::panel_state( Dock::NAV );
		return $html . '><div class="' . self::CLASS_NAME . '__content">' . $content . '</div>'
			. '<aside ' . Dock::panel_attributes( Dock::NAV, self::CLASS_NAME . '__panel' ) . ' aria-label="' . esc_attr__( 'The demos', 'rooster-lms' ) . '">'
			. Dock::head( __( 'Demos', 'rooster-lms' ), Dock::layout( Dock::NAV ), $state['folded'] )
			. self::panel( $anchors )
			. '</aside></div>';
	}

	public static function panel( array $anchors ): string {
		$record = Demo::record();
		$post   = (int) ( $record['course_post'] ?? 0 );
		$html   = '<p class="' . self::CLASS_NAME . '__hint">' . esc_html__( 'Every demo in one place. Drag this panel by its head, fold it, or dock it left or right: every course page has the same navigator, and your choice holds there too.', 'rooster-lms' ) . '</p>';
		if ( array() !== $anchors ) {
			$html .= '<h3>' . esc_html__( 'On this page', 'rooster-lms' ) . '</h3><ul class="' . self::CLASS_NAME . '__list">';
			foreach ( $anchors as $id => $text ) {
				$html .= '<li><a href="#' . esc_attr( $id ) . '">' . esc_html( html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) ) . '</a></li>';
			}
			$html .= '</ul>';
		}
		if ( $post > 0 ) {
			$html .= '<h3>' . esc_html__( 'The demo course', 'rooster-lms' ) . '</h3>'
				. '<p class="' . self::CLASS_NAME . '__course"><a href="' . esc_url( (string) get_permalink( $post ) ) . '">' . esc_html( get_the_title( $post ) ) . '</a></p>'
				. do_shortcode( '[rooster_lms_course_outline course="' . $post . '"]' );
		}
		if ( current_user_can( 'manage_options' ) ) {
			$html .= '<h3>' . esc_html__( 'For administrators', 'rooster-lms' ) . '</h3><ul class="' . self::CLASS_NAME . '__list ' . self::CLASS_NAME . '__admin">';
			foreach ( DemoLinks::admin_links( $record ) as $link ) {
				$html .= '<li><a href="' . esc_url( $link[1] ) . '">' . esc_html( $link[0] ) . '</a></li>';
			}
			$html .= '</ul>';
		}
		return $html;
	}
}
