<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Progress\ProgressRepository;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class LearnerView {

	private array $known = array();

	public function remember( int $attempt_id, bool $may ): void {
		$this->known[ $attempt_id ] = $may;
	}

	public function attempt( Attempt $a, Actor $actor ): array {
		if ( $this->hides( $a, $actor->user_id ) ) {
			return $this->withheld_array( $a );
		}
		return $a->to_array();
	}

	public function hides( Attempt $a, int $viewer_id ): bool {
		return $a->withheld() && ( $viewer_id === $a->user_id || $viewer_id <= 0 );
	}

	public function withheld_array( Attempt $a ): array {
		return array(
			'id'            => $a->id,
			'attempt_no'    => $a->attempt_no,
			'status'        => 'withheld',
			'submitted_at'  => $a->submitted_at,
			'deadline_at'   => $a->deadline_at,
			'mode'          => $a->mode->slug(),
			'delivery'      => $a->delivery->slug(),
			'disclosure'    => $a->disclosure->slug(),
			'release_at'    => $a->release_at,
			'class_release' => $this->class_release( $a ),
			'may_continue'  => $this->may_continue( $a ),
			'withheld'      => true,
		);
	}

	public function review( Attempt $a, int $viewer_id, string $lang ): array {
		$renderer = Services::review();
		$grader   = ! $this->hides( $a, $viewer_id ) && $renderer->is_grader( $a, $viewer_id );
		$mode     = $renderer->mode_for( $a, $viewer_id );
		return array( $renderer->data( $a, $lang, $mode, $grader ), $renderer->attempt( $a, $lang, $mode, $grader ) );
	}

	public function may_continue( Attempt $a ): bool {
		if ( isset( $this->known[ $a->id ] ) ) {
			return $this->known[ $a->id ];
		}
		$repo = Services::progress_repo();
		if ( ProgressStatus::COMPLETED === ( $repo->item_statuses( $a->user_id, $a->course_id, $a->cycle )[ $a->item_id ] ?? null ) ) {
			return true;
		}
		return 0 !== ( ( $repo->item_flags( $a->user_id, $a->course_id, $a->cycle )[ $a->item_id ] ?? 0 ) & ProgressRepository::MAY_CONTINUE );
	}

	public function class_release( Attempt $a ): bool {
		if ( $a->cohort_id > 0 ) {
			return true;
		}
		return Services::policy_resolver()->for_scope( $a->item_id, $a->org_id, $a->cohort_id )->class_release;
	}
}
