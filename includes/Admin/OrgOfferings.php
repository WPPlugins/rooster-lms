<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Admin\Tables\OfferingCandidatesTable;
use RoosterLMS\Admin\Tables\OfferingRosterTable;
use RoosterLMS\Admin\Tables\OrgOfferingsTable;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\Offering;
use RoosterLMS\Orgs\Org;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class OrgOfferings {

	public const TAB = 'offerings';

	public const ACTIONS = array(
		'rooster_lms_offering_save'    => 'save',
		'rooster_lms_offering_state'   => 'state',
		'rooster_lms_offering_roster'  => 'roster',
		'rooster_lms_offering_close'   => 'close_row',
		'rooster_lms_offering_reopen'  => 'reopen_row',
		'rooster_lms_offering_archive' => 'archive_row',
		'rooster_lms_offering_restore' => 'restore_row',
		'rooster_lms_offering_delete'  => 'delete_row',
		'rooster_lms_offerings_bulk'   => 'bulk',
	);

	public function register(): void {
		add_filter( 'rooster_lms_org_admin_tabs', array( $this, 'tabs' ), 10, 2 );
		add_action( 'rooster_lms_org_admin_tab_' . self::TAB, array( $this, 'render' ) );
		foreach ( self::ACTIONS as $action => $method ) {
			add_action( 'admin_post_' . $action, array( $this, $method ) );
		}
	}

	public function tabs( $tabs, $org = null ) {
		unset( $org );
		if ( is_array( $tabs ) ) {
			$tabs[ self::TAB ] = array(
				'label'    => __( 'Offerings', 'rooster-lms' ),
				'own_form' => true,
			);
		}
		return $tabs;
	}

	public function render( $org ): void {
		if ( ! $org instanceof Org ) {
			return;
		}
		$offering = Request::int( 'offering' );
		if ( $offering > 0 ) {
			$this->render_offering( $org, $offering );
		} else {
			$this->render_list( $org );
		}
	}

	private function render_list( Org $org ): void {
		$view  = OrgOfferingsTable::STATES[ Request::key( OrgOfferingsTable::VIEW_ARG ) ] ?? 0;
		$table = ( new OrgOfferingsTable() )->with_context(
			array(
				'org'  => $org->id,
				'view' => $view,
			)
		);
		Card::open(
			OrgsPage::PAGE,
			'offerings',
			array( 'actions' => OrgTabs::screen_action( AdminModule::OFFERINGS_SLUG, $org, __( 'Open in the Offerings list', 'rooster-lms' ) ) )
		);
		if ( $table->is_empty() ) {
			Card::empty_state( __( 'No offering yet.', 'rooster-lms' ), array() === $table->catalogue() ? '' : __( 'Open the first one below.', 'rooster-lms' ) );
		} else {
			$counts  = $table->view_counts();
			$current = (string) array_search( $view, OrgOfferingsTable::STATES, true );
			$views   = StateViews::table(
				self::url( $org->id ),
				OrgOfferingsTable::VIEW_ARG,
				array(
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
				),
				'' === $current ? 'all' : $current
			);
			$table = $table->with_views( $views );
			DataTable::display( $table );
		}
		Card::footer();
		Card::note( __( 'An offering is one run of a course for this organisation: for a cohort, a part of the organisation, a period. Each learner\'s attempt at the course belongs to one offering; a closed offering stays readable, but nothing more can be completed in it.', 'rooster-lms' ) );
		Card::close();

		Card::open( OrgsPage::PAGE, 'add_offering' );
		if ( array() === $table->catalogue() ) {
			Card::empty_state( __( 'Add courses to the catalogue first.', 'rooster-lms' ), '', self::catalogue_action( $org ) );
		} else {
			self::create_card_form( $org, $table );
		}
		Card::close();
	}

	public static function create_card_form( Org $org, OrgOfferingsTable $table, string $back = '' ): void {
		$html = self::create_form( $org, $table, $back, 'rooster-lms-offering-add-form' );
		echo wp_kses( $html, Kses::admin() );
		if ( str_contains( $html, 'id="rooster-lms-offering-add-form"' ) ) {
			OrgsPage::footer_submit( __( 'Open offering', 'rooster-lms' ), 'rooster-lms-offering-add-form', 'secondary' );
		}
	}

	public static function catalogue_action( Org $org ): string {
		return \RoosterLMS\UI\Ui::button(
			__( 'Open the Catalogue tab', 'rooster-lms' ),
			'secondary',
			array(
				'href' => OrgsPage::tab_url( $org->id, 'catalogue' ),
				'size' => 'sm',
			)
		);
	}

	public static function catalogue_first( Org $org, string $back ): string {
		$link = '' === $back ? '' : ' <a href="' . esc_url(
			AdminModule::page_url(
				AdminModule::ORGS_SLUG,
				array(
					'action' => 'edit',
					'org'    => $org->id,
					'tab'    => 'catalogue',
				)
			)
		) . '">' . esc_html__( 'Open the Catalogue tab', 'rooster-lms' ) . '</a>';
		return '<p>' . esc_html__( 'Add courses to the catalogue first.', 'rooster-lms' ) . $link . '</p>';
	}

	public static function create_form( Org $org, OrgOfferingsTable $table, string $back = '', string $id = '' ): string {
		$catalogue = $table->catalogue();
		if ( array() === $catalogue ) {
			return self::catalogue_first( $org, $back );
		}
		$tz      = PolicyForm::org_zone( $org );
		$cohorts = $table->cohorts();
		$units   = $table->units();
		$paths   = $table->paths();
		$level   = $table->level();
		$html    = AdminPost::form( 'rooster_lms_offering_save', $org->id, array(), 'rooster-lms-offering-add' ) . ( '' !== $back ? AdminPost::back_field( $back ) : '' );
		$html    = '' !== $id ? (string) preg_replace( '/^<form /', '<form id="' . esc_attr( $id ) . '" ', $html, 1 ) : $html;
		$options = '';
		foreach ( $catalogue as $course ) {
			$options .= '<option value="' . esc_attr( (string) $course ) . '">' . esc_html( $table->title( $course ) ) . '</option>';
		}
		$fields  = Ui::row_field( __( 'Course', 'rooster-lms' ), 'rooster-lms-offering-course', '<select id="rooster-lms-offering-course" name="course" required>' . $options . '</select>' );
		$options = '<option value="0">' . esc_html__( 'No cohort', 'rooster-lms' ) . '</option>';
		foreach ( $cohorts as $c ) {
			if ( $c->is_active() ) {
				$what     = $c->is_programme() ? __( 'programme', 'rooster-lms' ) : $table->title( $c->course_id );
				$options .= '<option value="' . esc_attr( (string) $c->id ) . '">' . esc_html( $c->name . ' (' . $what . ')' ) . '</option>';
			}
		}
		$fields .= Ui::row_field( __( 'Cohort', 'rooster-lms' ), 'rooster-lms-offering-cohort', '<select id="rooster-lms-offering-cohort" name="cohort">' . $options . '</select>' );
		if ( array() !== $units ) {
			$options = '<option value="0">' . esc_html__( 'The organisation itself', 'rooster-lms' ) . '</option>';
			foreach ( $units as $u ) {
				if ( $u->is_active() ) {
					$options .= '<option value="' . esc_attr( (string) $u->id ) . '">' . esc_html( (string) ( $paths[ $u->id ] ?? $u->name ) ) . '</option>';
				}
			}
			$fields .= Ui::row_field( '' !== $level ? $level : __( 'Part of the organisation', 'rooster-lms' ), 'rooster-lms-offering-unit', '<select id="rooster-lms-offering-unit" name="unit">' . $options . '</select>' );
		}
		$fields .= Ui::row_field( __( 'Name', 'rooster-lms' ), 'rooster-lms-offering-name', '<input type="text" id="rooster-lms-offering-name" name="name" class="regular-text" maxlength="190" aria-describedby="rooster-lms-offering-name-help" />', __( 'Optional: learners see the course\'s title when it is empty.', 'rooster-lms' ) );
		$fields .= Ui::row_field( __( 'Starts', 'rooster-lms' ), 'rooster-lms-offering-starts', '<input type="datetime-local" id="rooster-lms-offering-starts" name="starts_at" required />' );
		/* translators: %s: time zone name. */
		$fields .= Ui::row_field( __( 'Ends', 'rooster-lms' ), 'rooster-lms-offering-ends', '<input type="datetime-local" id="rooster-lms-offering-ends" name="ends_at" required aria-describedby="rooster-lms-offering-ends-help" />', sprintf( __( 'Time zone: %s.', 'rooster-lms' ), $tz->getName() ) );
		$html   .= Ui::kit_grid( $fields );
		if ( '' !== $id ) {
			return $html . '</form>';
		}
		return $html . Ui::button(
			__( 'Open offering', 'rooster-lms' ),
			'secondary',
			array( 'type' => 'submit' )
		) . '</form>';
	}

	private function render_offering( Org $org, int $offering_id ): void {
		$back = \RoosterLMS\UI\Ui::button(
			__( '← All offerings', 'rooster-lms' ),
			'secondary',
			array(
				'href' => self::url( $org->id ),
				'size' => 'sm',
			)
		);
		$named = Services::offering_repo()->get_with_cohort_name( $offering_id );
		$o     = null === $named ? null : $named['offering'];
		if ( null === $o || $o->org_id !== $org->id ) {
			Card::open(
				OrgsPage::PAGE,
				'offering',
				array(
					'actions' => $back,
					'pin'     => false,
				)
			);
			echo wp_kses( Notices::message_html( 'error', __( 'That offering does not belong to this organisation.', 'rooster-lms' ) ), Kses::admin() );
			Card::close();
			return;
		}
		$tz     = PolicyForm::org_zone( $org );
		$lang   = Switcher::current();
		$course = (string) ( Services::posts()->titles( ObjectType::COURSE, array( $o->course_id ), $lang )[ $o->course_id ]['title'] ?? '' );
		$unit   = '';
		if ( $o->unit_id > 0 ) {
			Services::org_unit_repo()->for_org( $org->id, true );
			$unit = (string) ( Services::org_unit_repo()->path_labels( array( $o->unit_id ), $lang )[ $o->unit_id ] ?? '' );
		}
		Card::open(
			OrgsPage::PAGE,
			'offering',
			array(
				'title'   => '' !== $o->name ? $o->name : $course,
				'meta'    => self::state_badge( $o->state ),
				'actions' => $back,
				'pin'     => false,
			)
		);
		Card::desc(
			implode(
				' · ',
				array_filter(
					array(
						$course,
						$named['cohort_name'],
						$unit,
						PolicyForm::local_text( $o->starts_at, $tz ) . ' – ' . PolicyForm::local_text( $o->ends_at, $tz ),
					)
				)
			)
		);
		echo '<div class="rooster-lms-offering-state">' . wp_kses( self::state_forms( $org->id, $o ), Kses::admin() ) . '</div>';
		Card::close();

		$csv = \RoosterLMS\Rest\DownloadRoute::url( 'roster', '/orgs/' . $org->id . '/offerings/' . $o->id . '/roster', array( 'format' => 'csv' ) );
		Card::open( OrgsPage::PAGE, 'offering_learners', array( 'pin' => false ) );
		$roster = new OfferingRosterTable( $org->id, $o->id );
		$html   = DataTable::render( $roster );
		if ( $roster->found_nothing() ) {
			Card::empty_state( __( 'Nobody is in this offering yet.', 'rooster-lms' ) );
		} else {
			echo wp_kses( $html, Kses::admin() );
			echo wp_kses( str_replace( '<form ', '<form id="' . esc_attr( $roster->form_id() ) . '" ', AdminPost::form( 'rooster_lms_offering_roster', $org->id, array( 'offering' => $o->id ), 'rooster-lms-offering-roster-form' ) ), Kses::admin() ) . '</form>';
			$asks = \RoosterLMS\UI\Ui::confirm( __( 'Withdraw the selected learners from this offering? Their progress stays.', 'rooster-lms' ), __( 'Withdraw the selected learners', 'rooster-lms' ), false );
			OrgsPage::footer_submit(
				__( 'Withdraw the selected learners', 'rooster-lms' ),
				$roster->form_id(),
				'secondary',
				array(
					'name'  => 'op',
					'value' => 'withdraw',
				) + $asks['attrs']
			);
			echo wp_kses( $asks['dialog'] . ' ' . Ui::button( __( 'Export CSV', 'rooster-lms' ), 'secondary', array( 'href' => $csv ) ), Kses::admin() );
		}
		Card::close();

		Card::open( OrgsPage::PAGE, 'offering_add', array( 'pin' => false ) );
		if ( ! $o->is_open() ) {
			Card::empty_state( __( 'Open the offering again to add learners.', 'rooster-lms' ) );
			Card::close();
			return;
		}
		$candidates = new OfferingCandidatesTable( $org->id, $o->id );
		$html       = DataTable::render( $candidates );
		if ( $candidates->found_nothing() ) {
			Card::empty_state( __( 'Nobody else can join: enrol members in the course first.', 'rooster-lms' ) );
			Card::footer();
		} else {
			echo wp_kses( $html, Kses::admin() );
			echo wp_kses( str_replace( '<form ', '<form id="' . esc_attr( $candidates->form_id() ) . '" ', AdminPost::form( 'rooster_lms_offering_roster', $org->id, array( 'offering' => $o->id ), 'rooster-lms-offering-add-form' ) ), Kses::admin() );
			echo wp_kses( '<p>' . Ui::check( '<input type="checkbox" name="move" value="1" />', esc_html__( 'Move learners who are in another open offering of this course here, keeping their progress', 'rooster-lms' ) ) . '</p>', Kses::admin() ) . '</form>';
			OrgsPage::footer_submit(
				__( 'Add the selected learners to this offering', 'rooster-lms' ),
				$candidates->form_id(),
				'primary',
				array(
					'name'  => 'op',
					'value' => 'enrol',
				)
			);
		}
		Card::note( __( 'Members of this organisation enrolled in the course. A learner who completed the course, or whose current attempt belongs to another offering, starts the course again in this one; the earlier attempt stays in their history. A learner withdrawn from another offering of the course carries on with the same attempt here.', 'rooster-lms' ) );
		Card::close();
	}

	public function save(): void {
		$org_id = AdminPost::verify( 'rooster_lms_offering_save', AdminModule::ORGS_CAP );
		$tz     = PolicyForm::org_zone( Services::org_repo()->get( $org_id ) );
		$course = Request::posted_int( 'course' );
		$cohort = Request::posted_int( 'cohort' );
		$unit   = Request::posted_int( 'unit' );
		$name   = Request::posted_text( 'name', 190 );
		$starts = (string) PolicyForm::to_utc( Request::posted_text( 'starts_at', 25 ), $tz );
		$ends   = (string) PolicyForm::to_utc( Request::posted_text( 'ends_at', 25 ), $tz );
		$id     = 0;
		$result = AdminPost::attempt(
			static function () use ( $org_id, $course, $cohort, $unit, $name, $starts, $ends, &$id ): string {
				$created = false;
				$id      = Services::offerings()->create( $org_id, $unit, $course, $cohort, 0, 0, $name, $starts, $ends, AdminPost::actor(), 0, $created )->id;
				return $created ? 'offering_added' : 'offering_exists';
			},
			array(
				'dates'           => 'offering_dates_invalid',
				'cohort_course'   => 'offering_cohort_course',
				'archived_exists' => 'offering_archived_exists',
			)
		);
		AdminPost::redirect( AdminPost::posted_back( self::url( $org_id, array( 'offering' => $id ) ), array( 'offering' => $id ) ), $result[0], $result[1] );
	}

	public function state(): void {
		$org_id = AdminPost::verify( 'rooster_lms_offering_state', AdminModule::ORGS_CAP );
		$id     = Request::posted_int( 'offering' );
		$op     = Request::posted_key( 'op' );
		$result = AdminPost::attempt(
			static function () use ( $org_id, $id, $op ): array|string {
				self::own( $org_id, $id );
				switch ( $op ) {
					case 'close':
						Services::offerings()->close( $id, AdminPost::actor() );
						return 'offering_closed';
					case 'reopen':
						Services::offerings()->reopen( $id, AdminPost::actor() );
						return 'offering_reopened';
					case 'archive':
						return self::archived( $id );
				}
				DomainError::raise( ErrorCode::INVALID );
			},
			array( 'has_learners' => 'offering_has_learners' )
		);
		$args   = 'archive' === $op ? array() : array( 'offering' => $id );
		AdminPost::redirect( AdminPost::posted_back( self::url( $org_id, $args ), $args ), $result[0], $result[1] );
	}

	public function roster(): void {
		$org_id = AdminPost::verify( 'rooster_lms_offering_roster', AdminModule::ORGS_CAP );
		$id     = Request::posted_int( 'offering' );
		$users  = Request::posted_ints( 'users' );
		$enrol  = 'enrol' === Request::posted_key( 'op' );
		$move   = Request::posted_flag( 'move' );
		$result = array() === $users ? array( 'nothing_changed', array() ) : AdminPost::attempt(
			static function () use ( $org_id, $id, $users, $enrol, $move ): array {
				self::own( $org_id, $id );
				$done    = 0;
				$refused = 0;
				if ( $enrol ) {
					foreach ( Services::offerings()->enrol_many( $id, $users, AdminPost::actor(), 0, $move ) as $result ) {
						if ( 'refused' === $result['outcome'] ) {
							if ( 'offering_closed' === $result['reason'] ) {
								DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'offering_closed' ) );
							}
							++$refused;
							continue;
						}
						$done += 'unchanged' === $result['outcome'] ? 0 : 1;
					}
					return array( 'offering_learners_added', array( $done, $refused ) );
				}
				foreach ( $users as $user_id ) {
					$done += Services::offerings()->withdraw( $id, $user_id, AdminPost::actor() ) ? 1 : 0;
				}
				return array( 'offering_learners_withdrawn', array( $done ) );
			},
			array( 'offering_closed' => 'offering_not_open' )
		);
		AdminPost::redirect( AdminPost::posted_back( self::url( $org_id, array( 'offering' => $id ) ), array( 'offering' => $id ) ), $result[0], $result[1] );
	}

	public function close_row(): void {
		RowHandlers::row(
			'rooster_lms_offering_close',
			AdminModule::ORGS_CAP,
			static function ( int $id ): string {
				Services::offerings()->close( $id, AdminPost::actor() );
				return 'offering_closed';
			},
			static fn( int $id ): string => self::list_of( $id )
		);
	}

	public function reopen_row(): void {
		RowHandlers::row(
			'rooster_lms_offering_reopen',
			AdminModule::ORGS_CAP,
			static function ( int $id ): string {
				Services::offerings()->reopen( $id, AdminPost::actor() );
				return 'offering_reopened';
			},
			static fn( int $id ): string => self::list_of( $id )
		);
	}

	public function archive_row(): void {
		RowHandlers::row(
			'rooster_lms_offering_archive',
			AdminModule::ORGS_CAP,
			static fn( int $id ): array|string => self::archived( $id ),
			static fn( int $id ): string => self::list_of( $id )
		);
	}

	public function restore_row(): void {
		RowHandlers::row(
			'rooster_lms_offering_restore',
			AdminModule::ORGS_CAP,
			static function ( int $id ): string {
				Services::offerings()->restore( $id, AdminPost::actor() );
				return 'object_restored';
			},
			static fn( int $id ): string => self::list_of( $id, 'archived' )
		);
	}

	public function delete_row(): void {
		RowHandlers::delete(
			'rooster_lms_offering_delete',
			AdminModule::ORGS_CAP,
			static fn( int $id ) => Services::offerings()->delete( $id, AdminPost::actor() ),
			static fn( int $id ): string => self::list_of( $id ),
			static fn( int $id ): string => self::archivable( $id ) ? 'rooster_lms_offering_archive' : ''
		);
	}

	private static function archivable( int $id ): bool {
		return Offering::ARCHIVED !== ( Services::offering_repo()->get( $id )?->state ?? Offering::ARCHIVED );
	}

	public function bulk(): void {
		$actor   = AdminPost::actor();
		$service = Services::offerings();
		RowHandlers::bulk(
			OrgOfferingsTable::BULK_ACTION,
			AdminModule::ORGS_CAP,
			array(
				Bulk::ARCHIVE => static fn( int $id ) => $service->archive( $id, $actor ),
				Bulk::RESTORE => static fn( int $id ) => $service->restore( $id, $actor ),
				Bulk::DELETE  => static fn( int $id ) => $service->delete( $id, $actor ),
			),
			AdminModule::page_url( AdminModule::ORGS_SLUG ),
			null,
			static function ( int $id ): string {
				$o = Services::offering_repo()->get( $id );
				return null === $o ? '' : $o->name;
			},
			array(
				'has_learners' => static function ( DomainError $e ): string {
					$n = (int) ( $e->data['learners'] ?? 0 );
					/* translators: %s: number of learners. */
					return sprintf( _n( '%s learner is still active in it', '%s learners are still active in it', $n, 'rooster-lms' ), number_format_i18n( $n ) );
				},
			),
			static fn( int $id ): bool => self::archivable( $id )
		);
	}

	private static function archived( int $id ): array|string {
		try {
			Services::offerings()->archive( $id, AdminPost::actor() );
		} catch ( DomainError $e ) {
			if ( ErrorCode::INVALID === $e->error && 'has_learners' === ( $e->data['reason'] ?? '' ) ) {
				return array( 'offering_has_learners', array( (int) ( $e->data['learners'] ?? 0 ) ) );
			}
			throw $e;
		}
		return 'offering_archived';
	}

	private static function list_of( int $offering_id, string $view = '' ): string {
		$o = Services::offering_repo()->get( $offering_id );
		if ( null === $o ) {
			return AdminModule::page_url( AdminModule::ORGS_SLUG );
		}
		return add_query_arg( '' === $view ? array() : array( OrgOfferingsTable::VIEW_ARG => $view ), self::url( $o->org_id ) );
	}

	public static function row_actions( Offering $o, string $name ): string {
		return RowActions::html( self::row_items( $o, $name ) );
	}

	public static function row_items( Offering $o, string $name ): array {
		$archive            = RowActions::archive( 'rooster_lms_offering_archive', $o->id );
		$archive['confirm'] = __( 'Archive this offering? It leaves the list; its learners keep it read only.', 'rooster-lms' );
		$items              = match ( $o->state ) {
			Offering::OPEN => array( RowActions::action( __( 'Close', 'rooster-lms' ), 'rooster_lms_offering_close', $o->id, array(), __( 'Close this offering? Its learners keep it read only: nothing more can be completed in it.', 'rooster-lms' ) ), $archive ),
			Offering::CLOSED => array( RowActions::action( __( 'Open again', 'rooster-lms' ), 'rooster_lms_offering_reopen', $o->id ), $archive ),
			default => array( RowActions::restore( 'rooster_lms_offering_restore', $o->id ) ),
		};
		$items[] = RowActions::delete( 'rooster_lms_offering_delete', $o->id, $name );
		return $items;
	}

	public static function state_badge( int $state ): string {
		$tone = match ( $state ) {
			Offering::CLOSED => 'warning',
			Offering::ARCHIVED => 'secondary',
			default => 'success',
		};
		return \RoosterLMS\UI\Ui::badge( Offering::label( $state ), $tone . ' sm' );
	}

	public static function state_forms( int $org_id, Offering $o, string $back = '' ): string {
		$buttons = match ( $o->state ) {
			Offering::OPEN => array( 'close' => array( __( 'Close', 'rooster-lms' ), __( 'Close this offering? Its learners keep it read only: nothing more can be completed in it.', 'rooster-lms' ) ) ),
			Offering::CLOSED => array(
				'reopen'  => array( __( 'Open again', 'rooster-lms' ), '' ),
				'archive' => array( __( 'Archive', 'rooster-lms' ), __( 'Archive this offering? It leaves the list; its learners keep it read only.', 'rooster-lms' ) ),
			),
			default => array(),
		};
		$html = '';
		foreach ( $buttons as $op => $label ) {
			$args = array(
				'offering' => $o->id,
				'op'       => $op,
			) + ( '' !== $back ? array( AdminPost::BACK_FIELD => $back ) : array() );
			$asks  = '' !== $label[1] ? \RoosterLMS\UI\Ui::confirm( $label[1], $label[0], false ) : null;
			$html .= Ui::button(
				$label[0],
				'secondary',
				array(
					'href' => RowActions::url( 'rooster_lms_offering_state', $org_id, $args ),
					'size' => 'sm',
				) + ( null !== $asks ? $asks['attrs'] : array() )
			) . ( null !== $asks ? $asks['dialog'] : '' ) . ' ';
		}
		return '' === $html ? '—' : $html;
	}

	private static function own( int $org_id, int $offering_id ): void {
		Services::offering_repo()->forget();
		$o = Services::offering_repo()->get( $offering_id );
		if ( null === $o || $o->org_id !== $org_id ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
	}

	public static function url( int $org_id, array $args = array() ): string {
		return AdminModule::page_url(
			AdminModule::ORGS_SLUG,
			array_merge(
				array(
					'action' => 'edit',
					'org'    => $org_id,
					'tab'    => self::TAB,
				),
				array_filter( $args )
			)
		);
	}
}
