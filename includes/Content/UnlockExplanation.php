<?php

namespace RoosterLMS\Content;

use RoosterLMS\Enrolment\AccessReason;

defined( 'ABSPATH' ) || exit;

final class UnlockExplanation {

	public function __construct(
		public readonly int $item_id,
		public readonly int $course_id,
		public readonly bool $locked,
		public readonly ?AccessReason $reason,
		public readonly bool $preview,
		public readonly array $steps
	) {}

	public function step( UnlockCondition $kind ): ?UnlockStep {
		foreach ( $this->steps as $step ) {
			if ( $kind === $step->kind ) {
				return $step;
			}
		}
		return null;
	}

	public function start_item(): int {
		$explanation = $this;
		$seen        = array();
		while ( ! isset( $seen[ $explanation->item_id ] ) ) {
			$seen[ $explanation->item_id ] = true;
			$previous                      = $explanation->step( UnlockCondition::PREVIOUS );
			if ( null === $previous ) {
				return 0;
			}
			if ( null === $previous->then ) {
				return $previous->item_id;
			}
			$explanation = $previous->then;
		}
		return 0;
	}
}
