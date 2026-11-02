<?php

namespace RoosterLMS\Admin;

defined( 'ABSPATH' ) || exit;

use RoosterLMS\Admin\Tables\LiveSessionsTable;
use RoosterLMS\Certificates\AttendanceCertificateHandler;
use RoosterLMS\Certificates\CertificateRule;
use RoosterLMS\Certificates\CertTemplateKind;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\DbError;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Live\Crypto;
use RoosterLMS\Live\LiveSettings;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\Placement;
use RoosterLMS\Live\Presenter;
use RoosterLMS\Live\ProviderKey;
use RoosterLMS\Live\Recurrence;
use RoosterLMS\Live\Rrule;
use RoosterLMS\Live\RruleError;
use RoosterLMS\Live\Schedule;
use RoosterLMS\Live\Session;
use RoosterLMS\Live\SessionRepository;
use RoosterLMS\Live\SessionState;
use RoosterLMS\Live\Visibility;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Admin\FormTie;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Admin\Tabs;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Output;
use RoosterLMS\UI\Ui;

final class LivePage {

	public const SAVE = 'rooster_lms_live_save';

	public const CANCEL = 'rooster_lms_live_cancel';

	public const TRASH = 'rooster_lms_live_trash';

	public const SETTINGS = 'rooster_lms_live_settings';

	public const LINK_SETTINGS = 'rooster_lms_live_link_settings';

	public const HOST = 'rooster_lms_live_host';

	public const CANCEL_OCCURRENCE = 'rooster_lms_live_cancel_occurrence';

	public const RESYNC = 'rooster_lms_live_resync';

	public const ISSUE_CERTS = 'rooster_lms_live_issue_certs';

	public const RESTORE = 'rooster_lms_live_restore';

	public const DELETE = 'rooster_lms_live_delete';

	public const BULK = 'rooster_lms_live_bulk';

	public const REACTIVATE = 'rooster_lms_live_reactivate';

	public const DELETE_ARG = 'delete_session';

	public const ACTIONS = array(
		self::SAVE              => 'save',
		self::CANCEL            => 'cancel',
		self::TRASH             => 'trash',
		self::RESTORE           => 'restore',
		self::DELETE            => 'delete',
		self::BULK              => 'bulk',
		self::REACTIVATE        => 'reactivate',
		self::SETTINGS          => 'save_settings',
		self::LINK_SETTINGS     => 'save_link_settings',
		self::HOST              => 'start_host',
		self::CANCEL_OCCURRENCE => 'cancel_occurrence',
		self::RESYNC            => 'resync',
		self::ISSUE_CERTS       => 'issue_certificates',
	);

	public const TABS = array( 'sessions', 'calendar', 'invitations', 'attendance', 'settings' );

	public const PAGE = 'live';

	public const ORG_LIMIT = 500;

	public const LESSON_LIMIT = 2000;

	public const COURSE_ANCHOR = 'rooster-lms-live';

	public const SCRIPT = 'rooster-lms-live-admin';

	private const FORM_TTL = 300;

	private const FIELD_NOTICES = array(
		'title'           => 'live_invalid_title',
		'timezone'        => 'live_invalid_time',
		'starts_local'    => 'live_invalid_time',
		'duration_min'    => 'live_invalid_time',
		'join_before_min' => 'live_invalid_time',
		'password'        => 'live_invalid_time',
		'rrule'           => 'live_invalid_recurrence',
		'join_url'        => 'live_invalid_link',
		'host_url'        => 'live_invalid_link',
		'placement'       => 'live_invalid_placement',
		'unit_id'         => 'live_invalid_placement',
		'course_id'       => 'live_invalid_placement',
		'section_id'      => 'live_invalid_placement',
		'provider'        => 'live_invalid_provider',
		'org_ids'         => 'live_invalid_orgs',
		'certificate_tpl' => 'live_invalid_certificate',
		'certificate_rule' => 'live_invalid_certificate',
		'certificate_min_pct' => 'live_invalid_certificate',
	);

	private static array $kept_input = array();

	public static function edit_url( int $session_id ): string {
		return AdminModule::page_url(
			AdminModule::LIVE_SLUG,
			array(
				'action'  => 'edit',
				'session' => $session_id,
			)
		);
	}

	public static function new_url( array $presets = array() ): string {
		return AdminModule::page_url( AdminModule::LIVE_SLUG, array( 'action' => 'new' ) + $presets );
	}

	public static function return_anchor( int $post_id ): string {
		return PostTypes::LESSON === get_post_type( $post_id ) ? Connections\LessonLiveBox::ID : self::COURSE_ANCHOR;
	}

	public static function provider_label( ProviderKey $key ): string {
		$provider = Services::live_providers()->get( $key->slug() );
		if ( null !== $provider ) {
			return $provider->label();
		}
		return match ( $key ) {
			ProviderKey::ZOOM => __( 'Zoom', 'rooster-lms' ),
			ProviderKey::EROOM => __( 'eRoom', 'rooster-lms' ),
			ProviderKey::IN_PERSON => __( 'In person', 'rooster-lms' ),
			ProviderKey::STREAM => __( 'Live stream', 'rooster-lms' ),
			ProviderKey::MEET => __( 'Google Meet', 'rooster-lms' ),
			ProviderKey::TEAMS => __( 'Microsoft Teams', 'rooster-lms' ),
			default => __( 'Meeting link', 'rooster-lms' ),
		};
	}

	public static function duration_text( int $minutes ): string {
		if ( $minutes < 60 ) {
			/* translators: %d: minutes. */
			return sprintf( __( '%d min', 'rooster-lms' ), $minutes );
		}
		$h = intdiv( $minutes, 60 );
		$m = $minutes % 60;
		/* translators: 1: hours, 2: minutes. */
		return 0 === $m ? sprintf( _n( '%d hour', '%d hours', $h, 'rooster-lms' ), $h ) : sprintf( __( '%1$d h %2$d min', 'rooster-lms' ), $h, $m );
	}

	public static function when_html( Session $s, ?Occurrence $o ): string {
		if ( ! $s->is_scheduled() ) {
			return '<span class="rooster-lms-muted">' . esc_html__( 'Not scheduled', 'rooster-lms' ) . '</span>';
		}
		$start = null === $o ? $s->start_utc() : $o->start();
		if ( null === $start ) {
			return '';
		}
		$zone   = Schedule::is_zone( $s->timezone ) ? new \DateTimeZone( $s->timezone ) : new \DateTimeZone( 'UTC' );
		$format = (string) get_option( 'date_format', 'Y-m-d' ) . ' ' . (string) get_option( 'time_format', 'H:i' );
		$html   = '<span class="rooster-lms-live-when">' . esc_html( wp_date( $format, $start->getTimestamp(), $zone ) ) . '</span>';
		$html  .= ' ' . ( Ui::kit_badge( str_replace( '_', ' ', $s->timezone ), 'secondary sm' ) ?? '<span class="rooster-lms-badge rooster-lms-badge--sm">' . esc_html( str_replace( '_', ' ', $s->timezone ) ) . '</span>' );
		$html  .= '<br /><span class="description">' . esc_html( gmdate( 'Y-m-d H:i', $start->getTimestamp() ) . ' UTC' ) . '</span>';
		if ( null !== $o && $o->is_cancelled() ) {
			$html .= ' ' . ( Ui::kit_badge( __( 'Cancelled', 'rooster-lms' ), 'destructive sm' ) ?? '<span class="rooster-lms-badge rooster-lms-badge--sm rooster-lms-badge--destructive">' . esc_html__( 'Cancelled', 'rooster-lms' ) . '</span>' );
		}
		return $html;
	}

	public static function can_open(): bool {
		return current_user_can( Visibility::SCREEN_CAP ) || current_user_can( Visibility::STANDALONE_CAP ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- the course post type's primitive and a Rooster site capability.
	}

	public function render(): void {
		if ( ! self::can_open() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		self::enqueue();
		$action = Request::action();
		if ( 'new' === $action || 'edit' === $action ) {
			$this->render_edit( 'edit' === $action ? Request::int( 'session' ) : 0 );
		} elseif ( Request::int( self::DELETE_ARG ) > 0 ) {
			$this->render_delete_permanently( Request::int( self::DELETE_ARG ) );
		} elseif ( Invitations\InvitationsTab::is_record_request() ) {
			( new Invitations\InvitationsTab() )->render_record();
		} else {
			$this->render_list();
		}
		Page::close();
	}

	private static function open_page( array $opts = array() ): void {
		Page::open( self::PAGE, array( 'class' => 'rooster-lms-live' ) + $opts );
	}

	private static function add_button(): string {
		return Ui::button(
			__( 'Add live session', 'rooster-lms' ),
			'primary',
			array(
				'href' => self::new_url(),
				'size' => 'sm',
			)
		);
	}

	public static function enqueue(): void {
		wp_enqueue_script( self::SCRIPT, plugins_url( 'assets/admin/live.js', ROOSTER_LMS_FILE ), array(), ROOSTER_LMS_VERSION, true );
	}

	private function render_list(): void {
		$tabs = array(
			'sessions'    => __( 'Sessions', 'rooster-lms' ),
			'calendar'    => __( 'Calendar', 'rooster-lms' ),
			'invitations' => __( 'Invitations', 'rooster-lms' ),
			'attendance'  => __( 'Attendance', 'rooster-lms' ),
		);
		if ( current_user_can( AdminModule::SETTINGS_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- a Rooster site capability.
			$tabs['settings'] = array(
				'label' => __( 'Settings', 'rooster-lms' ),
				'align' => 'right',
			);
		}
		$tab  = Tabs::current( $tabs, array( 'default' => 'sessions' ) );
		$view = Request::key( 'view' );
		$view = isset( LiveSessionsTable::VIEW_IDS[ $view ] ) ? $view : 'upcoming';
		self::open_page(
			array(
				'aside'   => 'sessions' === $tab ? NameFields::language_bar( AdminModule::page_url( AdminModule::LIVE_SLUG, 'upcoming' === $view ? array() : array( 'view' => $view ) ), 'list' ) : '',
				'actions' => 'invitations' === $tab ? Invitations\InvitationsTab::new_button() : self::add_button(),
			)
		);
		do_action( 'rooster_lms_live_admin_notices', $tab );
		Tabs::strip( self::PAGE, $tabs, $tab, array( 'label' => __( 'Live sessions sections', 'rooster-lms' ) ) );
		if ( 'settings' === $tab ) {
			$this->render_settings();
			return;
		}
		if ( 'invitations' === $tab ) {
			( new Invitations\InvitationsTab() )->render_list();
			return;
		}
		if ( 'attendance' === $tab ) {
			echo wp_kses( \RoosterLMS\Live\Lesson\AttendancePage::list_html( Request::int( 'course' ) ), Kses::admin() );
			return;
		}
		if ( 'calendar' === $tab ) {
			echo wp_kses( LiveCalendarTab::html(), Kses::admin() );
			return;
		}
		Card::open( self::PAGE, 'sessions', array( 'flush' => true ) );
		echo wp_kses( self::views_html( $view ), Kses::admin() );
		try {
			DataTable::display( ( new LiveSessionsTable() )->with_context( array( 'view' => LiveSessionsTable::VIEW_IDS[ $view ] ) ) );
		} catch ( DbError $e ) {
			unset( $e );
			echo wp_kses( Notices::html( ErrorCode::DB->value ), Kses::admin() );
		}
		Card::footer();
		Card::note( __( 'Times are shown in each meeting\'s own time zone, with UTC below. Participants also see their own local time.', 'rooster-lms' ) );
		Card::close();
	}

	private static function views_html( string $view ): string {
		$names = array(
			'upcoming'    => __( 'Upcoming', 'rooster-lms' ),
			'running'     => __( 'Running', 'rooster-lms' ),
			'past'        => __( 'Past', 'rooster-lms' ),
			'unscheduled' => __( 'Unscheduled', 'rooster-lms' ),
			'trash'       => __( 'Trash', 'rooster-lms' ),
		);
		$html  = '';
		foreach ( $names as $key => $label ) {
			$count = 'trash' === $key ? Services::live_session_repo()->trash_count( get_current_user_id() ) : null;
			$html .= '<li class="' . esc_attr( $key ) . '"><a class="rooster-lms-table__view' . ( 0 === $count ? ' is-empty' : '' ) . '" href="' . esc_url( EditLanguage::keep( AdminModule::page_url( AdminModule::LIVE_SLUG, array( 'view' => $key ) ) ) ) . '"' . ( $key === $view ? ' aria-current="page"' : '' ) . '>'
				. esc_html( $label ) . ( null !== $count ? '<span class="rooster-lms-table__view-count">' . esc_html( number_format_i18n( $count ) ) . '</span>' : '' ) . '</a></li>';
		}
		return '<nav class="rooster-lms-table__views rooster-lms-live-views" aria-label="' . esc_attr__( 'Sessions by date', 'rooster-lms' ) . '"><ul class="rooster-lms-table__views-list">' . $html . '</ul></nav>';
	}

	private function render_settings(): void {
		Card::open( self::PAGE, 'defaults' );
		echo wp_kses( self::form_with_id( AdminPost::form( self::SETTINGS, 0, array(), 'rooster-lms-live-settings' ), 'rooster-lms-live-settings-form' ), Kses::admin() );
		$zone = self::zone_select_html(
			'rooster-lms-live-default-zone',
			'timezone',
			LiveSettings::stored_zone(),
			/* translators: %s: time zone name. */
			sprintf( __( 'The site\'s time zone (%s)', 'rooster-lms' ), str_replace( '_', ' ', LiveSettings::site_zone() ) ),
			'rooster-lms-live-default-zone-help'
		);
		Card::rows(
			array(
				Field::row(
					__( 'Join opens', 'rooster-lms' ),
					'<input type="number" id="rooster-lms-live-join-before" name="join_before" min="0" max="1440" step="1" class="small-text" value="' . esc_attr( (string) (int) LiveSettings::join_before() ) . '" aria-describedby="rooster-lms-live-join-before-help" />',
					__( 'The default of new sessions: participants can join this many minutes before each start.', 'rooster-lms' ),
					array(
						'for'  => 'rooster-lms-live-join-before',
						'unit' => __( 'minutes before the start', 'rooster-lms' ),
					)
				),
				Field::row(
					__( 'Default time zone', 'rooster-lms' ),
					$zone . self::offset_warning_html(),
					__( 'New sessions start in this zone; each session can have its own. Times are kept in the meeting\'s zone, whatever the site\'s or the server\'s zone.', 'rooster-lms' ),
					array( 'for' => 'rooster-lms-live-default-zone' )
				),
			)
		);
		echo '</form>';
		Card::footer();
		echo wp_kses( self::save_button( 'rooster-lms-live-settings-form' ), Kses::admin() );
		Card::close();
		Card::open( self::PAGE, 'meeting_links' );
		echo wp_kses( self::form_with_id( AdminPost::form( self::LINK_SETTINGS, 0, array(), 'rooster-lms-live-link-settings' ), 'rooster-lms-live-link-settings-form' ), Kses::admin() );
		Card::rows(
			array(
				Field::row(
					__( 'Ended courses', 'rooster-lms' ),
					Ui::check( '<input type="checkbox" name="hide_ended_links" value="1"' . checked( LiveSettings::hide_ended_links(), true, false ) . ' aria-describedby="rooster-lms-live-hide-links-help" />', esc_html__( 'Hide the meeting links typed into their text once their live sessions have ended', 'rooster-lms' ) ),
					__( 'Zoom, Google Meet, Microsoft Teams, Webex and Jitsi links and eRoom meetings in the text of a course and its lessons each become "The meeting link is no longer available." Recordings stay. Each course can choose otherwise, or hide them at once (Settings › Live in the course builder). Live sessions hide their own links once they end, whatever this says.', 'rooster-lms' ),
					array(
						'id'      => 'rooster-lms-live-hide-links-row',
						'help_id' => 'rooster-lms-live-hide-links-help',
						'layout'  => 'check',
					)
				),
			)
		);
		echo '</form>';
		Card::footer();
		echo wp_kses( self::save_button( 'rooster-lms-live-link-settings-form' ), Kses::admin() );
		Card::close();
		echo wp_kses( Invitations\InvitationsTab::defaults_card_html(), Kses::admin() );
		do_action( 'rooster_lms_live_settings_panel', AdminModule::page_url( AdminModule::LIVE_SLUG, array( 'tab' => 'settings' ) ) );
	}

	private function render_session_cards( $session, array $values ): void {
		Card::open( self::PAGE, 'details', array( 'pin' => false ) );
		echo '<table class="form-table" role="presentation"><tbody>';
		$this->render_title_rows( $session, $values );
		$this->render_placement_rows( $session, $values );
		echo '</tbody></table>';
		Card::close();
		Card::open( self::PAGE, 'schedule', array( 'pin' => false ) );
		echo '<table class="form-table" role="presentation"><tbody>';
		$this->render_time_rows( $values );
		echo '</tbody></table>';
		Card::close();
		Card::open( self::PAGE, 'repeats', array( 'pin' => false ) );
		echo '<table class="form-table" role="presentation"><tbody>';
		$this->render_recurrence_rows( $values );
		echo '</tbody></table>';
		Card::close();
		Card::open( self::PAGE, 'access', array( 'pin' => false ) );
		echo '<table class="form-table" role="presentation"><tbody>';
		$this->render_access_rows( $session, $values );
		echo '</tbody></table>';
		Card::close();
		Card::open( self::PAGE, 'certificate', array( 'pin' => false ) );
		$this->render_certificate_card( $session, $values );
		Card::close();
		Card::open( self::PAGE, 'provider', array( 'pin' => false ) );
		echo '<table class="form-table" role="presentation"><tbody>';
		$this->render_provider_row( $session, $values );
		echo '</tbody></table>';
		$this->render_provider_panels( $session, $values );
		Card::footer();
		echo wp_kses( Ui::button( null === $session ? __( 'Create session', 'rooster-lms' ) : __( 'Save session', 'rooster-lms' ), 'primary', array( 'type' => 'submit' ) ), Kses::admin() );
		Card::close();
	}

	private static function band_open(): void {
		if ( function_exists( 'rooster_admin_band_open' ) && Ui::chrome() ) {
			rooster_admin_band_open();
		}
	}

	private static function band_close(): void {
		if ( function_exists( 'rooster_admin_band_close' ) && Ui::chrome() ) {
			rooster_admin_band_close();
		}
	}

	public static function form_with_id( string $form, string $id ): string {
		return (string) preg_replace( '/^<form\b/', '<form id="' . esc_attr( $id ) . '"', $form, 1 );
	}

	public static function save_button( string $form ): string {
		return Ui::button(
			__( 'Save settings', 'rooster-lms' ),
			'primary',
			array(
				'type' => 'submit',
				'form' => $form,
			)
		);
	}

	public static function zone_select( string $id, string $name, string $current, string $empty_label = '', string $describedby = '' ): void {
		echo wp_kses( self::zone_select_html( $id, $name, $current, $empty_label, $describedby ), Kses::admin() );
	}

	public static function zone_select_html( string $id, string $name, string $current, string $empty_label = '', string $describedby = '' ): string {
		$zones = \DateTimeZone::listIdentifiers();
		if ( '' !== $current && ! in_array( $current, $zones, true ) && Schedule::is_zone( $current ) ) {
			array_unshift( $zones, $current );
		}
		$html = '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" class="rooster-lms-live-zone" data-placeholder="' . esc_attr__( 'Search time zones…', 'rooster-lms' ) . '"' . ( '' !== $describedby ? ' aria-describedby="' . esc_attr( $describedby ) . '"' : '' ) . '>';
		if ( '' !== $empty_label ) {
			$html .= '<option value=""' . selected( '', $current, false ) . '>' . esc_html( $empty_label ) . '</option>';
		}
		foreach ( $zones as $zone ) {
			$html .= '<option value="' . esc_attr( $zone ) . '"' . selected( $zone, $current, false ) . '>' . esc_html( str_replace( '_', ' ', $zone ) ) . '</option>';
		}
		return $html . '</select>';
	}

	public static function offset_warning(): void {
		echo wp_kses( self::offset_warning_html(), Kses::admin() );
	}

	public static function offset_warning_html(): string {
		$text = LiveSettings::offset_warning();
		if ( '' === $text ) {
			return '';
		}
		return \RoosterLMS\UI\Ui::kit_markup() ? \RoosterLMS\UI\Ui::notice( $text, 'warning' ) : '<p class="rooster-lms-live-offset-warning notice notice-warning inline">' . esc_html( $text ) . '</p>';
	}

	private function render_edit( int $session_id ): void {
		$session = $session_id > 0 ? Services::live_session_repo()->get( $session_id ) : null;
		$back    = AdminModule::page_url( AdminModule::LIVE_SLUG );
		if ( $session_id > 0 && ( null === $session || SessionState::TRASHED === $session->state || ! Services::live_visibility()->can_edit( $session, get_current_user_id() ) ) ) {
			self::open_page(
				array(
					'record' => __( 'Live session not found', 'rooster-lms' ),
					'pin'    => false,
				)
			);
			Card::open( self::PAGE, 'not_found', array( 'pin' => false ) );
			Card::empty_state(
				__( 'Live session not found.', 'rooster-lms' ),
				__( 'It may be in the trash or deleted, or it is not one you may edit. Open it again from the list.', 'rooster-lms' ),
				Ui::button(
					__( 'Back to live sessions', 'rooster-lms' ),
					'outline',
					array(
						'href' => $back,
						'size' => 'sm',
					)
				)
			);
			Card::close();
			return;
		}
		$values           = self::values( $session );
		$kept             = get_transient( self::form_key() );
		self::$kept_input = array();
		if ( is_array( $kept ) && (int) ( $kept['session'] ?? -1 ) === $session_id ) {
			$values           = array_merge( $values, is_array( $kept['live'] ?? null ) ? $kept['live'] : array() );
			self::$kept_input = is_array( $kept['provider_input'] ?? null ) ? array_map( 'strval', $kept['provider_input'] ) : array();
			delete_transient( self::form_key() );
		}
		$own       = null !== $session && Placement::LESSON !== $session->placement;
		$cancelled = null !== $session && SessionState::CANCELLED === $session->state;
		$return    = Request::int( 'return_post' );
		if ( null === $session ) {
			$here = self::new_url(
				array_filter(
					array(
						'placement'   => Request::key( 'placement' ),
						'course'      => Request::int( 'course' ),
						'unit'        => Request::int( 'unit' ),
						'return_post' => $return,
					)
				)
			);
			self::open_page(
				array(
					'entry' => 'new_live_session',
					'pin'   => false,
					'aside' => NameFields::language_bar( $here ),
				)
			);
		} else {
			self::open_page(
				array(
					'record' => $own ? NameFields::value( TextObject::LIVE_SESSION, $session->id, (string) $values['title'] ) : Services::live_session_repo()->title( $session, Switcher::current() ),
					'meta'   => $cancelled ? Ui::badge( __( 'Cancelled', 'rooster-lms' ), 'destructive' ) : '',
					'aside'  => $own ? NameFields::language_bar( self::edit_url( $session->id ) ) : '',
				)
			);
			echo wp_kses( self::warnings_html( $session ), Kses::admin() );
			echo wp_kses( self::sync_error_html( $session ), Kses::admin() );
			if ( \RoosterLMS\Live\SessionService::eroom_owned( $session ) ) {
				echo wp_kses( Notices::message_html( 'info', __( 'This meeting belongs to eRoom: change its date, time, repeats and passcode in eRoom; Rooster follows. Here you can change its title, placement and who may join.', 'rooster-lms' ) ), Kses::admin() );
			}
			self::band_open();
			$this->render_session_tools( $session );
		}
		if ( $cancelled ) {
			$ask = Ui::confirm( __( 'Reactivate this live session? Participants see it again and its provider creates a new meeting.', 'rooster-lms' ), __( 'Reactivate session', 'rooster-lms' ), false );
			Card::open( self::PAGE, 'reactivate', array( 'pin' => false ) );
			echo wp_kses( self::form_with_id( AdminPost::form( self::REACTIVATE, $session->id, array(), 'rooster-lms-inline-form' ), 'rooster-lms-live-reactivate-form' ) . '</form>' . $ask['dialog'], Kses::admin() );
			Card::footer();
			echo wp_kses(
				Ui::button(
					__( 'Reactivate session', 'rooster-lms' ),
					'primary',
					array(
						'type' => 'submit',
						'form' => 'rooster-lms-live-reactivate-form',
					) + $ask['attrs']
				),
				Kses::admin()
			);
			Card::close();
			$this->render_delete( $session );
			return;
		}
		self::band_close();
		$form     = 'rooster-lms-live-form';
		$detached = Page::on_board() && function_exists( 'rooster_admin_band_open' );
		echo wp_kses( FormTie::with_id( AdminPost::form( self::SAVE, $session_id, $return > 0 ? array( 'return_post' => $return ) : array(), $form ) . NameFields::hidden(), $form, $detached ), Kses::admin() );
		unset( $own );
		$cards = function () use ( $session, $values ): void {
			$this->render_session_cards( $session, $values );
		};
		if ( $detached ) {
			echo '</form>';
			self::band_open();
			echo wp_kses( FormTie::tie( Output::capture( $cards ), $form ), Kses::admin() );
			self::band_close();
		} else {
			$cards();
			echo '</form>';
		}
		if ( null !== $session ) {
			self::band_open();
			$this->render_material_qr( $session );
			echo wp_kses( Invitations\InvitationsTab::session_card_html( $session ), Kses::admin() );
			$this->render_delete( $session );
		}
	}

	private function render_material_qr( Session $session ): void {
		$kind = $session->unit_id > 0 ? \RoosterLMS\Live\MaterialQr\MaterialQrKind::UNIT : \RoosterLMS\Live\MaterialQr\MaterialQrKind::SESSION;
		$parts = \RoosterLMS\Live\MaterialQr\MaterialQrCard::parts( $kind, $session->unit_id > 0 ? $session->unit_id : $session->id, get_current_user_id(), self::edit_url( $session->id ) );
		if ( '' === $parts['body'] ) {
			return;
		}
		Card::open( self::PAGE, 'material_qr', array( 'pin' => false ) );
		echo wp_kses( $parts['body'], Kses::admin() );
		Card::footer();
		echo wp_kses( $parts['footer'], Kses::admin() );
		Card::close();
	}

	private function render_session_tools( Session $session ): void {
		if ( ! $session->is_active() ) {
			return;
		}
		$user   = get_current_user_id();
		$join   = Services::live_sessions()->join_url( $session, $user );
		$next   = Services::live_session_repo()->next_occurrences( array( $session->id ), new \DateTimeImmutable( '@' . \RoosterLMS\Core\Clock::timestamp() ) )[ $session->id ] ?? null;
		$failed = $session->option( \RoosterLMS\Live\SessionService::SYNC_FAILED, array() );
		$actions = '';
		if ( self::may_have_host_link( $session ) ) {
			$actions .= Ui::button(
				__( 'Start as host', 'rooster-lms' ),
				'primary',
				array(
					'href'   => RowActions::url( self::HOST, $session->id ),
					'target' => '_blank',
					'rel'    => 'noopener',
				)
			);
		}
		if ( '' !== $join ) {
			$actions .= Ui::button(
				__( 'Copy join link', 'rooster-lms' ),
				'secondary',
				array(
					'class'               => 'rooster-lms-live-copy',
					'data-rl-live-copy'   => $join,
					'data-rl-live-copied' => __( 'Copied', 'rooster-lms' ),
					'title'               => __( 'Copies the meeting\'s join link (never the host link), to share with participants.', 'rooster-lms' ),
				)
			);
		}
		if ( $session->is_scheduled() ) {
			$actions .= Ui::button( __( 'Add to calendar', 'rooster-lms' ), 'secondary', array( 'href' => Presenter::ics_url( $session ) ) );
		}
		if ( null !== $next && '' !== $session->rrule ) {
			$ask      = Ui::confirm( __( 'Cancel this date only? The other dates of the series stay, and the learners are told.', 'rooster-lms' ), __( 'Cancel this date', 'rooster-lms' ), true );
			$actions .= Ui::button(
				__( 'Cancel this date', 'rooster-lms' ),
				'dim',
				array(
					'href'  => RowActions::url( self::CANCEL_OCCURRENCE, $next->id ),
					'class' => 'rooster-lms-button--destructive',
				) + $ask['attrs']
			) . $ask['dialog'];
		}
		$rows = array(
			Field::row( null !== $next ? __( 'Next date', 'rooster-lms' ) : __( 'Date', 'rooster-lms' ), '<div class="rooster-lms-live-tools__when">' . self::when_html( $session, $next ) . '</div>' ),
		);
		if ( '' !== $actions ) {
			$rows[] = Field::row( __( 'Links', 'rooster-lms' ), '<div class="rooster-lms-live-actions rooster-lms-live-tools__actions">' . $actions . '</div>' );
		}
		Card::open( self::PAGE, 'tools', array( 'pin' => false ) );
		if ( is_array( $failed ) && array() !== $failed ) {
			echo wp_kses( Notices::message_html( 'warning', __( 'The meeting provider did not take every change of single dates (a cancelled or moved date). Check the meeting on the provider\'s side.', 'rooster-lms' ) ), Kses::admin() );
		}
		Card::rows( $rows );
		Card::close();
	}

	public static function may_have_host_link( Session $session ): bool {
		return '' !== $session->host_url_sealed
			|| ( ProviderKey::ZOOM === $session->provider && '' !== $session->provider_ref )
			|| ( ProviderKey::EROOM === $session->provider && $session->eroom_post_id > 0 );
	}

	public static function warnings_html( Session $session ): string {
		if ( empty( $session->option( 'remote_cleanup_failed' ) ) ) {
			return '';
		}
		$ref = $session->option( 'remote_cleanup_ref' );
		$ref = is_scalar( $ref ) ? (string) $ref : '';
		return Notices::message_html(
			'warning',
			'' !== $ref
				/* translators: %s: Zoom meeting ID. */
				? sprintf( __( 'Rooster could not remove the earlier meeting from Zoom (meeting ID %s). Delete it in Zoom.', 'rooster-lms' ), $ref )
				: __( 'Rooster could not remove the earlier meeting from its provider. Delete it there.', 'rooster-lms' )
		);
	}

	public static function sync_error_html( Session $session ): string {
		$error = \RoosterLMS\Live\SyncStatus::of( $session );
		if ( null === $error || ! $session->is_active() || ProviderKey::EROOM === $session->provider ) {
			return '';
		}
		return '<div class="notice notice-warning inline rooster-lms-notice rooster-lms-live-sync-error" data-rl-sync-error="' . esc_attr( (string) ( $error['reason'] ?? '' ) ) . '"><p>'
			. esc_html( \RoosterLMS\Live\SyncStatus::text( $error, $session ) ) . '</p>'
			. AdminPost::form( self::RESYNC, $session->id, array(), 'rooster-lms-inline-form' )
			. '<p>' . Ui::button(
				__( 'Resync', 'rooster-lms' ),
				'secondary',
				array(
					'type' => 'submit',
					'size' => 'sm',
				)
			) . ' <span class="description">' . esc_html__( 'Sends Rooster\'s date, time and repeats to the meeting again. Rooster stays the reference: nothing is copied back.', 'rooster-lms' ) . '</span></p></form></div>';
	}

	public function start_host(): void {
		$id      = AdminPost::verify( self::HOST, Visibility::SCREEN_CAP );
		$session = Services::live_session_repo()->get( $id );
		$user    = get_current_user_id();
		if ( null === $session || ! $session->is_active() || ! Services::live_visibility()->can_edit( $session, $user ) ) {
			AdminPost::redirect( AdminModule::page_url( AdminModule::LIVE_SLUG ), ErrorCode::NOT_FOUND->value );
		}
		$url = \RoosterLMS\Live\Providers\LinkProvider::clean_url( Services::live_sessions()->host_url( $session, $user ) );
		if ( '' === $url ) {
			AdminPost::redirect( self::edit_url( $id ), 'live_no_host_link' );
		}
		$host  = (string) wp_parse_url( $url, PHP_URL_HOST );
		$allow = static function ( $hosts ) use ( $host ) {
			return array_merge( is_array( $hosts ) ? $hosts : array(), array( $host ) );
		};
		nocache_headers();
		add_filter( 'allowed_redirect_hosts', $allow );
		try {
			wp_safe_redirect( \RoosterLMS\Admin\View::sign( $url ), 302, 'Rooster LMS' );
		} finally {
			remove_filter( 'allowed_redirect_hosts', $allow );
		}
		exit;
	}

	private function render_delete( Session $session ): void {
		$forms   = '';
		$buttons = '';
		if ( $session->is_active() ) {
			$ask      = Ui::confirm( self::cancel_question(), __( 'Cancel session', 'rooster-lms' ), true );
			$forms   .= self::form_with_id( AdminPost::form( self::CANCEL, $session->id, array( 'return' => 'edit' ), 'rooster-lms-inline-form' ), 'rooster-lms-live-cancel-form' ) . '</form>' . $ask['dialog'];
			$buttons .= Ui::button(
				__( 'Cancel session', 'rooster-lms' ),
				'secondary',
				array(
					'type' => 'submit',
					'form' => 'rooster-lms-live-cancel-form',
				) + $ask['attrs']
			) . ' ';
		}
		$message = self::trash_question( $session );
		$ask     = '' !== $message ? Ui::confirm( $message, __( 'Move to trash', 'rooster-lms' ), true ) : null;
		$forms  .= self::form_with_id( AdminPost::form( self::TRASH, $session->id, array(), 'rooster-lms-inline-form' ), 'rooster-lms-live-trash-form' ) . '</form>' . ( null !== $ask ? $ask['dialog'] : '' );
		$buttons .= Ui::button(
			__( 'Move to trash', 'rooster-lms' ),
			null !== $ask ? 'dim' : 'secondary',
			array(
				'type'  => 'submit',
				'form'  => 'rooster-lms-live-trash-form',
				'class' => null !== $ask ? 'rooster-lms-button--destructive' : '',
			) + ( null !== $ask ? $ask['attrs'] : array() )
		);
		Card::open( self::PAGE, 'delete', array( 'pin' => false ) );
		echo wp_kses( $forms, Kses::admin() );
		Card::footer();
		echo wp_kses( '<div class="rooster-lms-live-actions">' . $buttons . '</div>', Kses::admin() );
		Card::close();
	}

	public static function cancel_question(): string {
		return __( 'Cancel this live session? Participants see it as cancelled and its meeting is removed. This cannot be undone.', 'rooster-lms' );
	}

	public static function trash_question( Session $session ): string {
		if ( Placement::LESSON === $session->placement ) {
			return __( 'Move this live session to the trash? Its lesson leaves the course and goes to the bin.', 'rooster-lms' );
		}
		return $session->is_active() ? __( 'Move this live session to the trash? Its meeting is removed; if you restore it, it gets a new one.', 'rooster-lms' ) : '';
	}

	public static function trash_question_many(): string {
		return __( 'Move the selected live sessions to the trash? Their meetings are removed; a lesson session\'s lesson goes to the bin.', 'rooster-lms' );
	}

	private function render_title_rows( ?Session $session, array $values ): void {
		$lesson  = null !== $session && Placement::LESSON === $session->placement;
		$default = Names::default_language();
		$own = ! $lesson && ! NameFields::edits_stored();
		if ( $own ) {
			$value = isset( $values['title_translation'] ) && is_scalar( $values['title_translation'] ) ? (string) $values['title_translation'] : NameFields::value( TextObject::LIVE_SESSION, null === $session ? 0 : $session->id, (string) $values['title'] );
		} else {
			$value = (string) $values['title'];
		}
		printf(
			'<tr><th scope="row"><label for="rooster-lms-live-title">%1$s</label></th><td><input type="text" id="rooster-lms-live-title" name="%4$s" class="regular-text" maxlength="190"%6$s value="%2$s" lang="%5$s" dir="auto" />%3$s</td></tr>',
			esc_html__( 'Title', 'rooster-lms' ),
			esc_attr( $value ),
			$lesson ? '<p class="description">' . esc_html__( 'The title of its lesson: translate it with the lesson.', 'rooster-lms' ) . '</p>' : '',
			esc_attr( $lesson ? 'live[title]' : ( $own ? 'live[title_translation]' : 'live[titles][' . $default . ']' ) ),
			esc_attr( $own ? NameFields::language() : $default ),
			$own && null !== $session ? '' : ' required'
		);
	}

	private function render_placement_rows( ?Session $session, array $values ): void {
		$links = null === $session ? '' : self::placement_links_html( $session );
		if ( null !== $session && Placement::LESSON === $session->placement ) {
			$course = Services::posts()->titles( ObjectType::COURSE, array( $session->course_id ), Switcher::current() )[ $session->course_id ]['title'] ?? '';
			printf(
				'<tr><th scope="row">%1$s</th><td>%2$s<input type="hidden" name="live[placement]" value="lesson" />%3$s</td></tr>',
				esc_html__( 'Placement', 'rooster-lms' ),
				/* translators: %s: course title. */
				esc_html( sprintf( __( 'A lesson of its own in "%s"', 'rooster-lms' ), $course ) ),
				wp_kses( $links, Kses::admin() )
			);
			return;
		}
		$user       = get_current_user_id();
		$only       = Request::int( 'course' );
		$courses    = self::editable_courses( $only );
		$offered    = array();
		$visibility = Services::live_visibility();
		if ( $visibility->can_edit_standalone( $user ) || ( null !== $session && Placement::STANDALONE === $session->placement ) ) {
			$offered['standalone'] = __( 'Standalone (a site-wide event)', 'rooster-lms' );
		}
		if ( array() !== $courses ) {
			$offered['activity'] = __( 'An activity of a lesson (shown on the lesson)', 'rooster-lms' );
			if ( null === $session ) {
				$offered['lesson'] = __( 'A lesson of its own in a course', 'rooster-lms' );
			}
		}
		echo '<tr><th scope="row"><label for="rooster-lms-live-placement">' . esc_html__( 'Placement', 'rooster-lms' ) . '</label></th><td>';
		echo '<select id="rooster-lms-live-placement" name="live[placement]" data-rl-live-placement data-rl-native>';
		foreach ( $offered as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $key, (string) $values['placement'], false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'Course sessions are for the learners who can open the course\'s lessons; standalone ones for every logged-in user, or the organisations chosen below.', 'rooster-lms' ) . '</p>';
		echo wp_kses( $links, Kses::admin() ) . '</td></tr>';
		if ( array() === $courses ) {
			return;
		}
		$current = isset( $offered[ (string) $values['placement'] ] ) ? (string) $values['placement'] : (string) array_key_first( $offered );
		$lessons = self::lessons_of( array_keys( $courses ) );
		echo '<tr data-rl-live-for="activity"' . esc_attr( self::hidden_unless( 'activity', $current ) ) . '><th scope="row"><label for="rooster-lms-live-target">' . esc_html__( 'Lesson', 'rooster-lms' ) . '</label></th><td>';
		echo '<select id="rooster-lms-live-target" name="live[target]" data-placeholder="' . esc_attr__( 'Search lessons…', 'rooster-lms' ) . '">';
		echo '<option value="">' . esc_html__( 'Choose a lesson…', 'rooster-lms' ) . '</option>';
		foreach ( $courses as $course_id => $course_title ) {
			if ( empty( $lessons[ $course_id ] ) ) {
				continue;
			}
			echo '<optgroup label="' . esc_attr( $course_title ) . '">';
			foreach ( $lessons[ $course_id ] as $unit_id => $lesson_title ) {
				$value = $course_id . ':' . $unit_id;
				echo '<option value="' . esc_attr( $value ) . '"' . selected( $value, (string) $values['target'], false ) . '>' . esc_html( $lesson_title ) . '</option>';
			}
			echo '</optgroup>';
		}
		echo '</select></td></tr>';
		if ( null !== $session ) {
			return;
		}
		$sections = Services::curriculum_repo()->sections_of_courses( array_keys( $courses ) );
		echo '<tr data-rl-live-for="lesson"' . esc_attr( self::hidden_unless( 'lesson', $current ) ) . '><th scope="row"><label for="rooster-lms-live-course">' . esc_html__( 'Course', 'rooster-lms' ) . '</label></th><td>';
		echo '<select id="rooster-lms-live-course" name="live[course_id]">';
		foreach ( $courses as $course_id => $course_title ) {
			echo '<option value="' . esc_attr( (string) $course_id ) . '"' . selected( $course_id, (int) $values['course_id'], false ) . '>' . esc_html( $course_title ) . '</option>';
		}
		echo '</select> <label for="rooster-lms-live-section">' . esc_html__( 'Section', 'rooster-lms' ) . '</label> ';
		echo '<select id="rooster-lms-live-section" name="live[section]" data-rooster-lms-sections-for="rooster-lms-live-course">';
		echo '<option value="last"' . selected( 'last', (string) $values['section'], false ) . '>' . esc_html__( 'The course\'s last section', 'rooster-lms' ) . '</option>';
		echo '<option value="0"' . selected( '0', (string) $values['section'], false ) . '>' . esc_html__( 'No section', 'rooster-lms' ) . '</option>';
		foreach ( $courses as $course_id => $course_title ) {
			if ( empty( $sections[ $course_id ] ) ) {
				continue;
			}
			echo '<optgroup label="' . esc_attr( $course_title ) . '" data-course="' . esc_attr( (string) $course_id ) . '">';
			foreach ( $sections[ $course_id ] as $section ) {
				echo '<option value="' . esc_attr( (string) $section->id ) . '"' . selected( (string) $section->id, (string) $values['section'], false ) . '>' . esc_html( $section->title ) . '</option>';
			}
			echo '</optgroup>';
		}
		echo '</select><p class="description">' . esc_html__( 'Added at the end of the section, as an optional lesson (it does not count towards completion). Reorder it in the course\'s curriculum.', 'rooster-lms' ) . '</p></td></tr>';
	}

	public static function placement_links_html( Session $session ): string {
		if ( ! $session->placement->in_course() ) {
			return '';
		}
		$lang    = Switcher::current();
		$course  = Services::posts()->titles( ObjectType::COURSE, array( $session->course_id ), $lang )[ $session->course_id ]['post_id'] ?? 0;
		$lesson  = $session->unit_id > 0 ? ( Services::posts()->titles( ObjectType::UNIT, array( $session->unit_id ), $lang )[ $session->unit_id ]['post_id'] ?? 0 ) : 0;
		$links   = array();
		$targets = array(
			array( $course, self::COURSE_ANCHOR, __( 'Open the course', 'rooster-lms' ) ),
			array( $lesson, Connections\LessonLiveBox::ID, __( 'Open the lesson', 'rooster-lms' ) ),
		);
		foreach ( $targets as list( $post_id, $anchor, $label ) ) {
			$url = self::post_link( (int) $post_id, $anchor );
			if ( '' !== $url ) {
				$links[] = Ui::button(
					$label,
					'outline',
					array(
						'href' => $url,
						'size' => 'sm',
					)
				);
			}
		}
		return array() === $links ? '' : '<p class="rooster-lms-live-placement-links">' . implode( ' ', $links ) . '</p>';
	}

	private static function post_link( int $post_id, string $anchor ): string {
		if ( $post_id <= 0 ) {
			return '';
		}
		if ( current_user_can( 'edit_post', $post_id ) ) {
			$edit = (string) get_edit_post_link( $post_id, 'raw' );
			if ( '' !== $edit ) {
				return $edit . '#' . $anchor;
			}
		}
		return 'publish' === get_post_status( $post_id ) ? (string) get_permalink( $post_id ) : '';
	}

	private function render_time_rows( array $values ): void {
		printf(
			'<tr><th scope="row"><label for="rooster-lms-live-date">%1$s</label></th><td><input type="date" id="rooster-lms-live-date" name="live[date]" value="%2$s" /> <label for="rooster-lms-live-time" class="screen-reader-text">%3$s</label><input type="time" id="rooster-lms-live-time" name="live[time]" value="%4$s" /><p class="description">%5$s</p></td></tr>',
			esc_html__( 'Date and time', 'rooster-lms' ),
			esc_attr( (string) $values['date'] ),
			esc_html__( 'Time', 'rooster-lms' ),
			esc_attr( (string) $values['time'] ),
			esc_html__( 'In the meeting\'s time zone below. Leave the date empty for a session without a date yet.', 'rooster-lms' )
		);
		echo '<tr><th scope="row"><label for="rooster-lms-live-zone">' . esc_html__( 'Time zone', 'rooster-lms' ) . '</label></th><td>';
		self::zone_select( 'rooster-lms-live-zone', 'live[timezone]', (string) $values['timezone'] );
		echo '<p class="description">' . esc_html__( 'The meeting keeps this zone\'s wall time, also across daylight saving changes.', 'rooster-lms' ) . '</p>';
		self::offset_warning();
		echo '</td></tr>';
		printf(
			'<tr><th scope="row"><label for="rooster-lms-live-duration">%1$s</label></th><td><input type="number" id="rooster-lms-live-duration" name="live[duration]" min="1" max="1440" step="1" class="small-text" value="%2$d" /> %3$s</td></tr>',
			esc_html__( 'Duration', 'rooster-lms' ),
			(int) $values['duration'],
			esc_html__( 'minutes', 'rooster-lms' )
		);
	}

	private static function hidden_unless( string $words, string $value ): string {
		return in_array( $value, explode( ' ', $words ), true ) ? '' : ' hidden';
	}

	private function render_recurrence_rows( array $values ): void {
		$freqs = array(
			'none'    => __( 'Does not repeat', 'rooster-lms' ),
			'daily'   => __( 'Daily', 'rooster-lms' ),
			'weekly'  => __( 'Weekly', 'rooster-lms' ),
			'monthly' => __( 'Monthly', 'rooster-lms' ),
		);
		$freq = isset( $freqs[ (string) $values['freq'] ] ) ? (string) $values['freq'] : 'none';
		echo '<tr><th scope="row"><label for="rooster-lms-live-freq">' . esc_html__( 'Repeats', 'rooster-lms' ) . '</label></th><td>';
		echo '<select id="rooster-lms-live-freq" name="live[freq]" data-rl-live-freq data-rl-native>';
		foreach ( $freqs as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $key, (string) $values['freq'], false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select> <span data-rl-live-repeat="daily weekly monthly"' . esc_attr( self::hidden_unless( 'daily weekly monthly', $freq ) ) . '><label for="rooster-lms-live-interval">' . esc_html__( 'every', 'rooster-lms' ) . '</label> ';
		printf( '<input type="number" id="rooster-lms-live-interval" name="live[interval]" min="1" max="90" step="1" class="small-text" value="%d" />', (int) $values['interval'] );
		echo ' <span data-rl-live-repeat="daily"' . esc_attr( self::hidden_unless( 'daily', $freq ) ) . '>' . esc_html__( 'day(s)', 'rooster-lms' ) . '</span><span data-rl-live-repeat="weekly"' . esc_attr( self::hidden_unless( 'weekly', $freq ) ) . '>' . esc_html__( 'week(s)', 'rooster-lms' ) . '</span><span data-rl-live-repeat="monthly"' . esc_attr( self::hidden_unless( 'monthly', $freq ) ) . '>' . esc_html__( 'month(s)', 'rooster-lms' ) . '</span></span>';
		echo '<p class="description">' . esc_html__( 'Up to every 90 days, 12 weeks or 3 months (the limits Zoom shares).', 'rooster-lms' ) . '</p></td></tr>';

		echo '<tr data-rl-live-repeat="weekly"' . esc_attr( self::hidden_unless( 'weekly', $freq ) ) . '><th scope="row">' . esc_html__( 'On', 'rooster-lms' ) . '</th><td><fieldset class="rooster-lms-live-weekdays"><legend class="screen-reader-text">' . esc_html__( 'Weekdays', 'rooster-lms' ) . '</legend>';
		global $wp_locale;
		$order = array(
			'MO' => 1,
			'TU' => 2,
			'WE' => 3,
			'TH' => 4,
			'FR' => 5,
			'SA' => 6,
			'SU' => 0,
		);
		foreach ( $order as $code => $index ) {
			$name  = Recurrence::weekday( $code );
			$short = $wp_locale instanceof \WP_Locale ? $wp_locale->get_weekday_abbrev( $wp_locale->get_weekday( $index ) ) : $code;
			$sw  = \RoosterLMS\UI\Ui::kit_toggle( 'live[weekdays][]', in_array( $code, (array) $values['weekdays'], true ), array( 'id' => 'rooster-lms-live-weekday-' . $code, 'value' => $code, 'hidden' => false, 'label' => $short, 'aria-label' => $name, 'tip' => $name ) );
			$kit = null !== $sw ? $sw . ' ' : null;
			if ( null !== $kit ) {
				echo wp_kses( $kit, \RoosterLMS\UI\Kses::admin() );
			} else {
				printf(
					'<label class="rooster-lms-toggle" data-rl-tip="%1$s"><input class="rooster-lms-toggle__input" type="checkbox" role="switch" name="live[weekdays][]" value="%2$s"%3$s aria-label="%1$s" /> <span class="rooster-lms-toggle__label" aria-hidden="true">%4$s</span></label> ',
					esc_attr( $name ),
					esc_attr( $code ),
					checked( in_array( $code, (array) $values['weekdays'], true ), true, false ),
					esc_html( $short )
				);
			}
		}
		echo '<p class="description">' . esc_html__( 'None chosen: the start date\'s weekday.', 'rooster-lms' ) . '</p></fieldset></td></tr>';

		echo '<tr data-rl-live-repeat="monthly"' . esc_attr( self::hidden_unless( 'monthly', $freq ) ) . '><th scope="row">' . esc_html__( 'On', 'rooster-lms' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'Monthly on', 'rooster-lms' ) . '</legend>';
		printf(
			'<label><input type="radio" name="live[monthly]" value="day"%1$s /> %2$s</label> <input type="number" name="live[month_day]" min="1" max="31" step="1" class="small-text" value="%3$s" aria-label="%4$s" /><br />',
			checked( 'nth' !== $values['monthly'], true, false ),
			esc_html__( 'day', 'rooster-lms' ),
			esc_attr( (string) $values['month_day'] ),
			esc_attr__( 'Day of the month', 'rooster-lms' )
		);
		printf( '<label><input type="radio" name="live[monthly]" value="nth"%1$s /> %2$s</label> ', checked( 'nth' === $values['monthly'], true, false ), esc_html__( 'the', 'rooster-lms' ) );
		echo '<select name="live[month_week]" aria-label="' . esc_attr__( 'Which week', 'rooster-lms' ) . '" data-rl-native>';
		foreach ( array( 1, 2, 3, 4, -1 ) as $n ) {
			echo '<option value="' . esc_attr( (string) $n ) . '"' . selected( $n, (int) $values['month_week'], false ) . '>' . esc_html( Recurrence::nth( $n ) ) . '</option>';
		}
		echo '</select> <select name="live[month_weekday]" aria-label="' . esc_attr__( 'Weekday', 'rooster-lms' ) . '" data-rl-native>';
		foreach ( Rrule::WEEKDAYS as $code ) {
			echo '<option value="' . esc_attr( $code ) . '"' . selected( $code, (string) $values['month_weekday'], false ) . '>' . esc_html( Recurrence::weekday( $code ) ) . '</option>';
		}
		echo '</select><p class="description">' . esc_html__( 'Months without that day are skipped.', 'rooster-lms' ) . '</p></fieldset></td></tr>';

		echo '<tr data-rl-live-repeat="daily weekly monthly"' . esc_attr( self::hidden_unless( 'daily weekly monthly', $freq ) ) . '><th scope="row"><label for="rooster-lms-live-end">' . esc_html__( 'Ends', 'rooster-lms' ) . '</label></th><td>';
		$ends = array(
			'never' => __( 'Never (kept 18 months ahead)', 'rooster-lms' ),
			'count' => __( 'After a number of times', 'rooster-lms' ),
			'until' => __( 'On a date', 'rooster-lms' ),
		);
		echo '<select id="rooster-lms-live-end" name="live[end]" data-rl-live-end data-rl-native>';
		foreach ( $ends as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $key, (string) $values['end'], false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select> ';
		$end = isset( $ends[ (string) $values['end'] ] ) ? (string) $values['end'] : 'never';
		printf( '<input type="number" name="live[count]" min="1" max="500" step="1" class="small-text" value="%1$d" aria-label="%2$s" data-rl-live-end-for="count"%3$s /> ', (int) $values['count'], esc_attr__( 'Number of times', 'rooster-lms' ), esc_attr( self::hidden_unless( 'count', $end ) ) );
		printf( '<input type="date" name="live[until]" value="%1$s" aria-label="%2$s" data-rl-live-end-for="until"%3$s />', esc_attr( (string) $values['until'] ), esc_attr__( 'Last date', 'rooster-lms' ), esc_attr( self::hidden_unless( 'until', $end ) ) );
		echo '<p class="description">' . esc_html__( 'Zoom repeats a meeting at most 60 times: with Zoom or eRoom, a series that never ends ends after 60 meetings.', 'rooster-lms' ) . '</p>';
		echo '</td></tr>';
	}

	private function render_access_rows( ?Session $session, array $values ): void {
		printf(
			'<tr><th scope="row"><label for="rooster-lms-live-join-before-edit">%1$s</label></th><td><input type="number" id="rooster-lms-live-join-before-edit" name="live[join_before]" min="0" max="1440" step="1" class="small-text" value="%2$d" /> %3$s</td></tr>',
			esc_html__( 'Join opens', 'rooster-lms' ),
			(int) $values['join_before'],
			esc_html__( 'minutes before each start', 'rooster-lms' )
		);
		printf(
			'<tr><th scope="row"><label for="rooster-lms-live-password">%1$s</label></th><td><input type="text" id="rooster-lms-live-password" name="live[password]" class="regular-text" maxlength="64" autocomplete="off" value="%2$s" /><p class="description">%3$s</p></td></tr>',
			esc_html__( 'Passcode', 'rooster-lms' ),
			esc_attr( (string) $values['password'] ),
			esc_html__( 'Optional. Shown to participants who can join.', 'rooster-lms' )
		);
		if ( ! Services::live_visibility()->can_edit_standalone( get_current_user_id() ) ) {
			return;
		}
		echo '<tr><th scope="row"><label for="rooster-lms-live-orgs">' . esc_html__( 'Organisations', 'rooster-lms' ) . '</label></th><td>';
		echo '<input type="hidden" name="live[orgs_field]" value="1" />';
		echo '<select id="rooster-lms-live-orgs" name="live[org_ids][]" multiple class="rooster-lms-multiselect" data-placeholder="' . esc_attr__( 'Search organisations…', 'rooster-lms' ) . '">';
		$chosen = array_map( 'intval', (array) $values['org_ids'] );
		foreach ( Services::org_repo()->names_page( 0, self::ORG_LIMIT, \RoosterLMS\I18n\Names::display_language() ) as $id => $name ) {
			echo '<option value="' . esc_attr( (string) $id ) . '"' . selected( in_array( (int) $id, $chosen, true ), true, false ) . '>' . esc_html( $name ) . '</option>';
		}
		echo '</select><p class="description">' . esc_html__( 'None: everyone the placement allows. Chosen: only the current members of these organisations (course sessions: those of them who can open the course).', 'rooster-lms' ) . '</p></td></tr>';
		unset( $session );
	}

	private function render_provider_row( ?Session $session, array $values ): void {
		echo '<tr><th scope="row"><label for="rooster-lms-live-provider">' . esc_html__( 'How people join', 'rooster-lms' ) . '</label></th><td>';
		echo '<select id="rooster-lms-live-provider" name="live[provider]" data-rl-live-provider-select data-rl-native>';
		foreach ( self::offered_providers( $session ) as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $key, (string) $values['provider'], false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		$pro = \RoosterLMS\Live\Providers\ProviderAdmin::pro_html();
		if ( '' !== $pro ) {
			echo '<p class="description rooster-lms-live-pro-hint">' . wp_kses( $pro, Kses::admin() ) . '</p>';
		}
		echo '</td></tr>';
	}

	private function render_provider_panels( ?Session $session, array $values ): void {
		self::register_link_fields();
		foreach ( array_keys( self::offered_providers( $session ) ) as $slug ) {
			echo '<div class="rooster-lms-live-provider-panel" data-rl-live-provider="' . esc_attr( $slug ) . '"' . ( $slug === $values['provider'] ? '' : ' hidden' ) . '>';
			do_action( 'rooster_lms_live_provider_fields', $session, $slug );
			echo '</div>';
		}
	}

	public static function register_link_fields(): void {
		if ( false === has_action( 'rooster_lms_live_provider_fields', array( self::class, 'link_fields' ) ) ) {
			add_action( 'rooster_lms_live_provider_fields', array( self::class, 'link_fields' ), 10, 2 );
		}
	}

	public static function link_fields( $session = null, $slug = '' ): void {
		if ( ProviderKey::LINK->slug() !== $slug ) {
			return;
		}
		$join = $session instanceof Session && ProviderKey::LINK === $session->provider ? $session->join_url : '';
		$host = $session instanceof Session && ProviderKey::LINK === $session->provider ? Crypto::open( $session->host_url_sealed ) : '';
		if ( isset( self::$kept_input['join_url'] ) ) {
			$join = self::$kept_input['join_url'];
		}
		echo '<table class="form-table" role="presentation"><tbody>';
		printf(
			'<tr><th scope="row"><label for="rooster-lms-live-join-url">%1$s</label></th><td><input type="url" id="rooster-lms-live-join-url" name="provider_input[join_url]" class="large-text code" maxlength="2000" placeholder="https://" value="%2$s" /><p class="description">%3$s</p></td></tr>',
			esc_html__( 'Meeting link', 'rooster-lms' ),
			esc_attr( $join ),
			esc_html__( 'Paste the meeting\'s link (Google Meet, Microsoft Teams, Zoom, Webex …). Participants reach it through the Join button, only while the session is open.', 'rooster-lms' )
		);
		printf(
			'<tr><th scope="row"><label for="rooster-lms-live-host-url">%1$s</label></th><td><input type="url" id="rooster-lms-live-host-url" name="provider_input[host_url]" class="large-text code" maxlength="2000" placeholder="https://" value="%2$s" autocomplete="off" /><p class="description">%3$s</p></td></tr>',
			esc_html__( 'Host link', 'rooster-lms' ),
			esc_attr( $host ),
			esc_html__( 'Optional. Stored encrypted; shown only to the people who can edit this session.', 'rooster-lms' )
		);
		echo '</tbody></table>';
	}

	public static function offered_providers( ?Session $session ): array {
		$out = array();
		foreach ( Services::live_providers()->available() as $slug => $provider ) {
			$out[ $slug ] = $provider->label();
		}
		if ( null !== $session && ! isset( $out[ $session->provider->slug() ] ) ) {
			$out[ $session->provider->slug() ] = ProviderKey::EROOM === $session->provider && \RoosterLMS\Live\Providers\ERoomProvider::serves_existing()
				/* translators: %s: provider name. */
				? sprintf( __( '%s (existing meetings only)', 'rooster-lms' ), self::provider_label( $session->provider ) )
				/* translators: %s: provider name. */
				: sprintf( __( '%s (not available now)', 'rooster-lms' ), self::provider_label( $session->provider ) );
		}
		return $out;
	}

	private static function values( ?Session $session ): array {
		$values = array(
			'title'         => '',
			'titles'        => array(),
			'placement'     => 'standalone',
			'target'        => '',
			'course_id'     => 0,
			'section'       => 'last',
			'provider'      => ProviderKey::LINK->slug(),
			'date'          => '',
			'time'          => '',
			'timezone'      => LiveSettings::default_zone(),
			'duration'      => 60,
			'freq'          => 'none',
			'interval'      => 1,
			'weekdays'      => array(),
			'monthly'       => 'day',
			'month_day'     => '',
			'month_week'    => 1,
			'month_weekday' => 'MO',
			'end'           => 'never',
			'count'         => 10,
			'until'         => '',
			'join_before'   => LiveSettings::join_before(),
			'password'      => '',
			'org_ids'       => array(),
			'certificate_tpl' => '',
			'certificate_rule' => CertificateRule::EACH_DATE->slug(),
			'certificate_min_pct' => 100,
		);
		if ( null === $session ) {
			$placement = Request::key( 'placement' );
			$course    = Request::int( 'course' );
			$unit      = Request::int( 'unit' );
			if ( in_array( $placement, array( 'standalone', 'activity', 'lesson' ), true ) ) {
				$values['placement'] = $placement;
			} elseif ( ! Services::live_visibility()->can_edit_standalone( get_current_user_id() ) ) {
				$values['placement'] = 'activity';
			}
			$values['course_id'] = $course;
			if ( $course > 0 && $unit > 0 ) {
				$values['target'] = $course . ':' . $unit;
			}
			$date = Request::text( 'date', 10 );
			$time = Request::text( 'time', 5 );
			if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) && false !== \DateTimeImmutable::createFromFormat( '!Y-m-d', $date ) ) {
				$values['date'] = $date;
				if ( 1 === preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $time ) ) {
					$values['time'] = $time;
				}
			}
			return $values;
		}
		$repo = Services::live_session_repo();
		$values['title']     = $repo->title( $session, Placement::LESSON === $session->placement ? Switcher::current() : Names::default_language() );
		$values['titles']    = array();
		$values['placement'] = $session->placement->slug();
		$values['target']    = Placement::ACTIVITY === $session->placement ? $session->course_id . ':' . $session->unit_id : '';
		$values['course_id'] = $session->course_id;
		$values['provider']  = $session->provider->slug();
		$values['timezone']  = $session->timezone;
		$values['duration']  = $session->duration_min;
		if ( null !== $session->starts_local ) {
			$values['date'] = substr( $session->starts_local, 0, 10 );
			$values['time'] = substr( $session->starts_local, 11, 5 );
		}
		$values['join_before'] = $session->join_before_min;
		$values['password']    = $session->password;
		$values['org_ids']     = $repo->org_ids( $session->id );
		$values['certificate_tpl']     = null === $session->certificate_tpl_id ? '' : (string) $session->certificate_tpl_id;
		$values['certificate_rule']    = $session->certificate_rule->slug();
		$values['certificate_min_pct'] = $session->certificate_min_pct;
		try {
			$rule = Rrule::parse( $session->rrule );
		} catch ( RruleError $e ) {
			unset( $e );
			$rule = null;
		}
		if ( null !== $rule ) {
			$values['freq']     = strtolower( $rule->freq );
			$values['interval'] = $rule->interval;
			if ( Rrule::WEEKLY === $rule->freq ) {
				$values['weekdays'] = $rule->weekdays;
			}
			if ( null !== $rule->month_week ) {
				$values['monthly']       = 'nth';
				$values['month_week']    = $rule->month_week;
				$values['month_weekday'] = $rule->weekdays[0] ?? 'MO';
			} elseif ( null !== $rule->month_day ) {
				$values['month_day'] = $rule->month_day;
			}
			if ( null !== $rule->count ) {
				$values['end']   = 'count';
				$values['count'] = $rule->count;
			} elseif ( null !== $rule->until ) {
				$values['end']   = 'until';
				$values['until'] = substr( Schedule::local_of_utc( $rule->until, Schedule::is_zone( $session->timezone ) ? $session->timezone : 'UTC' ), 0, 10 );
			}
		}
		return $values;
	}

	public static function input( array $live, array $provider_input, ?Session $current, bool $orgs_allowed ): array {
		$text  = static fn( string $key, int $max = 190 ): string => isset( $live[ $key ] ) && is_scalar( $live[ $key ] ) ? mb_substr( trim( (string) $live[ $key ] ), 0, $max ) : '';
		$int   = static fn( string $key ): int => isset( $live[ $key ] ) && is_numeric( $live[ $key ] ) ? (int) $live[ $key ] : 0;
		$input = array(
			'provider'        => $text( 'provider', 16 ),
			'timezone'        => $text( 'timezone', 64 ),
			'duration_min'    => $int( 'duration' ),
			'join_before_min' => $int( 'join_before' ),
			'password'        => $text( 'password', 64 ),
			'provider_input'  => $provider_input,
		);
		if ( isset( $live['title'] ) ) {
			$input['title'] = $text( 'title' );
		}
		if ( isset( $live['titles'] ) && is_array( $live['titles'] ) ) {
			$input['titles'] = array();
			foreach ( $live['titles'] as $lang => $value ) {
				$input['titles'][ (string) $lang ] = is_scalar( $value ) ? (string) $value : '';
			}
		}
		$date                  = $text( 'date', 10 );
		$time                  = $text( 'time', 8 );
		$input['starts_local'] = '' === $date ? '' : $date . ' ' . ( '' === $time ? '00:00' : substr( $time, 0, 5 ) );
		$placement             = $text( 'placement', 16 );
		$placement             = '' !== $placement ? $placement : ( null === $current ? Placement::STANDALONE->slug() : $current->placement->slug() );
		if ( null === $current || Placement::LESSON !== $current->placement ) {
			$input['placement'] = $placement;
			if ( 'activity' === $placement ) {
				$parts              = explode( ':', $text( 'target', 41 ) );
				$input['course_id'] = (int) ( $parts[0] ?? 0 );
				$input['unit_id']   = (int) ( $parts[1] ?? 0 );
			} elseif ( 'lesson' === $placement ) {
				$input['course_id']  = $int( 'course_id' );
				$section             = $text( 'section', 20 );
				$input['section_id'] = 'last' === $section ? self::last_section( $input['course_id'] ) : (int) $section;
			}
		}
		$freq = $text( 'freq', 10 );
		if ( in_array( $freq, array( 'daily', 'weekly', 'monthly' ), true ) ) {
			$interval   = max( 1, $int( 'interval' ) );
			$weekdays   = array();
			$month_day  = null;
			$month_week = null;
			if ( 'weekly' === $freq && isset( $live['weekdays'] ) && is_array( $live['weekdays'] ) ) {
				$weekdays = array_values( array_intersect( Rrule::WEEKDAYS, array_map( 'strval', $live['weekdays'] ) ) );
			}
			if ( 'monthly' === $freq ) {
				if ( 'nth' === $text( 'monthly', 8 ) ) {
					$month_week = $int( 'month_week' );
					$weekdays   = array( $text( 'month_weekday', 2 ) );
				} elseif ( '' !== $text( 'month_day', 2 ) ) {
					$month_day = $int( 'month_day' );
				}
			}
			$count = null;
			$until = null;
			$end   = $text( 'end', 8 );
			if ( 'count' === $end ) {
				$count = $int( 'count' );
			} elseif ( 'until' === $end && '' !== $text( 'until', 10 ) ) {
				$zone  = Schedule::is_zone( $input['timezone'] ) ? $input['timezone'] : ( null !== $current ? $current->timezone : LiveSettings::default_zone() );
				$local = $text( 'until', 10 ) . ' 23:59:59';
				if ( ! Schedule::is_local( $local ) ) {
					RruleError::raise( RruleError::UNTIL, 'The end date is not a date.' );
				}
				$until = Schedule::utc_of_local( $local, $zone );
			}
			$input['rrule'] = Rrule::create( strtoupper( $freq ), $interval, $weekdays, $month_day, $month_week, $count, $until )->build();
		} else {
			$input['rrule'] = '';
		}
		if ( $orgs_allowed && ! empty( $live['orgs_field'] ) ) {
			$input['org_ids'] = isset( $live['org_ids'] ) && is_array( $live['org_ids'] ) ? array_map( 'intval', $live['org_ids'] ) : array();
		}
		if ( isset( $live['certificate_rule'] ) ) {
			$input['certificate_tpl']     = $text( 'certificate_tpl', 20 );
			$input['certificate_rule']    = $text( 'certificate_rule', 16 );
			$input['certificate_min_pct'] = $int( 'certificate_min_pct' );
		}
		return $input;
	}

	private static function translated_title( array $live, ?Session $current ): ?array {
		if ( ! isset( $live['title_translation'] ) || ! is_scalar( $live['title_translation'] ) || '' === NameFields::posted_language() ) {
			return null;
		}
		if ( null !== $current && Placement::LESSON === $current->placement ) {
			return null;
		}
		$text = mb_substr( trim( sanitize_text_field( (string) $live['title_translation'] ) ), 0, 190 );
		return array( $text, null === $current ? '' : Services::live_session_repo()->title( $current, Names::default_language() ) );
	}

	public function save(): void {
		$id      = AdminPost::verify( self::SAVE, Visibility::SCREEN_CAP );
		$live    = Request::posted_array( 'live' );
		$pi      = self::posted_raw( 'provider_input' );
		$return  = Request::posted_int( 'return_post' );
		$current = $id > 0 ? Services::live_session_repo()->get( $id ) : null;
		$user    = get_current_user_id();
		$saved   = 0;
		try {
			$translated = self::translated_title( $live, $current );
			if ( null !== $translated && null !== $current ) {
				if ( ! Services::live_visibility()->can_edit( $current, $user ) ) {
					DomainError::raise( ErrorCode::FORBIDDEN );
				}
				NameFields::save( TextObject::LIVE_SESSION, $current->id, $translated[1], $translated[0], static function (): void {} );
				Services::live_session_repo()->forget();
			}
			$input = self::input( $live, $pi, $current, Services::live_visibility()->can_edit_standalone( $user ) );
			if ( null !== $current && \RoosterLMS\Live\SessionService::eroom_owned( $current ) ) {
				$input = array_diff_key( $input, array_flip( array( 'provider', 'timezone', 'starts_local', 'duration_min', 'rrule', 'password', 'provider_input' ) ) );
			}
			if ( null !== $translated ) {
				unset( $input['title'], $input['titles'] );
				if ( null === $current ) {
					$input['titles'] = array( Names::default_language() => $translated[0] );
				}
			}
			if ( $id > 0 ) {
				$saved  = Services::live_sessions()->update( $id, $input, AdminPost::actor() )->id;
				$notice = 'live_session_saved';
			} else {
				$saved  = Services::live_sessions()->create( $input, AdminPost::actor() )->id;
				$notice = 'live_session_created';
				$made   = Services::live_session_repo()->get( $saved );
				if ( null !== $translated && null !== $made && Placement::LESSON !== $made->placement ) {
					NameFields::created( TextObject::LIVE_SESSION, $saved, $translated[0] );
				}
			}
		} catch ( RruleError $e ) {
			unset( $e );
			$notice = 'live_invalid_recurrence';
		} catch ( DomainError $e ) {
			$notice = self::notice_of( $e );
		} catch ( DbError $e ) {
			unset( $e );
			$notice = ErrorCode::DB->value;
		}
		if ( $saved > 0 ) {
			delete_transient( self::form_key() );
			if ( $return > 0 && current_user_can( 'edit_post', $return ) ) {
				AdminPost::redirect( (string) get_edit_post_link( $return, 'raw' ) . '#' . self::return_anchor( $return ), $notice );
			}
			AdminPost::redirect( EditLanguage::back( self::edit_url( $saved ) ), $notice );
		}
		unset( $live['password'] );
		set_transient(
			self::form_key(),
			array(
				'session'        => $id,
				'live'           => $live,
				'provider_input' => isset( $pi['join_url'] ) && is_string( $pi['join_url'] ) ? array( 'join_url' => $pi['join_url'] ) : array(),
			),
			self::FORM_TTL
		);
		$args = $id > 0 ? array(
			'action'  => 'edit',
			'session' => $id,
		) : array( 'action' => 'new' );
		if ( $return > 0 ) {
			$args['return_post'] = $return;
		}
		AdminPost::redirect( AdminModule::page_url( AdminModule::LIVE_SLUG, $args ), $notice );
	}

	private function render_certificate_card( ?Session $session, array $values ): void {
		$run_id = Request::int( 'run' );
		$run    = null !== $session && $run_id > 0 ? Services::runs()->get( $run_id ) : null;
		if ( $run instanceof Run && AttendanceCertificateHandler::KIND . ':' . $session->id === $run->kind ) {
			echo wp_kses( \RoosterLMS\Admin\RunView::html( $run, AdminModule::CERTIFICATES_SLUG ), Kses::admin() );
		}
		$current = (string) $values['certificate_tpl'];
		$choices = array(
			''  => __( 'No certificate', 'rooster-lms' ),
			'0' => __( 'Built-in certificate of attendance', 'rooster-lms' ),
		);
		foreach ( Services::cert_templates()->choices( CertTemplateKind::ATTENDANCE, Names::display_language() ) as $post_id => $title ) {
			$choices[ (string) $post_id ] = $title;
		}
		if ( '' !== $current && '0' !== $current && ! isset( $choices[ $current ] ) ) {
			/* translators: %d: template post ID. */
			$choices[ $current ] = sprintf( __( 'Template #%d (not available)', 'rooster-lms' ), (int) $current );
		}
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="rooster-lms-live-cert-tpl">' . esc_html__( 'Certificate', 'rooster-lms' ) . '</label></th><td>';
		echo '<select id="rooster-lms-live-cert-tpl" name="live[certificate_tpl]" data-rl-native>';
		foreach ( $choices as $value => $label ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( (string) $value, $current, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select><p class="description">' . esc_html__( 'Learners marked Present or Late receive it once the date has ended. Attendance templates are made under Certificate templates → Live events.', 'rooster-lms' );
		if ( current_user_can( 'edit_rooster_certificate_tpls' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- the certificate template type's primitive (Core\Capabilities::POST_CAPABILITY_TYPES).
			echo ' <a href="' . esc_url( CertificateTemplatesPage::url( CertTemplateKind::ATTENDANCE ) ) . '">' . esc_html__( 'Edit the templates', 'rooster-lms' ) . '</a>';
		}
		$tpl_type = get_post_type_object( PostTypes::CERTIFICATE_TPL );
		if ( null !== $tpl_type && current_user_can( (string) $tpl_type->cap->create_posts ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the template type's own create capability.
			echo ' · <a href="' . esc_url( \RoosterLMS\Admin\Tables\CertTemplatesTable::new_url( CertTemplateKind::ATTENDANCE ) ) . '">' . esc_html__( 'New template', 'rooster-lms' ) . '</a>';
		}
		echo '</p></td></tr>';
		$rule = (string) $values['certificate_rule'];
		echo '<tr><th scope="row">' . esc_html__( 'Earned by', 'rooster-lms' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'Earned by', 'rooster-lms' ) . '</legend>';
		foreach ( CertificateRule::cases() as $case ) {
			$id = 'rooster-lms-live-cert-rule-' . $case->slug();
			echo '<p>' . wp_kses( Ui::check( '<input type="radio" id="' . esc_attr( $id ) . '" name="live[certificate_rule]" value="' . esc_attr( $case->slug() ) . '"' . checked( $case->slug(), $rule, false ) . ' />', esc_html( $case->label() ) ), Kses::admin() );
			if ( CertificateRule::SERIES === $case ) {
				printf(
					' <label for="rooster-lms-live-cert-pct" class="screen-reader-text">%1$s</label><input type="number" id="rooster-lms-live-cert-pct" name="live[certificate_min_pct]" min="1" max="100" step="1" class="small-text" value="%2$d" /> %3$s',
					esc_html__( 'Share of the dates', 'rooster-lms' ),
					(int) $values['certificate_min_pct'],
					esc_html__( '% of its dates (a series with an end: a number of times or an end date, or a single date)', 'rooster-lms' )
				);
			}
			echo '</p>';
		}
		echo '</fieldset></td></tr>';
		if ( null !== $session && $session->has_certificate() && $session->is_active() ) {
			echo '<tr><th scope="row">' . esc_html__( 'Issue now', 'rooster-lms' ) . '</th><td>';
			echo wp_kses(
				Ui::button(
					__( 'Issue certificates of attendance', 'rooster-lms' ),
					'outline',
					array(
						'href'  => self::issue_certificates_url( 0, $session->id ),
						'size'  => 'sm',
						'class' => 'rooster-lms-live-issue-certs',
					)
				),
				Kses::admin()
			);
			echo '<p class="description">' . esc_html__( 'Issues what the ended dates (or the ended series) earned and nobody holds yet; nothing is issued twice and nothing is taken back.', 'rooster-lms' ) . '</p></td></tr>';
		}
		echo '</tbody></table>';
	}

	public static function issue_certificates_url( int $occurrence_id, int $session_id ): string {
		$args = array( 'action' => self::ISSUE_CERTS );
		if ( $occurrence_id > 0 ) {
			$args['occurrence'] = $occurrence_id;
		} else {
			$args['session'] = $session_id;
		}
		return wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), self::ISSUE_CERTS );
	}

	public function issue_certificates(): void {
		AdminPost::require_cap( Visibility::SCREEN_CAP );
		Request::check_referer( self::ISSUE_CERTS );
		$occurrence = Request::posted_int( 'occurrence' );
		$session    = Request::posted_int( 'session' );

		$run_id = 0;
		try {
			$run    = Services::certificates()->queue_attendance_run( $occurrence > 0 ? array( 'occurrence_id' => $occurrence ) : array( 'session_id' => $session ), AdminPost::actor() );
			$run_id = $run->id;
			$notice = 'attendance_certs_queued';
			if ( $occurrence > 0 ) {
				$session = (int) ( Services::live_session_repo()->occurrence( $occurrence )?->session_id ?? 0 );
			}
		} catch ( DomainError $e ) {
			$notice = ErrorCode::INVALID === $e->error && 'certificate_tpl' === ( $e->data['reason'] ?? '' ) ? 'live_invalid_certificate' : self::notice_of( $e );
		}
		if ( $occurrence > 0 ) {
			$back = (string) wp_get_referer();
			$back = '' !== $back ? remove_query_arg( array( 'rl_notice', 'run', 'notice' ), $back ) : \RoosterLMS\Live\Lesson\AttendancePage::url( $occurrence );
			$to   = add_query_arg(
				array_filter(
					array(
						'rl_notice' => $notice,
						'run'       => $run_id,
					)
				),
				$back
			);
			wp_safe_redirect( \RoosterLMS\Admin\View::sign( $to ) );
			exit;
		}
		AdminPost::redirect( add_query_arg( array_filter( array( 'run' => $run_id ) ), self::edit_url( $session ) ), 'attendance_certs_queued' === $notice ? 'live_certificates_queued' : $notice );
	}

	private function render_delete_permanently( int $id ): void {
		$session = Services::live_session_repo()->get( $id );
		$trash   = AdminModule::page_url( AdminModule::LIVE_SLUG, array( 'view' => 'trash' ) );
		$back    = Ui::button(
			__( 'Back to the trash', 'rooster-lms' ),
			'outline',
			array(
				'href' => $trash,
				'size' => 'sm',
			)
		);
		self::open_page(
			array(
				'record' => __( 'Delete permanently', 'rooster-lms' ),
				'pin'    => false,
			)
		);
		if ( null === $session || SessionState::TRASHED !== $session->state || ! Services::live_visibility()->can_edit( $session, get_current_user_id() ) ) {
			Card::open( self::PAGE, 'not_found', array( 'pin' => false ) );
			Card::empty_state( __( 'Live session not found in the trash.', 'rooster-lms' ), __( 'It may have been restored or deleted already. Open the trash to see what it holds.', 'rooster-lms' ), $back );
			Card::close();
			return;
		}
		$title    = Services::live_session_repo()->title( $session, Switcher::current() );
		$dates    = $this->occurrence_count( $id );
		$uses     = Services::live_sessions()->uses( $id );
		$question = '<p>' . esc_html(
			sprintf(
				/* translators: 1: session title in quotes, 2: number of dates. */
				_n( 'Delete %1$s permanently, with its %2$s date and its organisation links? This cannot be undone.', 'Delete %1$s permanently, with its %2$s dates and its organisation links? This cannot be undone.', $dates, 'rooster-lms' ),
				\RoosterLMS\Domain\Uses::quote( $title ),
				number_format_i18n( $dates )
			)
		) . '</p>';
		if ( array() !== $uses ) {
			Card::open(
				self::PAGE,
				'delete_permanently',
				array(
					'title' => $title,
					'pin'   => false,
				)
			);
			echo wp_kses( $question . Notices::message_html( 'error', \RoosterLMS\Domain\Uses::message( $title, $uses ) ), Kses::admin() );
			Card::footer();
			Card::note( __( 'A session that was held stays in the trash; restore it to use it again.', 'rooster-lms' ) );
			echo wp_kses( $back, Kses::admin() );
			Card::close();
			return;
		}
		echo wp_kses( AdminPost::form( self::DELETE, $id ), Kses::admin() );
		Card::open(
			self::PAGE,
			'delete_permanently',
			array(
				'title' => $title,
				'pin'   => false,
			)
		);
		echo wp_kses( $question, Kses::admin() );
		Card::footer();
		echo wp_kses(
			Ui::button( __( 'Delete permanently', 'rooster-lms' ), 'destructive', array( 'type' => 'submit' ) ) . ' '
			. Ui::button( __( 'Cancel', 'rooster-lms' ), 'outline', array( 'href' => $trash ) ),
			Kses::admin()
		);
		Card::close();
		echo '</form>';
	}

	private function occurrence_count( int $id ): int {
		global $wpdb;
		return (int) \RoosterLMS\Data\Db::value( SqlPart::of( 'SELECT COUNT(*) FROM %i WHERE session_id = %d', \RoosterLMS\Data\Db::table( 'live_occurrences' ), $id ) );
	}

	public function restore(): void {
		$id     = AdminPost::verify( self::RESTORE, Visibility::SCREEN_CAP );
		$result = AdminPost::attempt(
			static function () use ( $id ): string {
				Services::live_sessions()->restore( $id, AdminPost::actor() );
				return 'object_restored';
			}
		);
		AdminPost::redirect( AdminPost::back( AdminModule::page_url( AdminModule::LIVE_SLUG, array( 'view' => 'trash' ) ) ), $result[0] );
	}

	public function delete(): void {
		$id     = AdminPost::verify( self::DELETE, Visibility::SCREEN_CAP );
		$result = AdminPost::attempt(
			static function () use ( $id ): string {
				Services::live_sessions()->delete( $id, AdminPost::actor() );
				return 'object_deleted';
			}
		);
		AdminPost::redirect( AdminModule::page_url( AdminModule::LIVE_SLUG, array( 'view' => 'trash' ) ), $result[0] );
	}

	public function reactivate(): void {
		$id     = AdminPost::verify( self::REACTIVATE, Visibility::SCREEN_CAP );
		$result = AdminPost::attempt(
			static function () use ( $id ): string {
				Services::live_sessions()->update( $id, array( 'state' => 'active' ), AdminPost::actor() );
				return 'object_restored';
			}
		);
		AdminPost::redirect( self::edit_url( $id ), $result[0] );
	}

	public function bulk(): void {
		$request  = Bulk::read( self::BULK, Visibility::SCREEN_CAP );
		$outcome  = new BulkOutcome( self::BULK );
		$actor    = AdminPost::actor();
		$sessions = Services::live_sessions();
		$verbs    = array(
			Bulk::TRASH   => 'trashed',
			Bulk::RESTORE => 'restored',
			Bulk::DELETE  => 'deleted',
		);
		$back     = AdminPost::back( AdminModule::page_url( AdminModule::LIVE_SLUG ) );
		if ( ! isset( $verbs[ $request['op'] ] ) || array() === $request['ids'] ) {
			AdminPost::redirect( $back, 'nothing_changed' );
		}
		$call = match ( $request['op'] ) {
			Bulk::TRASH => static fn( int $i ) => $sessions->trash( $i, $actor ),
			Bulk::RESTORE => static fn( int $i ) => $sessions->restore( $i, $actor ),
			default => static fn( int $i ) => $sessions->delete( $i, $actor ),
		};
		foreach ( $request['ids'] as $id ) {
			$outcome->apply( $id, $call );
		}
		$outcome->redirect( $back, $verbs[ $request['op'] ], '' );
	}

	public function cancel(): void {
		$id     = AdminPost::verify( self::CANCEL, Visibility::SCREEN_CAP );
		$result = AdminPost::attempt(
			static function () use ( $id ): string {
				Services::live_sessions()->cancel( $id, AdminPost::actor() );
				return 'live_session_cancelled';
			}
		);
		$this->back( $id, $result[0], in_array( Request::posted_key( 'return' ), array( 'edit' ), true ) );
	}

	public function cancel_occurrence(): void {
		$id         = AdminPost::verify( self::CANCEL_OCCURRENCE, Visibility::SCREEN_CAP );
		$occurrence = Services::live_session_repo()->occurrence( $id );
		$result     = AdminPost::attempt(
			static function () use ( $id ): string {
				Services::live_sessions()->cancel_occurrence( $id, AdminPost::actor() );
				return 'live_occurrence_cancelled';
			}
		);
		$this->back( null === $occurrence ? 0 : $occurrence->session_id, $result[0], true );
	}

	public function resync(): void {
		$id     = AdminPost::verify( self::RESYNC, Visibility::SCREEN_CAP );
		$result = AdminPost::attempt(
			static function () use ( $id ): string {
				Services::live_sessions()->resync( $id, AdminPost::actor() );
				return 'live_session_resynced';
			}
		);
		$this->back( $id, $result[0], true );
	}

	public function trash(): void {
		$id     = AdminPost::verify( self::TRASH, Visibility::SCREEN_CAP );
		$result = AdminPost::attempt(
			static function () use ( $id ): string {
				Services::live_sessions()->trash( $id, AdminPost::actor() );
				return 'live_session_trashed';
			}
		);
		$this->back( 0, $result[0], false );
	}

	private function back( int $id, string $notice, bool $to_edit ): void {
		$return = Request::posted_int( 'return_post' );
		if ( $return > 0 && current_user_can( 'edit_post', $return ) ) {
			AdminPost::redirect( (string) get_edit_post_link( $return, 'raw' ) . '#' . self::return_anchor( $return ), $notice );
		}
		if ( $to_edit && $id > 0 ) {
			AdminPost::redirect( self::edit_url( $id ), $notice );
		}
		$view = Request::posted_key( 'view' );
		AdminPost::redirect( AdminPost::back( AdminModule::page_url( AdminModule::LIVE_SLUG, isset( LiveSessionsTable::VIEW_IDS[ $view ] ) ? array( 'view' => $view ) : array() ) ), $notice );
	}

	public function save_settings(): void {
		AdminPost::verify( self::SETTINGS, AdminModule::SETTINGS_CAP );
		$zone   = Request::posted_text( 'timezone', 64 );
		$before = Request::posted_int( 'join_before' );
		Settings::update(
			array(
				'live_join_before' => min( 1440, $before ),
				'live_timezone'    => Schedule::is_zone( $zone ) ? $zone : '',
			)
		);
		AdminPost::redirect( AdminModule::page_url( AdminModule::LIVE_SLUG, array( 'tab' => 'settings' ) ), 'live_settings_saved' );
	}

	public function save_link_settings(): void {
		AdminPost::verify( self::LINK_SETTINGS, AdminModule::SETTINGS_CAP );
		Settings::update( array( 'live_hide_ended_links' => Request::posted_flag( 'hide_ended_links' ) ) );
		AdminPost::redirect( AdminModule::page_url( AdminModule::LIVE_SLUG, array( 'tab' => 'settings' ) ), 'live_settings_saved' );
	}

	public static function editable_courses( int $only = 0 ): array {
		$user = get_current_user_id();
		if ( $only > 0 ) {
			$ids = array( $only );
		} elseif ( current_user_can( 'edit_others_rooster_courses' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- the course post type's primitive (Core\Capabilities::POST_CAPABILITY_TYPES).
			$ids = Services::course_repo()->active_ids( CurriculumMetaBox::COURSE_LIMIT );
		} else {
			$ids = Services::course_staff()->course_ids_of( $user );
		}
		$visibility = Services::live_visibility();
		$ids        = array_values( array_filter( $ids, static fn( int $id ): bool => $visibility->can_edit_course( $id, $user ) ) );
		$out        = array();
		foreach ( Services::posts()->titles( ObjectType::COURSE, $ids, Switcher::current() ) as $id => $entry ) {
			$out[ (int) $id ] = $entry['title'];
		}
		return $out;
	}

	public static function lessons_of( array $course_ids ): array {
		$course_ids = array_values( array_filter( array_map( 'intval', $course_ids ) ) );
		if ( array() === $course_ids ) {
			return array();
		}
		$rows  = Db::rows(

				'SELECT i.course_id, i.unit_id FROM %i i JOIN %i u ON u.id = i.unit_id AND u.unit_type NOT IN (%d, %d) LEFT JOIN %i s ON s.id = i.section_id WHERE i.state = 1 AND i.course_id IN (' . implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) . ') ORDER BY i.course_id, i.section_id IS NOT NULL, s.position, i.position, i.id LIMIT %d',
				array_merge( array( Db::table( 'items' ), Db::table( 'units' ), UnitType::QUIZ->value, UnitType::LIVE->value, Db::table( 'sections' ) ), $course_ids, array( self::LESSON_LIMIT ) )

		);
		$units = array_values( array_unique( array_map( static fn( array $r ): int => (int) $r['unit_id'], $rows ) ) );
		$names = array() === $units ? array() : Services::posts()->titles( ObjectType::UNIT, $units, Switcher::current() );
		$out   = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['course_id'] ][ (int) $row['unit_id'] ] = (string) ( $names[ (int) $row['unit_id'] ]['title'] ?? '' );
		}
		return $out;
	}

	private static function last_section( int $course_id ): int {
		$sections = Services::curriculum_repo()->sections_of_courses( array( $course_id ) )[ $course_id ] ?? array();
		$last     = end( $sections );
		return false === $last ? 0 : (int) $last->id;
	}

	private static function posted_raw( string $key ): array {
		return (array) map_deep( Request::posted_fields( $key ), static fn( $v ) => is_string( $v ) ? trim( $v ) : $v );
	}

	private static function form_key(): string {
		return 'rooster_lms_live_form_' . get_current_user_id();
	}

	public static function notice_of( DomainError $e ): string {
		$field = is_string( $e->data['field'] ?? null ) ? (string) $e->data['field'] : '';
		if ( ErrorCode::INVALID === $e->error && 'eroom_owned' === ( $e->data['reason'] ?? null ) ) {
			return 'live_eroom_owned';
		}
		$key = ErrorCode::INVALID === $e->error && isset( self::FIELD_NOTICES[ $field ] ) ? self::FIELD_NOTICES[ $field ] : $e->error->value;
		return Notices::provider_notice( $e, $key );
	}
}
