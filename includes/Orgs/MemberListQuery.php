<?php

namespace RoosterLMS\Orgs;

defined( 'ABSPATH' ) || exit;

final class MemberListQuery {

	public function __construct(
		public readonly string $search = '',
		public readonly int $role_mask = 0,
		public readonly int $page = 1,
		public readonly int $per_page = 50,
		public readonly int $job_role_id = 0,
		public readonly int $location_id = 0,
		public readonly string $staff_status = '',
		public readonly string $orderby = 'name',
		public readonly string $order = 'asc',
		public readonly ?int $known_total = null,
		public readonly array $job_role_ids = array(),
		public readonly array $location_ids = array(),
		public readonly array $staff_statuses = array(),
		public readonly array $unit_ids = array(),
		public readonly bool $has_extras = false,
		public readonly array $fields = array(),
		public readonly bool $incomplete = false,
		public readonly bool $with_fields = false,
		public readonly bool $flag_incomplete = false
	) {}

	public function job_role_list(): array {
		return self::ids( array_merge( array( $this->job_role_id ), $this->job_role_ids ) );
	}

	public function location_list(): array {
		return self::ids( array_merge( array( $this->location_id ), $this->location_ids ) );
	}

	public function unit_list(): array {
		return self::ids( array_merge( array( $this->location_id ), $this->location_ids, $this->unit_ids ) );
	}

	public function staff_list(): array {
		return self::keys( array_merge( array( $this->staff_status ), $this->staff_statuses ) );
	}

	public static function ids( array $ids ): array {
		$out = array();
		foreach ( $ids as $id ) {
			$id = is_numeric( $id ) ? (int) $id : 0;
			if ( $id > 0 && ! in_array( $id, $out, true ) ) {
				$out[] = $id;
			}
		}
		return array_slice( $out, 0, \RoosterLMS\UI\TableQuery::MULTI_MAX );
	}

	public static function keys( array $keys ): array {
		$out = array();
		foreach ( $keys as $key ) {
			if ( is_string( $key ) && '' !== $key && ! in_array( $key, $out, true ) ) {
				$out[] = $key;
			}
		}
		return array_slice( $out, 0, \RoosterLMS\UI\TableQuery::MULTI_MAX );
	}
}
