<?php

namespace RoosterLMS\Progress;

use RoosterLMS\Content\CompletionRule;
use RoosterLMS\Content\Course;

defined( 'ABSPATH' ) || exit;

final class CompletionEngine {

	public function evaluate( Course $course, int $done_required, int $total_required, ProgressStatus $previous, bool $started, ?bool $final_passed = null ): array {
		$total   = max( 0, $total_required );
		$done    = max( 0, min( $done_required, $total ) );
		$percent = self::percent( $done, $total );

		$met = match ( $course->completion_rule ) {
			CompletionRule::PERCENT => $total > 0 && $percent >= $course->completion_percent,
			CompletionRule::FINAL_QUIZ => null === $final_passed ? $total > 0 && $done === $total : true === $final_passed,
			default => $total > 0 && $done === $total,
		};

		if ( $met || ProgressStatus::COMPLETED === $previous ) {
			$status = ProgressStatus::COMPLETED;
		} elseif ( $done > 0 || $started ) {
			$status = ProgressStatus::IN_PROGRESS;
		} else {
			$status = ProgressStatus::NOT_STARTED;
		}
		return array(
			'status'  => $status,
			'percent' => $percent,
		);
	}

	public static function percent( int $done, int $total ): int {
		$total = max( 0, $total );
		$done  = max( 0, min( $done, $total ) );
		return $total > 0 ? intdiv( $done * 100, $total ) : 0;
	}
}
