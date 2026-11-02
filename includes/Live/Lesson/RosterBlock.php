<?php

namespace RoosterLMS\Live\Lesson;

use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\Request as BlocksRequest;
use RoosterLMS\Live\Visibility;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class RosterBlock {

	public const NAME = 'live-roster';

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$viewer = get_current_user_id();
		$org_id = max( 0, (int) ( $attributes['orgId'] ?? 0 ) );
		if ( $viewer <= 0 ) {
			return '<div ' . Markup::wrapper( self::NAME, $block ) . '>' . Markup::login_prompt( __( 'Log in to see the sessions.', 'rooster-lms' ) ) . '</div>';
		}
		$staff = Visibility::is_site_staff( $viewer );
		if ( $org_id <= 0 ) {
			$managed = OrgScope::for_user( $viewer )->org_ids( MemberRole::MANAGER->value );
			$org_id  = (int) ( $managed[0] ?? 0 );
		}
		if ( $org_id <= 0 || ( ! $staff && ! in_array( $org_id, OrgScope::for_user( $viewer )->org_ids( MemberRole::MANAGER->value ), true ) ) ) {
			return '';
		}
		Interactivity::no_page_cache();
		$base       = remove_query_arg( array( 'rl_occurrence', 'qr', 'rl_notice' ) );
		$occurrence = BlocksRequest::int( 'rl_occurrence' );
		$html       = AttendancePage::notice();
		if ( $occurrence > 0 ) {
			$roster = RosterView::roster( $occurrence, add_query_arg( 'rl_occurrence', $occurrence, $base ), BlocksRequest::int( 'qr' ) > 0 );
			$html  .= '' !== $roster ? $roster : Markup::notice( __( 'This roster is not available to you.', 'rooster-lms' ) );
			$html  .= '<p><a href="' . esc_url( $base ) . '">' . esc_html__( 'All sessions', 'rooster-lms' ) . '</a></p>';
		} else {
			$html .= '<h2>' . esc_html__( 'Sessions', 'rooster-lms' ) . '</h2>' . RosterView::paged_list(
				$viewer,
				$org_id,
				static fn( int $id ): string => add_query_arg( 'rl_occurrence', $id, remove_query_arg( 'rl_page', $base ) ),
				'rl_page',
				remove_query_arg( 'rl_page', $base )
			);
		}
		return '<div ' . Markup::wrapper( self::NAME, $block ) . '>' . $html . '</div>';
	}
}
