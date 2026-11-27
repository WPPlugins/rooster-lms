<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\OrgView;
use RoosterLMS\Blocks\PortalData;
use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\OrgUnit;
use RoosterLMS\Orgs\UnitLabels;

defined( 'ABSPATH' ) || exit;

final class OrgEnroller {

	private const MAX_CATEGORIES = 200;

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$ctx = OrgView::open( 'org-enroller', $attributes, $block );
		if ( is_string( $ctx ) ) {
			return $ctx;
		}
		$org_id    = $ctx->org->id;
		$lang      = Switcher::current();
		$name_lang = PortalData::name_lang( $lang );
		$roles     = array();
		foreach ( Services::job_role_repo()->for_org( $org_id ) as $role ) {
			$roles[ $role->id ] = $role->name;
		}
		if ( '' !== $name_lang && array() !== $roles ) {
			$roles = Services::job_role_repo()->names( array_keys( $roles ), $name_lang ) + $roles;
		}
		$units  = UnitLabels::units( $org_id, $ctx->unit_scope );
		$places = UnitLabels::names( $units, $lang );
		$base   = array() === $units ? 0 : min( array_map( static fn( OrgUnit $u ): int => $u->depth, $units ) );
		$levels = array();
		foreach ( $units as $unit ) {
			$levels[ $unit->id ] = $unit->depth - $base;
		}
		try {
			$catalogue = Services::catalogue_repo()->course_ids( $ctx->scope, $org_id );
		} catch ( DomainError $e ) {
			$catalogue = array();
		}
		$courses = array();
		foreach ( array() === $catalogue ? array() : Services::posts()->titles( ObjectType::COURSE, $catalogue, $lang ) as $id => $title ) {
			$courses[ $id ] = $title['title'];
		}
		asort( $courses, SORT_NATURAL | SORT_FLAG_CASE );
		$tree  = array_slice( Services::category_repo()->tree( CategoryTaxonomy::COURSE ), 0, self::MAX_CATEGORIES );
		$nodes = array() === $tree ? array() : Services::category_resolver()->nodes( array_map( static fn( $c ): int => $c->id, $tree ), $lang );

		$html  = '<h3>' . esc_html__( 'Bulk enrolment', 'rooster-lms' ) . '</h3>';
		$html .= '<p>' . esc_html__( 'Choose learners and courses, look at the preview, then enrol or unenrol. Unenrolling removes only the courses your organisation gave; courses a programme gives may come back with the next programme change.', 'rooster-lms' ) . '</p>';
		$html .= '<form method="post" class="rooster-lms-org-enroller__form" data-wp-on--change="actions.resetBulk">';
		$html .= self::fieldset( __( 'Learners with these job roles', 'rooster-lms' ), 'job_role_ids', $roles, __( 'Every learner when none is ticked.', 'rooster-lms' ) );
		$html .= self::fieldset( UnitLabels::units_phrase( $org_id, 'learners' ), 'location_ids', $places, '', $levels );
		$html .= self::learners( $org_id );
		$html .= self::fieldset( __( 'Courses', 'rooster-lms' ), 'course_ids', $courses, '' );
		$cats  = array();
		$deep  = array();
		foreach ( $tree as $category ) {
			if ( isset( $nodes[ $category->id ] ) ) {
				$cats[ $category->id ] = $nodes[ $category->id ]->name;
				$deep[ $category->id ] = $category->depth;
			}
		}
		$html .= self::fieldset( __( 'Courses of these categories', 'rooster-lms' ), 'category_ids', $cats, '', $deep );
		if ( array() !== $cats ) {
			$html .= '<p>' . \RoosterLMS\UI\Ui::check( '<input type="checkbox" name="subcategories" value="1" checked>', esc_html__( 'Include subcategories', 'rooster-lms' ), array( 'markup' => 'lms' ) ) . '</p>';
		}
		$html .= '<p>' . \RoosterLMS\UI\Ui::check( '<input type="checkbox" name="notify" value="1" checked>', esc_html__( 'Tell the learners by e-mail (one e-mail each, when e-mails are switched on for the site)', 'rooster-lms' ), array( 'markup' => 'lms' ) ) . '</p>';
		$html .= OrgView::button( 'actions.previewBulk', __( 'Preview enrolment', 'rooster-lms' ), ' data-mode="enrol"', false ) . ' '
			. OrgView::button( 'actions.previewBulk', __( 'Preview unenrolment', 'rooster-lms' ), ' data-mode="unenrol"', false );
		$html .= '</form>';
		$html .= '<div class="rooster-lms-org-enroller__preview" role="status" aria-live="polite" tabindex="-1">'
			. '<ul class="rooster-lms-org-enroller__counts" hidden data-wp-bind--hidden="!context.bulk.lines.length"><template data-wp-each--line="context.bulk.lines" data-wp-each-key="context.line.key"><li data-wp-text="context.line.text"></li></template></ul>'
			. '</div>'
			. '<p class="rooster-lms-org-enroller__act" data-wp-class--is-ready="context.bulk.ready"><button type="button" class="rooster-lms-button wp-element-button rooster-lms-org-enroller__apply" data-wp-on--click="actions.applyBulk" data-wp-bind--disabled="context.busy" data-wp-bind--aria-busy="context.busy" data-wp-text="context.bulk.applyLabel"></button></p>'
			. '<p class="rooster-lms-org-enroller__run" role="status" data-wp-text="context.bulk.run"></p>';
		return OrgView::wrap(
			'org-enroller',
			$block,
			$ctx,
			$html,
			array(
				'bulk'     => array(
					'ready'      => false,
					'mode'       => '',
					'token'      => '',
					'lines'      => array(),
					'applyLabel' => '',
					'run'        => '',
				),
				'learners' => array(
					'list' => array(),
					'seq'  => 0,
				),
				'labels'   => array(
					/* translators: %s: the number of enrolments the button makes (1). */
					'enrolOne'           => __( 'Make %s enrolment', 'rooster-lms' ),
					/* translators: %s: the number of enrolments the button makes (more than 1). */
					'enrolMany'          => __( 'Make %s enrolments', 'rooster-lms' ),
					/* translators: %s: the number of enrolments the button removes (1). */
					'unenrolOne'         => __( 'Remove %s enrolment', 'rooster-lms' ),
					/* translators: %s: the number of enrolments the button removes (more than 1). */
					'unenrolMany'        => __( 'Remove %s enrolments', 'rooster-lms' ),
					/* translators: %s: a number. */
					'enrolDone'          => __( 'Enrolments made: %s', 'rooster-lms' ),
					/* translators: %s: a number. */
					'unenrolDone'        => __( 'Enrolments removed: %s', 'rooster-lms' ),
					/* translators: %s: a number. */
					'learners'           => __( 'Learners: %s', 'rooster-lms' ),
					/* translators: %s: a number. */
					'courses'            => __( 'Courses: %s', 'rooster-lms' ),
					/* translators: %s: a number. */
					'changes'            => __( 'Enrolments to make: %s', 'rooster-lms' ),
					/* translators: %s: a number. */
					'removals'           => __( 'Enrolments to remove: %s', 'rooster-lms' ),
					/* translators: %s: a number. */
					'unchanged'          => __( 'Already so: %s', 'rooster-lms' ),
					/* translators: %s: a number. */
					'excluded_catalogue' => __( 'Left out, not in your catalogue: %s', 'rooster-lms' ),
					/* translators: %s: a number. */
					'excluded_protected' => __( 'Left out, accounts you cannot manage: %s', 'rooster-lms' ),
					/* translators: %s: a number. */
					'programme_sourced'  => __( 'Given by the programme too (may come back): %s', 'rooster-lms' ),
					/* translators: 1: number of learners done so far, 2: number of courses changed so far. */
					'progress'           => __( 'Running: learners done %1$s, changes %2$s', 'rooster-lms' ),
					'nothing'            => __( 'Choose at least one course or category.', 'rooster-lms' ),
					'noLearner'          => __( 'No learner matches.', 'rooster-lms' ),
				),
			)
		);
	}

	private static function learners( int $org_id ): string {
		$url = add_query_arg(
			array(
				'per_page' => 20,
				'role'     => 'learner',
				'search'   => '{q}',
			),
			rest_url( 'rooster-lms/v1/orgs/' . $org_id . '/members' )
		);
		return '<div class="rooster-lms-org-enroller__set rooster-lms-card" data-set="user_ids">'
			. '<label class="rooster-lms-org-enroller__legend" for="rooster-lms-enroller-find">' . esc_html__( 'Only these learners', 'rooster-lms' ) . '</label>'
			. '<p class="rooster-lms-org__hint rooster-lms-field__help" id="rooster-lms-enroller-find-help">' . esc_html__( 'Optional: find learners by name or e-mail. When any is chosen, only they are enrolled.', 'rooster-lms' ) . '</p>'
			. '<select id="rooster-lms-enroller-find" name="user_ids" multiple aria-describedby="rooster-lms-enroller-find-help"'
			. ' data-placeholder="' . esc_attr__( 'Search learners…', 'rooster-lms' ) . '"'
			. ' data-rl-search="' . esc_attr( $url ) . '" data-rl-nonce="' . esc_attr( wp_create_nonce( 'wp_rest' ) ) . '"'
			. ' data-rl-search-items="items" data-rl-search-value="user_id" data-rl-search-label="display_name" data-rl-search-meta="email"></select></div>';
	}

	private static function fieldset( string $legend, string $name, array $options, string $hint, array $depth = array() ): string {
		if ( array() === $options ) {
			return '';
		}
		$id   = 'rooster-lms-enroller-' . str_replace( '_', '-', $name );
		$list = '';
		foreach ( $options as $option_id => $label ) {
			$level = (int) ( $depth[ $option_id ] ?? 0 );
			$list .= '<option value="' . esc_attr( (string) $option_id ) . '"' . ( $level > 0 ? ' data-depth="' . esc_attr( (string) $level ) . '"' : '' ) . '>' . esc_html( $label ) . '</option>';
		}
		return '<div class="rooster-lms-org-enroller__set rooster-lms-card" data-set="' . esc_attr( $name ) . '">'
			. '<label class="rooster-lms-org-enroller__legend" for="' . esc_attr( $id ) . '">' . esc_html( $legend ) . '</label>'
			. ( '' !== $hint ? '<p class="rooster-lms-org__hint rooster-lms-field__help">' . esc_html( $hint ) . '</p>' : '' )
			. '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" multiple data-placeholder="' . esc_attr__( 'Search…', 'rooster-lms' ) . '">' . $list . '</select></div>';
	}
}
