<?php

namespace RoosterLMS\Live;

use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class SyncStatus {

	public static function of( Session $s ): ?array {
		$value = $s->option( SessionService::SYNC_ERROR );
		return is_array( $value ) && is_string( $value['provider'] ?? null ) && '' !== $value['provider'] ? $value : null;
	}

	public static function provider_name( array $error ): string {
		$slug     = (string) $error['provider'];
		$provider = Services::live_providers()->get( $slug );
		if ( null !== $provider ) {
			return $provider->label();
		}
		$key = ProviderKey::from_slug( $slug );
		return null === $key ? $slug : \RoosterLMS\Admin\LivePage::provider_label( $key );
	}

	public static function text( array $error, Session $s ): string {
		$name  = self::provider_name( $error );
		$what  = self::what( $error, $s, $name );
		$since = self::show( self::first( $error['at'] ?? '' ), wp_timezone() );
		if ( '' !== $since ) {
			/* translators: 1: Zoom, Microsoft Teams or Google Meet, 2: what differs, 3: date and time the difference was found. */
			return sprintf( __( 'Out of sync with %1$s: %2$s, since %3$s.', 'rooster-lms' ), $name, $what, $since );
		}
		/* translators: 1: Zoom, Microsoft Teams or Google Meet, 2: what differs. */
		return sprintf( __( 'Out of sync with %1$s: %2$s.', 'rooster-lms' ), $name, $what );
	}

	public static function what( array $error, Session $s, string $name ): string {
		if ( is_string( $error['message'] ?? null ) && '' !== trim( $error['message'] ) ) {
			return trim( wp_strip_all_tags( $error['message'] ) );
		}
		$zone   = self::zone( $s->timezone );
		$ours   = self::show( self::first( $error['ours'] ?? '' ), $zone );
		$theirs = self::show( self::first( $error['theirs'] ?? '' ), $zone );
		$count  = max( 0, (int) ( $error['count'] ?? 0 ) );
		$more   = $count > 1 ? ' ' . sprintf(
			/* translators: %s: number of dates that differ. */
			_n( '(%s date differs)', '(%s dates differ)', $count, 'rooster-lms' ),
			number_format_i18n( $count )
		) : '';
		switch ( (string) ( $error['reason'] ?? '' ) ) {
			case 'gone':
				/* translators: %s: Zoom, Microsoft Teams or Google Meet. */
				return sprintf( __( 'the meeting no longer exists on %s', 'rooster-lms' ), $name );
			case 'missing':
				if ( '' === $ours ) {
					/* translators: %s: Zoom, Microsoft Teams or Google Meet. */
					return sprintf( __( '%s lacks dates that Rooster has', 'rooster-lms' ), $name ) . $more;
				}
				/* translators: 1: date and time, 2: Zoom, Microsoft Teams or Google Meet. */
				return sprintf( __( 'Rooster has a date on %1$s that %2$s does not have', 'rooster-lms' ), $ours, $name ) . $more;
			case 'extra':
				if ( '' === $theirs ) {
					/* translators: %s: Zoom, Microsoft Teams or Google Meet. */
					return sprintf( __( '%s has dates that Rooster does not have', 'rooster-lms' ), $name ) . $more;
				}
				/* translators: 1: Zoom, Microsoft Teams or Google Meet, 2: date and time. */
				return sprintf( __( '%1$s has a date on %2$s that Rooster does not have', 'rooster-lms' ), $name, $theirs ) . $more;
			default:
				if ( '' === $ours || '' === $theirs ) {
					/* translators: %s: Zoom, Microsoft Teams or Google Meet. */
					return sprintf( __( 'the times on %s differ from Rooster\'s', 'rooster-lms' ), $name ) . $more;
				}
				/* translators: 1: Zoom, Microsoft Teams or Google Meet, 2: their date and time, 3: Rooster's date and time. */
				return sprintf( __( '%1$s has %2$s where Rooster has %3$s', 'rooster-lms' ), $name, $theirs, $ours ) . $more;
		}
	}

	public static function out_of_sync( array $sessions ): array {
		return array_values( array_filter( $sessions, static fn( $s ): bool => $s instanceof Session && $s->is_active() && null !== self::of( $s ) ) );
	}

	private static function first( $value ): string {
		if ( is_array( $value ) ) {
			$value = reset( $value );
		}
		return is_string( $value ) ? trim( $value ) : '';
	}

	private static function show( string $utc, \DateTimeZone $zone ): string {
		$t = '' === $utc ? false : \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $utc, new \DateTimeZone( 'UTC' ) );
		if ( false === $t ) {
			return '';
		}
		return (string) wp_date( (string) get_option( 'date_format', 'j F Y' ) . ' ' . (string) get_option( 'time_format', 'H:i' ), $t->getTimestamp(), $zone );
	}

	private static function zone( string $name ): \DateTimeZone {
		try {
			return new \DateTimeZone( '' !== $name ? $name : 'UTC' );
		} catch ( \Exception $e ) {
			unset( $e );
			return new \DateTimeZone( 'UTC' );
		}
	}
}
