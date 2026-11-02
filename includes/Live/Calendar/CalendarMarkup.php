<?php

namespace RoosterLMS\Live\Calendar;

use RoosterLMS\Admin\LivePage;

defined( 'ABSPATH' ) || exit;

final class CalendarMarkup {

	public const ATTR = 'data-rl-calendar';

	public const CLASS_NAME = 'rooster-lms-calendar';

	public static function container( string $id, array $config, string $fallback_html, array $opts = array() ): string {
		$id           = preg_replace( '/[^A-Za-z0-9_-]/', '', $id );
		$id           = '' !== $id ? $id : self::id( (string) ( $config['surface'] ?? 'showcase' ) );
		$config['id'] = $id;
		CalendarAssets::add_instance( $id, $config );
		CalendarAssets::enqueue();
		$surface = (string) ( $config['surface'] ?? 'showcase' );
		$label   = (string) ( $opts['label'] ?? __( 'Calendar', 'rooster-lms' ) );
		$class   = trim( self::CLASS_NAME . ' ' . self::CLASS_NAME . '--' . sanitize_html_class( $surface ) . ' ' . (string) ( $opts['class'] ?? '' ) );
		return '<div class="' . esc_attr( $class ) . '" id="' . esc_attr( $id ) . '" ' . self::ATTR . '="' . esc_attr( $id ) . '" data-rl-calendar-surface="' . esc_attr( $surface ) . '" data-rl-calendar-scope="' . esc_attr( (string) ( $config['scope'] ?? '' ) ) . '" role="region" aria-label="' . esc_attr( $label ) . '">'
			. '<a class="rooster-lms-calendar__skip screen-reader-text" href="#' . esc_attr( $id ) . '-after" data-rl-calendar-skip>' . esc_html__( 'Skip the calendar', 'rooster-lms' ) . '</a>'
			. '<div class="rooster-lms-calendar__fallback" data-rl-calendar-fallback>' . $fallback_html . '</div>'
			. '<div class="rooster-lms-calendar__mount" data-rl-calendar-mount hidden></div>'
			. '<p class="rooster-lms-calendar__live screen-reader-text" aria-live="polite" data-rl-calendar-live></p>'
			. '</div><span id="' . esc_attr( $id ) . '-after" class="rooster-lms-calendar__after" tabindex="-1"></span>';
	}

	public static function id( string $surface, string $suffix = '' ): string {
		return self::CLASS_NAME . '-' . sanitize_html_class( $surface ) . ( '' !== $suffix ? '-' . sanitize_html_class( $suffix ) : '' );
	}

	public static function config( string $surface, CalendarScope $scope, CalendarFilters $filters, array $over = array() ): array {
		$admin  = 'admin' === $surface;
		$config = array(
			'surface'      => $surface,
			'scope'        => $scope->scope,
			'org'          => $scope->org_id,
			'filters'      => $filters->to_array(),
			'views'        => $admin ? array( 'month', 'week', 'day', 'list' ) : array( 'month', 'week', 'list' ),
			'view'         => 'month',
			'mobileView'   => 'list',
			'date'         => '',
			'zone'         => $admin ? 'site' : 'viewer',
			'zoneSwitch'   => $admin,
			'colourBy'     => 'category',
			'range'        => null,
			'events'       => array(),
			'truncated'    => false,
			'window'       => array(
				'from' => '',
				'to'   => '',
			),
			'create'       => $admin ? LivePage::new_url() . '&date=%1$s&time=%2$s' : '',
			'detail'       => $admin ? 'link' : 'dialog',
			'urls'         => array(),
			'headingLevel' => 3,
			'remember'     => true,
		);
		return array_merge( $config, $over );
	}

	public static function with_range( array $config, array $payload ): array {
		$config['range']     = $payload['range'] ?? null;
		$config['events']    = $payload['events'] ?? array();
		$config['truncated'] = (bool) ( $payload['truncated'] ?? false );
		return $config;
	}
}
