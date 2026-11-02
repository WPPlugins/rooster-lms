<?php

namespace RoosterLMS\Orgs;

defined( 'ABSPATH' ) || exit;

final class Cohort {

	public const ACTIVE = 1;

	public const ARCHIVED = 2;

	public function __construct(
		public readonly int $id,
		public readonly int $org_id,
		public readonly int $course_id,
		public readonly string $name,
		public readonly string $starts_at,
		public readonly string $ends_at,
		public readonly int $state,
		public readonly int $kind = 1,
		public readonly int $unit_id = 0,
		public readonly int $programme_id = 0
	) {}

	public static function from_row( array $r ): self {
		return new self(
			(int) $r['id'],
			(int) $r['org_id'],
			(int) $r['course_id'],
			(string) $r['name'],
			(string) $r['starts_at'],
			(string) $r['ends_at'],
			(int) $r['state'],
			(int) ( $r['kind'] ?? CohortKind::COURSE_INTAKE->value ),
			(int) ( $r['unit_id'] ?? 0 ),
			(int) ( $r['programme_id'] ?? 0 )
		);
	}

	public function is_active(): bool {
		return self::ACTIVE === $this->state;
	}

	public function is_programme(): bool {
		return CohortKind::PROGRAMME->value === $this->kind;
	}

	public function kind(): CohortKind {
		return CohortKind::tryFrom( $this->kind ) ?? CohortKind::COURSE_INTAKE;
	}

	public function with( string $name, string $starts_at, string $ends_at, int $state ): self {
		return new self( $this->id, $this->org_id, $this->course_id, $name, $starts_at, $ends_at, $state, $this->kind, $this->unit_id, $this->programme_id );
	}

	public function to_array(): array {
		return array(
			'id'           => $this->id,
			'org_id'       => $this->org_id,
			'course_id'    => $this->course_id,
			'name'         => $this->name,
			'starts_at'    => $this->starts_at,
			'ends_at'      => $this->ends_at,
			'state'        => self::ACTIVE === $this->state ? 'active' : 'archived',
			'kind'         => $this->kind()->slug(),
			'unit_id'      => $this->unit_id,
			'programme_id' => $this->programme_id,
		);
	}
}
