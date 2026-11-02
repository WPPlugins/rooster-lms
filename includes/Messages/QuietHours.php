<?php

namespace RoosterLMS\Messages;

use RoosterLMS\Core\Clock;
use RoosterLMS\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class QuietHours {

	public static function active( ?int $ts = null ): bool {
		if ( true !== Settings::get( 'msg_quiet_hours' ) ) {
			return false;
		}
		$from = (int) Settings::get( 'msg_quiet_from' );
		$to   = (int) Settings::get( 'msg_quiet_to' );
		if ( $from === $to ) {
			return false;
		}
		$hour = (int) wp_date( 'G', $ts ?? Clock::timestamp(), wp_timezone() );
		return $from < $to ? ( $hour >= $from && $hour < $to ) : ( $hour >= $from || $hour < $to );
	}

	public static function ends_at( ?int $ts = null ): int {
		$ts = $ts ?? Clock::timestamp();
		if ( ! self::active( $ts ) ) {
			return $ts;
		}
		$to  = (int) Settings::get( 'msg_quiet_to' );
		$end = ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( wp_timezone() )->setTime( $to, 0 );
		if ( $end->getTimestamp() <= $ts ) {
			$end = $end->modify( '+1 day' );
		}
		return $end->getTimestamp();
	}
}
