<?php

namespace RoosterLMS\Admin\Structure;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\OrgAssessments;
use RoosterLMS\Admin\PolicyForm;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Admin\StateViews;
use RoosterLMS\Admin\Tables\CohortsTable;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\Cohort;
use RoosterLMS\Orgs\CohortWords;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class CohortsPage {

	public const ACTIONS = array();

	public const PAGE = 'programme_cohorts';

	public function render(): void {
		AdminPost::require_cap( AdminModule::ORGS_CAP );
		$action = Request::action();
		$id     = Request::int( 'id' );
		$id     = $id > 0 ? $id : Request::int( 'cohort' );
		if ( 'edit' === $action && $id > 0 ) {
			$this->render_edit( $id );
		} elseif ( 'new' === $action || 'edit' === $action ) {
			$this->render_new( Request::int( 'org' ) );
		} else {
			$this->render_list();
		}
	}

	public static function url( array $args = array() ): string {
		return AdminModule::page_url( AdminModule::COHORTS_SLUG, $args );
	}

	public static function edit_url( int $id ): string {
		return self::url(
			array(
				'action' => 'edit',
				'id'     => $id,
			)
		);
	}

	private static function actions(): string {
		return ScreenCards::add_html( __( 'Add new cohort', 'rooster-lms' ), self::url( array( 'action' => 'new' ) ) )
			. ScreenCards::builder_html( Request::int( 'org' ) );
	}

	private function render_list(): void {
		$org      = Request::int( 'org' );
		$org      = isset( Pickers::org_options( false )[ $org ] ) ? $org : 0;
		$archived = 'archived' === Request::key( CohortsTable::VIEW_ARG );
		$table    = ( new CohortsTable() )->with_context(
			array(
				'org'      => $org,
				'archived' => $archived ? 1 : 0,
			)
		);
		Page::open( self::PAGE, array( 'actions' => self::actions() ) );
		$counts = $table->view_counts();
		Card::open(
			self::PAGE,
			'list',
			array(
				'flush' => true,
				'title' => $org > 0 ? $table->caption() : '',
			)
		);
		DataTable::display(
			$table->with_views(
				StateViews::table(
					self::url( $org > 0 ? array( 'org' => $org ) : array() ),
					CohortsTable::VIEW_ARG,
					array(
						'active'   => array(
							'label' => __( 'Active', 'rooster-lms' ),
							'count' => $counts['active'],
						),
						'archived' => array(
							'label' => __( 'Archived', 'rooster-lms' ),
							'count' => $counts['archived'],
						),
					),
					$archived ? 'archived' : 'active'
				)
			)
		);
		Card::close();
		Page::close();
	}

	private function render_new( int $org_id ): void {
		$active = Pickers::org_options( true );
		if ( $org_id <= 0 && 1 === count( $active ) && Pickers::only_org() > 0 ) {
			$org_id = (int) array_key_first( $active );
		}
		$org = isset( $active[ $org_id ] ) ? Services::org_repo()->get( $org_id ) : null;
		$all = ScreenCards::link_html( __( 'All cohorts', 'rooster-lms' ), self::url() );
		if ( null === $org ) {
			Page::open(
				self::PAGE,
				array(
					'entry'   => 'new_cohort',
					'pin'     => false,
					'actions' => $all,
				)
			);
			ScreenCards::org_step( self::PAGE, 'choose_org', AdminModule::COHORTS_SLUG, array(), __( 'Choose the organisation of the new course intake. Programme cohorts are created by study programmes.', 'rooster-lms' ) );
			Page::close();
			return;
		}
		Page::open(
			self::PAGE,
			array(
				'entry'   => 'new_cohort',
				'pin'     => false,
				/* translators: %s: the name of an organisation. */
				'desc'    => sprintf( __( 'Organisation: %s', 'rooster-lms' ), $active[ $org_id ] ),
				'actions' => ( count( $active ) > 1 ? ScreenCards::link_html( __( 'Change organisation', 'rooster-lms' ), self::url( array( 'action' => 'new' ) ) ) : '' ) . $all,
			)
		);
		$back = self::url(
			array(
				'action' => 'edit',
				'org'    => $org->id,
			)
		);
		Card::open(
			self::PAGE,
			'add_cohort',
			array(
				'pin'   => false,
				'title' => CohortWords::add( $org ) ?? '',
			)
		);
		OrgAssessments::cohort_card_form( $org, null, $back );
		Card::close();
		Page::close();
	}

	private static function visible( int $id ): ?array {
		global $wpdb;
		$row = Db::row(
			\RoosterLMS\Data\SqlPart::of( 'SELECT og.*, c.id AS rl_id, c.org_id AS rl_org_id, c.course_id AS rl_course_id, c.name AS rl_name, c.starts_at AS rl_starts_at, c.ends_at AS rl_ends_at, c.state AS rl_state, c.kind AS rl_kind, c.unit_id AS rl_unit_id, c.programme_id AS rl_programme_id, ' )->add( UnitPaths::select( 'c.unit_id' ) )->add( \RoosterLMS\Data\SqlPart::of(
				' FROM %i c JOIN %i og ON og.id = c.org_id AND og.status NOT IN (%d, %d) WHERE c.id = %d',
				Db::table( 'cohorts' ),
				Db::table( 'orgs' ),
				OrgStatus::DELETED->value,
				OrgStatus::PENDING->value,
				$id
			) )->add( ScreenScope::unit_where( 'c.org_id', 'c.unit_id' ) )
		);
		if ( null === $row ) {
			return null;
		}
		$cohort = array();
		foreach ( array( 'id', 'org_id', 'course_id', 'name', 'starts_at', 'ends_at', 'state', 'kind', 'unit_id', 'programme_id' ) as $key ) {
			$cohort[ $key ] = $row[ 'rl_' . $key ];
		}
		$c = Cohort::from_row( $cohort );
		Services::cohort_repo()->prime( $c );
		return array( $c, Services::org_repo()->remember( array( $row ) )[0], isset( $row['rl_chain'] ) ? (string) $row['rl_chain'] : null );
	}

	private function render_edit( int $id ): void {
		$found = self::visible( $id );
		if ( null === $found ) {
			ScreenCards::not_found( self::PAGE, __( 'Cohort not found', 'rooster-lms' ), __( 'That cohort was not found.', 'rooster-lms' ), __( 'All cohorts', 'rooster-lms' ), self::url() );
			return;
		}
		list( $c, $org, $chain ) = $found;
		$tz                      = PolicyForm::org_zone( $org );
		$here                    = self::edit_url( $c->id );
		$course                  = $c->is_programme() ? '' : (string) ( Services::posts()->titles( ObjectType::COURSE, array( $c->course_id ), Switcher::current() )[ $c->course_id ]['title'] ?? '' );
		$unit                    = null === $chain ? '' : (string) ( UnitPaths::labels( array( $c->id => $chain ), Names::display_language() )[ $c->id ] ?? '' );
		$links                   = ScreenCards::link_html( __( 'Open on the organisation\'s Assessments tab', 'rooster-lms' ), OrgAssessments::tab_url( $org->id, array( 'cohort' => $c->id ) ) );
		$invite                  = OrgAssessments::invite_url( $c );
		if ( '' !== $invite ) {
			$links .= ScreenCards::link_html( __( 'Invite to join', 'rooster-lms' ), $invite );
		}
		Page::open(
			self::PAGE,
			array(
				'record'  => $c->name,
				'meta'    => $c->is_active() ? '' : Ui::badge( __( 'Archived', 'rooster-lms' ), 'secondary sm' ),
				'desc'    => implode(
					' · ',
					array_filter(
						array(
							OrgAssessments::kind_label( $c ),
							$course,
							Services::org_repo()->names( array( $org->id ), Names::display_language() )[ $org->id ] ?? $org->name,
							$unit,
							PolicyForm::local_text( $c->starts_at, $tz ) . ' – ' . PolicyForm::local_text( $c->ends_at, $tz ),
						)
					)
				),
				'actions' => $links . ScreenCards::link_html( __( 'All cohorts', 'rooster-lms' ), self::url() ),
			)
		);
		if ( ! $c->is_active() ) {
			echo wp_kses( Ui::notice( __( 'This cohort is archived: new attempts ignore it; its results not published yet are still released at its end.', 'rooster-lms' ), 'info' ), Kses::admin() );
		}

		Card::open( self::PAGE, 'details', array( 'pin' => false ) );
		OrgAssessments::cohort_card_form( $org, $c, $here );
		Card::close();
		Card::open( self::PAGE, $c->is_active() ? 'archive' : 'restore', array( 'pin' => false ) );
		if ( $c->is_active() ) {
			\RoosterLMS\Admin\OrgsPage::footer_form(
				AdminPost::form( 'rooster_lms_cohort_archive', $org->id, array( 'cohort' => $c->id ), 'rooster-lms-inline-form' ) . AdminPost::back_field( $here )
				. '<p>' . Ui::button( __( 'Archive cohort', 'rooster-lms' ), 'secondary', array( 'type' => 'submit' ) ) . '</p></form>',
				'rooster-lms-cohort-archive-form'
			);
		} else {
			echo wp_kses( '<p>' . Ui::button( __( 'Restore', 'rooster-lms' ), 'secondary', array( 'href' => RowActions::url( 'rooster_lms_cohort_restore', $c->id ) ) ) . '</p>', Kses::admin() );
		}
		Card::close();
		Page::close();
	}
}
