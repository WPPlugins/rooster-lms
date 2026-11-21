<?php

namespace RoosterLMS\Admin\Home;

use RoosterLMS\Account\RoosterAccount;

defined( 'ABSPATH' ) || exit;

final class StatusRows {

	public const ACCOUNT_ANCHOR = 'rooster-lms-account';

	public const STATES = array( 'on', 'hold', 'off', 'error' );

	private const ORDER = array( 'core', 'pro', 'lti', 'lrs', 'account' );

	public static function rows(): array {
		$status = Chrome::status();
		$rows   = array(
			'core' => self::core_row( (bool) $status['pro'] ),
			'pro'  => self::plugin_row( 'lms-pro', __( 'Rooster LMS Pro', 'rooster-lms' ), (bool) $status['pro'], (bool) $status['pro_installed'], (string) $status['pro_version'] ),
			'lti'  => self::plugin_row( 'lti', __( 'Rooster LTI add-on', 'rooster-lms' ), (bool) $status['lti'], (bool) $status['lti_installed'], (string) $status['lti_version'] ),
		);
		if ( current_user_can( 'manage_options' ) ) {
			$rows['account'] = self::account_row();
		}
		$filtered = apply_filters( 'rooster_lms_status_rows', $rows );
		return self::clean( is_array( $filtered ) ? $filtered : $rows );
	}

	public static function clean( array $rows ): array {
		$ids = array_keys( $rows );
		usort(
			$ids,
			static function ( $a, $b ): int {
				$ia = array_search( $a, self::ORDER, true );
				$ib = array_search( $b, self::ORDER, true );
				return ( false === $ia ? 99 : $ia ) <=> ( false === $ib ? 99 : $ib );
			}
		);
		$out = array();
		foreach ( $ids as $id ) {
			$row = $rows[ $id ];
			if ( ! is_string( $id ) || ! is_array( $row ) || ! is_string( $row['name'] ?? null ) || '' === $row['name'] ) {
				continue;
			}
			$out[] = array(
				'id'     => sanitize_key( $id ),
				'name'   => $row['name'],
				'state'  => in_array( $row['state'] ?? '', self::STATES, true ) ? (string) $row['state'] : 'off',
				'detail' => is_string( $row['detail'] ?? null ) ? $row['detail'] : '',
				'url'    => is_string( $row['url'] ?? null ) ? esc_url_raw( $row['url'] ) : '',
				'fix'    => is_string( $row['fix'] ?? null ) && '' !== $row['fix'] ? $row['fix'] : __( 'Fix', 'rooster-lms' ),
			);
		}
		return $out;
	}

	private static function core_row( bool $pro ): array {
		$days    = RoosterAccount::trial_days_left();
		$edition = $pro ? _x( 'Pro', 'edition', 'rooster-lms' ) : _x( 'Free', 'edition', 'rooster-lms' );
		if ( null !== $days ) {
			/* translators: %d: days left of the Pro trial. */
			$edition = sprintf( _n( 'Pro trial · %d day left', 'Pro trial · %d days left', $days, 'rooster-lms' ), $days );
		}
		return array(
			'name'   => __( 'Rooster LMS', 'rooster-lms' ),
			'state'  => null !== $days && $days <= 3 ? 'hold' : 'on',
			/* translators: 1: version number, 2: "Free", "Pro" or the trial's days. */
			'detail' => sprintf( __( 'v%1$s · %2$s', 'rooster-lms' ), ROOSTER_LMS_VERSION, $edition ),
		);
	}

	private static function plugin_row( string $slug, string $name, bool $active, bool $installed, string $version ): array {
		if ( $active ) {
			return array(
				'name'   => $name,
				'state'  => 'on',
				/* translators: %s: version number, e.g. " · v0.3.0" (with a leading separator) or "". */
				'detail' => sprintf( __( 'Active%s', 'rooster-lms' ), '' !== $version ? ' · v' . $version : '' ),
			);
		}
		if ( $installed ) {
			return array(
				'name'   => $name,
				'state'  => 'hold',
				'detail' => __( 'Installed, not active', 'rooster-lms' ),
				'url'    => Addons::activate_url( $slug ),
				'fix'    => __( 'Activate', 'rooster-lms' ),
			);
		}
		$may = current_user_can( 'manage_options' ) && '' !== Addons::basename( $slug );
		return array(
			'name'   => $name,
			'state'  => 'off',
			'detail' => __( 'Not installed', 'rooster-lms' ),
			'url'    => $may ? HomePage::url() . '#' . self::ACCOUNT_ANCHOR : '',
		);
	}

	private static function account_row(): array {
		if ( ! RoosterAccount::is_connected() ) {
			return array(
				'name'   => __( 'Rooster account', 'rooster-lms' ),
				'state'  => 'off',
				'detail' => __( 'Not connected', 'rooster-lms' ),
				'url'    => HomePage::url() . '#' . self::ACCOUNT_ANCHOR,
			);
		}
		$wallet  = RoosterAccount::cached_wallet();
		$balance = null === $wallet ? '' : $wallet->balance_text();
		return array(
			'name'   => __( 'Rooster account', 'rooster-lms' ),
			'state'  => 'on',
			/* translators: %s: credits balance, e.g. "12.34 USD". */
			'detail' => '' === $balance ? __( 'Connected', 'rooster-lms' ) : sprintf( __( 'Connected · %s credits', 'rooster-lms' ), $balance ),
		);
	}

	public const PRODUCT_URL = 'https://rooster.systems/get-rooster-lms/';

	public const PRO_URL = 'https://rooster.systems/get-rooster-lms-pro/';

	public const CONVERTER_URL = 'https://rooster.systems/scorm-to-cmi5-converter/';

	public static function offer(): array {
		$offer = array(
			'trial_days'    => 14,
			/* translators: %s: the lowest yearly price, e.g. "$99". */
			'price'         => sprintf( __( 'from %s/year', 'rooster-lms' ), '$99' ),
			'tiers'         => array(
				array(
					'price' => '$99',
					'sites' => __( '1 site', 'rooster-lms' ),
				),
				array(
					'price' => '$199',
					'sites' => __( 'up to 10 sites', 'rooster-lms' ),
				),
				array(
					'price' => '$399',
					'sites' => __( 'unlimited sites', 'rooster-lms' ),
				),
			),
			'pricing_url'   => self::PRO_URL,
			'converter_url' => self::CONVERTER_URL,
			'downloads_url' => Addons::default_downloads_url(),
		);
		$filtered = apply_filters( 'rooster_lms_pro_offer', $offer );
		if ( ! is_array( $filtered ) ) {
			return $offer;
		}
		$tiers = array();
		foreach ( is_array( $filtered['tiers'] ?? null ) ? $filtered['tiers'] : array() as $tier ) {
			if ( is_array( $tier ) && is_string( $tier['price'] ?? null ) && is_string( $tier['sites'] ?? null ) && '' !== $tier['price'] ) {
				$tiers[] = array(
					'price' => $tier['price'],
					'sites' => $tier['sites'],
				);
			}
		}
		return array(
			'trial_days'    => isset( $filtered['trial_days'] ) && is_numeric( $filtered['trial_days'] ) ? max( 0, (int) $filtered['trial_days'] ) : $offer['trial_days'],
			'price'         => is_string( $filtered['price'] ?? null ) ? $filtered['price'] : '',
			'tiers'         => $tiers,
			'pricing_url'   => is_string( $filtered['pricing_url'] ?? null ) ? esc_url_raw( $filtered['pricing_url'] ) : $offer['pricing_url'],
			'converter_url' => is_string( $filtered['converter_url'] ?? null ) ? esc_url_raw( $filtered['converter_url'] ) : $offer['converter_url'],
			'downloads_url' => is_string( $filtered['downloads_url'] ?? null ) ? esc_url_raw( $filtered['downloads_url'] ) : $offer['downloads_url'],
		);
	}
}
