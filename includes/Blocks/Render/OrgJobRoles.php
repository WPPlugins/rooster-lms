<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\OrgView;
use RoosterLMS\Blocks\PortalData;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;

defined( 'ABSPATH' ) || exit;

final class OrgJobRoles {

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$ctx = OrgView::open( 'org-job-roles', $attributes, $block );
		if ( is_string( $ctx ) ) {
			return $ctx;
		}
		$registry = Services::job_role_repo()->all();
		$active   = array_map( static fn( $role ): int => $role->id, Services::job_role_repo()->for_org( $ctx->org->id ) );
		$lang     = PortalData::name_lang( Switcher::current() );
		$names    = array();
		foreach ( $registry as $role ) {
			$names[ $role->id ] = $role->name;
		}
		if ( '' !== $lang && array() !== $names ) {
			$names = Services::job_role_repo()->names( array_keys( $names ), $lang ) + $names;
		}
		$html = '<h3>' . esc_html__( 'Job roles', 'rooster-lms' ) . '</h3>';
		if ( array() === $registry ) {
			$html .= Markup::notice( __( 'The site has no job roles yet. Ask the site administrator to add them.', 'rooster-lms' ) );
			return OrgView::wrap( 'org-job-roles', $block, $ctx, $html );
		}
		$list = '';
		foreach ( $registry as $role ) {
			$on    = in_array( $role->id, $active, true );
			$list .= '<li data-job-role="' . esc_attr( (string) $role->id ) . '">' . \RoosterLMS\UI\Ui::check( '<input type="checkbox" name="job_role_ids" value="' . esc_attr( (string) $role->id ) . '"' . checked( $on, true, false ) . '>', esc_html( $names[ $role->id ] ?? $role->name ), array( 'markup' => 'lms' ) ) . '</li>';
		}
		$html .= '<p>' . esc_html__( 'Tick the job roles of your organisation. Members of a job role you remove lose it, and the courses it gave them.', 'rooster-lms' ) . '</p>'
			. '<form method="post" class="rooster-lms-org-job-roles__form" data-wp-on--submit="actions.saveJobRoles"><ul class="rooster-lms-org__checklist">' . $list . '</ul>'
			. '<button type="submit" class="rooster-lms-button wp-element-button" data-wp-bind--disabled="context.busy">' . esc_html__( 'Save job roles', 'rooster-lms' ) . '</button></form>';
		return OrgView::wrap( 'org-job-roles', $block, $ctx, $html );
	}
}
