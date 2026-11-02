<?php

namespace RoosterLMS\Progress;

use RoosterLMS\I18n\Format;

defined( 'ABSPATH' ) || exit;

final class ScopedView {

	public function __construct(
		public readonly int $user_id,
		public readonly int $course_id,
		public readonly int $items_done,
		public readonly int $items_total
	) {}

	public function percent(): int {
		return CompletionEngine::percent( $this->items_done, $this->items_total );
	}

	public function counts(): bool {
		return $this->items_total > 0;
	}

	public static function note(): string {
		return __( 'Progress over the parts you have', 'rooster-lms' );
	}

	public function label(): string {
		return sprintf(
			/* translators: %s: a percentage, e.g. "100 %". */
			__( 'in scope %s', 'rooster-lms' ),
			Format::percent( $this->percent() )
		);
	}

	public function to_array(): array {
		$percent = $this->percent();
		return array(
			'items_done'    => $this->items_done,
			'items_total'   => $this->items_total,
			'items_label'   => ProgressSnapshot::items_label( $this->items_done, $this->items_total ),
			'percent'       => $percent,
			'percent_label' => Format::percent( $percent ),
			'width'         => $percent . '%',
			'note'          => self::note(),
		);
	}
}
