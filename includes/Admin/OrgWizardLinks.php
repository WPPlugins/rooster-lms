<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Admin\Home\HomePage;
use RoosterLMS\Data\Db;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class OrgWizardLinks {

	public const ACTION = 'wizard';

	public const NAMES_TTL = HOUR_IN_SECONDS;

	private static ?bool $has_orgs = null;

	public static function url( array $args = array() ): string {
		$args = array_filter(
			$args,
			static fn( $value ): bool => null !== $value && '' !== $value && 0 !== $value && array() !== $value
		);
		$args = array_map( static fn( $value ) => is_string( $value ) ? rawurlencode( $value ) : $value, $args );
		return AdminModule::page_url( AdminModule::ORGS_SLUG, array_merge( array( 'action' => self::ACTION ), $args ) );
	}

	public static function hold_names( array $names ): string {
		$key = strtolower( wp_generate_password( 16, false, false ) );
		set_transient( self::names_transient( get_current_user_id(), $key ), array_values( array_map( 'strval', $names ) ), self::NAMES_TTL );
		return $key;
	}

	public static function held_names( string $key ): array {
		if ( 1 !== preg_match( '/^[a-z0-9]{16}$/', $key ) || get_current_user_id() <= 0 ) {
			return array();
		}
		$held = get_transient( self::names_transient( get_current_user_id(), $key ) );
		return is_array( $held ) ? array_values( array_filter( array_map( static fn( $n ): string => is_string( $n ) ? $n : '', $held ), static fn( string $n ): bool => '' !== $n ) ) : array();
	}

	public static function forget_names( string $key ): void {
		if ( 1 === preg_match( '/^[a-z0-9]{16}$/', $key ) && get_current_user_id() > 0 ) {
			delete_transient( self::names_transient( get_current_user_id(), $key ) );
		}
	}

	private static function names_transient( int $user_id, string $key ): string {
		return 'rooster_lms_ow_names_' . $user_id . '_' . $key;
	}

	public static function site_has_orgs(): bool {
		if ( null === self::$has_orgs ) {
			self::$has_orgs = null !== Db::value( 'SELECT id FROM %i WHERE status <> %d LIMIT 1', Db::table( 'orgs' ), OrgStatus::DELETED->value );
		}
		return self::$has_orgs;
	}

	public static function forget(): void {
		self::$has_orgs = null;
	}

	public static function no_orgs_html(): string {
		return '<div class="notice notice-info inline rooster-lms-ow-notice"><p>' . esc_html__( 'No organisations yet: create them from your top course categories, or type their names.', 'rooster-lms' )
			. ' <a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Create organisations…', 'rooster-lms' ) . '</a></p></div>';
	}

	public static function home_notice(): void {
		if ( HomePage::SLUG !== Request::page() || ! current_user_can( AdminModule::ORGS_CAP ) || self::site_has_orgs() ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			return;
		}
		echo wp_kses( str_replace( ' inline', '', self::no_orgs_html() ), Kses::admin() );
	}

	public static function after_import_html( array $totals ): string {
		$created = static fn( string $step ): int => is_array( $totals[ $step ] ?? null ) && is_numeric( $totals[ $step ]['created'] ?? null ) ? (int) $totals[ $step ]['created'] : 0;
		if ( $created( 'courses' ) <= 0 || $created( 'categories' ) <= 0 || ! current_user_can( AdminModule::ORGS_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			return '';
		}
		return '<p class="rooster-lms-ow-import">' . esc_html__( 'Your top course categories can become organisations, with their courses and learners.', 'rooster-lms' ) . ' '
			. Ui::button(
				__( 'Set up the organisations', 'rooster-lms' ),
				'secondary',
				array(
					'href' => self::url(),
					'size' => 'sm',
				)
			) . '</p>';
	}
}
