<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Providers;
use RoosterLMS\Live\Calendar\CalendarFilters;
use RoosterLMS\Live\Calendar\CalendarMarkup;
use RoosterLMS\Live\Calendar\CalendarPayload;
use RoosterLMS\Live\Calendar\CalendarQuery;
use RoosterLMS\Live\Calendar\CalendarRange;
use RoosterLMS\Live\Calendar\CalendarScope;
use RoosterLMS\Live\LiveSettings;
use RoosterLMS\Live\ProviderKey;
use RoosterLMS\Live\SessionState;
use RoosterLMS\Live\Visibility;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\Venues\Venue;

defined( 'ABSPATH' ) || exit;

final class LiveCalendarTab {

	public const CARD = 'calendar';

	public const INSTANCE = 'rooster-lms-calendar-admin';

	public const SUBMITTED = 'rl_cal';

	public const FIELDS = array( 'provider', 'course', 'org', 'venue', 'cancelled', 'colour_by', 'cal', 'date' );

	public static function html(): string {
		$user      = get_current_user_id();
		$scope     = new CalendarScope( CalendarScope::ADMIN, $user );
		$filters   = self::filters();
		$colour_by = self::colour_by();
		$date      = self::date();
		$zone      = self::zone();
		$lang      = Language::normalize( Providers::current()->current_language() );
		$range     = CalendarRange::month_grid( substr( $date, 0, 7 ), $zone, (int) get_option( 'start_of_week', 1 ) );
		$payload   = null !== $range ? CalendarPayload::build( new CalendarQuery( $scope, $range, $filters ), $lang, new \DateTimeImmutable( '@' . Clock::timestamp() ) ) : array();
		$config    = CalendarMarkup::config(
			'admin',
			$scope,
			$filters,
			array(
				'date'     => $date,
				'colourBy' => $colour_by,
				'urls'     => array( 'list' => AdminModule::page_url( AdminModule::LIVE_SLUG ) ),
			)
		);
		$config    = CalendarMarkup::with_range( $config, $payload );
		return Card::open_html( LivePage::PAGE, self::CARD, array( 'flush' => false ) )
			. self::form_html( $filters, $colour_by )
			. self::unscheduled_html( $user )
			. CalendarMarkup::container( self::INSTANCE, $config, self::fallback_html( $payload['events'] ?? array(), $zone ) )
			. Card::close_html();
	}

	public static function filters(): CalendarFilters {
		$submitted = Request::has( self::SUBMITTED );
		$values    = array(
			'provider'  => Request::key( 'provider' ),
			'course'    => Request::int( 'course' ),
			'venue'     => Request::int( 'venue' ),
			'cancelled' => $submitted ? Request::flag( 'cancelled' ) : true,
		);
		if ( Services::live_visibility()->can_edit_standalone( get_current_user_id() ) ) {
			$values['org'] = Request::int( 'org' );
		}
		return CalendarFilters::from_array( $values );
	}

	public static function colour_by(): string {
		$rule = Request::key( 'colour_by' );
		return in_array( $rule, array( 'category', 'provider', 'delivery' ), true ) ? $rule : 'category';
	}

	public static function date(): string {
		$date = Request::text( 'date', 10 );
		if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) && false !== \DateTimeImmutable::createFromFormat( '!Y-m-d', $date ) ) {
			return $date;
		}
		return (string) wp_date( 'Y-m-d', Clock::timestamp(), self::zone() );
	}

	public static function zone(): \DateTimeZone {
		try {
			return new \DateTimeZone( LiveSettings::site_zone() );
		} catch ( \Exception $e ) {
			unset( $e );
			return wp_timezone();
		}
	}

	private static function form_html( CalendarFilters $filters, string $colour_by ): string {
		$providers = array( '' => __( 'Any provider', 'rooster-lms' ) );
		foreach ( ProviderKey::cases() as $key ) {
			$providers[ $key->slug() ] = LivePage::provider_label( $key );
		}
		$courses = array( '' => __( 'All courses', 'rooster-lms' ) );
		foreach ( Services::posts()->titles( ObjectType::COURSE, Services::course_repo()->active_ids( LivePage::ORG_LIMIT ), \RoosterLMS\I18n\Switcher::current() ) as $id => $entry ) {
			$courses[ (string) $id ] = (string) ( $entry['title'] ?? '' );
		}
		$venues = array( '' => __( 'Any venue', 'rooster-lms' ) );
		foreach ( Services::venue_repo()->all( Venue::ACTIVE ) as $venue ) {
			$venues[ (string) $venue->id ] = $venue->name . ( '' !== $venue->city ? ' · ' . $venue->city : '' );
		}
		$html = '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="' . ( \RoosterLMS\UI\Ui::kit_markup() ? 'rooster-admin-filters ' : '' ) . 'rooster-lms-calendar-filters" role="search" aria-label="' . esc_attr__( 'Filter the calendar', 'rooster-lms' ) . '">'
			. '<input type="hidden" name="page" value="' . esc_attr( AdminModule::LIVE_SLUG ) . '"><input type="hidden" name="tab" value="calendar"><input type="hidden" name="' . esc_attr( self::SUBMITTED ) . '" value="1">';
		foreach ( array( 'cal', 'date' ) as $kept ) {
			$value = Request::text( $kept, 10 );
			if ( '' !== $value ) {
				$html .= '<input type="hidden" name="' . esc_attr( $kept ) . '" value="' . esc_attr( $value ) . '">';
			}
		}
		$html .= self::select( 'provider', __( 'Provider', 'rooster-lms' ), $providers, $filters->provider );
		$html .= self::select( 'course', __( 'Course', 'rooster-lms' ), $courses, $filters->course > 0 ? (string) $filters->course : '' );
		if ( Services::live_visibility()->can_edit_standalone( get_current_user_id() ) ) {
			$orgs = array( '' => __( 'Any organisation', 'rooster-lms' ) );
			foreach ( Services::org_repo()->names_page( 0, LivePage::ORG_LIMIT, Names::display_language() ) as $id => $name ) {
				$orgs[ (string) $id ] = (string) $name;
			}
			$html .= self::select( 'org', __( 'Organisation', 'rooster-lms' ), $orgs, $filters->org > 0 ? (string) $filters->org : '' );
		}
		if ( count( $venues ) > 1 ) {
			$html .= self::select( 'venue', __( 'Venue', 'rooster-lms' ), $venues, $filters->venue > 0 ? (string) $filters->venue : '' );
		}
		$html .= \RoosterLMS\UI\Ui::kit_toggle( 'cancelled', (bool) $filters->cancelled, array( 'id' => 'rooster-lms-calendar-cancelled', 'label' => __( 'Show cancelled', 'rooster-lms' ), 'hidden' => false ) )
			?? '<label class="rooster-lms-toggle"><input class="rooster-lms-toggle__input" type="checkbox" role="switch" name="cancelled" value="1"' . ( $filters->cancelled ? ' checked="checked"' : '' ) . '><span class="rooster-lms-toggle__label">' . esc_html__( 'Show cancelled', 'rooster-lms' ) . '</span></label>';
		$html .= self::select(
			'colour_by',
			__( 'Colour by', 'rooster-lms' ),
			array(
				'category' => __( 'Course category', 'rooster-lms' ),
				'provider' => __( 'Provider', 'rooster-lms' ),
				'delivery' => __( 'Delivery', 'rooster-lms' ),
			),
			$colour_by
		);
		$show  = \RoosterLMS\UI\Ui::button( __( 'Show', 'rooster-lms' ), 'secondary', array( 'type' => 'submit' ) );
		$html .= \RoosterLMS\UI\Ui::kit_markup() ? \RoosterLMS\UI\Ui::filter_actions( $show ) : $show;
		return $html . '</form>';
	}

	private static function select( string $name, string $label, array $options, string $selected ): string {
		$id   = 'rooster-lms-calendar-filter-' . $name;
		$html = '';
		foreach ( $options as $value => $text ) {
			$html .= '<option value="' . esc_attr( (string) $value ) . '"' . ( (string) $value === $selected ? ' selected="selected"' : '' ) . '>' . esc_html( $text ) . '</option>';
		}
		$select = '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" class="' . esc_attr( \RoosterLMS\UI\Ui::select_class() ) . '">' . $html . '</select>';
		if ( \RoosterLMS\UI\Ui::kit_markup() ) {
			return \RoosterLMS\UI\Ui::filter_start( $label, $id ) . $select . \RoosterLMS\UI\Ui::filter_end();
		}
		return '<label for="' . esc_attr( $id ) . '"><span>' . esc_html( $label ) . '</span>' . $select . '</label>';
	}

	public static function unscheduled_html( int $user ): string {
		global $wpdb;
		$count = (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM %i s WHERE ', Db::table( 'live_sessions' ) )->add( Services::live_visibility()->sql_for_editor( $user, 's' ) )->add( SqlPart::of( ' AND s.state <> %d AND s.starts_at IS NULL', SessionState::TRASHED->value ) ) );
		if ( $count <= 0 ) {
			return '';
		}
		$url = EditLanguage::keep( AdminModule::page_url( AdminModule::LIVE_SLUG, array( 'view' => 'unscheduled' ) ) );
		return '<p class="rooster-lms-calendar__unscheduled description"><a href="' . esc_url( $url ) . '">'
			/* translators: %s: number of sessions without a date. */
			. esc_html( sprintf( _n( '%s session has no date yet and is not on the calendar.', '%s sessions have no date yet and are not on the calendar.', $count, 'rooster-lms' ), number_format_i18n( $count ) ) )
			. '</a></p>';
	}

	public static function fallback_html( array $events, \DateTimeZone $zone ): string {
		$format = (string) get_option( 'date_format', 'j F Y' ) . ' ' . (string) get_option( 'time_format', 'H:i' );
		$html   = '';
		foreach ( $events as $event ) {
			$start = strtotime( (string) ( $event['start'] ?? '' ) );
			$when  = false !== $start ? (string) wp_date( $format, $start, $zone ) : '';
			$title = (string) ( $event['title'] ?? '' );
			$url   = (string) ( $event['url'] ?? '' );
			$key   = ProviderKey::from_slug( (string) ( $event['provider'] ?? '' ) );
			$html .= '<li' . ( ! empty( $event['cancelled'] ) ? ' class="is-cancelled"' : '' ) . '><time datetime="' . esc_attr( (string) ( $event['start'] ?? '' ) ) . '">' . esc_html( $when ) . '</time> · '
				. ( '' !== $url ? '<a href="' . esc_url( $url ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title ) )
				. ( null !== $key ? ' <span class="description">' . esc_html( LivePage::provider_label( $key ) ) . '</span>' : '' )
				. ( ! empty( $event['cancelled'] ) ? ' ' . ( \RoosterLMS\UI\Ui::kit_badge( __( 'Cancelled', 'rooster-lms' ), 'secondary sm' ) ?? '<span class="rooster-lms-badge rooster-lms-badge--sm">' . esc_html__( 'Cancelled', 'rooster-lms' ) . '</span>' ) : '' )
				. '</li>';
		}
		return ( '' !== $html ? '<ul class="rooster-lms-calendar__list">' . $html . '</ul>' : '<p class="rooster-lms-calendar__none">' . esc_html__( 'No live sessions in this period.', 'rooster-lms' ) . '</p>' )
			. '<p class="rooster-lms-calendar__nojs description">' . esc_html__( 'The calendar needs JavaScript.', 'rooster-lms' ) . ' <a href="' . esc_url( AdminModule::page_url( AdminModule::LIVE_SLUG ) ) . '">' . esc_html__( 'The Sessions tab lists the same sessions.', 'rooster-lms' ) . '</a></p>';
	}
}
