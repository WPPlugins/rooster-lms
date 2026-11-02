<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\OrgContext;
use RoosterLMS\Blocks\OrgView;
use RoosterLMS\Blocks\Tables\PortalQuizResultsTable;
use RoosterLMS\UI\DataTable;

defined( 'ABSPATH' ) || exit;

final class OrgQuizResults {

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		if ( get_current_user_id() <= 0 ) {
			return '<div ' . Markup::wrapper( 'org-quiz-results', $block ) . '>' . Markup::login_prompt( __( 'Log in to see your organisation.', 'rooster-lms' ) ) . '</div>';
		}
		Interactivity::no_page_cache();
		$ctx = OrgContext::resolve( isset( $attributes['orgId'] ) ? max( 0, (int) $attributes['orgId'] ) : 0 );
		if ( null === $ctx ) {
			return '<div ' . Markup::wrapper( 'org-quiz-results', $block ) . '>' . Markup::notice( OrgView::no_org_message() ) . '</div>';
		}
		if ( ! $ctx->grade && ! $ctx->reports ) {
			return '<div ' . Markup::wrapper( 'org-quiz-results', $block ) . '>' . Markup::notice( __( 'You may not see the quiz results of this organisation.', 'rooster-lms' ) ) . '</div>';
		}
		$table = new PortalQuizResultsTable( $ctx->org->id );
		$query = $table->request_query();
		$table = $table->for_courses( $query->ints( 'course' ) );
		$query = $table->request_query();
		$html  = '<h3>' . esc_html__( 'Quiz results', 'rooster-lms' ) . '</h3>' . DataTable::render( $table, $query );
		$attrs = array(
			'data-org'            => $ctx->org->id,
			'data-wp-interactive' => Interactivity::ORG_STORE,
		);
		return '<div ' . Markup::wrapper( 'org-quiz-results', $block, $attrs ) . '>' . $html . '</div>';
	}
}
