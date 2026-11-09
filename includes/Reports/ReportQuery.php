<?php

namespace RoosterLMS\Reports;

use RoosterLMS\Orgs\MemberListQuery;

defined( 'ABSPATH' ) || exit;

final class ReportQuery {

	public const UNIT_MAX = 500;

	public function __construct(
		public readonly int $org_id,
		public readonly int $course_id = 0,
		public readonly ?\RoosterLMS\Progress\ProgressStatus $status = null,
		public readonly string $search = '',
		public readonly string $orderby = 'name',
		public readonly string $order = 'asc',
		public readonly int $page = 1,
		public readonly int $per_page = 50,
		public readonly string $lang = '',
		public readonly int $job_role_id = 0,
		public readonly int $location_id = 0,
		public readonly string $staff_status = '',
		public readonly int $user_id = 0,
		public readonly bool $not_assigned = false,
		public readonly ?ReportCounts $known_counts = null,
		public readonly ?int $known_total = null,
		public readonly array $course_ids = array(),
		public readonly array $statuses = array(),
		public readonly array $user_ids = array(),
		public readonly array $job_role_ids = array(),
		public readonly array $location_ids = array(),
		public readonly array $staff_statuses = array(),
		public readonly array $unit_ids = array(),
		public readonly bool $former = false
	) {}

	public function has_member_filter(): bool {
		return array() !== $this->job_role_list() || array() !== $this->unit_list() || array() !== $this->staff_list();
	}

	public function course_list(): array {
		return MemberListQuery::ids( array_merge( array( $this->course_id ), $this->course_ids ) );
	}

	public function status_list(): array {
		$chosen = array_merge( null === $this->status ? array() : array( $this->status ), $this->statuses );
		return array_values( array_filter( \RoosterLMS\Progress\ProgressStatus::cases(), static fn( $one ): bool => in_array( $one, $chosen, true ) ) );
	}

	public function user_list(): array {
		return MemberListQuery::ids( array_merge( array( $this->user_id ), $this->user_ids ) );
	}

	public function job_role_list(): array {
		return MemberListQuery::ids( array_merge( array( $this->job_role_id ), $this->job_role_ids ) );
	}

	public function location_list(): array {
		return MemberListQuery::ids( array_merge( array( $this->location_id ), $this->location_ids ) );
	}

	public function unit_list(): array {
		return self::unit_ids_of( array_merge( $this->location_list(), $this->unit_ids ) );
	}

	public function staff_list(): array {
		return MemberListQuery::keys( array_merge( array( $this->staff_status ), $this->staff_statuses ) );
	}

	public function to_array(): array {
		return array(
			'org_id'       => $this->org_id,
			'course_id'    => $this->course_id,
			'status'       => null === $this->status ? null : $this->status->value,
			'search'       => $this->search,
			'orderby'      => $this->orderby,
			'order'        => $this->order,
			'lang'         => $this->lang,
			'job_role_id'  => $this->job_role_id,
			'location_id'  => $this->location_id,
			'staff_status' => $this->staff_status,
			'user_id'      => $this->user_id,
			'not_assigned' => $this->not_assigned,
			'former'       => $this->former,
			'lists'        => array_filter(
				array(
					'course_ids'     => $this->course_list(),
					'statuses'       => array_map( static fn( $s ): int => $s->value, $this->status_list() ),
					'user_ids'       => $this->user_list(),
					'job_role_ids'   => $this->job_role_list(),
					'location_ids'   => $this->location_list(),
					'staff_statuses' => $this->staff_list(),
					'unit_ids'       => self::unit_ids_of( $this->unit_ids ),
				)
			),
		);
	}

	public static function from_array( array $data ): self {
		$lists    = is_array( $data['lists'] ?? null ) ? $data['lists'] : array();
		$list     = static fn( string $key ): array => is_array( $lists[ $key ] ?? null ) ? $lists[ $key ] : array();
		$statuses = array();
		foreach ( $list( 'statuses' ) as $value ) {
			$status = is_numeric( $value ) ? \RoosterLMS\Progress\ProgressStatus::tryFrom( (int) $value ) : null;
			if ( null !== $status ) {
				$statuses[] = $status;
			}
		}
		return new self(
			(int) ( $data['org_id'] ?? 0 ),
			(int) ( $data['course_id'] ?? 0 ),
			isset( $data['status'] ) ? \RoosterLMS\Progress\ProgressStatus::tryFrom( (int) $data['status'] ) : null,
			(string) ( $data['search'] ?? '' ),
			(string) ( $data['orderby'] ?? 'name' ),
			(string) ( $data['order'] ?? 'asc' ),
			1,
			50,
			(string) ( $data['lang'] ?? '' ),
			(int) ( $data['job_role_id'] ?? 0 ),
			(int) ( $data['location_id'] ?? 0 ),
			(string) ( $data['staff_status'] ?? '' ),
			max( 0, (int) ( $data['user_id'] ?? 0 ) ),
			! empty( $data['not_assigned'] ),
			null,
			null,
			MemberListQuery::ids( $list( 'course_ids' ) ),
			$statuses,
			MemberListQuery::ids( $list( 'user_ids' ) ),
			MemberListQuery::ids( $list( 'job_role_ids' ) ),
			MemberListQuery::ids( $list( 'location_ids' ) ),
			MemberListQuery::keys( $list( 'staff_statuses' ) ),
			self::unit_ids_of( $list( 'unit_ids' ) ),
			! empty( $data['former'] )
		);
	}

	private static function unit_ids_of( array $ids ): array {
		$out = array();
		foreach ( $ids as $id ) {
			$id = is_numeric( $id ) ? (int) $id : 0;
			if ( $id > 0 ) {
				$out[ $id ] = $id;
			}
		}
		ksort( $out );
		return array_slice( array_values( $out ), 0, self::UNIT_MAX );
	}
}
