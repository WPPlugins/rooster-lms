<?php

namespace RoosterLMS\Live\Calendar;

use RoosterLMS\Admin\LivePage;
use RoosterLMS\Admin\Request;
use RoosterLMS\Core\Clock;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Providers;
use RoosterLMS\Live\LiveSettings;
use RoosterLMS\Live\ProviderKey;
use RoosterLMS\Rest\CalendarController;
use RoosterLMS\Rest\Controller;
use RoosterLMS\UI\Assets;

defined( 'ABSPATH' ) || exit;

final class CalendarAssets {

	public const MODULE = '@rooster-lms/calendar';

	public const STYLE = 'rooster-lms-calendar';

	public const STYLE_LIB = 'rooster-lms-calendar-lib';

	public const DIR = 'build/calendar/';

	public const FILE = 'calendar.js';

	private static array $instances = array();

	private static bool $registered = false;

	private static array|false|null $asset = null;

	public static function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		if ( ! self::available() ) {
			return;
		}
		$asset = self::asset();
		$url   = plugins_url( self::DIR, ROOSTER_LMS_FILE );
		wp_register_script_module( self::MODULE, $url . self::FILE, array(), $asset['version'] );
		wp_register_style( self::STYLE_LIB, $url . 'calendar.css', array( Assets::UI ), $asset['version'] );
		wp_style_add_data( self::STYLE_LIB, 'rtl', 'replace' );
		wp_register_style( self::STYLE, plugins_url( 'assets/ui/calendar.css', ROOSTER_LMS_FILE ), array( self::STYLE_LIB ), Assets::ver( 'calendar.css' ) );
		add_filter( 'script_module_data_' . self::MODULE, array( self::class, 'module_data' ) );
	}

	public static function available(): bool {
		return false !== self::asset();
	}

	public static function asset(): array|false {
		if ( null === self::$asset ) {
			$path = ROOSTER_LMS_DIR . self::DIR . 'calendar.asset.php';
			$data = is_file( $path ) ? include $path : null;
			self::$asset = is_array( $data ) && is_file( ROOSTER_LMS_DIR . self::DIR . self::FILE )
				? array( 'version' => is_string( $data['version'] ?? null ) && '' !== $data['version'] ? $data['version'] : ROOSTER_LMS_VERSION )
				: false;
		}
		return self::$asset;
	}

	public static function enqueue(): void {
		self::register();
		if ( ! self::available() ) {
			return;
		}
		wp_enqueue_script_module( self::MODULE );
		self::enqueue_styles();
	}

	public static function enqueue_styles(): void {
		self::register();
		if ( self::available() ) {
			wp_enqueue_style( self::STYLE );
		}
	}

	public static function enqueue_admin_styles(): void {
		if ( 'calendar' === Request::key( 'tab' ) && 'list' === Request::action() ) {
			self::enqueue_styles();
		}
	}

	public static function add_instance( string $id, array $config ): void {
		self::$instances[ $id ] = $config;
	}

	public static function instances(): array {
		return self::$instances;
	}

	public static function module_data( $data ): array {
		return array_merge( is_array( $data ) ? $data : array(), self::shared_data(), array( 'instances' => self::$instances ) );
	}

	public static function shared_data(): array {
		$lang = Language::normalize( Providers::current()->current_language() );
		$locale = is_admin() ? strtolower( substr( (string) get_user_locale(), 0, 2 ) ) : $lang;
		return array(
			'api'       => CalendarPayload::API,
			'rest'      => array(
				'url'   => rest_url( Controller::NAMESPACE . CalendarController::ROUTE ),
				'nonce' => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
			),
			'lang'      => $lang,
			'locale'    => '' !== $locale ? $locale : 'en',
			'direction' => is_rtl() ? 'rtl' : 'ltr',
			'firstDay'  => max( 0, min( 6, (int) get_option( 'start_of_week', 1 ) ) ),
			'hourCycle' => self::hour_cycle(),
			'hour'      => self::hour_digits(),
			'meridiem'  => self::meridiem(),
			'siteZone'  => LiveSettings::site_zone(),
			'now'       => gmdate( 'Y-m-d\TH:i:s\Z', Clock::timestamp() ),
			'strings'   => self::strings(),
			'palette'   => CalendarColours::palette(),
		);
	}

	public static function hour_cycle(): string {
		return 1 === preg_match( '/[ghaA]/', (string) get_option( 'time_format', 'H:i' ) ) ? 'h12' : 'h23';
	}

	public static function hour_digits(): string {
		$format = (string) preg_replace( '/\\\\./', '', (string) get_option( 'time_format', 'H:i' ) );
		return 1 === preg_match( '/[hH]/', $format ) ? '2-digit' : 'numeric';
	}

	public static function meridiem(): string {
		$format = (string) preg_replace( '/\\\\./', '', (string) get_option( 'time_format', 'H:i' ) );
		return str_contains( $format, 'a' ) && ! str_contains( $format, 'A' ) ? 'lowercase' : '';
	}

	public static function strings(): array {
		$strings = array(
			'todayText'      => __( 'Today', 'rooster-lms' ),
			'prevText'       => __( 'Previous', 'rooster-lms' ),
			'nextText'       => __( 'Next', 'rooster-lms' ),
			'monthText'      => __( 'Month', 'rooster-lms' ),
			'weekTextLong'   => __( 'Week', 'rooster-lms' ),
			'weekTextShort'  => _x( 'Wk', 'abbreviation of week', 'rooster-lms' ),
			'dayText'        => __( 'Day', 'rooster-lms' ),
			'listText'       => __( 'List', 'rooster-lms' ),
			'allDayText'     => __( 'All day', 'rooster-lms' ),
			'timedText'      => __( 'Timed', 'rooster-lms' ),
			'noEventsText'   => __( 'No live sessions in this period.', 'rooster-lms' ),
			'closeHint'      => __( 'Close', 'rooster-lms' ),
			'eventsHint'     => __( 'Live sessions', 'rooster-lms' ),
			'viewChangeHint' => __( 'Change the view', 'rooster-lms' ),
			/* translators: %s: the period shown (month, week or day). */
			'prevHint'       => __( 'Previous %s', 'rooster-lms' ),
			/* translators: %s: the period shown (month, week or day). */
			'nextHint'       => __( 'Next %s', 'rooster-lms' ),
			/* translators: %s: the period shown (month, week or day). */
			'todayHint'      => __( 'This %s', 'rooster-lms' ),
			/* translators: %s: a date. */
			'navLinkHint'    => __( 'Go to %s', 'rooster-lms' ),
			/* translators: %d: number of further sessions on that day. */
			'moreLinkText'   => __( '+%d more', 'rooster-lms' ),
			/* translators: %d: number of further sessions on that day. */
			'moreLinkHint'   => __( 'Show %d more sessions', 'rooster-lms' ),
			'calendar'       => __( 'Calendar', 'rooster-lms' ),
			'skip'           => __( 'Skip the calendar', 'rooster-lms' ),
			/* translators: 1: the period shown (e.g. "October 2026"), 2: number of live sessions in it. */
			'announce'       => __( '%1$s: %2$d live sessions', 'rooster-lms' ),
			'loading'        => __( 'Loading…', 'rooster-lms' ),
			'failed'         => __( 'The calendar could not load these dates.', 'rooster-lms' ),
			'truncated'      => __( 'Only the first 1,000 dates of this period are shown.', 'rooster-lms' ),
			'horizon'        => __( 'Dates are scheduled up to 18 months ahead.', 'rooster-lms' ),
			'cancelled'      => __( 'Cancelled', 'rooster-lms' ),
			'legend'         => __( 'Legend', 'rooster-lms' ),
			'colourBy'       => __( 'Colour by', 'rooster-lms' ),
			'byCategory'     => __( 'Course category', 'rooster-lms' ),
			'byProvider'     => __( 'Provider', 'rooster-lms' ),
			'byDelivery'     => __( 'Delivery', 'rooster-lms' ),
			'noColour'       => __( 'No category colour', 'rooster-lms' ),
			/* translators: %s: time zone name. */
			'zoneSite'       => __( 'Site time (%s)', 'rooster-lms' ),
			/* translators: %s: time zone name. */
			'zoneMine'       => __( 'My time zone (%s)', 'rooster-lms' ),
			/* translators: %s: time zone name. */
			'timesIn'        => __( 'Times in %s', 'rooster-lms' ),
			'open'           => _x( 'Open', 'action', 'rooster-lms' ),
			'openLesson'     => __( 'Open the lesson', 'rooster-lms' ),
			'join'           => __( 'Join', 'rooster-lms' ),
			'edit'           => __( 'Edit', 'rooster-lms' ),
			'roster'         => __( 'Roster', 'rooster-lms' ),
			/* translators: %s: a date. */
			'addAt'          => __( 'Add a live session on %s', 'rooster-lms' ),
			'addToCalendar'  => __( 'Add to calendar', 'rooster-lms' ),
			'details'        => __( 'Details', 'rooster-lms' ),
			'close'          => __( 'Close', 'rooster-lms' ),
			'online'         => __( 'Online', 'rooster-lms' ),
			'inPerson'       => __( 'In person', 'rooster-lms' ),
			'hybrid'         => __( 'Hybrid', 'rooster-lms' ),
			'when'           => __( 'When', 'rooster-lms' ),
			'where'          => __( 'Where', 'rooster-lms' ),
			'course'         => __( 'Course', 'rooster-lms' ),
			'google'         => __( 'Google Calendar', 'rooster-lms' ),
			'outlook'        => __( 'Outlook.com', 'rooster-lms' ),
			'showMine'       => __( 'Show in my time zone', 'rooster-lms' ),
		);
		foreach ( ProviderKey::cases() as $key ) {
			$strings[ 'provider_' . $key->slug() ] = LivePage::provider_label( $key );
		}
		return $strings;
	}

	public static function reset(): void {
		self::$instances = array();
		self::$asset     = null;
		wp_dequeue_style( self::STYLE );
		wp_dequeue_style( self::STYLE_LIB );
		wp_dequeue_script_module( self::MODULE );
	}
}
