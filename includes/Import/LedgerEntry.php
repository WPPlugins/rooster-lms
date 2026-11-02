<?php

namespace RoosterLMS\Import;

defined( 'ABSPATH' ) || exit;

final class LedgerEntry {

	public function __construct(
		public readonly string $source_type,
		public readonly string $source_key,
		public readonly ImportObject $object_type,
		public readonly int $object_id,
		public readonly int $run_id,
		public readonly string $checksum,
		public readonly LedgerMode $mode,
		public readonly ?array $prev
	) {}

	public static function from_row( array $row ): self {
		$prev = isset( $row['prev_json'] ) && is_string( $row['prev_json'] ) ? json_decode( $row['prev_json'], true ) : null;
		return new self(
			(string) $row['source_type'],
			(string) $row['source_key'],
			ImportObject::tryFrom( (int) $row['object_type'] ) ?? ImportObject::SETTING,
			(int) $row['object_id'],
			(int) $row['run_id'],
			(string) $row['checksum'],
			LedgerMode::tryFrom( (int) $row['mode'] ) ?? LedgerMode::COPIED,
			is_array( $prev ) ? $prev : null
		);
	}
}
