<?php

namespace RoosterLMS\Spreadsheet;

defined( 'ABSPATH' ) || exit;

final class CellDate {

	public static function from_serial( float $serial, bool $date1904 ): ?string {
		if ( ! is_finite( $serial ) || $serial < 1 ) {
			return null;
		}
		$days = (int) floor( $serial );
		$base = $date1904 ? gmmktime( 0, 0, 0, 1, 1, 1904 ) : gmmktime( 0, 0, 0, 12, 30, 1899 );
		if ( ! $date1904 && $days < 61 ) {
			$base = gmmktime( 0, 0, 0, 12, 31, 1899 );
		}
		$date = gmdate( 'Y-m-d', $base + $days * DAY_IN_SECONDS );
		return $date >= '2000-01-01' && $date <= '2100-12-31' ? $date : null;
	}

	public static function to_serial( string $ymd ): int {
		$time = strtotime( $ymd . ' 00:00:00 UTC' );
		return false === $time ? 0 : (int) round( ( $time - gmmktime( 0, 0, 0, 12, 30, 1899 ) ) / DAY_IN_SECONDS );
	}
}
