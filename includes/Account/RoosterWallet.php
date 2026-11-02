<?php

namespace RoosterLMS\Account;

defined( 'ABSPATH' ) || exit;

final class RoosterWallet {

	public function __construct(
		public readonly ?int $balance_micros,
		public readonly string $topup_url,
		public readonly int $fetched_at
	) {}

	public function balance_text(): string {
		if ( null === $this->balance_micros ) {
			return '';
		}
		/* translators: %s: an amount in US dollars, e.g. 12.34. */
		return sprintf( __( '%s USD', 'rooster-lms' ), number_format_i18n( $this->balance_micros / 1000000, 2 ) );
	}

	public function to_array(): array {
		return array(
			'balance_micros' => $this->balance_micros,
			'topup_url'      => $this->topup_url,
			'fetched_at'     => $this->fetched_at,
		);
	}

	public static function from_array( $a ): ?self {
		if ( ! is_array( $a ) || ! isset( $a['fetched_at'] ) || ! is_int( $a['fetched_at'] ) ) {
			return null;
		}
		return new self(
			isset( $a['balance_micros'] ) && is_int( $a['balance_micros'] ) ? $a['balance_micros'] : null,
			isset( $a['topup_url'] ) && is_string( $a['topup_url'] ) ? $a['topup_url'] : '',
			$a['fetched_at']
		);
	}
}
