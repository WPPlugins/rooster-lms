<?php

namespace RoosterLMS\Progress;

use RoosterLMS\I18n\Format;

defined( 'ABSPATH' ) || exit;

final class ProgressSnapshot {

	public function __construct(
		public readonly int $user_id,
		public readonly int $course_id,
		public readonly int $cycle,
		public readonly ProgressStatus $status,
		public readonly int $percent,
		public readonly int $items_done,
		public readonly int $items_total,
		public readonly ?string $started_at,
		public readonly ?string $completed_at,
		public readonly ?string $last_activity_at
	) {}

	public static function empty( int $user_id, int $course_id ): self {
		return new self( $user_id, $course_id, 1, ProgressStatus::NOT_STARTED, 0, 0, 0, null, null, null );
	}

	public static function from_row( array $row ): self {
		return new self(
			(int) $row['user_id'],
			(int) $row['course_id'],
			(int) $row['cycle'],
			ProgressStatus::tryFrom( (int) $row['status'] ) ?? ProgressStatus::NOT_STARTED,
			(int) $row['percent'],
			(int) $row['items_done'],
			(int) $row['items_total'],
			isset( $row['started_at'] ) ? (string) $row['started_at'] : null,
			isset( $row['completed_at'] ) ? (string) $row['completed_at'] : null,
			isset( $row['last_activity_at'] ) ? (string) $row['last_activity_at'] : null
		);
	}

	public static function items_label( int $done, int $total ): string {
		return sprintf(
			/* translators: 1: lessons completed, 2: lessons in the course. */
			_n( '%1$s of %2$s lesson completed', '%1$s of %2$s lessons completed', $total, 'rooster-lms' ),
			Format::number( $done ),
			Format::number( $total )
		);
	}

	public function to_array(): array {
		return array(
			'status'           => $this->status->slug(),
			'percent'          => $this->percent,
			'percent_label'    => Format::percent( $this->percent ),
			'width'            => $this->percent . '%',
			'items_done'       => $this->items_done,
			'items_total'      => $this->items_total,
			'items_label'      => self::items_label( $this->items_done, $this->items_total ),
			'started_at'       => $this->started_at,
			'completed_at'     => $this->completed_at,
			'last_activity_at' => $this->last_activity_at,
		);
	}

	public function with_scope( ?ScopedView $scope ): array {
		$out = $this->to_array();
		if ( null !== $scope ) {
			$out['scope'] = $scope->to_array();
		}
		return $out;
	}
}
