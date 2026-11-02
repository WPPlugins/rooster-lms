<?php

namespace RoosterLMS\Orgs;

defined( 'ABSPATH' ) || exit;

final class Offering {

	public const OPEN = 1;

	public const CLOSED = 2;

	public const ARCHIVED = 3;

	public function __construct(
		public readonly int $id,
		public readonly int $org_id,
		public readonly int $unit_id,
		public readonly int $course_id,
		public readonly int $cohort_id,
		public readonly int $period_id,
		public readonly int $stage_id,
		public readonly string $name,
		public readonly string $starts_at,
		public readonly string $ends_at,
		public readonly int $state,
		public readonly ?string $closed_at = null,
		public readonly int $run_id = 0,
		public readonly int $created_by = 0,
		public readonly string $created_at = '',
		public readonly string $updated_at = ''
	) {}

	public static function from_row( array $r ): self {
		return new self(
			(int) $r['id'],
			(int) $r['org_id'],
			(int) $r['unit_id'],
			(int) $r['course_id'],
			(int) $r['cohort_id'],
			(int) $r['period_id'],
			(int) $r['stage_id'],
			(string) $r['name'],
			(string) $r['starts_at'],
			(string) $r['ends_at'],
			(int) $r['state'],
			isset( $r['closed_at'] ) ? (string) $r['closed_at'] : null,
			(int) ( $r['run_id'] ?? 0 ),
			(int) ( $r['created_by'] ?? 0 ),
			(string) ( $r['created_at'] ?? '' ),
			(string) ( $r['updated_at'] ?? '' )
		);
	}

	public function is_open(): bool {
		return self::OPEN === $this->state;
	}

	public function state_slug(): string {
		return self::slug( $this->state );
	}

	public static function slug( int $state ): string {
		return match ( $state ) {
			self::CLOSED => 'closed',
			self::ARCHIVED => 'archived',
			default => 'open',
		};
	}

	public static function state_of( string $slug ): int {
		return match ( $slug ) {
			'open' => self::OPEN,
			'closed' => self::CLOSED,
			'archived' => self::ARCHIVED,
			default => 0,
		};
	}

	public static function label( int $state ): string {
		return match ( $state ) {
			self::CLOSED => __( 'Closed', 'rooster-lms' ),
			self::ARCHIVED => __( 'Archived', 'rooster-lms' ),
			default => _x( 'Open', 'offering state', 'rooster-lms' ),
		};
	}

	public function to_array(): array {
		return array(
			'id'         => $this->id,
			'org_id'     => $this->org_id,
			'unit_id'    => $this->unit_id,
			'course_id'  => $this->course_id,
			'cohort_id'  => $this->cohort_id,
			'period_id'  => $this->period_id,
			'stage_id'   => $this->stage_id,
			'name'       => $this->name,
			'starts_at'  => $this->starts_at,
			'ends_at'    => $this->ends_at,
			'state'      => $this->state_slug(),
			'closed_at'  => $this->closed_at,
			'run_id'     => $this->run_id,
			'created_at' => $this->created_at,
		);
	}
}
