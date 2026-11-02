<?php

namespace RoosterLMS\Blocks;

use RoosterLMS\Blocks\Render\OrgPortal;
use RoosterLMS\Core\Settings;
use RoosterLMS\Orgs\Org;

defined( 'ABSPATH' ) || exit;

final class PortalTabs {

	public const LOCKED = array( 'dashboard' );

	public const SLUG = '/^[a-z0-9-]{1,40}$/';

	public const MAX = 64;

	public const SITE_KEY = 'portal_tabs_hidden';

	public const ORG_KEY = 'portal_tabs';

	private static ?array $site_hidden = null;

	public static function offered( int $org_id = 0 ): array {
		$labels = OrgPortal::labels( $org_id );
		$out    = array();
		foreach ( array_keys( OrgContext::TABS ) as $slug ) {
			$out[ $slug ] = (string) ( $labels[ $slug ] ?? $slug );
		}
		if ( $org_id <= 0 ) {
			$out['structure'] = __( 'Structure', 'rooster-lms' );
		}
		foreach ( OrgContext::extra_tabs() as $slug => $tab ) {
			$out[ $slug ] = $tab['label'];
		}
		return $out;
	}

	public static function site_hidden(): array {
		if ( null === self::$site_hidden ) {
			self::$site_hidden = self::clean_list( Settings::get( self::SITE_KEY ) );
		}
		return self::$site_hidden;
	}

	public static function shown( Org $org, string $tab ): bool {
		$tab = OrgContext::canonical_tab( $tab );
		if ( in_array( $tab, self::LOCKED, true ) ) {
			return true;
		}
		$own = $org->settings->portal_tabs[ $tab ] ?? null;
		if ( is_bool( $own ) ) {
			return $own;
		}
		return ! in_array( $tab, self::site_hidden(), true );
	}

	public static function filter( Org $org, array $tabs ): array {
		return array_values( array_filter( $tabs, static fn( string $tab ): bool => self::shown( $org, $tab ) ) );
	}

	public static function hidden( Org $org, ?array $tabs = null ): array {
		$tabs ??= array_keys( self::offered( $org->id ) );
		return array_values( array_filter( $tabs, static fn( string $tab ): bool => ! self::shown( $org, $tab ) ) );
	}

	public static function clean_list( $raw ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $slug ) {
			$slug = self::slug( $slug );
			if ( '' !== $slug && ! in_array( $slug, $out, true ) ) {
				$out[] = $slug;
			}
		}
		return array_slice( $out, 0, self::MAX );
	}

	public static function clean_map( $raw ): ?array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $slug => $value ) {
			$slug = self::slug( $slug );
			if ( '' === $slug ) {
				continue;
			}
			if ( is_bool( $value ) ) {
				$bool = $value;
			} elseif ( is_int( $value ) && ( 0 === $value || 1 === $value ) ) {
				$bool = 1 === $value;
			} elseif ( is_string( $value ) && '' !== $value ) {
				$bool = filter_var( $value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
			} else {
				$bool = null;
			}
			if ( ! is_bool( $bool ) ) {
				continue;
			}
			$out[ $slug ] = $bool;
		}
		$out = array_slice( $out, 0, self::MAX, true );
		return array() === $out ? null : $out;
	}

	private static function slug( $raw ): string {
		if ( ! is_string( $raw ) || 1 !== preg_match( self::SLUG, $raw ) ) {
			return '';
		}
		$slug = OrgContext::canonical_tab( $raw );
		return in_array( $slug, self::LOCKED, true ) ? '' : $slug;
	}

	public static function reset(): void {
		self::$site_hidden = null;
	}
}
