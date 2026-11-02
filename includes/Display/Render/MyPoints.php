<?php

namespace RoosterLMS\Display\Render;

use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Core\Settings;
use RoosterLMS\Display\View;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\Points\PointsController;
use RoosterLMS\Points\PointsEvent;

defined( 'ABSPATH' ) || exit;

final class MyPoints {

	public const NAME = 'my-points';

	public const SHORTCODE = 'rooster_lms_my_points';

	public const BEFORE_ARG = 'rl_pts_before';

	public const SHORTCODE_ATTRS = array(
		'history'       => array( 'showHistory', 'bool' ),
		'per_page'      => array( 'perPage', 'int' ),
		'heading'       => array( 'heading', 'text' ),
		'show_heading'  => array( 'showHeading', 'bool' ),
		'heading_level' => array( 'headingLevel', 'int' ),
	);

	public static function attributes( array $raw ): array {
		return array(
			'showHistory' => View::flag( $raw, 'showHistory', true ),
			'perPage'     => max( 1, min( 100, isset( $raw['perPage'] ) ? (int) $raw['perPage'] : 10 ) ),
		) + View::heading_attributes( $raw );
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$a    = self::attributes( $attributes );
		$user = get_current_user_id();
		if ( $user <= 0 ) {
			return '<div ' . Markup::wrapper( self::NAME, $block ) . '>' . Markup::login_prompt( __( 'Log in to see your points.', 'rooster-lms' ) ) . '</div>';
		}
		Interactivity::no_page_cache();
		if ( ! Settings::get( 'points_enabled' ) ) {
			return View::section( self::NAME, $block, $a, __( 'My points', 'rooster-lms' ), Markup::notice( __( 'Points are not in use on this site.', 'rooster-lms' ) ) );
		}
		$repo  = Services::points_repo();
		$total = $repo->total( $user );
		$rank  = $total > 0 ? $repo->rank( $user ) : 0;
		$label = PointsController::label();
		$body  = '<div class="rooster-lms-points-balance"><div class="rooster-lms-stat"><span class="rooster-lms-stat__value">' . esc_html( Format::number( $total ) ) . '</span>'
			. '<span class="rooster-lms-stat__label">' . esc_html( $label ) . '</span></div>';
		if ( $rank > 0 ) {
			/* translators: %s: the learner's place on the leaderboard. */
			$body .= '<div class="rooster-lms-stat"><span class="rooster-lms-stat__value">' . esc_html( sprintf( __( '#%s', 'rooster-lms' ), Format::number( $rank ) ) ) . '</span><span class="rooster-lms-stat__label">' . esc_html__( 'Your place', 'rooster-lms' ) . '</span></div>';
		}
		$body .= '</div>';
		if ( $a['showHistory'] ) {
			$body .= self::history( $user, (int) $a['perPage'], $label );
		}
		return View::section( self::NAME, $block, $a, __( 'My points', 'rooster-lms' ), $body );
	}

	private static function history( int $user, int $limit, string $label ): string {
		$before = Request::int( self::BEFORE_ARG );
		$rows   = Services::points_repo()->history( $user, $before, $limit );
		if ( array() === $rows ) {
			return 0 === $before ? '<p class="rooster-lms-points-history__empty">' . esc_html__( 'You have not earned any points yet.', 'rooster-lms' ) . '</p>' : '';
		}
		$body = '';
		foreach ( $rows as $row ) {
			$event  = PointsEvent::tryFrom( $row['event'] );
			$points = (int) $row['points'];
			$body  .= '<tr data-event="' . esc_attr( null === $event ? '' : $event->slug() ) . '"><td>' . esc_html( Format::date( $row['created_at'] ) ) . '</td>'
				. '<td>' . esc_html( null === $event ? _x( 'Points', 'gamification', 'rooster-lms' ) : $event->label() ) . '</td>'
				. '<td class="rooster-lms-points-history__points' . ( $points < 0 ? ' is-negative' : '' ) . '">' . esc_html( ( $points > 0 ? '+' : '' ) . Format::number( $points ) ) . '</td></tr>';
		}
		$nav = '';
		if ( count( $rows ) === $limit ) {
			$last = end( $rows );
			$nav .= '<a class="rooster-lms-button rooster-lms-button--outline" href="' . esc_url( Request::url( array( self::BEFORE_ARG => (int) $last['id'] ) ) ) . '">' . esc_html__( 'Older', 'rooster-lms' ) . '</a>';
		}
		if ( $before > 0 ) {
			$nav = '<a class="rooster-lms-button rooster-lms-button--outline" href="' . esc_url( Request::url( array(), array( self::BEFORE_ARG ) ) ) . '">' . esc_html__( 'Newest', 'rooster-lms' ) . '</a>' . $nav;
		}
		return '<div class="rooster-lms-table__scroll"><table class="rooster-lms-table rooster-lms-points-history"><caption class="screen-reader-text">' . esc_html__( 'Points history', 'rooster-lms' ) . '</caption>'
			. '<thead><tr><th scope="col">' . esc_html__( 'Date', 'rooster-lms' ) . '</th><th scope="col">' . esc_html__( 'For', 'rooster-lms' ) . '</th><th scope="col">' . esc_html( $label ) . '</th></tr></thead>'
			. '<tbody>' . $body . '</tbody></table></div>' . ( '' !== $nav ? '<p class="rooster-lms-points-history__nav">' . $nav . '</p>' : '' );
	}

	public static function shortcode( $atts = array() ): string {
		return \RoosterLMS\Display\DisplayModule::shortcode( self::NAME, self::SHORTCODE, self::SHORTCODE_ATTRS, $atts );
	}
}
