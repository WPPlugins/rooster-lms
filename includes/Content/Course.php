<?php

namespace RoosterLMS\Content;

defined( 'ABSPATH' ) || exit;

final class Course {

	public function __construct(
		public readonly int $id,
		public readonly int $home_post_id,
		public readonly CourseVisibility $visibility,
		public readonly EnrolPolicy $enrol_policy,
		public readonly CompletionRule $completion_rule,
		public readonly int $completion_percent,
		public readonly bool $sequential,
		public readonly ?int $validity_days,
		public readonly ObjectState $state,
		public readonly ?int $certificate_tpl_id = null,
		public readonly int $prereq_count = 0,
		public readonly Delivery $delivery = Delivery::SELF_PACED,
		public readonly int $capacity = 0,
		public readonly int $venue_id = 0,
		public readonly int $edition_of = 0,
		public readonly bool $attendance_required = false,
		public readonly ?string $available_from = null,
		public readonly int $level_id = 0,
		public readonly string $duration_label = '',
		public readonly string $video_duration_label = '',
		public readonly bool $is_featured = false,
		public readonly int $badge_id = 0,
		public readonly ?string $badge_from = null,
		public readonly ?string $badge_until = null,
		public readonly int $coming_soon_flags = 0,
		public readonly int $qa_mode = 0,
		public readonly int $reviews_mode = 0,
		public readonly string $page_template = '',
		public readonly int $grade_scale_id = 0,
		public readonly int $meeting_links = 0,
		public readonly int $qa_private = 0,
		public readonly ?string $archived_at = null,
		public readonly string $code = '',
		public readonly int $length_minutes = 0
	) {}

	public static function from_row( array $row ): self {
		return new self(
			(int) $row['id'],
			(int) $row['home_post_id'],
			CourseVisibility::tryFrom( (int) $row['visibility'] ) ?? CourseVisibility::PUBLIC,
			EnrolPolicy::tryFrom( (int) $row['enrol_policy'] ) ?? EnrolPolicy::GRANTED,
			CompletionRule::tryFrom( (int) $row['completion_rule'] ) ?? CompletionRule::ALL_REQUIRED,
			max( 1, min( 100, (int) $row['completion_percent'] ) ),
			(bool) (int) $row['sequential'],
			null === $row['validity_days'] ? null : (int) $row['validity_days'],
			ObjectState::tryFrom( (int) $row['state'] ) ?? ObjectState::DRAFT,
			isset( $row['certificate_tpl_id'] ) ? (int) $row['certificate_tpl_id'] : null,
			(int) ( $row['prereq_count'] ?? 0 ),
			Delivery::tryFrom( (int) ( $row['delivery'] ?? 1 ) ) ?? Delivery::SELF_PACED,
			(int) ( $row['capacity'] ?? 0 ),
			(int) ( $row['venue_id'] ?? 0 ),
			(int) ( $row['edition_of'] ?? 0 ),
			1 === (int) ( $row['attendance_required'] ?? 0 ),
			isset( $row['available_from'] ) ? (string) $row['available_from'] : null,
			(int) ( $row['level_id'] ?? 0 ),
			(string) ( $row['duration_label'] ?? '' ),
			(string) ( $row['video_duration_label'] ?? '' ),
			1 === (int) ( $row['is_featured'] ?? 0 ),
			(int) ( $row['badge_id'] ?? 0 ),
			isset( $row['badge_from'] ) ? (string) $row['badge_from'] : null,
			isset( $row['badge_until'] ) ? (string) $row['badge_until'] : null,
			(int) ( $row['coming_soon_flags'] ?? 0 ),
			(int) ( $row['qa_mode'] ?? 0 ),
			(int) ( $row['reviews_mode'] ?? 0 ),
			(string) ( $row['page_template'] ?? '' ),
			(int) ( $row['grade_scale_id'] ?? 0 ),
			(int) ( $row['meeting_links'] ?? 0 ),
			(int) ( $row['qa_private'] ?? 0 ),
			isset( $row['archived_at'] ) ? (string) $row['archived_at'] : null,
			(string) ( $row['code'] ?? '' ),
			(int) ( $row['length_minutes'] ?? 0 )
		);
	}

	public function is_active(): bool {
		return ObjectState::ACTIVE === $this->state;
	}

	public function is_archived(): bool {
		return ObjectState::ARCHIVED === $this->state;
	}

	public function is_coming_soon( string $now ): bool {
		if ( 0 === ( $this->coming_soon_flags & 1 ) ) {
			return false;
		}
		return null === $this->available_from || $this->available_from > $now;
	}

	public function badge_active( string $now ): bool {
		return $this->badge_id > 0 && ( null === $this->badge_from || $this->badge_from <= $now ) && ( null === $this->badge_until || $now < $this->badge_until );
	}
}
