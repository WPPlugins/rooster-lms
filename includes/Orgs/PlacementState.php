<?php

namespace RoosterLMS\Orgs;

defined( 'ABSPATH' ) || exit;

final class PlacementState {

	public readonly array $before;

	public readonly int $before_primary;

	public function __construct(
		public readonly int $org_id,
		public readonly int $user_id,
		public int $primary,
		public array $extras,
		public readonly bool $learner,
		public readonly array $pools
	) {
		$this->before         = $this->units();
		$this->before_primary = $primary;
	}

	public function units(): array {
		$out = $this->primary > 0 ? array( $this->primary ) : array();
		foreach ( $this->extras as $extra ) {
			if ( ! in_array( $extra->unit_id, $out, true ) ) {
				$out[] = $extra->unit_id;
			}
		}
		return $out;
	}

	public function holds( int $unit_id ): bool {
		return in_array( $unit_id, $this->units(), true );
	}
}
