<?php

namespace RoosterLMS\Admin\Invitations;

defined( 'ABSPATH' ) || exit;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\Notices;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\Tables\InvitationsTable;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Core\Clock;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\DbError;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Invitations\Invitation;
use RoosterLMS\Invitations\InvitationKind;
use RoosterLMS\Invitations\InvitationRepository;
use RoosterLMS\Invitations\InvitationService;
use RoosterLMS\Invitations\InvitationState;
use RoosterLMS\Invitations\Panel;
use RoosterLMS\Invitations\RsvpAnswer;
use RoosterLMS\Invitations\RsvpService;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\Placement;
use RoosterLMS\Live\Session;
use RoosterLMS\Live\SessionState;
use RoosterLMS\Live\Visibility;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

final class InvitationsTab {

	public const TAB = 'invitations';

	public const PAGE = 'live';

	public const VIEW_ARG = 'inv_view';

	public const ACTION_INVITE = 'invite';

	public const INVITATION_ARG = 'invitation';

	public const SETTINGS = 'rooster_lms_live_inv_settings';

	public const STOP = 'rooster_lms_invitation_stop';

	public const BULK = 'rooster_lms_invitations_bulk';

	public const ACTIONS = array(
		self::SETTINGS => 'save_defaults',
		self::STOP     => 'stop',
		self::BULK     => 'bulk',
	);

	public const PICKER_DAYS = 90;

	public const PICKER_LIMIT = 200;

	public static function url( array $args = array() ): string {
		return AdminModule::page_url( AdminModule::LIVE_SLUG, array( 'tab' => self::TAB ) + $args );
	}

	public static function view_url( int $id, bool $edit = false ): string {
		return self::url( array( self::INVITATION_ARG => $id ) + ( $edit ? array( 'edit' => 1 ) : array() ) );
	}

	public static function invite_url( int $course = 0, int $unit = 0, int $occurrence = 0 ): string {
		return self::url( array( 'action' => self::ACTION_INVITE ) + array_filter( array( 'course' => $course, 'unit' => $unit, 'occurrence' => $occurrence ) ) );
	}

	public static function course_url( int $course_id, string $view = 'courses' ): string {
		return self::url( array_filter( array( self::VIEW_ARG => 'live' === $view ? '' : $view, 'course' => $course_id ) ) );
	}

	public static function export_url( int $id ): string {
		return \RoosterLMS\Rest\DownloadRoute::url( 'invitees', '/invitations/' . $id . '/invitees', array( 'format' => 'csv' ) );
	}

	public static function is_record_request(): bool {
		return self::TAB === Request::key( 'tab' ) && ( self::ACTION_INVITE === Request::key( 'action' ) || Request::int( self::INVITATION_ARG ) > 0 );
	}

	public static function view(): string {
		$view = Request::key( self::VIEW_ARG );
		return isset( InvitationsTable::VIEW_IDS[ $view ] ) ? $view : 'live';
	}

	public static function cohorts_allowed( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		if ( user_can( $user_id, Visibility::STANDALONE_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- a Rooster site capability.
			return true;
		}
		return array() !== OrgScope::for_user( $user_id )->org_ids( OrgScope::MANAGE_MASK );
	}

	public static function new_button(): string {
		return Ui::button(
			__( 'New invitation', 'rooster-lms' ),
			'primary',
			array(
				'href' => self::invite_url(),
				'size' => 'sm',
			)
		);
	}

	private static function back_button( string $view = 'live' ): string {
		return Ui::button(
			__( 'All invitations', 'rooster-lms' ),
			'outline',
			array(
				'href' => self::url( 'live' === $view ? array() : array( self::VIEW_ARG => $view ) ),
				'size' => 'sm',
			)
		);
	}

	public function render_list(): void {
		$view  = self::view();
		$user  = get_current_user_id();
		if ( 'cohorts' === $view && ! self::cohorts_allowed( $user ) ) {
			$view = 'live';
		}
		Card::open( self::PAGE, 'invitations', array( 'flush' => true ) );
		echo wp_kses( self::views_html( $view, $user ), Kses::admin() );
		try {
			DataTable::display(
				( new InvitationsTable() )->with_context(
					array(
						'view'   => InvitationsTable::VIEW_IDS[ $view ],
						'course' => Request::int( 'course' ),
					)
				)
			);
		} catch ( DbError $e ) {
			unset( $e );
			echo wp_kses( Notices::html( ErrorCode::DB->value ), Kses::admin() );
		}
		Card::footer();
		Card::note( __( 'Lesson dates are shown in each meeting\'s own time zone. The standing lists of people who asked to be notified are not invitations and are not listed.', 'rooster-lms' ) );
		Card::close();
	}

	private static function views_html( string $view, int $user ): string {
		$names = array(
			'live'    => __( 'Live lessons', 'rooster-lms' ),
			'courses' => __( 'Courses', 'rooster-lms' ),
			'cohorts' => __( 'Cohorts', 'rooster-lms' ),
			'all'     => __( 'All', 'rooster-lms' ),
		);
		if ( ! self::cohorts_allowed( $user ) ) {
			unset( $names['cohorts'] );
		}
		$html = '';
		foreach ( $names as $key => $label ) {
			$html .= '<li class="' . esc_attr( $key ) . '"><a class="rooster-lms-table__view" href="' . esc_url( self::url( 'live' === $key ? array() : array( self::VIEW_ARG => $key ) ) ) . '"' . ( $key === $view ? ' aria-current="page"' : '' ) . ' data-rl-inv-view="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</a></li>';
		}
		return '<nav class="rooster-lms-table__views rooster-lms-live-views" aria-label="' . esc_attr__( 'Invitations by target', 'rooster-lms' ) . '"><ul class="rooster-lms-table__views-list">' . $html . '</ul></nav>';
	}

	public function render_record(): void {
		$id = Request::int( self::INVITATION_ARG );
		if ( $id > 0 ) {
			$this->render_view( $id );
			return;
		}
		$this->render_picker();
	}

	private function render_view( int $id ): void {
		$inv  = InvitationRepository::get( $id );
		$user = get_current_user_id();
		if ( null === $inv || InvitationKind::INTEREST === $inv->kind || ! InvitationService::may_manage_invitation( $inv, $user ) ) {
			Page::open(
				self::PAGE,
				array(
					'record'  => __( 'Invitation not found', 'rooster-lms' ),
					'desc'    => '',
					'actions' => self::back_button(),
				)
			);
			Card::open( self::PAGE, 'invitation', array( 'pin' => false ) );
			Card::empty_state(
				__( 'Invitation not found.', 'rooster-lms' ),
				__( 'It may have been removed, or it is not one you may manage. Open it again from the list.', 'rooster-lms' ),
				self::back_button()
			);
			Card::close();
			return;
		}
		$target = self::target( $inv );
		$view   = $inv->is_cohort_only() ? 'cohorts' : ( $inv->unit_id > 0 ? 'live' : 'courses' );
		Page::open(
			self::PAGE,
			array(
				'record'  => InvitationsTable::title_of( $inv ),
				'meta'    => InvitationsTable::state_html( $inv ),
				'desc'    => $target['sentence'],
				'actions' => self::back_button( $view ),
			)
		);
		$opts = array(
			'open'    => $inv->id,
			'buttons' => 'rooster',
		);
		if ( 'edit' === Request::key( 'edit' ) || Request::int( 'edit' ) > 0 ) {
			$opts['edit'] = InvitationKind::RSVP === $inv->kind && InvitationState::DRAFT === $inv->state ? $inv->id : 0;
		}
		Card::open( self::PAGE, 'invitation', array( 'pin' => false ) );
		echo wp_kses( $inv->is_cohort_only() ? Panel::cohort_html( $inv->target_cohort_id, false, $opts ) : Panel::html( $inv->course_id, $inv->unit_id, true, $opts ), Kses::admin() );
		Card::close();
		do_action( 'rooster_lms_invitation_admin_view', $inv );
	}

	private static function target( Invitation $inv ): array {
		$lang = Switcher::current();
		if ( $inv->is_cohort_only() ) {
			$cohort = Services::cohort_repo()->get( $inv->target_cohort_id );
			$name   = null !== $cohort ? $cohort->name : '#' . $inv->target_cohort_id;
			/* translators: %s: cohort name. */
			return array( 'sentence' => sprintf( __( 'An invitation to join the cohort %s', 'rooster-lms' ), $name ) );
		}
		$course = Services::posts()->titles( ObjectType::COURSE, array( $inv->course_id ), $lang )[ $inv->course_id ]['title'] ?? ( '#' . $inv->course_id );
		if ( $inv->unit_id <= 0 ) {
			/* translators: %s: course title. */
			return array( 'sentence' => sprintf( __( 'An invitation to the course %s', 'rooster-lms' ), $course ) );
		}
		$lesson = Services::posts()->titles( ObjectType::UNIT, array( $inv->unit_id ), $lang )[ $inv->unit_id ]['title'] ?? ( '#' . $inv->unit_id );
		$when   = '';
		if ( $inv->occurrence_id > 0 ) {
			$o = Services::live_session_repo()->occurrence( $inv->occurrence_id );
			$s = null === $o ? null : Services::live_session_repo()->get( $o->session_id );
			if ( null !== $o && null !== $s ) {
				$when = InvitationsTable::when_text( $o->starts_at, $s->timezone );
			}
		}
		return array(
			'sentence' => '' !== $when
				/* translators: 1: lesson title, 2: date and time, 3: course title. */
				? sprintf( __( 'An invitation to the live lesson %1$s on %2$s, in the course %3$s', 'rooster-lms' ), $lesson, $when, $course )
				/* translators: 1: lesson title, 2: course title. */
				: sprintf( __( 'An invitation to the live lesson %1$s, in the course %2$s', 'rooster-lms' ), $lesson, $course ),
		);
	}

	private function render_picker(): void {
		$user       = get_current_user_id();
		$occurrence = Request::int( 'occurrence' );
		$course     = Request::int( 'course' );
		$unit       = Request::int( 'unit' );
		$resolved   = self::resolve_target( $course, $unit, $occurrence, $user );
		if ( null !== $resolved ) {
			$this->render_compose( $resolved );
			return;
		}
		Page::open(
			self::PAGE,
			array(
				'entry'   => 'new_invitation',
				'pin'     => false,
				'actions' => self::back_button(),
			)
		);
		if ( $course > 0 || $occurrence > 0 ) {
			echo wp_kses( Notices::message_html( 'warning', __( 'That lesson date or course is not available for an invitation: choose another one below.', 'rooster-lms' ) ), Kses::admin() );
		}
		Card::open( self::PAGE, 'invitation_new', array( 'pin' => false ) );
		Card::rows( self::picker_rows( $user ) );
		Card::close();
	}

	private static function picker_rows( int $user ): array {
		$dates = self::upcoming_dates( $user );
		if ( array() === $dates ) {
			$dates_html = '<p class="rooster-lms-muted" id="rooster-lms-inv-pick-date-help">' . esc_html( sprintf( /* translators: %d: days. */ __( 'No live lesson date in the next %d days in the courses you may edit. Add a live session first, or invite people to a whole course.', 'rooster-lms' ), self::PICKER_DAYS ) ) . '</p>';
		} else {
			$options = '';
			$groups  = array();
			foreach ( $dates as $date ) {
				$groups[ $date['course_title'] ][] = $date;
			}
			foreach ( $groups as $course_title => $list ) {
				$options .= '<optgroup label="' . esc_attr( (string) $course_title ) . '">';
				foreach ( $list as $date ) {
					$options .= '<option value="' . esc_attr( (string) $date['occurrence_id'] ) . '">' . esc_html( $date['title'] . ' — ' . $date['when'] ) . '</option>';
				}
				$options .= '</optgroup>';
			}
			$dates_html = '<form method="get" action="' . esc_url( admin_url( AdminModule::PARENT ) ) . '" class="' . esc_attr( Ui::filters_class( 'rooster-lms-inline-form rooster-lms-inv-pick' ) ) . '">'
				. AdminPost::hidden_get(
					AdminModule::LIVE_SLUG,
					array(
						'tab'    => self::TAB,
						'action' => self::ACTION_INVITE,
					)
				)
				. '<select id="rooster-lms-inv-pick-date" name="occurrence" aria-describedby="rooster-lms-inv-pick-date-help">' . $options . '</select> '
				. Ui::filter_actions( Ui::button( __( 'Continue', 'rooster-lms' ), 'secondary', array( 'type' => 'submit' ) ) ) . '</form>';
		}
		$courses      = \RoosterLMS\Admin\LivePage::editable_courses();
		$courses_html = '';
		if ( array() === $courses ) {
			$courses_html = '<p class="rooster-lms-muted" id="rooster-lms-inv-pick-course-help">' . esc_html__( 'No course you may edit.', 'rooster-lms' ) . '</p>';
		} else {
			$options = '';
			foreach ( $courses as $id => $title ) {
				$options .= '<option value="' . esc_attr( (string) $id ) . '">' . esc_html( $title ) . '</option>';
			}
			$courses_html = '<form method="get" action="' . esc_url( admin_url( AdminModule::PARENT ) ) . '" class="' . esc_attr( Ui::filters_class( 'rooster-lms-inline-form rooster-lms-inv-pick' ) ) . '">'
				. AdminPost::hidden_get(
					AdminModule::LIVE_SLUG,
					array(
						'tab'    => self::TAB,
						'action' => self::ACTION_INVITE,
					)
				)
				. '<select id="rooster-lms-inv-pick-course" name="course" aria-describedby="rooster-lms-inv-pick-course-help">' . $options . '</select> '
				. Ui::filter_actions( Ui::button( __( 'Continue', 'rooster-lms' ), 'secondary', array( 'type' => 'submit' ) ) ) . '</form>';
		}
		$rows = array(
			Field::row(
				__( 'A live lesson date', 'rooster-lms' ),
				$dates_html,
				array() === $dates ? '' : sprintf( /* translators: %d: days. */ __( 'The dates of the next %d days of the live sessions placed in the courses you may edit. The invitation names the lesson and its date.', 'rooster-lms' ), self::PICKER_DAYS ),
				array(
					'for'    => 'rooster-lms-inv-pick-date',
					'layout' => 'wide',
				)
			),
			Field::row(
				__( 'A whole course', 'rooster-lms' ),
				$courses_html,
				array() === $courses ? '' : __( 'An invitation to the course itself, without a lesson date: its answers close at the deadline you set.', 'rooster-lms' ),
				array(
					'for'    => 'rooster-lms-inv-pick-course',
					'layout' => 'wide',
				)
			),
		);
		if ( self::cohorts_allowed( $user ) ) {
			$rows[] = Field::row(
				__( 'Joining a cohort', 'rooster-lms' ),
				Ui::button(
					__( 'Open the cohorts', 'rooster-lms' ),
					'outline',
					array(
						'href' => AdminModule::page_url( AdminModule::COHORTS_SLUG ),
						'size' => 'sm',
					)
				),
				__( 'A programme cohort is invited from its own row: "Invite to join" opens its page with the editor of a new invitation.', 'rooster-lms' ),
				array( 'id' => 'rooster-lms-inv-pick-cohort-row' )
			);
		}
		return $rows;
	}

	public static function upcoming_dates( int $user ): array {
		global $wpdb;
		$now   = Clock::timestamp();
		$scope = Services::live_visibility()->sql_for_editor( $user, 's' );
		if ( ! user_can( $user, \RoosterLMS\Live\Visibility::STANDALONE_CAP ) && user_can( $user, 'edit_rooster_courses' ) ) {
			$scope = SqlPart::of( '( ' )->add( $scope )->add( SqlPart::of( ' OR s.course_id IN ( SELECT co.id FROM %i co JOIN %i p ON p.ID = co.home_post_id WHERE p.post_author = %d ) )', Db::table( 'courses' ), $wpdb->posts, $user ) );
		}
		$rows  = Db::rows(
			SqlPart::of(
				'SELECT /* outside-tx */ o.id AS occurrence_id, o.starts_at, s.id AS session_id FROM %i o JOIN %i s ON s.id = o.session_id WHERE s.state = %d AND o.state = %d AND s.placement IN (%d, %d) AND s.course_id > 0 AND s.unit_id > 0 AND o.starts_at >= %s AND o.starts_at < %s AND ',
				Db::table( 'live_occurrences' ),
				Db::table( 'live_sessions' ),
				SessionState::ACTIVE->value,
				Occurrence::SCHEDULED,
				Placement::LESSON->value,
				Placement::ACTIVITY->value,
				gmdate( 'Y-m-d H:i:s', $now ),
				gmdate( 'Y-m-d H:i:s', $now + self::PICKER_DAYS * DAY_IN_SECONDS )
			)->add( $scope )->add( SqlPart::of( ' ORDER BY o.starts_at, o.id LIMIT %d', self::PICKER_LIMIT ) )
		);
		if ( array() === $rows ) {
			return array();
		}
		$repo     = Services::live_session_repo();
		$sessions = $repo->get_many( array_map( static fn( array $r ): int => (int) $r['session_id'], $rows ) );
		$lang     = Switcher::current();
		$titles   = $repo->titles( array_values( $sessions ), $lang );
		$courses  = Services::posts()->titles( ObjectType::COURSE, array_map( static fn( Session $s ): int => $s->course_id, $sessions ), $lang );
		$out      = array();
		foreach ( $rows as $row ) {
			$s = $sessions[ (int) $row['session_id'] ] ?? null;
			if ( null === $s ) {
				continue;
			}
			$out[] = array(
				'occurrence_id' => (int) $row['occurrence_id'],
				'session_id'    => $s->id,
				'course_id'     => $s->course_id,
				'unit_id'       => $s->unit_id,
				'title'         => $titles[ $s->id ] ?? \RoosterLMS\Live\SessionRepository::fallback_title(),
				'course_title'  => $courses[ $s->course_id ]['title'] ?? ( '#' . $s->course_id ),
				'when'          => InvitationsTable::when_text( (string) $row['starts_at'], $s->timezone ),
			);
		}
		return $out;
	}

	public static function resolve_target( int $course, int $unit, int $occurrence, int $user ): ?array {
		if ( $occurrence > 0 ) {
			$o = Services::live_session_repo()->occurrence( $occurrence );
			$s = null === $o ? null : Services::live_session_repo()->get( $o->session_id );
			if ( null === $o || null === $s || $o->is_cancelled() || SessionState::ACTIVE !== $s->state || ! $s->placement->in_course() || $s->course_id <= 0 || $s->unit_id <= 0 ) {
				return null;
			}
			if ( ( $course > 0 && $course !== $s->course_id ) || ( $unit > 0 && $unit !== $s->unit_id ) || ! Services::live_visibility()->can_edit( $s, $user ) || ! InvitationService::may_manage( $s->course_id, $user ) ) {
				return null;
			}
			return array(
				'course'     => $s->course_id,
				'unit'       => $s->unit_id,
				'occurrence' => $o->id,
				'session'    => $s,
				'when'       => InvitationsTable::when_text( $o->starts_at, $s->timezone ),
			);
		}
		if ( $course <= 0 || ! InvitationService::may_manage( $course, $user ) ) {
			return null;
		}
		if ( $unit > 0 ) {
			$sessions = array_filter( Services::live_session_repo()->for_unit( $unit ), static fn( Session $s ): bool => $s->course_id === $course && SessionState::TRASHED !== $s->state );
			if ( array() === $sessions ) {
				return null;
			}
		}
		return array(
			'course'     => $course,
			'unit'       => $unit,
			'occurrence' => 0,
			'session'    => null,
			'when'       => '',
		);
	}

	private function render_compose( array $target ): void {
		$lang   = Switcher::current();
		$course = Services::posts()->titles( ObjectType::COURSE, array( $target['course'] ), $lang )[ $target['course'] ]['title'] ?? ( '#' . $target['course'] );
		if ( $target['unit'] > 0 ) {
			$lesson = Services::posts()->titles( ObjectType::UNIT, array( $target['unit'] ), $lang )[ $target['unit'] ]['title'] ?? ( '#' . $target['unit'] );
			$record = '' !== $target['when'] ? $lesson . ' — ' . $target['when'] : $lesson;
			/* translators: %s: course title. */
			$desc = sprintf( __( 'A new invitation to this live lesson of the course %s: write it, add people, then preview and send it', 'rooster-lms' ), $course );
		} else {
			$record = $course;
			$desc   = __( 'A new invitation to the whole course: write it, add people, set when answers close, then preview and send it', 'rooster-lms' );
		}
		Page::open(
			self::PAGE,
			array(
				'record'  => $record,
				'desc'    => $desc,
				'actions' => self::back_button( $target['unit'] > 0 ? 'live' : 'courses' ),
			)
		);
		Card::open( self::PAGE, 'invitation', array( 'pin' => false ) );
		echo wp_kses(
			Panel::html(
				$target['course'],
				$target['unit'],
				true,
				array(
					'compose'    => true,
					'occurrence' => $target['occurrence'],
					'buttons'    => 'rooster',
				)
			),
			Kses::admin()
		);
		Card::close();
	}

	public static function session_card_html( Session $s ): string {
		if ( ! $s->placement->in_course() || $s->course_id <= 0 || $s->unit_id <= 0 || ! $s->is_active() || ! InvitationService::may_manage( $s->course_id, get_current_user_id() ) ) {
			return '';
		}
		$next  = Services::live_session_repo()->next_occurrences( array( $s->id ), new \DateTimeImmutable( '@' . Clock::timestamp() ) )[ $s->id ] ?? null;
		$panel = Panel::html(
			$s->course_id,
			$s->unit_id,
			true,
			array(
				'occurrence' => null !== $next ? $next->id : 0,
				'buttons'    => 'rooster',
			)
		);
		if ( '' === $panel ) {
			return '';
		}
		$html  = Card::open_html( self::PAGE, 'session_invitations', array( 'pin' => false ) );
		$html .= $panel;
		$html .= Card::footer_html();
		$html .= Ui::button(
			__( 'All invitations', 'rooster-lms' ),
			'outline',
			array(
				'href' => self::course_url( $s->course_id, 'live' ),
				'size' => 'sm',
			)
		);
		return $html . Card::close_html();
	}

	public static function defaults_card_html(): string {
		$bits   = (int) Settings::get( 'inv_rsvp' );
		$boxes  = '';
		foreach ( array( RsvpAnswer::YES, RsvpAnswer::NO, RsvpAnswer::MAYBE ) as $answer ) {
			$boxes .= \RoosterLMS\UI\Ui::check( '<input type="checkbox" name="inv_rsvp[]" value="' . esc_attr( $answer->slug() ) . '"' . checked( 0 !== ( $bits & $answer->bit() ), true, false ) . ' />', esc_html( $answer->label() ) );
		}
		$action  = (string) Settings::get( 'inv_yes_action' );
		$choices = array(
			'none'     => __( 'is counted only', 'rooster-lms' ),
			'register' => __( 'offers guests an account', 'rooster-lms' ),
			'enrol'    => __( 'enrols the person (free courses; other courses only when an administrator makes the invitation)', 'rooster-lms' ),
		);
		$select  = '<select id="rooster-lms-inv-yes-action" name="inv_yes_action" aria-describedby="rooster-lms-inv-yes-action-help">';
		foreach ( $choices as $value => $label ) {
			$select .= '<option value="' . esc_attr( $value ) . '"' . selected( $value, $action, false ) . '>' . esc_html( $label ) . '</option>';
		}
		$select  .= '</select>';
		$centre   = AdminModule::page_url( AdminModule::NOTIFICATIONS_SLUG );
		$html     = Card::open_html( self::PAGE, 'defaults_invitations' );
		$html    .= \RoosterLMS\Admin\LivePage::form_with_id( AdminPost::form( self::SETTINGS, 0, array(), 'rooster-lms-live-inv-settings' ), 'rooster-lms-live-inv-settings-form' );
		$html    .= Card::rows_html(
			array(
				Field::row(
					__( 'Answers offered', 'rooster-lms' ),
					$boxes,
					__( 'The buttons a new invitation offers; each invitation can change them. Without any, the e-mail asks for no answer.', 'rooster-lms' ),
					array(
						'id'     => 'rooster-lms-inv-rsvp-row',
						'layout' => 'grid',
					)
				),
				Field::row(
					__( 'Answers close', 'rooster-lms' ),
					'<input type="number" id="rooster-lms-inv-close-hours" name="inv_close_hours" min="0" max="720" step="1" class="small-text" value="' . esc_attr( (string) RsvpService::close_hours() ) . '" aria-describedby="rooster-lms-inv-close-hours-help" />',
					__( 'For an invitation to a lesson date without a deadline of its own. Read live: changing it moves the deadline of every open invitation without its own deadline, so a link already sent keeps working until the new time.', 'rooster-lms' ),
					array(
						'for'  => 'rooster-lms-inv-close-hours',
						'unit' => __( 'hours after the lesson ends', 'rooster-lms' ),
					)
				),
				Field::row(
					__( 'A "yes"', 'rooster-lms' ),
					$select,
					__( 'What a new invitation does with a "yes" besides counting it; each invitation can change it. "Enrols" falls back to "counted only" where the author may not enrol.', 'rooster-lms' ),
					array( 'for' => 'rooster-lms-inv-yes-action' )
				),
				Field::row(
					__( 'Sender name', 'rooster-lms' ),
					'<input type="text" id="rooster-lms-inv-from-name" name="inv_from_name" class="regular-text" maxlength="' . esc_attr( (string) Settings::FROM_NAME_MAX ) . '" value="' . esc_attr( (string) Settings::get( 'inv_from_name' ) ) . '" aria-describedby="rooster-lms-inv-from-name-help" />',
					__( 'The From name of invitation e-mails and their reminders only; empty = the site\'s mail sender. The From address never changes (your mail authentication stays valid).', 'rooster-lms' ),
					array( 'for' => 'rooster-lms-inv-from-name' )
				),
				Field::row(
					__( 'Wording', 'rooster-lms' ),
					'<a href="' . esc_url( $centre ) . '">' . esc_html__( 'Invitation to a lesson', 'rooster-lms' ) . '</a>',
					__( 'The default subject and text of invitations, in every language, are the notification "Invitation to a lesson" in the notification centre; an invitation\'s own text replaces them.', 'rooster-lms' ),
					array( 'id' => 'rooster-lms-inv-wording-row' )
				),
				Field::row(
					__( 'Weekly cap', 'rooster-lms' ),
					'<a href="' . esc_url( $centre ) . '">' . esc_html( sprintf( /* translators: %s: number of e-mails. */ _n( '%s offer e-mail per person in 7 days', '%s offer e-mails per person in 7 days', (int) Settings::get( 'offers_weekly_cap' ), 'rooster-lms' ), number_format_i18n( (int) Settings::get( 'offers_weekly_cap' ) ) ) ) . '</a>',
					__( 'Invitations and "new lesson" notices count against the same cap, set in the notification centre\'s settings (0 = no limit).', 'rooster-lms' ),
					array( 'id' => 'rooster-lms-inv-cap-row' )
				),
			)
		);
		$html .= '</form>' . Card::footer_html() . Ui::button(
			__( 'Save invitation defaults', 'rooster-lms' ),
			'primary',
			array(
				'type' => 'submit',
				'form' => 'rooster-lms-live-inv-settings-form',
			)
		);
		return $html . Card::close_html();
	}

	public function save_defaults(): void {
		AdminPost::verify( self::SETTINGS, AdminModule::SETTINGS_CAP );
		$bits = 0;
		foreach ( Request::posted_keys( 'inv_rsvp' ) as $slug ) {
			$answer = RsvpAnswer::from_slug( $slug );
			$bits  |= null === $answer ? 0 : $answer->bit();
		}
		Settings::update(
			array(
				'inv_rsvp'        => $bits,
				'inv_close_hours' => Request::posted_int( 'inv_close_hours' ),
				'inv_yes_action'  => Request::posted_key( 'inv_yes_action' ),
				'inv_from_name'   => Request::posted_text( 'inv_from_name', Settings::FROM_NAME_MAX ),
			)
		);
		AdminPost::redirect( AdminModule::page_url( AdminModule::LIVE_SLUG, array( 'tab' => 'settings' ) ), 'live_inv_settings_saved' );
	}

	public function stop(): void {
		$id    = AdminPost::verify( self::STOP, Visibility::SCREEN_CAP );
		$actor = AdminPost::actor();
		$back  = AdminPost::back( self::url( 'live' === self::view() ? array() : array( self::VIEW_ARG => self::view() ) ) );
		list( $key, $counts ) = AdminPost::attempt(
			static function () use ( $id, $actor ): string {
				InvitationService::cancel( $id, $actor );
				return 'invitation_stopped';
			}
		);
		AdminPost::redirect( $back, $key, $counts );
	}

	public function bulk(): void {
		$request = Bulk::read( self::BULK, Visibility::SCREEN_CAP );
		$back    = AdminPost::back( self::url() );
		if ( 'stop' !== $request['op'] || array() === $request['ids'] ) {
			AdminPost::redirect( $back, 'nothing_changed' );
		}
		$actor = AdminPost::actor();
		$done  = 0;
		$kept  = 0;
		foreach ( $request['ids'] as $id ) {
			try {
				InvitationService::cancel( $id, $actor );
				++$done;
			} catch ( DomainError | DbError $e ) {
				unset( $e );
				++$kept;
			}
		}
		AdminPost::redirect( $back, 'invitations_stopped', array( $done, $kept ) );
	}
}
