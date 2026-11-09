<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Assessment\Attempt;
use RoosterLMS\Assessment\AttemptRepository;
use RoosterLMS\Assessment\AttemptService;
use RoosterLMS\Assessment\AttemptStatus;
use RoosterLMS\Assessment\GradingScope;
use RoosterLMS\Assessment\QuestionType;
use RoosterLMS\Assessment\ReviewMode;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\Admin\Tables\GradingTable;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class GradingPage {

	public const ACTIONS = array(
		'rooster_lms_grade_attempt' => 'grade',
	);

	public const CAP = 'read';

	public const PAGE = 'grading';

	public const PER_PAGE = 50;

	private const REASONS = array(
		'points'   => 'grade_points_invalid',
		'feedback' => 'grade_feedback_invalid',
	);

	public static function scope( int $user_id ): GradingScope {
		if ( $user_id <= 0 ) {
			return new GradingScope( false, array(), array() );
		}
		$scope = Services::grade_access()->scope_for( $user_id );
		return $scope->site ? $scope : new GradingScope( false, array(), $scope->course_ids );
	}

	public static function visible(): bool {
		return ! self::scope( get_current_user_id() )->is_empty();
	}

	public function render(): void {
		$scope = self::scope( get_current_user_id() );
		if ( $scope->is_empty() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$attempt_id = Request::int( 'attempt' );
		if ( $attempt_id > 0 ) {
			$this->render_attempt( $attempt_id );
			return;
		}
		if ( MA\AssignmentsTab::handles() ) {
			MA\AssignmentsTab::render();
			return;
		}
		Page::open( self::PAGE, array( 'class' => 'rooster-lms-grading' ) );
		MA\AssignmentsTab::strip( 'queue' );
		Card::open( self::PAGE, 'queue', array( 'flush' => true ) );
		DataTable::display( new GradingTable() );
		Card::close();
		Page::close();
	}

	private function render_attempt( int $attempt_id ): void {
		$viewer  = get_current_user_id();
		$attempt = Services::attempt_repo()->get( $attempt_id );
		if ( null === $attempt || ! Services::grade_access()->can_grade( $viewer, $attempt ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to grade this attempt.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$name = QuizScreens::names( array( $attempt->user_id ) )[ $attempt->user_id ] ?? '';
		Page::open(
			self::PAGE,
			array(
				/* translators: 1: learner name, 2: attempt number. */
				'record'  => sprintf( __( '%1$s, attempt %2$s', 'rooster-lms' ), $name, number_format_i18n( $attempt->attempt_no ) ),
				'actions' => Ui::button(
					__( 'Back to the queue', 'rooster-lms' ),
					'outline',
					array(
						'href' => AdminModule::page_url( AdminModule::GRADING_SLUG ),
						'size' => 'sm',
					)
				),
				'class'   => 'rooster-lms-grading',
			)
		);
		Card::open( self::PAGE, 'review', array( 'host' => true ) );
		echo wp_kses( Services::review()->attempt( $attempt, Names::display_language(), ReviewMode::FULL, true ), Kses::admin() );
		Card::close();
		$essays = self::essays( $attempt, Names::display_language() );
		if ( array() === $essays || ! in_array( $attempt->status, array( AttemptStatus::NEEDS_REVIEW, AttemptStatus::GRADED ), true ) ) {
			Page::close();
			return;
		}
		echo wp_kses( AdminPost::form( 'rooster_lms_grade_attempt', $attempt->id, array(), 'rooster-lms-grading-form' ), Kses::admin() );
		Card::open( self::PAGE, 'essays' );
		foreach ( $essays as $n => $essay ) {
			$qid = $essay['question_id'];
			echo '<fieldset class="rooster-lms-grade" data-question="' . esc_attr( (string) $qid ) . '"><legend>' . esc_html(
				sprintf(
					/* translators: 1: essay number, 2: most points. */
					_n( 'Essay %1$s (up to %2$s point)', 'Essay %1$s (up to %2$s points)', (int) ceil( $essay['max'] ), 'rooster-lms' ),
					number_format_i18n( $n + 1 ),
					number_format_i18n( $essay['max'], floor( $essay['max'] ) === $essay['max'] ? 0 : 2 )
				)
			) . '</legend>';
			if ( '' !== $essay['text'] ) {
				echo '<div class="rooster-lms-grade__question">' . wp_kses_post( $essay['text'] ) . '</div>';
			}
			Card::rows(
				array(
					Field::row(
						__( 'Points', 'rooster-lms' ),
						sprintf(
							'<input type="number" id="rooster-lms-points-%1$d" name="points_%1$d" value="%2$s" min="0" max="%3$s" step="0.01" class="%4$s" required />',
							(int) $qid,
							esc_attr( null === $essay['points'] ? '' : (string) $essay['points'] ),
							esc_attr( (string) $essay['max'] ),
							esc_attr( Ui::input_class( 'small-text', array( 'short' => true ) ) )
						),
						'',
						array(
							'for'      => 'rooster-lms-points-' . (int) $qid,
							'required' => true,
						)
					),
					Field::row(
						__( 'Feedback to the learner (optional)', 'rooster-lms' ),
						sprintf(
							'<textarea id="rooster-lms-feedback-%1$d" name="feedback_%1$d" rows="4" class="%4$s" maxlength="%2$d">%3$s</textarea>',
							(int) $qid,
							(int) AttemptService::FEEDBACK_MAX,
							esc_textarea( (string) $essay['feedback'] ),
							esc_attr( Ui::textarea_class( 'large-text' ) )
						),
						'',
						array(
							'for'    => 'rooster-lms-feedback-' . (int) $qid,
							'layout' => 'wide',
						)
					),
				)
			);
			echo '</fieldset>';
		}
		Card::footer();
		echo wp_kses( Ui::button( __( 'Save the grades', 'rooster-lms' ), 'primary', array( 'type' => 'submit' ) ), Kses::admin() );
		Card::close();
		echo '</form>';
		Page::close();
	}

	public static function essays( Attempt $attempt, string $lang = '' ): array {
		$answers = Services::attempt_repo()->answers( $attempt->id );
		$pinned  = AttemptRepository::pinned_order( $attempt->unit_id, $answers );
		$versions = Services::quiz_repo()->versions( array_merge( array_values( $pinned ), array_map( static fn( array $a ): int => (int) $a['version_id'], array_values( $answers ) ) ) );
		$view = Services::quiz_repo()->view( $attempt->unit_id, '' !== $lang ? $lang : $attempt->lang, $attempt->token, array_keys( $pinned ), $pinned );
		$out  = array();
		foreach ( $view->questions as $q ) {
			$answer  = $answers[ $q->id ] ?? null;
			$version = null === $answer ? null : ( $versions[ $answer['version_id'] ] ?? null );
			if ( null === $version || QuestionType::ESSAY !== $version['key']->type ) {
				continue;
			}
			$out[] = array(
				'question_id' => $q->id,
				'text'        => $q->text,
				'max'         => (float) $version['points'],
				'points'      => $answer['points'],
				'feedback'    => $answer['feedback'],
			);
		}
		return $out;
	}

	public function grade(): void {
		$attempt_id = AdminPost::verify( 'rooster_lms_grade_attempt', self::CAP );
		$attempt    = Services::attempt_repo()->get( $attempt_id );
		$back       = AdminModule::page_url( AdminModule::GRADING_SLUG, array( 'attempt' => $attempt_id ) );
		if ( null === $attempt ) {
			AdminPost::redirect( AdminModule::page_url( AdminModule::GRADING_SLUG ), ErrorCode::NOT_FOUND->value );
			return;
		}
		$grades = array();
		foreach ( self::essays( $attempt ) as $essay ) {
			$qid    = $essay['question_id'];
			$points = str_replace( ',', '.', Request::posted_text( 'points_' . $qid, 20 ) );
			if ( '' === $points ) {
				continue;
			}
			if ( ! is_numeric( $points ) ) {
				AdminPost::redirect( $back, 'grade_points_invalid' );
				return;
			}
			$grades[ $qid ] = array(
				'points'   => (float) $points,
				'feedback' => Request::posted_textarea( 'feedback_' . $qid, AttemptService::FEEDBACK_MAX + 1 ),
			);
		}
		if ( array() === $grades ) {
			AdminPost::redirect( $back, 'grade_points_invalid' );
			return;
		}
		$result = AdminPost::attempt(
			static function () use ( $attempt, $grades ): string {
				$outcome = Services::attempts()->grade( $attempt->id, $grades, AdminPost::actor() );
				return AttemptStatus::GRADED === $outcome->attempt->status ? 'attempt_graded' : 'attempt_grade_saved';
			},
			self::REASONS
		);
		AdminPost::redirect( 'attempt_graded' === $result[0] ? AdminModule::page_url( AdminModule::GRADING_SLUG ) : $back, $result[0] );
	}
}
