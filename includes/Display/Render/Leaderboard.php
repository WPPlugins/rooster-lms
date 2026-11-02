<?php

namespace RoosterLMS\Display\Render;

use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Core\Settings;
use RoosterLMS\Display\View;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Points\PointsController;

defined( 'ABSPATH' ) || exit;

final class Leaderboard {

	public const NAME = 'points-leaderboard';

	public const SHORTCODE = 'rooster_lms_leaderboard';

	public const SHORTCODE_ATTRS = array(
		'limit'         => array( 'limit', 'int' ),
		'heading'       => array( 'heading', 'text' ),
		'show_heading'  => array( 'showHeading', 'bool' ),
		'heading_level' => array( 'headingLevel', 'int' ),
	);

	public static function attributes( array $raw ): array {
		return array(
			'limit' => max( 1, min( 50, isset( $raw['limit'] ) ? (int) $raw['limit'] : 10 ) ),
		) + View::heading_attributes( $raw );
	}

	public static function rows( int $me, int $limit ): array {
		if ( $me <= 0 || ! Settings::get( 'points_enabled' ) ) {
			return array();
		}
		$scope = OrgScope::for_user( $me );
		$all   = MemberRole::LEARNER->value | MemberRole::MANAGER->value | MemberRole::INSTRUCTOR->value | MemberRole::REPORTER->value;
		$top   = Services::points_repo()->top( max( 1, min( 50, $limit ) ), $scope->is_site_wide() ? null : $scope->org_ids( $all ) );
		$names = (bool) Settings::get( 'points_leaderboard_names' );
		if ( array() !== $top ) {
			cache_users( array_column( $top, 'user_id' ) );
		}
		$out  = array();
		$rank = 0;
		$prev = null;
		foreach ( $top as $i => $row ) {
			$rank    = $prev === $row['total'] ? $rank : $i + 1;
			$prev    = $row['total'];
			$user    = get_userdata( $row['user_id'] );
			$display = false === $user ? '' : (string) $user->display_name;
			$is_me   = $row['user_id'] === $me;
			$out[]   = array(
				'rank'  => $rank,
				'name'  => $is_me || $names ? $display : PointsController::initials( $display ),
				'total' => (int) $row['total'],
				'is_me' => $is_me,
			);
		}
		return $out;
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$a  = self::attributes( $attributes );
		$me = get_current_user_id();
		if ( $me <= 0 ) {
			return '<div ' . Markup::wrapper( self::NAME, $block ) . '>' . Markup::login_prompt( __( 'Log in to see the leaderboard.', 'rooster-lms' ) ) . '</div>';
		}
		Interactivity::no_page_cache();
		$rows = self::rows( $me, (int) $a['limit'] );
		if ( array() === $rows ) {
			$text = Settings::get( 'points_enabled' ) ? __( 'Nobody has earned points yet.', 'rooster-lms' ) : __( 'Points are not in use on this site.', 'rooster-lms' );
			return View::section( self::NAME, $block, $a, __( 'Leaderboard', 'rooster-lms' ), Markup::notice( $text ) );
		}
		$label = PointsController::label();
		$body  = '';
		foreach ( $rows as $row ) {
			$body .= '<tr' . ( $row['is_me'] ? ' class="is-me" aria-current="true"' : '' ) . '><td class="rooster-lms-leaderboard__rank">' . esc_html( Format::number( $row['rank'] ) ) . '</td>'
				. '<td>' . esc_html( $row['name'] ) . ( $row['is_me'] ? ' <span class="rooster-lms-badge rooster-lms-badge--primary">' . esc_html__( 'You', 'rooster-lms' ) . '</span>' : '' ) . '</td>'
				. '<td class="rooster-lms-leaderboard__total">' . esc_html( Format::number( $row['total'] ) ) . '</td></tr>';
		}
		$table = '<div class="rooster-lms-table__scroll"><table class="rooster-lms-table rooster-lms-leaderboard"><caption class="screen-reader-text">' . esc_html__( 'Leaderboard', 'rooster-lms' ) . '</caption>'
			. '<thead><tr><th scope="col">' . esc_html__( 'Place', 'rooster-lms' ) . '</th><th scope="col">' . esc_html__( 'Learner', 'rooster-lms' ) . '</th><th scope="col">' . esc_html( $label ) . '</th></tr></thead>'
			. '<tbody>' . $body . '</tbody></table></div>';
		return View::section( self::NAME, $block, $a, __( 'Leaderboard', 'rooster-lms' ), $table );
	}

	public static function shortcode( $atts = array() ): string {
		return \RoosterLMS\Display\DisplayModule::shortcode( self::NAME, self::SHORTCODE, self::SHORTCODE_ATTRS, $atts );
	}
}
