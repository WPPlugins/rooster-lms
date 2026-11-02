<?php

namespace RoosterLMS\Skills;

defined( 'ABSPATH' ) || exit;

final class Skill {

	public function __construct(
		public readonly int $id,
		public readonly string $uuid,
		public readonly int $parent_id,
		public readonly string $slug,
		public readonly string $name,
		public readonly string $code,
		public readonly string $framework,
		public readonly string $level_label,
		public readonly ?int $default_time_sec,
		public readonly ?float $mastery_theta,
		public readonly SkillState $state,
		public readonly int $position,
		public readonly string $created_at,
		public readonly string $updated_at
	) {}

	public static function from_row( array $row ): self {
		return new self(
			(int) $row['id'],
			(string) $row['uuid'],
			(int) $row['parent_id'],
			(string) $row['slug'],
			(string) $row['name'],
			(string) $row['code'],
			(string) $row['framework'],
			(string) $row['level_label'],
			null === $row['default_time_sec'] ? null : (int) $row['default_time_sec'],
			null === $row['mastery_theta'] ? null : (float) $row['mastery_theta'],
			SkillState::tryFrom( (int) $row['state'] ) ?? SkillState::ACTIVE,
			(int) $row['position'],
			(string) $row['created_at'],
			(string) $row['updated_at']
		);
	}

	public function is_active(): bool {
		return SkillState::ACTIVE === $this->state;
	}

	public function to_array( string $name = '' ): array {
		return array(
			'id'               => $this->id,
			'uuid'             => $this->uuid,
			'parent_id'        => $this->parent_id,
			'slug'             => $this->slug,
			'name'             => '' !== $name ? $name : $this->name,
			'stored_name'      => $this->name,
			'code'             => $this->code,
			'framework'        => $this->framework,
			'level_label'      => $this->level_label,
			'default_time_sec' => $this->default_time_sec,
			'mastery_theta'    => $this->mastery_theta,
			'state'            => $this->state->slug(),
			'archived'         => SkillState::ARCHIVED === $this->state,
			'position'         => $this->position,
		);
	}
}
