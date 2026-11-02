<?php

namespace RoosterLMS\Admin\Reports;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\QuizScreens;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Assessment\Attempt;
use RoosterLMS\Assessment\AttemptStatus;
use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Assessment\Reports\AnswerCorrections;
use RoosterLMS\Assessment\Reports\AttemptAllowances;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class AttemptActions {

	public static function review_url( Attempt $a, array $args = array() ): string {
		return AdminModule::page_url(
			AdminModule::ATTEMPTS_SLUG,
			array(
				'quiz'    => $a->unit_id,
				'attempt' => $a->id,
			) + $args
		);
	}

	public static function may_edit( Attempt $a, int $user_id ): bool {
		return QuizMode::SURVEY !== $a->mode
			&& in_array( $a->status, array( AttemptStatus::GRADED, AttemptStatus::NEEDS_REVIEW ), true )
			&& current_user_can( QuizScreens::CAP )
			&& AnswerCorrections::may_correct( $user_id, $a );
	}

	public static function items( Attempt $a ): array {
		$viewer = get_current_user_id();
		$items  = array();
		if ( current_user_can( QuizScreens::CAP ) ) {
			$items[] = RowActions::link( __( 'Review', 'rooster-lms' ), self::review_url( $a ), false, 'review' );
		} elseif ( Services::grade_access()->can_grade( $viewer, $a ) ) {
			$items[] = RowActions::link( __( 'Review', 'rooster-lms' ), AdminModule::page_url( AdminModule::GRADING_SLUG, array( 'attempt' => $a->id ) ), false, 'review' );
		}
		if ( self::may_edit( $a, $viewer ) ) {
			$items[] = RowActions::link( __( 'Edit answers', 'rooster-lms' ), self::review_url( $a, array( 'edit' => 1 ) ), false, 'edit_answers' );
		}
		if ( AttemptAllowances::may_grant( $a, $viewer ) ) {
			$items[] = RowActions::action( __( 'Allow another attempt', 'rooster-lms' ), ReportsPage::ALLOW_ACTION, $a->id );
		}
		return $items;
	}
}
