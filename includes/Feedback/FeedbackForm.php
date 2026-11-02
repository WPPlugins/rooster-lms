<?php

namespace RoosterLMS\Feedback;

defined( 'ABSPATH' ) || exit;

final class FeedbackForm {

	public const ACTIVE = 1;

	public const ARCHIVED = 2;

	public function __construct(
		public readonly int $id,
		public readonly int $unit_id,
		public readonly int $org_id,
		public readonly int $course_id,
		public readonly int $scope,
		public readonly FeedbackPrivacy $privacy,
		public readonly bool $editable,
		public readonly int $position,
		public readonly int $state,
		public readonly int $category_id = 0
	) {}

	public static function from_row( array $row ): self {
		return new self(
			(int) $row['id'],
			(int) $row['unit_id'],
			(int) $row['org_id'],
			(int) $row['course_id'],
			(int) $row['scope'],
			FeedbackPrivacy::tryFrom( (int) $row['privacy'] ) ?? FeedbackPrivacy::CONFIDENTIAL,
			1 === (int) $row['editable'],
			(int) $row['position'],
			(int) $row['state'],
			(int) ( $row['category_id'] ?? 0 )
		);
	}

	public function covers( FeedbackScope $scope ): bool {
		return $scope->in( $this->scope );
	}

	public function is_active(): bool {
		return self::ACTIVE === $this->state;
	}

	public function is_quiz_end(): bool {
		return 0 !== ( $this->scope & FeedbackScope::QUIZ_END );
	}

	public function to_array(): array {
		return array(
			'id'        => $this->id,
			'unit_id'   => $this->unit_id,
			'org_id'    => $this->org_id,
			'course_id' => $this->course_id,
			'category_id' => $this->category_id,
			'scope'     => FeedbackScope::slugs_of( $this->scope ),
			'privacy'   => $this->privacy->slug(),
			'editable'  => $this->editable,
			'position'  => $this->position,
			'state'     => self::ACTIVE === $this->state ? 'active' : 'archived',
		);
	}
}
