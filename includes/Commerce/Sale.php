<?php

namespace RoosterLMS\Commerce;

defined( 'ABSPATH' ) || exit;

final class Sale {

	public const FLAG_OVERSOLD = 1;

	public const FLAG_END_PENDING = 2;

	public function __construct(
		public readonly int $id,
		public readonly int $order_item_id,
		public readonly int $order_id,
		public readonly int $user_id,
		public readonly int $offer_id,
		public readonly int $qty,
		public readonly array $grant_ids,
		public readonly int $assignment_id,
		public readonly SaleState $state,
		public readonly int $flags,
		public readonly ?string $access_until,
		public readonly string $created_at,
		public readonly string $updated_at
	) {}

	public static function from_row( array $r ): self {
		$grants = json_decode( (string) ( $r['grant_ids'] ?? '' ), true );
		return new self(
			(int) $r['id'],
			(int) $r['order_item_id'],
			(int) $r['order_id'],
			(int) $r['user_id'],
			(int) $r['offer_id'],
			max( 1, (int) $r['qty'] ),
			is_array( $grants ) ? array_values( array_map( 'intval', $grants ) ) : array(),
			(int) $r['assignment_id'],
			SaleState::tryFrom( (int) $r['state'] ) ?? SaleState::CANCELLED,
			(int) $r['flags'],
			null === $r['access_until'] ? null : (string) $r['access_until'],
			(string) $r['created_at'],
			(string) $r['updated_at']
		);
	}

	public function is_granted(): bool {
		return SaleState::GRANTED === $this->state;
	}
}
