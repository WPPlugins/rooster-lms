<?php

namespace RoosterLMS\Admin\Home;

defined( 'ABSPATH' ) || exit;

final class Personas {

	private static ?array $all = null;

	public static function all(): array {
		if ( null !== self::$all ) {
			return self::$all;
		}
		$data = require __DIR__ . '/data/personas.php';
		$out  = array();
		foreach ( is_array( $data ) ? $data : array() as $key => $persona ) {
			if ( is_string( $key ) && 1 === preg_match( '/^[a-z_]+$/', $key ) && is_array( $persona ) ) {
				$out[ $key ] = array(
					'label'    => (string) ( $persona['label'] ?? $key ),
					'sentence' => (string) ( $persona['sentence'] ?? '' ),
					'all'      => ! empty( $persona['all'] ),
				);
			}
		}
		self::$all = $out;
		return $out;
	}

	public static function clean( $keys ): array {
		$keys = is_array( $keys ) ? array_map( 'strval', $keys ) : array();
		return array_values( array_intersect( array_keys( self::all() ), $keys ) );
	}

	public static function selected( int $user_id ): array {
		if ( $user_id <= 0 || ! class_exists( '\Rooster\Admin\Prefs', false ) ) {
			return array();
		}
		return self::clean( (array) \Rooster\Admin\Prefs::get( $user_id, \Rooster\Admin\Prefs::AUDIENCES, HomeModule::PRODUCT, array() ) );
	}

	public static function matches( array $audiences, array $selected ): bool {
		if ( array() === $selected ) {
			return true;
		}
		$all = self::all();
		foreach ( $selected as $key ) {
			if ( ! empty( $all[ $key ]['all'] ) ) {
				return true;
			}
		}
		return array() !== array_intersect( $audiences, $selected );
	}

	public static function sections( array $visible, array $selected, string $keep = '' ): array {
		$by = Registry::by_section( $visible );
		unset( $by[ Registry::CREATE ] );
		if ( array() === $selected ) {
			return array(
				'core'   => array_keys( $by ),
				'folded' => array(),
			);
		}
		$core   = array();
		$folded = array();
		$hit    = false;
		foreach ( $by as $key => $entries ) {
			$match = false;
			foreach ( $entries as $entry ) {
				if ( self::matches( (array) $entry['audiences'], $selected ) ) {
					$match = true;
					break;
				}
			}
			$hit = $hit || $match;
			if ( $match || $key === $keep ) {
				$core[] = (string) $key;
			} else {
				$folded[] = (string) $key;
			}
		}
		if ( ! $hit ) {
			return array(
				'core'   => array_keys( $by ),
				'folded' => array(),
			);
		}
		return array(
			'core'   => $core,
			'folded' => $folded,
		);
	}

	public static function slug_matches( string $slug, array $visible, array $selected ): ?bool {
		$found = null;
		foreach ( $visible as $entry ) {
			if ( Registry::CREATE === $entry['section'] || ( ! empty( $entry['menu'] ) ? Registry::menu_slug( $entry ) : (string) $entry['slug'] ) !== $slug ) {
				continue;
			}
			if ( self::matches( (array) $entry['audiences'], $selected ) ) {
				return true;
			}
			$found = false;
		}
		if ( null === $found ) {
			foreach ( Registry::entries() as $entry ) {
				if ( ! empty( $entry['listed'] ) || Registry::CREATE === $entry['section'] || ( ! empty( $entry['menu'] ) ? Registry::menu_slug( $entry ) : (string) $entry['slug'] ) !== $slug ) {
					continue;
				}
				if ( self::matches( (array) $entry['audiences'], $selected ) ) {
					return true;
				}
				$found = false;
			}
		}
		return $found;
	}
}
