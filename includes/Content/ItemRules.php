<?php

namespace RoosterLMS\Content;

use RoosterLMS\Assessment\QuizCompletion;

defined( 'ABSPATH' ) || exit;

final class ItemRules {

	public function __construct(
		public readonly UnlockRule $unlock = UnlockRule::NONE,
		public readonly ?int $days = null,
		public readonly ?string $at = null,
		public readonly QuizCompletion $quiz_completion = QuizCompletion::PASS
	) {}

	public static function from_row( array $row ): self {
		return new self(
			UnlockRule::tryFrom( (int) ( $row['unlock_rule'] ?? 0 ) ) ?? UnlockRule::NONE,
			isset( $row['unlock_days'] ) ? (int) $row['unlock_days'] : null,
			isset( $row['unlock_at'] ) && '' !== (string) $row['unlock_at'] ? (string) $row['unlock_at'] : null,
			QuizCompletion::tryFrom( (int) ( $row['quiz_completion'] ?? 1 ) ) ?? QuizCompletion::PASS
		);
	}

	public function opens_at( ?string $enrolled_at ): ?string {
		if ( UnlockRule::ON_DATE === $this->unlock ) {
			return $this->at;
		}
		if ( UnlockRule::DAYS_AFTER_ENROLMENT !== $this->unlock || null === $this->days || null === $enrolled_at || '' === $enrolled_at ) {
			return null;
		}
		$time = strtotime( $enrolled_at . ' UTC' );
		return false === $time ? null : gmdate( 'Y-m-d H:i:s', $time + $this->days * DAY_IN_SECONDS );
	}

	public function equals( ItemRules $other ): bool {
		return $this->unlock === $other->unlock && $this->days === $other->days && $this->at === $other->at && $this->quiz_completion === $other->quiz_completion;
	}
}
