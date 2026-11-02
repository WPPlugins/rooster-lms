<?php

namespace RoosterLMS\Account\Render;

use RoosterLMS\Account\AccountViewer;
use RoosterLMS\Admin\LivePage;
use RoosterLMS\Core\Clock;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Providers;
use RoosterLMS\Live\Calendar\CalendarFilters;
use RoosterLMS\Live\Calendar\CalendarMarkup;
use RoosterLMS\Live\Calendar\CalendarPayload;
use RoosterLMS\Live\Calendar\CalendarQuery;
use RoosterLMS\Live\Calendar\CalendarRange;
use RoosterLMS\Live\Calendar\CalendarScope;
use RoosterLMS\Live\LiveSettings;
use RoosterLMS\Live\ProviderKey;
use RoosterLMS\Live\Visibility;

defined( 'ABSPATH' ) || exit;

final class Calendar {

	public const INSTANCE = 'rooster-lms-calendar-account';

	public static function teaches( AccountViewer $viewer ): bool {
		return $viewer->can( Visibility::SCREEN_CAP ) || $viewer->can( Visibility::STANDALONE_CAP );
	}

	public static function learner( AccountViewer $viewer ): string {
		return self::render( $viewer, CalendarScope::MINE );
	}

	public static function staff( AccountViewer $viewer ): string {
		return self::render( $viewer, CalendarScope::ADMIN );
	}

	private static function render( AccountViewer $viewer, string $scope_key ): string {
		$admin   = CalendarScope::ADMIN === $scope_key;
		$scope   = new CalendarScope( $scope_key, $viewer->id() );
		$filters = CalendarFilters::from_array( array( 'cancelled' => true ) );
		$zone    = self::zone();
		$today   = (string) wp_date( 'Y-m-d', Clock::timestamp(), $zone );
		$range   = CalendarRange::month_grid( substr( $today, 0, 7 ), $zone, (int) get_option( 'start_of_week', 1 ) );
		$lang    = Language::normalize( Providers::current()->current_language() );
		$payload = null !== $range ? CalendarPayload::build( new CalendarQuery( $scope, $range, $filters ), $lang, new \DateTimeImmutable( '@' . Clock::timestamp() ) ) : array();
		$config  = CalendarMarkup::config(
			'account',
			$scope,
			$filters,
			array(
				'views'      => $admin ? array( 'month', 'week', 'day', 'list' ) : array( 'month', 'week', 'list' ),
				'date'       => $today,
				'zone'       => 'site',
				'zoneSwitch' => true,
				'detail'     => $admin ? 'link' : 'dialog',
				'create'     => '',
			)
		);
		$config = CalendarMarkup::with_range( $config, $payload );
		return CalendarMarkup::container(
			self::INSTANCE,
			$config,
			self::fallback_html( $payload['events'] ?? array(), $zone ),
			array( 'label' => $admin ? __( 'Teaching calendar', 'rooster-lms' ) : __( 'My calendar', 'rooster-lms' ) )
		);
	}

	private static function zone(): \DateTimeZone {
		try {
			return new \DateTimeZone( LiveSettings::site_zone() );
		} catch ( \Exception $e ) {
			unset( $e );
			return wp_timezone();
		}
	}

	public static function fallback_html( array $events, \DateTimeZone $zone ): string {
		$format = (string) get_option( 'date_format', 'j F Y' ) . ' ' . (string) get_option( 'time_format', 'H:i' );
		$html   = '';
		foreach ( $events as $event ) {
			$start = strtotime( (string) ( $event['start'] ?? '' ) );
			try {
				$own = new \DateTimeZone( (string) ( $event['zone'] ?? 'UTC' ) );
			} catch ( \Exception $e ) {
				unset( $e );
				$own = $zone;
			}
			$when  = false !== $start ? (string) wp_date( $format, $start, $own ) . ( '' !== (string) ( $event['city'] ?? '' ) ? ' (' . (string) $event['city'] . ')' : '' ) : '';
			$title = (string) ( $event['title'] ?? '' );
			$url   = (string) ( $event['url'] ?? '' );
			$key   = ProviderKey::from_slug( (string) ( $event['provider'] ?? '' ) );
			$html .= '<li' . ( ! empty( $event['cancelled'] ) ? ' class="is-cancelled"' : '' ) . '><time datetime="' . esc_attr( (string) ( $event['start'] ?? '' ) ) . '">' . esc_html( $when ) . '</time> · '
				. ( '' !== $url ? '<a href="' . esc_url( $url ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title ) )
				. ( null !== $key ? ' <span class="rooster-lms-account-page__muted">' . esc_html( LivePage::provider_label( $key ) ) . '</span>' : '' )
				. ( ! empty( $event['cancelled'] ) ? ' <span class="rooster-lms-badge rooster-lms-badge--sm">' . esc_html__( 'Cancelled', 'rooster-lms' ) . '</span>' : '' )
				. '</li>';
		}
		return '' !== $html
			? '<ul class="rooster-lms-calendar__list rooster-lms-account-page__list rooster-lms-account-page__list--plain">' . $html . '</ul>'
			: '<p class="rooster-lms-calendar__none">' . esc_html__( 'No live sessions this month.', 'rooster-lms' ) . '</p>';
	}
}
