<?php

namespace RoosterLMS\Orgs;

defined( 'ABSPATH' ) || exit;

final class RegistrationResult {

	public const OUTCOMES = array( 'created', 'updated', 'unchanged', 'exists_elsewhere', 'protected', 'own_manager', 'invalid', 'skipped', 'moved', 'added' );

	public function __construct(
		public readonly string $outcome,
		public readonly int $user_id,
		public readonly array $problems,
		public readonly int $unit_id = 0,
		public readonly array $unit_path = array(),
		public readonly string $unit_label = '',
		public readonly array $manages = array(),
		public readonly array $teaches = array(),
		public readonly int $roles_before = 0,
		public readonly int $roles_after = 0,
		public readonly array $unit_ids = array(),
		public readonly int $ends = 0
	) {}

	public function with( string $outcome, int $user_id, array $problems ): self {
		return new self( $outcome, $user_id, array_values( $problems ), $this->unit_id, $this->unit_path, $this->unit_label, $this->manages, $this->teaches, $this->roles_before, $this->roles_after, $this->unit_ids, $this->ends );
	}

	public function with_ends( int $ends ): self {
		return new self( $this->outcome, $this->user_id, $this->problems, $this->unit_id, $this->unit_path, $this->unit_label, $this->manages, $this->teaches, $this->roles_before, $this->roles_after, $this->unit_ids, max( 0, $ends ) );
	}

	public function with_roles( int $before, int $after ): self {
		return new self( $this->outcome, $this->user_id, $this->problems, $this->unit_id, $this->unit_path, $this->unit_label, $this->manages, $this->teaches, $before, $after, $this->unit_ids, $this->ends );
	}

	public function role_changes(): array {
		if ( $this->roles_before <= 0 || $this->roles_after <= 0 ) {
			return array(
				'added'   => array(),
				'removed' => array(),
			);
		}
		return array(
			'added'   => MemberRole::slugs( $this->roles_after & ~$this->roles_before ),
			'removed' => MemberRole::slugs( $this->roles_before & ~$this->roles_after ),
		);
	}

	public static function typed( string $outcome, int $user_id, array $problems, StaffRow $row ): self {
		$segments = self::typed_segments( $row );
		return new self(
			$outcome,
			$user_id,
			array_values( $problems ),
			0,
			$segments,
			self::join( $segments ),
			self::typed_entries( $row->manages ),
			self::typed_entries( $row->teaches )
		);
	}

	public static function typed_segments( StaffRow $row ): array {
		if ( array() !== $row->unit_path ) {
			return array_values( array_map( static fn( $s ): string => trim( (string) $s ), $row->unit_path ) );
		}
		$location = trim( $row->location );
		return '' === $location ? array() : array( $location );
	}

	public static function typed_entries( array $entries ): array {
		$out = array();
		foreach ( $entries as $entry ) {
			$entry = trim( (string) $entry );
			if ( '' !== $entry ) {
				$out[] = array(
					'id'    => 0,
					'label' => $entry,
				);
			}
		}
		return $out;
	}

	public static function join( array $segments ): string {
		return implode( ' / ', array_values( array_filter( $segments, static fn( string $s ): bool => '' !== $s ) ) );
	}

	public function shape(): array {
		$out = array(
			'unit_path'  => array_values( $this->unit_path ),
			'unit_id'    => $this->unit_id,
			'unit_label' => $this->unit_label,
			'manages'    => array_values( $this->manages ),
			'teaches'    => array_values( $this->teaches ),
			'unit_ids'   => array_values( array_map( 'intval', $this->unit_ids ) ),
		);
		if ( 'moved' === $this->outcome ) {
			$out['ends'] = $this->ends;
		}
		return $out;
	}
}
