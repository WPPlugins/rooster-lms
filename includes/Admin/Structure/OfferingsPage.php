<?php

namespace RoosterLMS\Admin\Structure;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\OrgOfferings;
use RoosterLMS\Admin\PolicyForm;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\StateViews;
use RoosterLMS\Admin\Tables\OfferingsTable;
use RoosterLMS\Admin\Tables\OrgOfferingsTable;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\Offering;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class OfferingsPage {

	public const ACTIONS = array(
		'rooster_lms_offering_update' => 'update',
	);

	public const PAGE = 'offerings';

	public function render(): void {
		AdminPost::require_cap( AdminModule::ORGS_CAP );
		$action = Request::action();
		$id     = Request::int( 'id' );
		$id     = $id > 0 ? $id : Request::int( 'offering' );
		if ( 'edit' === $action && $id > 0 ) {
			$this->render_edit( $id );
		} elseif ( 'new' === $action || 'edit' === $action ) {
			$this->render_new( Request::int( 'org' ) );
		} else {
			$this->render_list();
		}
	}

	public static function url( array $args = array() ): string {
		return AdminModule::page_url( AdminModule::OFFERINGS_SLUG, $args );
	}

	public static function edit_url( int $id ): string {
		return self::url(
			array(
				'action' => 'edit',
				'id'     => $id,
			)
		);
	}

	private function render_list(): void {
		Page::open(
			self::PAGE,
			array(
				'actions' => ScreenCards::add_html( __( 'Add new offering', 'rooster-lms' ), self::url( array( 'action' => 'new' ) ) )
					. ScreenCards::builder_html( Request::int( 'org' ) ),
			)
		);
		$org     = Request::int( 'org' );
		$org     = isset( Pickers::org_options( false )[ $org ] ) ? $org : 0;
		$view    = OrgOfferingsTable::STATES[ Request::key( OfferingsTable::VIEW_ARG ) ] ?? 0;
		$table   = ( new OfferingsTable() )->with_context(
			array(
				'org'  => $org,
				'view' => $view,
			)
		);
		$counts  = $table->view_counts();
		$current = (string) array_search( $view, OrgOfferingsTable::STATES, true );
		$views   = array(
			'all'      => array(
				'label' => __( 'All', 'rooster-lms' ),
				'count' => $counts['all'],
			),
			'open'     => array(
				'label' => Offering::label( Offering::OPEN ),
				'count' => $counts['open'],
			),
			'closed'   => array(
				'label' => Offering::label( Offering::CLOSED ),
				'count' => $counts['closed'],
			),
			'archived' => array(
				'label' => Offering::label( Offering::ARCHIVED ),
				'count' => $counts['archived'],
			),
		);
		Card::open( self::PAGE, 'list', array( 'flush' => true ) );
		DataTable::display( $table->with_views( StateViews::table( self::url( $org > 0 ? array( 'org' => $org ) : array() ), OfferingsTable::VIEW_ARG, $views, '' === $current ? 'all' : $current ) ) );
		Card::close();
		Page::close();
	}

	private function render_new( int $org_id ): void {
		$active = Pickers::org_options( true );
		if ( $org_id <= 0 && 1 === count( $active ) && Pickers::only_org() > 0 ) {
			$org_id = (int) array_key_first( $active );
		}
		$org = isset( $active[ $org_id ] ) ? Services::org_repo()->get( $org_id ) : null;
		$all = ScreenCards::link_html( __( 'All offerings', 'rooster-lms' ), self::url() );
		if ( null === $org ) {
			Page::open(
				self::PAGE,
				array(
					'entry'   => 'new_offering',
					'pin'     => false,
					'actions' => $all,
				)
			);
			ScreenCards::org_step( self::PAGE, 'choose_org', AdminModule::OFFERINGS_SLUG, array(), __( 'Choose the organisation the offering is for.', 'rooster-lms' ) );
			Page::close();
			return;
		}
		Page::open(
			self::PAGE,
			array(
				'entry'   => 'new_offering',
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
		Card::open( self::PAGE, 'add_offering', array( 'pin' => false ) );
		OrgOfferings::create_card_form( $org, new OrgOfferingsTable( $org->id ), $back );
		Card::close();
		Page::close();
	}

	private static function visible( int $id ): ?array {
		global $wpdb;
		return Db::row(
			\RoosterLMS\Data\SqlPart::of( 'SELECT o.*, c.name AS rl_cohort, ' )->add( UnitPaths::select( 'o.unit_id' ) )->add( \RoosterLMS\Data\SqlPart::of(
				' FROM %i o JOIN %i og ON og.id = o.org_id AND og.status NOT IN (%d, %d) LEFT JOIN %i c ON c.id = o.cohort_id WHERE o.id = %d',
				Db::table( 'offerings' ),
				Db::table( 'orgs' ),
				OrgStatus::DELETED->value,
				OrgStatus::PENDING->value,
				Db::table( 'cohorts' ),
				$id
			) )->add( ScreenScope::unit_where( 'o.org_id', 'o.unit_id' ) )
		);
	}

	private function render_edit( int $id ): void {
		$row = self::visible( $id );
		$org = null === $row ? null : Services::org_repo()->get( (int) $row['org_id'] );
		if ( null === $row || ! $org instanceof Org ) {
			ScreenCards::not_found( self::PAGE, __( 'Offering not found', 'rooster-lms' ), __( 'That offering was not found.', 'rooster-lms' ), __( 'All offerings', 'rooster-lms' ), self::url() );
			return;
		}
		$o      = Offering::from_row( $row );
		$tz     = PolicyForm::org_zone( $org );
		$course = (string) ( Services::posts()->titles( ObjectType::COURSE, array( $o->course_id ), Switcher::current() )[ $o->course_id ]['title'] ?? '' );
		$unit   = null === $row['rl_chain'] ? '' : (string) ( UnitPaths::labels( array( $o->id => (string) $row['rl_chain'] ), Names::display_language() )[ $o->id ] ?? '' );
		$here   = self::edit_url( $o->id );
		Page::open(
			self::PAGE,
			array(
				'record'  => '' !== $o->name ? $o->name : $course,
				'meta'    => OrgOfferings::state_badge( $o->state ),
				'desc'    => implode(
					' · ',
					array_filter(
						array(
							$course,
							Services::org_repo()->names( array( $org->id ), Names::display_language() )[ $org->id ] ?? $org->name,
							(string) ( $row['rl_cohort'] ?? '' ),
							$unit,
						)
					)
				),
				'actions' => ScreenCards::link_html( __( 'Learners and roster', 'rooster-lms' ), OrgOfferings::url( $org->id, array( 'offering' => $o->id ) ) )
					. ScreenCards::link_html( __( 'All offerings', 'rooster-lms' ), self::url() ),
			)
		);
		$state = OrgOfferings::state_forms( $org->id, $o, $here );
		if ( '—' !== $state ) {
			Card::open( self::PAGE, 'state', array( 'pin' => false ) );
			echo '<div class="rooster-lms-offering-state">' . wp_kses( $state, Kses::admin() ) . '</div>';
			Card::close();
		}

		Card::open( self::PAGE, 'details', array( 'pin' => false ) );
		$html = AdminPost::form( 'rooster_lms_offering_update', $o->id, array(), 'rooster-lms-offering-edit' ) . AdminPost::back_field( $here )
			. Card::rows_html(
				array(
					Field::row(
						__( 'Name', 'rooster-lms' ),
						'<input type="text" id="rooster-lms-offering-name" name="name" class="regular-text" maxlength="190" value="' . esc_attr( $o->name ) . '" aria-describedby="rooster-lms-offering-name-help" />',
						__( 'Optional: learners see the course\'s title when it is empty.', 'rooster-lms' ),
						array( 'for' => 'rooster-lms-offering-name' )
					),
					Field::row(
						__( 'Starts', 'rooster-lms' ),
						'<input type="datetime-local" id="rooster-lms-offering-starts" name="starts_at" value="' . esc_attr( PolicyForm::to_local( $o->starts_at, $tz ) ) . '" required />',
						'',
						array(
							'for'      => 'rooster-lms-offering-starts',
							'required' => true,
						)
					),
					Field::row(
						__( 'Ends', 'rooster-lms' ),
						'<input type="datetime-local" id="rooster-lms-offering-ends" name="ends_at" value="' . esc_attr( PolicyForm::to_local( $o->ends_at, $tz ) ) . '" required aria-describedby="rooster-lms-offering-ends-help" />',
						/* translators: %s: time zone name. */
						sprintf( __( 'Time zone: %s.', 'rooster-lms' ), $tz->getName() ),
						array(
							'for'      => 'rooster-lms-offering-ends',
							'required' => true,
						)
					),
				)
			)
			. '<p class="submit">' . Ui::button(
				__( 'Save offering', 'rooster-lms' ),
				'primary',
				array(
					'type' => 'submit',
					'name' => 'submit',
				)
			) . '</p></form>';
		\RoosterLMS\Admin\OrgsPage::footer_form( $html, 'rooster-lms-offering-edit-form' );
		Card::close();
		Page::close();
	}

	public function update(): void {
		$id       = AdminPost::verify( 'rooster_lms_offering_update', AdminModule::ORGS_CAP );
		$o        = Services::offering_repo()->get( $id );
		$tz       = PolicyForm::org_zone( null === $o ? null : Services::org_repo()->get( $o->org_id ) );
		$name     = Request::posted_text( 'name', 190 );
		$starts   = (string) PolicyForm::to_utc( Request::posted_text( 'starts_at', 25 ), $tz );
		$ends     = (string) PolicyForm::to_utc( Request::posted_text( 'ends_at', 25 ), $tz );
		$result   = AdminPost::attempt(
			static function () use ( $id, $o, $name, $starts, $ends ): string {
				if ( null === $o ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$saved = Services::offerings()->update( $id, $name, $starts, $ends, AdminPost::actor() );
				return $saved->name === $o->name && $saved->starts_at === $o->starts_at && $saved->ends_at === $o->ends_at ? 'nothing_changed' : 'offering_saved';
			},
			array( 'dates' => 'offering_dates_invalid' )
		);
		$fallback = null === $o ? self::url() : OrgOfferings::url( $o->org_id, array( 'offering' => $id ) );
		AdminPost::redirect( AdminPost::posted_back( $fallback ), $result[0], $result[1] );
	}
}
