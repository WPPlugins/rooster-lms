<?php

namespace RoosterLMS\Admin\Venues;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\BulkOutcome;
use RoosterLMS\Admin\CourseScheduleBox;
use RoosterLMS\Admin\EditLanguage;
use RoosterLMS\Admin\JobRolesPage;
use RoosterLMS\Admin\LivePage;
use RoosterLMS\Admin\NameFields;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Admin\StateViews;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Admin\Plans\PlanHandlers;
use RoosterLMS\Admin\Plans\PlanNotice;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\Tables\VenuesTable;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Live\SessionState;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;
use RoosterLMS\Venues\Venue;

defined( 'ABSPATH' ) || exit;

final class VenuesPage {

	public const SLUG = 'rooster-lms-venues';

	public const PAGE = 'venues';

	public const CAP = AdminModule::SETTINGS_CAP;

	public const SAVE    = 'rooster_lms_venue_save';
	public const ARCHIVE = 'rooster_lms_venue_archive';
	public const RESTORE = 'rooster_lms_venue_restore';
	public const DELETE  = 'rooster_lms_venue_delete';
	public const BULK    = 'rooster_lms_venues_bulk';

	public const ACTIONS = array(
		self::SAVE    => 'save',
		self::ARCHIVE => 'archive',
		self::RESTORE => 'restore',
		self::DELETE  => 'delete',
		self::BULK    => 'bulk',
	);

	private const USES_LIMIT = 50;

	private const FIELDS = array(
		'name'     => array( 'text', 190 ),
		'address'  => array( 'text', 255 ),
		'city'     => array( 'text', 100 ),
		'country'  => array( 'text', 2 ),
		'map_url'  => array( 'url', 500 ),
		'capacity' => array( 'number', 7 ),
	);

	private const TRANSLATED = array( 'name', 'address' );

	public static function url( array $args = array() ): string {
		return AdminModule::page_url( self::SLUG, $args );
	}

	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- AdminModule::SETTINGS_CAP.
			wp_die( esc_html__( 'Sorry, you are not allowed to manage venues.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$action = Request::action();
		if ( 'edit' === $action || 'new' === $action ) {
			$venue = 'edit' === $action ? Services::venue_repo()->get( Request::int( 'venue' ) ) : null;
			$this->render_form( $venue );
		} else {
			$this->render_list( 'archived' === Request::key( 'venue_status' ) );
		}
	}

	private function render_list( bool $archived ): void {
		Page::open(
			self::PAGE,
			array(
				'class'   => 'rooster-lms-venues-admin',
				'aside'   => NameFields::language_bar( self::url( $archived ? array( 'venue_status' => 'archived' ) : array() ), 'list' ),
				'actions' => Ui::button(
					__( 'Add new venue', 'rooster-lms' ),
					'primary',
					array(
						'href' => EditLanguage::link( self::url( array( 'action' => 'new' ) ) ),
						'size' => 'sm',
					)
				),
			)
		);
		echo wp_kses( PlanNotice::current( true ), Kses::admin() );
		$counts = StateViews::counts( Db::table( 'venues' ) );
		$views  = StateViews::table(
			EditLanguage::keep( self::url() ),
			'venue_status',
			array(
				'active'   => array(
					'label' => __( 'Active', 'rooster-lms' ),
					'count' => $counts[ Venue::ACTIVE ] ?? 0,
				),
				'archived' => array(
					'label' => __( 'Archived', 'rooster-lms' ),
					'count' => $counts[ Venue::ARCHIVED ] ?? 0,
				),
			),
			$archived ? 'archived' : 'active'
		);
		Card::open( self::PAGE, 'list', array( 'flush' => true ) );
		DataTable::display( ( new VenuesTable() )->with_context( $archived ? array( 'archived' => 1 ) : array() )->with_views( $views ) );
		Card::close();
		Page::close();
	}

	public static function row_html( Venue $venue, array $shown = array(), array $state = array() ): string {
		$edit    = EditLanguage::link(
			self::url(
				array(
					'action' => 'edit',
					'venue'  => $venue->id,
				)
			)
		);
		$actions = array(
			RowActions::edit( $edit ),
			$venue->is_active() ? RowActions::archive( self::ARCHIVE, $venue->id ) : RowActions::restore( self::RESTORE, $venue->id ),
			RowActions::delete( self::DELETE, $venue->id, $venue->name ),
		);
		return sprintf(
			'<tr data-venue="%1$d">%9$s<td><strong><a href="%2$s">%3$s</a></strong>%10$s</td>%11$s<td>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td></tr>',
			(int) $venue->id,
			esc_url( $edit ),
			esc_html( (string) ( $shown['name'] ?? $venue->name ) ),
			esc_html( (string) ( $shown['address'] ?? $venue->address ) ),
			esc_html( $venue->city ),
			esc_html( $venue->country ),
			esc_html( $venue->capacity > 0 ? Format::number( $venue->capacity ) : '—' ),
			esc_html( '' !== $venue->timezone ? $venue->timezone : __( 'The site\'s', 'rooster-lms' ) ),
			DataTable::check_cell( $venue->id, JobRolesPage::select_label( $venue->name ) ),
			RowActions::html( $actions ),
			EditLanguage::cell( $state, $venue->id, $edit )
		);
	}

	private function render_form( ?Venue $venue ): void {
		$id   = null === $venue ? 0 : $venue->id;
		$here = self::url(
			null === $venue ? array( 'action' => 'new' ) : array(
				'action' => 'edit',
				'venue'  => $venue->id,
			)
		);
		$open = array(
			'class'   => 'rooster-lms-venues-admin',
			'pin'     => false,
			'aside'   => NameFields::language_bar( $here ),
			'actions' => Ui::button(
				__( 'Back to the venues', 'rooster-lms' ),
				'outline',
				array(
					'href' => EditLanguage::link( self::url() ),
					'size' => 'sm',
				)
			),
		);
		if ( null === $venue ) {
			$open['entry'] = 'new_venue';
		} else {
			$open['record'] = NameFields::value( TextObject::VENUE, $venue->id, $venue->name, 'name' );
			$open['meta']   = Ui::badge( $venue->is_active() ? __( 'Active', 'rooster-lms' ) : __( 'Archived', 'rooster-lms' ), $venue->is_active() ? 'success' : 'secondary' );
		}
		Page::open( self::PAGE, $open );
		echo wp_kses( PlanNotice::current( true ), Kses::admin() );
		Card::open( self::PAGE, 'details', array( 'pin' => false ) );
		echo wp_kses( (string) preg_replace( '/^<form\b/', '<form id="rooster-lms-venue-form"', AdminPost::form( self::SAVE, $id ), 1 ) . NameFields::hidden(), Kses::admin() );
		$labels = array(
			'name'     => __( 'Name', 'rooster-lms' ),
			'address'  => __( 'Address', 'rooster-lms' ),
			'city'     => __( 'City', 'rooster-lms' ),
			'country'  => __( 'Country (two letters, e.g. GR)', 'rooster-lms' ),
			'map_url'  => __( 'Map link', 'rooster-lms' ),
			'capacity' => __( 'Capacity (0 = no limit)', 'rooster-lms' ),
		);
		$help = array(
			'name'     => __( 'Learners see it, with the city, on the live sessions held here and on their certificates of attendance.', 'rooster-lms' ),
			'address'  => __( 'Shown after the name on the live sessions held here, in their calendar entries too.', 'rooster-lms' ),
			'map_url'  => __( 'The place on an online map: in-person sessions held here show a Directions button that opens this link.', 'rooster-lms' ),
			'capacity' => __( 'The room\'s places, for your own reference: a course\'s or a session\'s own capacity is what limits enrolment.', 'rooster-lms' ),
		);
		$rows = array();
		foreach ( self::FIELDS as $field => $spec ) {
			$value = null === $venue ? ( 'capacity' === $field ? '0' : '' ) : (string) $venue->{$field};
			if ( null !== $venue && in_array( $field, self::TRANSLATED, true ) ) {
				$value = NameFields::value( TextObject::VENUE, $venue->id, $value, $field );
			}
			$id     = 'rooster-lms-venue-' . $field;
			$rows[] = \RoosterLMS\UI\Admin\Field::row(
				$labels[ $field ],
				'<input type="' . esc_attr( $spec[0] ) . '" class="' . esc_attr( 'number' === $spec[0] || 'country' === $field ? 'small-text' : 'regular-text' ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $field ) . '" value="' . esc_attr( $value ) . '"'
					. ( 'number' === $spec[0] ? ' min="0" max="1000000"' : ' maxlength="' . esc_attr( (string) $spec[1] ) . '"' ) . ( 'name' === $field ? ' required' : '' ) . ' />',
				$help[ $field ] ?? '',
				array( 'for' => $id )
			);
		}
		$zone  = null === $venue ? '' : $venue->timezone;
		$zones = '<option value="">' . esc_html__( 'The site\'s time zone', 'rooster-lms' ) . '</option>';
		foreach ( timezone_identifiers_list() as $tz ) {
			$zones .= '<option value="' . esc_attr( $tz ) . '"' . selected( $tz, $zone, false ) . '>' . esc_html( $tz ) . '</option>';
		}
		$rows[] = \RoosterLMS\UI\Admin\Field::row( __( 'Time zone', 'rooster-lms' ), '<select id="rooster-lms-venue-timezone" name="timezone">' . $zones . '</select>', __( 'For your own reference: each session keeps the time zone set in its own form.', 'rooster-lms' ), array( 'for' => 'rooster-lms-venue-timezone' ) );
		if ( \RoosterLMS\Venues\Stores::available() ) {
			$store = null === $venue ? 0 : $venue->store_id;
			$shops = '<option value="0">' . esc_html__( 'None', 'rooster-lms' ) . '</option>';
			foreach ( \RoosterLMS\Venues\Stores::all() as $shop ) {
				$shops .= '<option value="' . esc_attr( (string) $shop['id'] ) . '"' . selected( $shop['id'], $store, false ) . '>' . esc_html( $shop['name'] ) . '</option>';
			}
			$rows[] = \RoosterLMS\UI\Admin\Field::row( __( 'Shop', 'rooster-lms' ), '<select id="rooster-lms-venue-store" name="store_id">' . $shops . '</select>', __( 'The Rooster One shop this venue is. The shop\'s page lists the events here and the appointments of the people who work here.', 'rooster-lms' ), array( 'for' => 'rooster-lms-venue-store' ) );
		}
		echo wp_kses( Card::rows_html( $rows ), Kses::admin() );
		echo '</form>';
		Card::footer();
		echo wp_kses(
			Ui::button(
				null === $venue ? __( 'Add venue', 'rooster-lms' ) : __( 'Save venue', 'rooster-lms' ),
				'primary',
				array(
					'type' => 'submit',
					'name' => 'submit',
					'form' => 'rooster-lms-venue-form',
				)
			),
			Kses::admin()
		);
		Card::close();
		if ( null !== $venue ) {
			self::render_uses( $venue );
		}
		Page::close();
	}

	private static function section_html( string $title, string $id ): string {
		if ( Ui::kit_markup() && function_exists( 'rooster_admin_card_section_html' ) ) {
			return rooster_admin_card_section_html( $title, array( 'id' => $id ) );
		}
		return '<h3>' . esc_html( $title ) . '</h3>';
	}

	private static function render_uses( Venue $venue ): void {
		global $wpdb;
		Card::open( self::PAGE, 'uses', array( 'pin' => false ) );

		$rows    = Db::rows(

				'SELECT p.*, c.id AS rl_course, c.state AS rl_state FROM %i c JOIN %i p ON p.ID = c.home_post_id WHERE c.venue_id = %d AND c.state <> %d ORDER BY c.id DESC LIMIT %d',
				Db::table( 'courses' ),
				$wpdb->posts,
				$venue->id,
				ObjectState::TRASHED->value,
				self::USES_LIMIT + 1

		);
		$courses = array();
		$posts   = array();
		foreach ( array_slice( $rows, 0, self::USES_LIMIT ) as $row ) {
			$courses[ (int) $row['rl_course'] ] = array(
				'home'  => (int) $row['ID'],
				'state' => (int) $row['rl_state'],
			);
			unset( $row['rl_course'], $row['rl_state'] );
			$posts[] = (object) $row;
		}
		if ( array() !== $posts ) {
			update_post_cache( $posts );
		}
		echo wp_kses( self::section_html( __( 'Courses', 'rooster-lms' ), 'rooster-lms-venue-uses-courses' ), Kses::admin() );
		if ( array() === $courses ) {
			Card::empty_state( __( 'No course is held at this venue.', 'rooster-lms' ), __( 'Choose the venue in a course\'s Schedule box.', 'rooster-lms' ) );
		} else {
			$body = '';
			foreach ( Services::posts()->titles( ObjectType::COURSE, array_keys( $courses ), Switcher::current() ) as $course_id => $entry ) {
				$home  = $courses[ $course_id ]['home'];
				$link  = current_user_can( 'edit_post', $home ) ? (string) get_edit_post_link( $home, 'raw' ) : '';
				$label = '' !== $link ? '<a href="' . esc_url( $link . '#' . CourseScheduleBox::ID ) . '">' . esc_html( $entry['title'] ) . '</a>' : esc_html( $entry['title'] );
				$state = match ( ObjectState::tryFrom( $courses[ $course_id ]['state'] ) ) {
					ObjectState::ACTIVE => __( 'Active', 'rooster-lms' ),
					ObjectState::ARCHIVED => __( 'Archived', 'rooster-lms' ),
					default => __( 'Draft', 'rooster-lms' ),
				};
				$body .= '<tr data-course="' . esc_attr( (string) $course_id ) . '"><td>' . $label . '</td><td>' . esc_html( $state ) . '</td></tr>';
			}
			DataTable::display_bare( array( __( 'Course', 'rooster-lms' ), __( 'Status', 'rooster-lms' ) ), $body, 'rooster-lms-venue-courses', __( 'Courses', 'rooster-lms' ) );
			if ( count( $rows ) > self::USES_LIMIT ) {
				echo '<p class="description">' . esc_html__( 'Only the newest 50 courses are listed.', 'rooster-lms' ) . '</p>';
			}
		}

		$repo     = Services::live_session_repo();
		$sessions = $repo->prime(
			Db::rows(

					'SELECT * FROM %i WHERE venue_id = %d AND state = %d ORDER BY id DESC LIMIT %d',
					Db::table( 'live_sessions' ),
					$venue->id,
					SessionState::ACTIVE->value,
					self::USES_LIMIT + 1

			)
		);
		$more     = count( $sessions ) > self::USES_LIMIT;
		$sessions = array_slice( $sessions, 0, self::USES_LIMIT );
		echo wp_kses( self::section_html( __( 'Live sessions', 'rooster-lms' ), 'rooster-lms-venue-uses-sessions' ), Kses::admin() );
		if ( array() === $sessions ) {
			Card::empty_state( __( 'No active live session takes place at this venue.', 'rooster-lms' ), __( 'Choose the venue in a live session\'s form.', 'rooster-lms' ) );
			Card::close();
			return;
		}
		$titles = $repo->titles( $sessions, Switcher::current() );
		$body   = '';
		foreach ( $sessions as $session ) {
			$body .= sprintf(
				'<tr data-session="%1$d"><td><a href="%2$s">%3$s</a></td><td>%4$s</td></tr>',
				(int) $session->id,
				esc_url( LivePage::edit_url( $session->id ) ),
				esc_html( $titles[ $session->id ] ?? '' ),
				LivePage::when_html( $session, null )
			);
		}
		DataTable::display_bare( array( __( 'Live session', 'rooster-lms' ), new Column( 'when', __( 'When', 'rooster-lms' ) ) ), $body, 'rooster-lms-venue-sessions', __( 'Live sessions', 'rooster-lms' ) );
		if ( $more ) {
			echo '<p class="description">' . esc_html__( 'Only the newest 50 live sessions are listed.', 'rooster-lms' ) . ' <a href="' . esc_url( AdminModule::page_url( AdminModule::LIVE_SLUG ) ) . '">' . esc_html__( 'Live sessions', 'rooster-lms' ) . '</a></p>';
		}
		Card::close();
	}

	public function save(): void {
		$id   = AdminPost::verify( self::SAVE, self::CAP );
		$data = self::posted();
		$new  = 0;
		$key  = PlanHandlers::attempt(
			static function () use ( $id, $data, &$new ): string {
				$new = self::save_venue( $id, $data, AdminPost::actor() );
				return 'venue_saved';
			}
		);
		$url  = 'venue_saved' === $key ? self::url() : self::url(
			$id > 0 ? array(
				'action' => 'edit',
				'venue'  => $id,
			) : array( 'action' => 'new' )
		);
		unset( $new );
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( PlanNotice::url( EditLanguage::back( $url ), $key ) ) );
		exit;
	}

	public static function save_venue( int $id, array $data, Actor $actor ): int {
		$lang = NameFields::posted_language();
		if ( '' === $lang ) {
			return $id > 0 ? Services::venues()->update( $id, $data, $actor )->id : Services::venues()->create( $data, $actor )->id;
		}
		$old = $id > 0 ? Services::venue_repo()->get( $id ) : null;
		if ( null === $old ) {
			$venue = $id > 0 ? Services::venues()->update( $id, $data, $actor ) : Services::venues()->create( $data, $actor );
			foreach ( self::TRANSLATED as $field ) {
				NameFields::created( TextObject::VENUE, $venue->id, (string) $venue->{$field}, $field );
			}
			return $venue->id;
		}
		$texts = array();
		foreach ( self::TRANSLATED as $field ) {
			$texts[ $field ] = (string) ( $data[ $field ] ?? '' );
			$data[ $field ]  = $old->{$field};
		}
		$venue = Services::venues()->update( $id, $data, $actor );
		foreach ( $texts as $field => $text ) {
			NameFields::save(
				TextObject::VENUE,
				$venue->id,
				(string) $old->{$field},
				$text,
				static function () {},
				$field
			);
		}
		return $venue->id;
	}

	public function archive(): void {
		$id       = AdminPost::verify( self::ARCHIVE, self::CAP );
		$archived = ! Request::posted_has( 'archived' ) || Request::posted_flag( 'archived' );
		$result   = AdminPost::attempt(
			static function () use ( $id, $archived ): string {
				Services::venues()->set_archived( $id, $archived, AdminPost::actor() );
				return $archived ? 'object_archived' : 'object_restored';
			}
		);
		AdminPost::redirect( AdminPost::back( self::url() ), $result[0] );
	}

	public function restore(): void {
		$id     = AdminPost::verify( self::RESTORE, self::CAP );
		$result = AdminPost::attempt(
			static function () use ( $id ): string {
				Services::venues()->restore( $id, AdminPost::actor() );
				return 'object_restored';
			}
		);
		AdminPost::redirect( AdminPost::back( self::url() ), $result[0] );
	}

	public function delete(): void {
		$id   = AdminPost::verify( self::DELETE, self::CAP );
		$back = AdminPost::back( self::url() );
		try {
			Services::venues()->delete( $id, AdminPost::actor() );
			$key = 'object_deleted';
			if ( str_contains( $back, 'action=edit' ) ) {
				$back = self::url();
			}
		} catch ( DomainError $e ) {
			$key = AdminPost::in_use( $e, self::archivable( $id ) ? RowActions::url( self::ARCHIVE, $id ) : '' );
		} catch ( DbError $e ) {
			unset( $e );
			$key = ErrorCode::DB->value;
		}
		AdminPost::redirect( $back, $key );
	}

	public function bulk(): void {
		$request = Bulk::read( self::BULK, self::CAP );
		$outcome = new BulkOutcome( self::BULK );
		$actor   = AdminPost::actor();
		$venues  = Services::venues();
		$verbs   = array(
			Bulk::ARCHIVE => 'archived',
			Bulk::RESTORE => 'restored',
			Bulk::DELETE  => 'deleted',
		);
		$back    = AdminPost::back( self::url() );
		if ( ! isset( $verbs[ $request['op'] ] ) || array() === $request['ids'] ) {
			AdminPost::redirect( $back, 'nothing_changed' );
		}
		$call = match ( $request['op'] ) {
			Bulk::ARCHIVE => static fn( int $i ) => $venues->archive( $i, $actor ),
			Bulk::RESTORE => static fn( int $i ) => $venues->restore( $i, $actor ),
			default => static fn( int $i ) => $venues->delete( $i, $actor ),
		};
		foreach ( $request['ids'] as $id ) {
			$outcome->apply( $id, $call );
		}
		$outcome->redirect( $back, $verbs[ $request['op'] ], Bulk::ARCHIVE, static fn( int $i ): bool => self::archivable( $i ) );
	}

	private static function archivable( int $id ): bool {
		return true === Services::venue_repo()->get( $id )?->is_active();
	}

	private static function posted(): array {
		$out = array();
		foreach ( self::FIELDS as $field => $spec ) {
			$out[ $field ] = match ( $spec[0] ) {
				'number' => Request::posted_int( $field ),
				'url' => Request::posted_link( $field ),
				default => Request::posted_text( $field, (int) $spec[1] ),
			};
		}
		$out['country']  = strtoupper( (string) $out['country'] );
		$out['timezone'] = Request::posted_text( 'timezone', 64 );
		if ( Request::posted_has( 'store_id' ) ) {
			$out['store_id'] = max( 0, Request::posted_int( 'store_id' ) );
		}
		return $out;
	}
}
