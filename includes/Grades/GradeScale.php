<?php

namespace RoosterLMS\Grades;

defined( 'ABSPATH' ) || exit;

final class GradeScale {

	public function __construct(
		public readonly int $id,
		public readonly string $name,
		public readonly int $state,
		public readonly bool $is_default,
		public readonly array $bands
	) {}

	public function band_of( float $percent ): ?array {
		$found = null;
		foreach ( $this->bands as $band ) {
			if ( $percent + 0.005 >= $band['min_percent'] ) {
				$found = $band;
			}
		}
		return $found;
	}

	public function to_array(): array {
		return array(
			'id'         => $this->id,
			'name'       => $this->name,
			'state'      => 3 === $this->state ? 'archived' : 'active',
			'is_default' => $this->is_default,
			'bands'      => array_map(
				static fn( array $b ): array => array(
					'id'          => $b['id'],
					'min_percent' => $b['min_percent'],
					'label'       => $b['label'],
					'points'      => $b['points'],
				),
				$this->bands
			),
		);
	}
}
