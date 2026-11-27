<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Content\Item;
use RoosterLMS\Content\ItemState;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\AccessReason;
use RoosterLMS\I18n\Format;

defined( 'ABSPATH' ) || exit;

final class QuizTry {

	public const RATE_LIMIT = 120;

	public const RATE_SUBJECT = 'quiz-try';

	public static function seed( int $unit_id ): string {
		return 'try:' . $unit_id;
	}

	public static function allowed( int $user_id, Item $item ): bool {
		if ( ! $item->is_preview || ItemState::ACTIVE !== $item->state ) {
			return false;
		}
		$unit = Services::unit_repo()->get_many( array( $item->unit_id ) )[ $item->unit_id ] ?? null;
		if ( null === $unit || UnitType::QUIZ !== $unit->type ) {
			return false;
		}
		$open = Services::gate()->can_open_item( $user_id, $item->id );
		if ( ! $open->allowed || AccessReason::PREVIEW !== $open->reason ) {
			return false;
		}
		if ( $user_id <= 0 ) {
			return true;
		}
		$enrolment = Services::enrolment_repo()->for_user( $user_id, array( $item->course_id ) )[ $item->course_id ] ?? null;
		return null === $enrolment || ! $enrolment->is_active();
	}

	public static function versions( int $unit_id ): array {
		$out = array();
		foreach ( Services::quiz_repo()->questions( $unit_id ) as $q ) {
			$out[ (int) $q['id'] ] = (int) $q['version_id'];
		}
		return $out;
	}

	public static function view( int $unit_id, string $lang, bool $with_feedback = false ): QuizView {
		return Services::quiz_repo()->view( $unit_id, $lang, self::seed( $unit_id ), array(), array(), $with_feedback );
	}

	public static function check( Item $item, array $answers, string $lang ): array {
		$unit     = $item->unit_id;
		$settings = Services::quizzes()->settings( $unit );
		$current  = self::versions( $unit );
		$view     = self::view( $unit, $lang, true );
		$versions = Services::quiz_repo()->versions( array_values( $current ) );
		$pinned   = array();
		foreach ( array_values( $view->questions ) as $i => $q ) {
			$version = $versions[ $current[ $q->id ] ?? 0 ] ?? null;
			if ( null === $version ) {
				continue;
			}
			$pinned[ $q->id ] = array(
				'version_id' => (int) $current[ $q->id ],
				'uuid'       => $q->uuid,
				'key'        => $version['key'],
				'max'        => AttemptService::weighted_max( $version['key'], (float) $version['points'], $unit ),
				'position'   => $i + 1,
				'required'   => ! empty( $q->meta['required'] ),
			);
		}
		$responses = Services::response_validator()->responses( $answers, $pinned );
		$missing   = Requirement::missing( $pinned, $responses, $settings->require_all );
		if ( array() !== $missing ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason'         => 'required',
					'questions'      => array_map( static fn( int $id ): int => (int) $pinned[ $id ]['position'], $missing ),
					'question_uuids' => array_map( static fn( int $id ): string => (string) $pinned[ $id ]['uuid'], $missing ),
				)
			);
		}
		$survey   = ! $settings->mode->scores();
		$grader   = Services::grader();
		$grades   = array();
		$verdicts = array();
		$pending  = false;
		foreach ( $pinned as $question_id => $answer ) {
			$response                           = $responses[ $question_id ] ?? array();
			$graded                             = $survey ? new GradeResult( AnswerVerdict::RECORDED, null, $answer['max'] ) : $grader->grade( $answer['key'], $answer['max'], $response );
			$grades[ $question_id ]             = $graded;
			$pinned[ $question_id ]['points']   = $graded->points;
			$pinned[ $question_id ]['response'] = $response;
			$pending                            = $pending || AnswerVerdict::PENDING === $graded->verdict;
			if ( ! $survey ) {
				$verdicts[ $answer['uuid'] ] = array(
					'verdict' => $graded->verdict->slug(),
					'label'   => self::verdict_label( $graded->verdict ),
				);
			}
		}
		$h = '<div class="rooster-lms-review rooster-lms-quiz__try-review" data-status="try">'
			. '<h3 class="rooster-lms-quiz__try-heading" tabindex="-1">' . esc_html__( 'Your result', 'rooster-lms' ) . '</h3>';
		if ( $survey ) {
			return array(
				'html'      => $h . '<p class="rooster-lms-review__summary">' . esc_html__( 'Thank you for trying this survey. Your answers were not saved.', 'rooster-lms' ) . '</p>' . self::again() . '</div>',
				'verdicts'  => array(),
				'score_pct' => null,
				'result'    => QuizResult::NONE->slug(),
			);
		}
		$totals = AttemptService::totals( $pinned );
		$result = ! $pending && $settings->mode->decides_result() ? $settings->rule()->result_of( $totals['score_pct'] ) : QuizResult::NONE;
		/* translators: %s: a score in percent, e.g. 80%. */
		$h .= '<p class="rooster-lms-review__summary">' . esc_html( sprintf( __( 'Score: %s', 'rooster-lms' ), \RoosterLMS\Grades\GradeScales::with_letter( Format::percent( (int) round( $totals['score_pct'] ) ), Services::grade_scales()->letter_for( $unit, $item->course_id, (float) $totals['score_pct'] ) ) ) );
		if ( QuizResult::NONE !== $result ) {
			$h .= ' <span class="rooster-lms-review__result" data-result="' . esc_attr( $result->slug() ) . '"' . \RoosterLMS\UI\States::status_beside( $result->slug() ) . '>' . esc_html( $result->label() ) . '</span>';
		}
		$h .= '</p>';
		if ( $pending ) {
			$h .= '<p class="rooster-lms-quiz__try-note">' . esc_html__( 'Written answers are graded by a person, so they count 0 here.', 'rooster-lms' ) . '</p>';
		}
		$h   .= '<p class="rooster-lms-quiz__try-note">' . esc_html__( 'Nothing was saved.', 'rooster-lms' ) . '</p>';
		$mode = $settings->review;
		if ( ReviewMode::FULL_AFTER_PASS === $mode ) {
			$mode = QuizResult::PASSED === $result ? ReviewMode::FULL : ReviewMode::ANSWERS;
		}
		if ( ReviewMode::SCORE !== $mode ) {
			$displays = Services::quiz_repo()->displays( $unit, $current, $lang );
			$stimulus = null;
			foreach ( $view->questions as $q ) {
				if ( ! isset( $pinned[ $q->id ] ) ) {
					continue;
				}
				$case = is_array( $q->meta['stimulus'] ?? null ) ? $q->meta['stimulus'] : null;
				if ( null !== $case && (string) ( $case['id'] ?? '' ) !== $stimulus ) {
					$h       .= \RoosterLMS\Blocks\QuizMarkup::stimulus( $case );
					$stimulus = (string) ( $case['id'] ?? '' );
				}
				$shown = $pinned[ $q->id ]['response'];
				unset( $shown['hs'] );
				$answer = array(
					'response'      => $shown,
					'explanation'   => isset( $displays[ $q->id ] ) ? $displays[ $q->id ]->explanation : '',
					'verdict_label' => self::verdict_label( $grades[ $q->id ]->verdict ),
				);
				$h     .= Services::review()->question( $q, $answer, $grades[ $q->id ], $mode, $pinned[ $q->id ]['key'] );
			}
		}
		return array(
			'html'      => $h . self::again() . '</div>',
			'verdicts'  => $verdicts,
			'score_pct' => round( (float) $totals['score_pct'], 2 ),
			'result'    => $result->slug(),
		);
	}

	public static function verdict_label( AnswerVerdict $verdict ): string {
		return match ( $verdict ) {
			AnswerVerdict::CORRECT => _x( 'Correct', 'a checked answer in the question preview', 'rooster-lms' ),
			AnswerVerdict::PARTIAL => _x( 'Partly correct', 'a checked answer in the question preview', 'rooster-lms' ),
			AnswerVerdict::WRONG => _x( 'Wrong', 'a checked answer in the question preview', 'rooster-lms' ),
			AnswerVerdict::PENDING => __( 'Graded by a person', 'rooster-lms' ),
			default => $verdict->label(),
		};
	}

	public static function rate_limit(): int {
		return max( 1, (int) apply_filters( 'rooster_lms_quiz_try_rate_limit', self::RATE_LIMIT ) );
	}

	private static function again(): string {
		return '<p class="rooster-lms-quiz__actions"><button type="button" class="rooster-lms-button wp-element-button" data-rl-try-again>' . esc_html__( 'Try again', 'rooster-lms' ) . '</button></p>';
	}
}
