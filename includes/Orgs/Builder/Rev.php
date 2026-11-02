<?php

namespace RoosterLMS\Orgs\Builder;

defined( 'ABSPATH' ) || exit;

final class Rev {

	public const PATTERN = '/^[0-9a-f]{16}$/';

	public static function of( array $units, array $settings, array $looks, array $assignments ): string {
		$rows = array();
		foreach ( $units as $row ) {
			$row    = array_values( (array) $row );
			$rows[] = array(
				(int) ( $row[0] ?? 0 ),
				(int) ( $row[1] ?? 0 ),
				(int) ( $row[2] ?? 0 ),
				(int) ( $row[3] ?? 0 ),
				(int) ( $row[4] ?? 0 ),
				null === ( $row[5] ?? null ) ? null : (int) $row[5],
				(string) ( $row[6] ?? '' ),
			);
		}
		usort( $rows, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );
		ksort( $settings );
		$own = array();
		foreach ( $looks as $unit_id => $key ) {
			$own[ (int) $unit_id ] = (string) $key;
		}
		ksort( $own );
		$assignments = array_values( $assignments );
		$canonical   = array(
			$rows,
			$settings,
			$own,
			array_map( 'intval', $assignments ),
		);
		return substr( md5( (string) wp_json_encode( $canonical ) ), 0, 16 );
	}
}
