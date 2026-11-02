<?php

namespace RoosterLMS\Orgs;

defined( 'ABSPATH' ) || exit;

final class Placement {

	public function __construct(
		public readonly int $id,
		public readonly int $org_id,
		public readonly int $user_id,
		public readonly int $unit_id,
		public readonly bool $open,
		public readonly string $joined_at,
		public readonly ?string $left_at = null,
		public readonly int $added_by = 0,
		public readonly ?int $ended_by = null
	) {}

	public static function from_row( array $row ): self {
		return new self(
			(int) $row['id'],
			(int) $row['org_id'],
			(int) $row['user_id'],
			(int) $row['unit_id'],
			isset( $row['open_slot'] ),
			(string) ( $row['joined_at'] ?? '' ),
			isset( $row['left_at'] ) ? (string) $row['left_at'] : null,
			(int) ( $row['added_by'] ?? 0 ),
			isset( $row['ended_by'] ) ? (int) $row['ended_by'] : null
		);
	}
}
