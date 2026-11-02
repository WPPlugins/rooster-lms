<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\OrgContext;
use RoosterLMS\Blocks\OrgView;
use RoosterLMS\Blocks\PortalData;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\AccessTemplate;
use RoosterLMS\UI\AccessMatrix;

defined( 'ABSPATH' ) || exit;

final class OrgMatrix {

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$ctx = OrgView::open( 'org-matrix', $attributes, $block );
		if ( is_string( $ctx ) ) {
			return $ctx;
		}
		$org       = $ctx->org;
		$lang      = Switcher::current();
		$templates = PortalData::templates( $ctx->scope, $org->id );
		$instances = $templates['instances'];
		$masters   = $templates['masters'];
		$by_id     = array();
		foreach ( $instances as $template ) {
			$by_id[ $template->id ] = $template;
		}
		$picked   = Request::int( 'rl_tpl' );
		$template = $by_id[ $picked ] ?? ( null !== $org->access_tpl_id ? ( $by_id[ $org->access_tpl_id ] ?? null ) : null ) ?? ( $instances[0] ?? null );

		$html  = '<h3>' . esc_html__( 'Access matrix', 'rooster-lms' ) . '</h3>';
		$html .= '<p class="rooster-lms-org-matrix__intro">' . esc_html__( 'Choose which courses each job role can access: tick a course for the whole course, or open it and tick only some of its lessons.', 'rooster-lms' ) . '</p>';
		$html .= self::picker( $ctx, $instances, $masters, $template );
		if ( null === $template ) {
			$html .= Markup::notice( __( 'This organisation has no access matrix yet. Create one from a master matrix or start an empty one.', 'rooster-lms' ) );
			return OrgView::wrap( 'org-matrix', $block, $ctx, $html, array( 'templateId' => 0 ) );
		}
		$name_lang = PortalData::name_lang( $lang );
		$roles     = array();
		foreach ( Services::job_role_repo()->for_org( $org->id ) as $role ) {
			$roles[ $role->id ] = $role->name;
		}
		if ( array() === $roles ) {
			$html .= Markup::notice( __( 'Choose the organisation’s job roles first (tab "Job roles").', 'rooster-lms' ) );
			return OrgView::wrap( 'org-matrix', $block, $ctx, $html, array( 'templateId' => $template->id ) );
		}
		if ( '' !== $name_lang ) {
			$roles = Services::job_role_repo()->names( array_keys( $roles ), $name_lang ) + $roles;
		}
		try {
			$catalogue = Services::catalogue_repo()->course_ids( $ctx->scope, $org->id );
		} catch ( DomainError $e ) {
			$catalogue = array();
		}
		$cats  = PortalData::matrix_categories( $catalogue, $lang );
		$html .= self::bulk_bar( $template, $roles, $cats['categories'] );
		if ( array() === $catalogue ) {
			$html .= Markup::notice( __( 'The organisation’s catalogue has no courses.', 'rooster-lms' ) );
			return OrgView::wrap( 'org-matrix', $block, $ctx, $html, array( 'templateId' => $template->id ) );
		}
		$data  = AccessMatrix::load( $template->id, $roles, $catalogue, $lang, $cats );
		$html .= '<form method="post" class="rooster-lms-org-matrix__grid" data-template="' . esc_attr( (string) $template->id ) . '" data-wp-on--submit="actions.saveMatrix">'
			. AccessMatrix::render(
				$data,
				array(
					'save' => '<button type="submit" class="rooster-lms-button wp-element-button" data-wp-bind--disabled="context.busy">' . esc_html__( 'Save', 'rooster-lms' ) . '</button>',
				)
			)
			. '</form>';
		return OrgView::wrap( 'org-matrix', $block, $ctx, $html, array( 'templateId' => $template->id ) );
	}

	private static function picker( OrgContext $ctx, array $instances, array $masters, ?AccessTemplate $shown ): string {
		$active  = $ctx->org->access_tpl_id;
		$options = array( 0 => __( 'No access matrix (no course is assigned by job role)', 'rooster-lms' ) );
		foreach ( $instances as $template ) {
			$options[ $template->id ] = $template->name;
		}
		$html   = '<div class="rooster-lms-org-matrix__picker">';
		$html  .= '<form method="post" class="rooster-lms-org-matrix__active" data-wp-on--submit="actions.activateTemplate">'
			. Markup::select( 'template_id', __( 'Active matrix', 'rooster-lms' ), $options, (string) ( $active ?? 0 ) )
			. '<button type="submit" class="rooster-lms-button wp-element-button" data-wp-bind--disabled="context.busy">' . esc_html__( 'Activate', 'rooster-lms' ) . '</button>';
		$source = null !== $active ? self::find( $instances, $active )?->source_id : null;
		if ( null !== $source ) {
			$html .= ' <button type="button" class="rooster-lms-button rooster-lms-button--secondary" data-wp-on--click="actions.openDialog" data-dialog="rooster-lms-matrix-resync" data-wp-bind--disabled="context.busy">' . esc_html__( 'Update from its master', 'rooster-lms' ) . '</button>';
		}
		$html .= '</form>';
		if ( null !== $active && null !== self::find( $instances, $active ) ) {
			$master = null !== $source ? self::find( $masters, $source ) : null;
			$line   = null !== $master
				/* translators: 1: matrix name, 2: master matrix name. */
				? sprintf( __( 'Active matrix: %1$s — copied from %2$s', 'rooster-lms' ), self::find( $instances, $active )->name, $master->name )
				/* translators: %s: matrix name. */
				: sprintf( __( 'Active matrix: %s', 'rooster-lms' ), self::find( $instances, $active )->name );
			$html .= '<p class="rooster-lms-org-matrix__active-line rooster-lms-notice rooster-lms-notice--info">' . esc_html( $line ) . '</p>';
			if ( null !== $source ) {
				$html .= OrgView::dialog(
					'rooster-lms-matrix-resync',
					__( 'Update from its master', 'rooster-lms' ),
					'<p>' . esc_html__( 'The matrix is replaced by its master\'s current rules. Changes made here are lost, and learners may lose courses the master no longer gives.', 'rooster-lms' ) . '</p>',
					__( 'Update', 'rooster-lms' ),
					'destructive',
					'actions.resyncTemplate'
				);
			}
		}
		if ( count( $instances ) > 1 && null !== $shown ) {
			$shown_options = array();
			foreach ( $instances as $template ) {
				$shown_options[ $template->id ] = $template->name;
			}
			$html .= '<form class="rooster-lms-org-matrix__shown" method="get" action="' . esc_url( Request::base() ) . '">'
				. Markup::hidden_args( array( 'rl_tpl', 'rl_after' ) )
				. Markup::select( 'rl_tpl', __( 'Edit matrix', 'rooster-lms' ), $shown_options, (string) $shown->id )
				. '<button type="submit" class="rooster-lms-button">' . esc_html__( 'Show', 'rooster-lms' ) . '</button></form>';
		}
		$master_options = array( 0 => __( 'Empty matrix', 'rooster-lms' ) );
		foreach ( $masters as $master ) {
			$master_options[ $master->id ] = $master->name;
		}
		$html .= '<form method="post" class="rooster-lms-org-matrix__create" data-wp-on--submit="actions.createTemplate">'
			. Markup::select( 'master_id', __( 'Start from', 'rooster-lms' ), $master_options, '0' )
			. '<label><span>' . esc_html__( 'Name', 'rooster-lms' ) . '</span> <input type="text" name="name" maxlength="190" required></label> '
			. '<button type="submit" class="rooster-lms-button" data-wp-bind--disabled="context.busy">' . esc_html__( 'Create matrix', 'rooster-lms' ) . '</button></form>';
		return $html . '</div>';
	}

	private static function find( array $templates, int $id ): ?AccessTemplate {
		foreach ( $templates as $template ) {
			if ( $template->id === $id ) {
				return $template;
			}
		}
		return null;
	}

	private static function bulk_bar( AccessTemplate $template, array $roles, array $categories ): string {
		$role_options = '<option value="0">' . esc_html__( 'All job roles', 'rooster-lms' ) . '</option>';
		foreach ( $roles as $id => $name ) {
			$role_options .= '<option value="' . (int) $id . '">' . esc_html( $name ) . '</option>';
		}
		$top = '<option value="0">' . esc_html__( 'All categories', 'rooster-lms' ) . '</option>';
		$sub = '<option value="0" data-parent="0">' . esc_html__( 'All sub-categories', 'rooster-lms' ) . '</option>';
		foreach ( $categories as $id => $category ) {
			if ( 0 === $category['depth'] ) {
				$top .= '<option value="' . (int) $id . '">' . esc_html( $category['name'] ) . '</option>';
			} else {
				$sub .= '<option value="' . (int) $id . '" data-parent="' . (int) $category['parent'] . '">' . esc_html( $category['name'] ) . '</option>';
			}
		}
		return '<section class="rooster-lms-card rooster-lms-org-matrix__bulk" data-template="' . esc_attr( (string) $template->id ) . '"><div class="rooster-lms-card__header"><h4 class="rooster-lms-card__title">' . esc_html__( 'Bulk assign', 'rooster-lms' ) . '</h4></div><div class="rooster-lms-card__body rooster-lms-form-row">'
			. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-bulk-role">' . esc_html__( 'Job role', 'rooster-lms' ) . '</label><select class="rooster-lms-select" id="rooster-lms-bulk-role" name="bulk_job_role">' . $role_options . '</select></p>'
			. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-bulk-category">' . esc_html__( 'Category', 'rooster-lms' ) . '</label><select class="rooster-lms-select" id="rooster-lms-bulk-category" name="bulk_category" data-wp-on--change="actions.bulkCategory">' . $top . '</select></p>'
			. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-bulk-sub">' . esc_html__( 'Sub-category', 'rooster-lms' ) . '</label><select class="rooster-lms-select" id="rooster-lms-bulk-sub" name="bulk_sub">' . $sub . '</select></p>'
			. '<p class="rooster-lms-field rooster-lms-org-matrix__bulk-actions">'
			. OrgView::button( 'actions.bulkRules', __( 'Grant access', 'rooster-lms' ), ' data-grant="1"' ) . ' '
			. '<button type="button" class="rooster-lms-button rooster-lms-button--destructive" data-wp-on--click="actions.bulkRules" data-grant="0" data-wp-bind--disabled="context.busy">' . esc_html__( 'Revoke access', 'rooster-lms' ) . '</button></p>'
			. '</div><p class="rooster-lms-field__help rooster-lms-org-matrix__bulk-help">' . esc_html__( 'Applied at once to every catalogue course of the category (all pages); ticks you have not saved in the matrix are lost.', 'rooster-lms' ) . '</p></section>';
	}
}
