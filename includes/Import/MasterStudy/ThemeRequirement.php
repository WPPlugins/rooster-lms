<?php

namespace RoosterLMS\Import\MasterStudy;

defined( 'ABSPATH' ) || exit;

final class ThemeRequirement {

	public static function register(): void {
		add_action( 'tgmpa_register', array( self::class, 'drop' ), PHP_INT_MAX );
	}

	public static function drop(): void {
		$tgmpa = $GLOBALS['tgmpa'] ?? null;
		if ( ! is_object( $tgmpa ) || ! isset( $tgmpa->plugins ) || ! is_array( $tgmpa->plugins ) ) {
			return;
		}
		$active  = (array) get_option( 'active_plugins', array() );
		$network = is_multisite() ? (array) get_site_option( 'active_sitewide_plugins', array() ) : array();
		$slugs   = array();
		foreach ( Schema::PLUGIN_FOLDERS as $slug ) {
			$entry = $tgmpa->plugins[ $slug ] ?? null;
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$file = is_string( $entry['file_path'] ?? null ) ? $entry['file_path'] : $slug . '/' . $slug . '.php';
			if ( ! in_array( $file, $active, true ) && ! isset( $network[ $file ] ) ) {
				$slugs[] = $slug;
			}
		}
		if ( array() === $slugs ) {
			return;
		}
		$remove = function ( array $slugs ): void {
			foreach ( $slugs as $slug ) {
				unset( $this->plugins[ $slug ] );
				if ( isset( $this->sort_order ) && is_array( $this->sort_order ) ) {
					unset( $this->sort_order[ $slug ] );
				}
			}
		};
		\Closure::bind( $remove, $tgmpa, get_class( $tgmpa ) )( $slugs );
	}
}
