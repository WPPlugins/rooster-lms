<?php

namespace RoosterLMS\Persons;

defined( 'ABSPATH' ) || exit;

final class PersonLink {

	public function __construct(
		public readonly int $id,
		public readonly int $person_id,
		public readonly PersonTarget $target_type,
		public readonly int $target_id,
		public readonly int $role_id,
		public readonly string $label,
		public readonly int $position,
		public readonly ?string $starts_on,
		public readonly ?string $ends_on,
		public readonly LinkState $state,
		public readonly string $created_at,
	) {}

	public static function from_row( array $row ): ?self {
		$type = PersonTarget::tryFrom( (int) ( $row['target_type'] ?? 0 ) );
		if ( null === $type ) {
			return null;
		}
		return new self(
			(int) $row['id'],
			(int) $row['person_id'],
			$type,
			(int) $row['target_id'],
			(int) ( $row['role_id'] ?? 0 ),
			(string) ( $row['label'] ?? '' ),
			(int) ( $row['position'] ?? 0 ),
			self::date( $row['starts_on'] ?? null ),
			self::date( $row['ends_on'] ?? null ),
			LinkState::tryFrom( (int) ( $row['state'] ?? 0 ) ) ?? LinkState::ACTIVE,
			(string) ( $row['created_at'] ?? '' ),
		);
	}

	public static function date( $value ): ?string {
		return is_string( $value ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) && '0000-00-00' !== $value ? $value : null;
	}

	public function is_current( string $today ): bool {
		return LinkState::ACTIVE === $this->state && ( null === $this->starts_on || $this->starts_on <= $today ) && ( null === $this->ends_on || $this->ends_on >= $today );
	}

	public function is_former( string $today ): bool {
		return null !== $this->ends_on && $this->ends_on < $today;
	}

	public function to_array(): array {
		return array(
			'id'          => $this->id,
			'person_id'   => $this->person_id,
			'target_type' => $this->target_type->slug(),
			'target_id'   => $this->target_id,
			'role_id'     => $this->role_id,
			'label'       => $this->label,
			'position'    => $this->position,
			'starts_on'   => $this->starts_on,
			'ends_on'     => $this->ends_on,
			'state'       => $this->state->slug(),
		);
	}
}
