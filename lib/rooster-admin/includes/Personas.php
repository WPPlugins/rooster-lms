<?php

namespace Rooster\Admin;

defined( 'ABSPATH' ) || exit;

final class Personas {

	public static function clean( array $product, $keys ): array {
		$keys = is_array( $keys ) ? array_map( 'strval', $keys ) : array();
		return array_values( array_intersect( array_keys( $product['audiences'] ), $keys ) );
	}

	public static function selected( int $user_id, array $product ): array {
		if ( array() === $product['audiences'] ) {
			return array();
		}
		return self::clean( $product, Prefs::get( $user_id, Prefs::AUDIENCES, $product['slug'], array() ) );
	}

	public static function matches( array $product, array $audiences, array $selected ): bool {
		if ( array() === $selected ) {
			return true;
		}
		foreach ( $selected as $key ) {
			if ( ! empty( $product['audiences'][ $key ]['all'] ) ) {
				return true;
			}
		}
		return array() !== array_intersect( $audiences, $selected );
	}

	public static function sections( array $product, array $by, array $selected, string $keep = '' ): array {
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
				if ( self::matches( $product, (array) $entry['audiences'], $selected ) ) {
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
}
