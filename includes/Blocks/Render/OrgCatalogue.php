<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\CatalogueTree;
use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\OrgContext;
use RoosterLMS\Blocks\OrgView;
use RoosterLMS\Blocks\Tables\PortalCatalogueTable;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class OrgCatalogue {

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		if ( get_current_user_id() <= 0 ) {
			return '<div ' . Markup::wrapper( 'org-catalogue', $block ) . '>' . Markup::login_prompt( __( 'Log in to see your organisation.', 'rooster-lms' ) ) . '</div>';
		}
		Interactivity::no_page_cache();
		$ctx = OrgContext::resolve( isset( $attributes['orgId'] ) ? max( 0, (int) $attributes['orgId'] ) : 0 );
		if ( null === $ctx ) {
			return '<div ' . Markup::wrapper( 'org-catalogue', $block ) . '>' . Markup::notice( OrgView::no_org_message() ) . '</div>';
		}
		if ( ! $ctx->manage && ! $ctx->reports ) {
			return '<div ' . Markup::wrapper( 'org-catalogue', $block ) . '>' . Markup::notice( __( 'You may not manage this organisation.', 'rooster-lms' ) ) . '</div>';
		}
		try {
			$catalogue = Services::catalogue_repo()->course_ids( $ctx->scope, $ctx->org->id );
		} catch ( DomainError $e ) {
			$catalogue = array();
		}
		$lang = Switcher::current();
		if ( ! $ctx->scope->is_site_wide() ) {
			$tree  = CatalogueTree::of( $catalogue, $lang );
			$table = ( new PortalCatalogueTable( $ctx->org->id ) )->with_tree( $tree );
			$html  = '<h3>' . esc_html__( 'Assigned courses', 'rooster-lms' ) . ' ' . Ui::badge( Format::number( count( $tree->courses ) ), 'secondary' ) . '</h3>'
				. DataTable::render( $table, $table->request_query() );
			return '<div ' . Markup::wrapper( 'org-catalogue', $block, array( 'data-org' => $ctx->org->id ) ) . '>' . $html . '</div>';
		}
		OrgView::enqueue_store();
		$tree   = CatalogueTree::of( array_merge( $catalogue, Services::course_repo()->active_ids( CatalogueTree::MAX_COURSES ) ), $lang );
		$chosen = array_fill_keys( $catalogue, true );
		$html   = '<h3>' . esc_html__( 'Course catalogue', 'rooster-lms' ) . ' ' . Ui::badge( sprintf( /* translators: %s: number of courses. */ _n( '%s course assigned', '%s courses assigned', count( $catalogue ), 'rooster-lms' ), Format::number( count( $catalogue ) ) ), 'success' ) . '</h3>';
		$html  .= '<p class="rooster-lms-field__help">' . esc_html__( 'Tick the courses this organisation may use. Ticking a category ticks its courses. Courses taken out of the catalogue stay with the learners who have them.', 'rooster-lms' ) . '</p>';
		$html  .= '<div class="rooster-lms-org-catalogue__tools">'
			. OrgView::button( 'actions.treeAll', __( 'Select all', 'rooster-lms' ), ' data-value="1"', false ) . ' '
			. OrgView::button( 'actions.treeAll', __( 'Deselect all', 'rooster-lms' ), ' data-value="0"', false ) . ' '
			. OrgView::button( 'actions.treeOpen', __( 'Expand all', 'rooster-lms' ), ' data-value="1"', false ) . ' '
			. OrgView::button( 'actions.treeOpen', __( 'Collapse all', 'rooster-lms' ), ' data-value="0"', false )
			. '</div>';
		$list   = self::level( $tree, 0, $chosen );
		$none   = $tree->uncategorised();
		if ( array() !== $none ) {
			$list .= self::node( __( 'Without a category', 'rooster-lms' ), 'none', self::courses( $tree, $none, $chosen ) );
		}
		$html .= '' === $list
			? Ui::empty_state( __( 'There are no courses yet.', 'rooster-lms' ) )
			: '<ul class="rooster-lms-org-catalogue__tree" role="list">' . $list . '</ul>';
		$html .= '<p class="rooster-lms-org-catalogue__apply">' . OrgView::button( 'actions.saveCatalogue', __( 'Assign selected courses', 'rooster-lms' ) ) . '</p>';
		$html .= OrgView::dialog(
			'rooster-lms-catalogue-remove',
			__( 'Remove courses from the catalogue', 'rooster-lms' ),
			'<p data-wp-text="context.catalogue.confirmText"></p>',
			__( 'Save the catalogue', 'rooster-lms' ),
			'destructive',
			'actions.applyCatalogue'
		);
		return OrgView::wrap(
			'org-catalogue',
			$block,
			$ctx,
			$html,
			array(
				'catalogue' => array(
					'add'         => array(),
					'remove'      => array(),
					'confirmText' => '',
				),
				'labels'    => array(
					/* translators: 1: number of courses added, 2: number of courses removed. */
					'saved'   => __( 'Catalogue saved: %1$s added, %2$s removed.', 'rooster-lms' ),
					/* translators: 1: number of courses to remove, 2: number of learners who have one of them. */
					'confirm' => __( '%1$s courses leave the catalogue. %2$s learners have one of them; they keep them, but no new learner can get them.', 'rooster-lms' ),
				),
			)
		);
	}

	private static function level( CatalogueTree $tree, int $parent_id, array $chosen ): string {
		$html = '';
		foreach ( $tree->children( $parent_id ) as $id ) {
			if ( ! $tree->holds_courses( $id ) ) {
				continue;
			}
			$inner = '';
			$sub   = self::level( $tree, $id, $chosen );
			if ( '' !== $sub ) {
				$inner .= $sub;
			}
			$inner .= self::courses( $tree, $tree->courses_in( $id ), $chosen );
			$html  .= self::node( $tree->categories[ $id ]['name'], (string) $id, $inner );
		}
		return $html;
	}

	private static function node( string $name, string $key, string $inner ): string {
		$id = 'rooster-lms-cat-' . sanitize_html_class( $key );
		return '<li class="rooster-lms-org-catalogue__node" data-category="' . esc_attr( $key ) . '">'
			. '<input type="checkbox" class="rooster-lms-org-catalogue__box" id="' . esc_attr( $id ) . '" data-node="category" data-wp-on--change="actions.treeToggle" aria-label="' . esc_attr( sprintf( /* translators: %s: category name. */ __( 'Every course of %s', 'rooster-lms' ), $name ) ) . '">'
			. '<details open><summary>' . esc_html( $name ) . '</summary><ul role="list">' . $inner . '</ul></details></li>';
	}

	private static function courses( CatalogueTree $tree, array $ids, array $chosen ): string {
		$html = '';
		foreach ( $ids as $id ) {
			$on    = isset( $chosen[ $id ] );
			$html .= '<li class="rooster-lms-org-catalogue__course">' . \RoosterLMS\UI\Ui::check(
				'<input type="checkbox" name="course_ids" value="' . (int) $id . '" data-course="' . (int) $id . '" data-initial="' . ( $on ? '1' : '0' ) . '"' . ( $on ? ' checked' : '' ) . ' data-wp-on--change="actions.treeToggle">',
				esc_html( $tree->courses[ $id ]['title'] ),
				array( 'markup' => 'lms' )
			)
				. ( $on ? ' ' . Ui::badge( __( '✓ assigned', 'rooster-lms' ), 'success sm' ) : '' ) . '</li>';
		}
		return $html;
	}
}
