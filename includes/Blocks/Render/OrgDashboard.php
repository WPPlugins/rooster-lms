<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\LiveData;
use RoosterLMS\Blocks\LiveMarkup;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\OrgContext;
use RoosterLMS\Blocks\OrgView;
use RoosterLMS\Blocks\PortalData;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\InForce;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\Orgs\OrgUnit;
use RoosterLMS\Orgs\StaffStatus;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\UI\Assets;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class OrgDashboard {

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$ctx = OrgView::open( 'org-dashboard', $attributes, $block, false );
		if ( is_string( $ctx ) ) {
			return $ctx;
		}
		try {
			$figures = PortalData::dashboard( $ctx->scope, $ctx->org->id, Switcher::current() );
		} catch ( DomainError $e ) {
			return '<div ' . Markup::wrapper( 'org-dashboard', $block ) . '>' . Markup::notice( __( 'You have no organisation reports.', 'rooster-lms' ) ) . '</div>';
		}
		Assets::enqueue_styles();
		$org_id = $ctx->org->id;
		$counts = $figures['counts'];
		$units  = UnitLabels::units( $org_id, $ctx->unit_scope );
		$depth  = array() === $units ? 1 : min( array_map( static fn( OrgUnit $u ): int => $u->depth, $units ) );
		$top    = count( array_filter( $units, static fn( OrgUnit $u ): bool => $u->depth === $depth ) );
		$nested = UnitLabels::depth_count( $org_id ) > 0;
		$roles  = Services::job_role_repo()->for_org( $org_id );
		try {
			$catalogue = count( Services::catalogue_repo()->course_ids( $ctx->scope, $org_id ) );
		} catch ( DomainError $e ) {
			$catalogue = 0;
		}
		$tiles = array(
			'members'     => array( $figures['members'], _n( 'Member', 'Members', $figures['members'], 'rooster-lms' ) ),
			'learners'    => array( $figures['learners'], _n( 'Learner', 'Learners', $figures['learners'], 'rooster-lms' ) ),
			'locations'   => array( $top, UnitLabels::depth_counted( $org_id, $depth, $top ) ),
			'job_roles'   => array( count( $roles ), _n( 'Job role', 'Job roles', count( $roles ), 'rooster-lms' ) ),
			'catalogue'   => array( $catalogue, _n( 'Catalogue course', 'Catalogue courses', $catalogue, 'rooster-lms' ) ),
			'assigned'    => array( $counts->assigned, _n( 'Course assignment', 'Course assignments', $counts->assigned, 'rooster-lms' ) ),
			'not_started' => array( $counts->not_started, __( 'Not started', 'rooster-lms' ) ),
			'in_progress' => array( $counts->in_progress, __( 'In progress', 'rooster-lms' ) ),
			'completed'   => array( $counts->completed, __( 'Completed', 'rooster-lms' ) ),
		);
		if ( ! $nested ) {
			unset( $tiles['locations'] );
		}
		$tiles = apply_filters( 'rooster_lms_org_dashboard_tiles', $tiles, $ctx );
		$html  = self::setup( $ctx, array() !== $units );
		$html .= '<ul class="rooster-lms-org-dashboard__tiles rooster-lms-stats">';
		foreach ( is_array( $tiles ) ? $tiles : array() as $key => $tile ) {
			if ( ! is_string( $key ) || 1 !== preg_match( '/^[a-z0-9_]{1,40}$/', $key ) || ! is_array( $tile ) || ! isset( $tile[0], $tile[1] ) || ! is_numeric( $tile[0] ) || ! is_string( $tile[1] ) ) {
				continue;
			}
			$html .= '<li class="rooster-lms-stat" data-count="' . esc_attr( $key ) . '" data-value="' . esc_attr( (string) $tile[0] ) . '"><strong class="rooster-lms-stat__value">' . esc_html( Format::number( (int) $tile[0] ) ) . '</strong> <span class="rooster-lms-stat__label">' . esc_html( $tile[1] ) . '</span></li>';
		}
		$html .= '</ul>';
		$html .= self::courses( $figures['by_course'] );
		$html .= self::live( $org_id );
		$html .= '<div class="rooster-lms-org-dashboard__groups-grid">';
		$html .= self::groups( 'job-role', __( 'Members by job role', 'rooster-lms' ), __( 'Job role', 'rooster-lms' ), $figures['by_job_role'] );
		if ( $nested ) {
			$addresses = array();
			foreach ( $units as $unit ) {
				$addresses[ $unit->id ] = $unit->address;
			}
			$places = $figures['by_location'];
			foreach ( $places as $i => $place ) {
				if ( 0 === (int) $place['id'] ) {
					$places[ $i ]['name'] = UnitLabels::depth_phrase( $org_id, 'none', $depth );
				}
			}
			$note  = $ctx->scope->multi_unit( $org_id ) ? __( 'A member placed at several units is counted at each of them; the totals count them once.', 'rooster-lms' ) : '';
			$html .= self::groups( 'location', UnitLabels::depth_phrase( $org_id, 'by', $depth ), UnitLabels::depth_label( $org_id, $depth ), $places, $addresses, $note );
		}
		$staff = array();
		foreach ( $figures['by_staff_status'] as $slug => $n ) {
			$staff[] = array(
				'id'      => $slug,
				'name'    => StaffStatus::label( (string) $slug ),
				'members' => (int) $n,
			);
		}
		$html .= self::groups( 'staff-status', __( 'Members by staff status', 'rooster-lms' ), __( 'Staff status', 'rooster-lms' ), $staff );
		$html .= '</div>';
		if ( $ctx->scope->is_site_wide() && ! ( \RoosterLMS\Orgs\ApparentRoot::unit_in( $ctx->org->id ) > 0 && \RoosterLMS\Orgs\ApparentRoot::hides() ) ) {
			return self::site_wide( $ctx, $block, $html );
		}
		return '<div ' . Markup::wrapper( 'org-dashboard', $block, array( 'data-org' => $ctx->org->id ) ) . '>' . $html . '</div>';
	}

	private static function setup( OrgContext $ctx, bool $has_units ): string {
		if ( ! $ctx->manages_org() || ! $ctx->org->is_active() ) {
			return '';
		}
		$settings = $ctx->org->settings;
		$title = \RoosterLMS\Orgs\ManagerTitles::for_org( $ctx->org );
		$steps = array(
			'template' => array( __( 'Choose a structure template', 'rooster-lms' ), '' !== $settings->template || ! $settings->default_levels() ),
			'levels'   => array( __( 'Shape the levels', 'rooster-lms' ), UnitLabels::depth_count( $ctx->org ) > 0 ),
			'units'    => array( __( 'Build the units', 'rooster-lms' ), $has_units ),
			'managers' => array(
				\RoosterLMS\Orgs\ManagerTitles::is_neutral( $title )
					? __( 'Add managers', 'rooster-lms' )
					/* translators: %s: what the organisation's managers are called, plural, e.g. "Group directors". */
					: sprintf( _x( 'Add %s', 'a setup step', 'rooster-lms' ), $title['plural'] ),
				self::has_managers( $ctx->org->id, $ctx->scope->user_id() ),
			),
		);
		$done  = count( array_filter( $steps, static fn( array $step ): bool => $step[1] ) );
		if ( count( $steps ) === $done ) {
			return '';
		}
		$items = '';
		foreach ( $steps as $key => $step ) {
			$items .= '<li class="rooster-lms-org-dashboard__setup-step' . ( $step[1] ? ' is-done' : '' ) . '"' . ( $step[1] ? ' data-status="completed"' : '' ) . ' data-step="' . esc_attr( $key ) . '">'
				. Ui::badge( $step[1] ? __( 'Done', 'rooster-lms' ) : __( 'To do', 'rooster-lms' ), $step[1] ? 'success sm' : 'secondary sm' )
				. ' <span>' . esc_html( $step[0] ) . '</span></li>';
		}
		$open = '';
		if ( $ctx->allows( 'structure' ) ) {
			$url  = Request::url( array( 'rl_tab' => 'structure' ), array( 'rl_page', 'rl_view', 'rl_unit', 'rl_status' ) );
			$open = '<p><a class="rooster-lms-button rooster-lms-button--primary wp-element-button" href="' . esc_url( $url ) . '">' . esc_html__( 'Open the builder', 'rooster-lms' ) . '</a></p>';
		}
		return '<section class="rooster-lms-card rooster-lms-org-dashboard__setup" aria-labelledby="rooster-lms-setup-title"><div class="rooster-lms-card__header">'
			. '<h3 class="rooster-lms-card__title" id="rooster-lms-setup-title">' . esc_html__( 'Set up your organisation', 'rooster-lms' ) . '</h3> '
			/* translators: 1: steps done, 2: all steps. */
			. Ui::badge( sprintf( __( '%1$s of %2$s', 'rooster-lms' ), Format::number( $done ), Format::number( count( $steps ) ) ), 'primary sm' ) . '</div>'
			. '<div class="rooster-lms-card__body"><ol class="rooster-lms-org-dashboard__setup-steps" role="list">' . $items . '</ol>'
			. $open . '</div></section>';
	}

	private static function has_managers( int $org_id, int $viewer ): bool {
		global $wpdb;
		return 1 === (int) Db::value(
			SqlPart::of( 'SELECT ( EXISTS ( SELECT 1 FROM %i ra', Db::table( 'role_assignments' ) )->add( InForce::join( 'ra' ) )->add( SqlPart::of( ' WHERE ra.org_id = %d AND ra.open_slot = 1 AND ra.roles IN (', $org_id ) )->add( MemberRole::values_sql( MemberRole::MANAGER->value ) . ')' )->add( InForce::not_ended_sql( 'ra', InForce::day( $org_id ) ) )->add( SqlPart::of( ' ) OR EXISTS ( SELECT 1 FROM %i w WHERE w.org_id = %d AND w.left_at IS NULL AND w.roles IN (', Db::table( 'org_members' ), $org_id ) )->add( MemberRole::values_sql( MemberRole::MANAGER->value ) )->add( SqlPart::of( ') AND w.user_id <> %d ) )', $viewer ) )
		);
	}

	private static function site_wide( OrgContext $ctx, ?\WP_Block $block, string $html ): string {
		OrgView::enqueue_store();
		$archived = OrgStatus::ARCHIVED === $ctx->org->status;
		$html    .= '<section class="rooster-lms-card rooster-lms-org-dashboard__settings"><div class="rooster-lms-card__body">'
			. \RoosterLMS\UI\Ui::check( '<input type="checkbox" name="instructor_reports" value="1"' . checked( $ctx->org->settings->instructor_reports, true, false ) . ' data-wp-on--change="actions.saveInstructorReports">', esc_html__( 'Instructors of this organisation also see the dashboard and the progress report', 'rooster-lms' ), array( 'markup' => 'lms' ) ) . '</div></section>';
		$html    .= '<section class="rooster-lms-card rooster-lms-org-dashboard__danger" aria-labelledby="rooster-lms-danger-title"><div class="rooster-lms-card__header"><h3 class="rooster-lms-card__title" id="rooster-lms-danger-title">' . esc_html__( 'Danger zone', 'rooster-lms' ) . '</h3></div><div class="rooster-lms-card__body">'
			. '<p>' . esc_html__( 'Archiving closes the portal to the organisation\'s managers and keeps everything; it can be undone. Dissolving ends every membership, takes back the organisation\'s courses and archives it; it can also delete the learner accounts that belong to no other organisation.', 'rooster-lms' ) . '</p>'
			. '<p class="rooster-lms-org-dashboard__danger-actions">'
			. OrgView::button( 'actions.setOrgStatus', $archived ? __( 'Make active again', 'rooster-lms' ) : __( 'Archive', 'rooster-lms' ), ' data-status="' . ( $archived ? 'active' : 'archived' ) . '"', false ) . ' '
			. '<button type="button" class="rooster-lms-button rooster-lms-button--destructive" data-wp-on--click="actions.askDissolve" data-wp-bind--disabled="context.busy">' . esc_html__( 'Dissolve the organisation', 'rooster-lms' ) . '</button>'
			. self::delete_link( $ctx, $archived )
			. '</p></div></section>';
		$html    .= OrgView::dialog(
			'rooster-lms-org-dissolve',
			__( 'Dissolve the organisation', 'rooster-lms' ),
			'<ul class="rooster-lms-org-dashboard__summary"><template data-wp-each--line="context.dissolve.lines" data-wp-each-key="context.line.key"><li data-wp-text="context.line.text"></li></template></ul>'
				. ( \RoosterLMS\Orgs\DeletableAccounts::allowed( \RoosterLMS\Domain\Actor::admin( get_current_user_id() ) ) ? '<p class="rooster-lms-field">' . \RoosterLMS\UI\Ui::check( '<input type="checkbox" name="delete_accounts" value="1" data-wp-on--change="actions.toggleDeleteAccounts">', esc_html__( 'Also delete the learner accounts that belong to no other organisation', 'rooster-lms' ), array( 'markup' => 'lms' ) ) . '</p>' : '' ),
			__( 'Dissolve', 'rooster-lms' ),
			'destructive',
			'actions.dissolveOrg',
			true
		);
		$context = array(
			'typed'    => '',
			'typeName' => $ctx->org->name,
			'dissolve' => array(
				'lines'          => array(),
				'deleteAccounts' => false,
			),
			'labels'   => array(
				/* translators: %s: a number. */
				'members'   => __( 'Current members whose membership ends: %s', 'rooster-lms' ),
				/* translators: %s: a number. */
				'learners'  => __( 'Learner accounts that can be deleted (nothing outside this organisation, not protected): %s', 'rooster-lms' ),
				/* translators: 1: a number, 2: up to five names. */
				'kept'      => __( 'Accounts kept in any case: %1$s %2$s', 'rooster-lms' ),
				/* translators: %s: a number. */
				'grants'    => __( 'Course assignments taken back: %s', 'rooster-lms' ),
				/* translators: %s: a number. */
				'templates' => __( 'Programmes kept with the archived organisation: %s', 'rooster-lms' ),
				'locations' => UnitLabels::units_phrase( $ctx->org->id, 'kept' ),
				/* translators: %s: a number. */
				'units'     => __( 'Units of the structure kept with the archived organisation: %s', 'rooster-lms' ),
				/* translators: %s: a number. */
				'roles'     => __( 'Roles in its units that end: %s', 'rooster-lms' ),
				/* translators: %s: a number. */
				'offerings' => __( 'Offerings kept with the archived organisation: %s', 'rooster-lms' ),
				/* translators: %s: a number. */
				'enrolled'  => __( 'Learners withdrawn from its offerings: %s', 'rooster-lms' ),
				/* translators: %s: a number. */
				'cohorts'   => __( 'Programme cohort memberships that end: %s', 'rooster-lms' ),
				'dissolved' => __( 'The organisation was dissolved.', 'rooster-lms' ),
			),
		);
		return OrgView::wrap( 'org-dashboard', $block, $ctx, $html, $context );
	}

	private static function delete_link( OrgContext $ctx, bool $archived ): string {
		if ( ! $archived || ! current_user_can( \RoosterLMS\Admin\AdminModule::ORGS_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster's capability.
			return '';
		}
		return ' <a class="rooster-lms-button rooster-lms-button--destructive rooster-lms-org-dashboard__delete" href="' . esc_url( \RoosterLMS\Admin\OrgsPage::delete_url( array( $ctx->org->id ) ) ) . '">' . esc_html__( 'Delete permanently…', 'rooster-lms' ) . '</a>';
	}

	private static function live( int $org_id ): string {
		$rows = LiveSessions::rows( LiveData::upcoming( get_current_user_id(), 5, 0, $org_id ) );
		if ( '' === $rows ) {
			return '';
		}
		return '<section class="rooster-lms-card rooster-lms-org-dashboard__live" aria-labelledby="rooster-lms-org-live-title"><div class="rooster-lms-card__header"><h3 class="rooster-lms-card__title" id="rooster-lms-org-live-title">' . esc_html__( 'Upcoming live sessions', 'rooster-lms' ) . '</h3></div>'
			. '<div class="rooster-lms-card__body">' . LiveMarkup::list( $rows, 'list', '' ) . '</div></section>';
	}

	private static function courses( array $rows ): string {
		$html = '<h3>' . esc_html__( 'Courses', 'rooster-lms' ) . '</h3>';
		if ( array() === $rows ) {
			return $html . Markup::notice( __( 'No course is assigned yet.', 'rooster-lms' ) );
		}
		$html .= '<div class="rooster-lms-table__scroll rooster-lms-report__table-wrap"><table class="rooster-lms-table rooster-lms-report__table rooster-lms-org-dashboard__courses" data-rl-num="2 3 4 5"><thead><tr>'
			. '<th scope="col">' . esc_html__( 'Course', 'rooster-lms' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Assigned', 'rooster-lms' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Not started', 'rooster-lms' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'In progress', 'rooster-lms' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Completed', 'rooster-lms' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Completion rate', 'rooster-lms' ) . '</th>'
			. '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$title = '' !== $row['url'] ? '<a href="' . esc_url( $row['url'] ) . '">' . esc_html( $row['title'] ) . '</a>' : esc_html( $row['title'] );
			$rate  = $row['assigned'] > 0 ? (int) floor( 100 * $row['completed'] / $row['assigned'] ) : 0;
			$html .= '<tr data-course="' . esc_attr( (string) $row['course_id'] ) . '" data-assigned="' . esc_attr( (string) $row['assigned'] ) . '" data-completed="' . esc_attr( (string) $row['completed'] ) . '" data-in-progress="' . esc_attr( (string) $row['in_progress'] ) . '">'
				. '<th scope="row">' . $title . '</th>'
				. '<td>' . esc_html( Format::number( $row['assigned'] ) ) . '</td>'
				. '<td>' . esc_html( Format::number( $row['not_started'] ) ) . '</td>'
				. '<td>' . esc_html( Format::number( $row['in_progress'] ) ) . '</td>'
				. '<td>' . esc_html( Format::number( $row['completed'] ) ) . '</td>'
				. '<td>' . Markup::bar( $rate ) . '</td></tr>';
		}
		return $html . '</tbody></table></div>';
	}

	private static function groups( string $key, string $heading, string $column, array $rows, array $addresses = array(), string $note = '' ): string {
		$html = '<section class="rooster-lms-card rooster-lms-org-dashboard__group"><div class="rooster-lms-card__header"><h3 class="rooster-lms-card__title">' . esc_html( $heading ) . '</h3></div><div class="rooster-lms-card__body">';
		if ( array() === $rows ) {
			return $html . Markup::notice( __( 'No members yet.', 'rooster-lms' ) ) . '</div></section>';
		}
		$html .= '<table class="rooster-lms-table rooster-lms-table--compact rooster-lms-report__table rooster-lms-org-dashboard__groups" data-group="' . esc_attr( $key ) . '" data-rl-num="2"><thead><tr>'
			. '<th scope="col">' . esc_html( $column ) . '</th><th scope="col">' . esc_html__( 'Members', 'rooster-lms' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$address = is_int( $row['id'] ) && '' !== ( $addresses[ $row['id'] ] ?? '' ) ? '<span class="rooster-lms-org-dashboard__address">' . esc_html( $addresses[ $row['id'] ] ) . '</span>' : '';
			$html   .= '<tr data-id="' . esc_attr( (string) $row['id'] ) . '" data-members="' . esc_attr( (string) $row['members'] ) . '"><th scope="row">' . esc_html( $row['name'] ) . $address . '</th><td>' . esc_html( Format::number( (int) $row['members'] ) ) . '</td></tr>';
		}
		$html .= '</tbody></table>';
		if ( '' !== $note ) {
			$html .= '<p class="rooster-lms-field__help rooster-lms-org-dashboard__note">' . esc_html( $note ) . '</p>';
		}
		return $html . '</div></section>';
	}
}
