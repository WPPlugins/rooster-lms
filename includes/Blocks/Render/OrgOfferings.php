<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\BlockRegistry;
use RoosterLMS\Blocks\OrgView;
use RoosterLMS\Blocks\PortalViews;
use RoosterLMS\Blocks\Tables\PortalOfferingsTable;
use RoosterLMS\UI\Assets;
use RoosterLMS\UI\DataTable;

defined( 'ABSPATH' ) || exit;

final class OrgOfferings {

	public const BLOCK = 'org-offerings';

	public const TAB = 'offerings';

	public const VIEW_ARG = 'rl_offerings';

	public static function tab( $tabs ) {
		if ( ! is_array( $tabs ) || isset( $tabs[ self::TAB ] ) ) {
			return $tabs;
		}
		$tabs[ self::TAB ] = array(
			'label'  => __( 'Offerings', 'rooster-lms' ),
			'access' => 'manage',
			'render' => array( self::class, 'render_tab' ),
		);
		return $tabs;
	}

	public static function render_tab( int $org_id ): string {
		if ( BlockRegistry::is_registered( self::BLOCK ) ) {
			return render_block(
				array(
					'blockName'    => 'rooster-lms/' . self::BLOCK,
					'attrs'        => array( 'orgId' => $org_id ),
					'innerHTML'    => '',
					'innerContent' => array(),
					'innerBlocks'  => array(),
				)
			);
		}
		return self::render( array( 'orgId' => $org_id ) );
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$ctx = OrgView::open( self::BLOCK, $attributes, $block );
		if ( is_string( $ctx ) ) {
			return $ctx;
		}
		$current = PortalViews::current( self::VIEW_ARG, array_keys( PortalOfferingsTable::VIEWS ) );
		$table   = ( new PortalOfferingsTable() )->with_context(
			array(
				'org'  => $ctx->org->id,
				'view' => PortalOfferingsTable::VIEWS[ $current ],
			)
		);
		$html    = '<h3>' . esc_html__( 'Offerings', 'rooster-lms' ) . '</h3>'
			. '<p>' . esc_html__( 'The runs of your courses: close, open again, archive or restore them. New offerings are created in the site\'s administration.', 'rooster-lms' ) . '</p>'
			. PortalViews::html( self::VIEW_ARG, $table->views(), $current, __( 'Open, closed and archived offerings', 'rooster-lms' ), array( 'rl_page' ) )
			. DataTable::render( $table, $table->request_query() );
		Assets::enqueue_styles();
		OrgView::enqueue_store();
		return OrgView::wrap(
			self::BLOCK,
			$block,
			$ctx,
			$html,
			array(
				'lifecycle' => array(
					'keepArchived' => __( 'Keep it archived, or remove its uses first.', 'rooster-lms' ),
					'reasons'      => array(
						'has_learners' => __( 'Learners are still active in this offering: close it, or withdraw them first.', 'rooster-lms' ),
					),
				),
			)
		);
	}
}
