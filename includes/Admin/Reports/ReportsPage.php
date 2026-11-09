<?php

namespace RoosterLMS\Admin\Reports;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\MA\Screen;
use RoosterLMS\Admin\QuizScreens;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\RowHandlers;
use RoosterLMS\Admin\Tables\QuizReportsTable;
use RoosterLMS\Assessment\Reports\ReportStatus;
use RoosterLMS\Assessment\Reports\ReviewExtras;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class ReportsPage {

	public const PAGE = 'quiz_reports';

	public const SLUG = 'rooster-lms-quiz-reports';

	public const CAP = 'read';

	public const REPLY_DIALOG = 'rooster-lms-quiz-report-reply';

	public const STATUS_ACTION = 'rooster_lms_quiz_report_status';

	public const ALLOW_ACTION = 'rooster_lms_attempt_allow';

	public const EDIT_ACTION = 'rooster_lms_attempt_edit_answers';

	public const ACTIONS = array(
		self::STATUS_ACTION          => 'status',
		ReviewExtras::CORRECT_ACTION => 'correct',
		self::ALLOW_ACTION           => 'allow',
		self::EDIT_ACTION            => 'edit_answers',
	);

	private const CORRECTION_REASONS = array(
		'reason'        => 'correction_reason',
		'points'        => 'correction_points',
		'verdict'       => 'correction_points',
		'mode'          => 'correction_mode',
		'essay'         => 'correction_mode',
		'not_submitted' => 'correction_not_submitted',
		'survey'        => 'correction_not_submitted',
		'unknown_uuid'  => 'correction_answer',
		'too_long'      => 'correction_answer',
		'text'          => 'correction_answer',
	);

	public static function url( array $args = array() ): string {
		return AdminModule::page_url( self::SLUG, $args );
	}

	public static function visible(): bool {
		return Services::quiz_reports()->visible( get_current_user_id() );
	}

	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ), 20 );
	}

	public static function enqueue( $hook_suffix ): void {
		if ( is_string( $hook_suffix ) && AdminModule::is_page( $hook_suffix, self::SLUG ) ) {
			Screen::enqueue();
		}
	}

	public function render(): void {
		if ( ! self::visible() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		Page::open( self::PAGE, array( 'class' => 'rooster-lms-quiz-reports' ) );
		Card::open(
			self::PAGE,
			'list',
			array(
				'flush' => true,
				'title' => __( 'Reports', 'rooster-lms' ),
			)
		);
		$report = Request::int( 'report' );
		DataTable::display( ( new QuizReportsTable() )->with_context( $report > 0 ? array( 'report' => $report ) : array() ) );
		Card::close();
		$help = __( 'The learner sees the reply under the question they reported and gets it by e-mail. The report is marked answered.', 'rooster-lms' );
		$body = Ui::kit_markup()
			? Ui::kit_fields(
				(string) Ui::kit_field(
					__( 'Reply', 'rooster-lms' ),
					'<textarea class="' . esc_attr( Ui::textarea_class() ) . '" id="rooster-lms-quiz-report-reply-text" name="reply" rows="6" maxlength="2000" dir="auto" required aria-describedby="rooster-lms-quiz-report-reply-text-help"></textarea>',
					array(
						'for'  => 'rooster-lms-quiz-report-reply-text',
						'help' => $help,
					)
				)
			)
			: '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-quiz-report-reply-text">' . esc_html__( 'Reply', 'rooster-lms' ) . '</label>'
			. '<textarea class="rooster-lms-input" id="rooster-lms-quiz-report-reply-text" name="reply" rows="6" maxlength="2000" dir="auto" required></textarea></p>'
			. '<p class="rooster-lms-field__help">' . esc_html( $help ) . '</p>';
		echo wp_kses( Ui::dialog( self::REPLY_DIALOG, __( 'Reply to the learner', 'rooster-lms' ), $body, __( 'Send the reply', 'rooster-lms' ) ), Kses::admin() );
		Page::close();
	}

	public function status(): void {
		RowHandlers::row(
			self::STATUS_ACTION,
			self::CAP,
			static function ( int $id ): string {
				$to = ReportStatus::from_slug( Request::posted_key( 'to' ) );
				$to = ReportStatus::OPEN === $to ? ReportStatus::OPEN : ReportStatus::CLOSED;
				Services::quiz_reports()->set_status( $id, $to, Actor::admin( get_current_user_id() ) );
				return ReportStatus::OPEN === $to ? 'quiz_report_reopened' : 'quiz_report_closed';
			},
			self::url()
		);
	}

	public function correct(): void {
		$attempt_id = AdminPost::verify( ReviewExtras::CORRECT_ACTION, self::CAP );
		$question   = Request::posted_int( 'question' );
		$report     = Request::posted_int( 'report' );
		$attempt    = Services::attempt_repo()->get( $attempt_id );
		$args       = array(
			'quiz'    => null === $attempt ? 0 : $attempt->unit_id,
			'attempt' => $attempt_id,
		);
		if ( $report > 0 ) {
			$args['report'] = $report;
		}
		$back   = AdminModule::page_url( AdminModule::ATTEMPTS_SLUG, $args );
		$input  = array(
			'mode'      => Request::posted_key( 'mode' ),
			'response'  => Request::posted_array( 'response' ),
			'verdict'   => Request::posted_key( 'verdict' ),
			'points'    => Request::posted_text( 'points', 20 ),
			'reason'    => Request::posted_textarea( 'reason', 1000 ),
			'notify'    => Request::posted_flag( 'notify' ),
			'report_id' => $report,
		);
		$result = AdminPost::attempt(
			static function () use ( $attempt_id, $question, $input ): string {
				Services::answer_corrections()->correct( $attempt_id, $question, $input, Actor::admin( get_current_user_id() ) );
				return 'answer_corrected';
			},
			self::CORRECTION_REASONS
		);
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( \RoosterLMS\Admin\Notices::url( $back, $result[0], $result[1] ) . '#' . ReviewExtras::anchor( $question ) ) );
		exit;
	}

	public function allow(): void {
		RowHandlers::row(
			self::ALLOW_ACTION,
			self::CAP,
			static function ( int $id ): string {
				return Services::attempt_allowances()->grant( $id, Actor::admin( get_current_user_id() ) ) ? 'attempt_allowed' : 'attempt_already_allowed';
			},
			static function ( int $id ): string {
				$attempt = Services::attempt_repo()->get( $id );
				return null === $attempt ? self::url() : AttemptActions::review_url( $attempt );
			}
		);
	}

	public function edit_answers(): void {
		$attempt_id = AdminPost::verify( self::EDIT_ACTION, self::CAP );
		$attempt    = Services::attempt_repo()->get( $attempt_id );
		$report     = Request::posted_int( 'report' );
		$args       = $report > 0 ? array( 'report' => $report ) : array();
		$back       = null === $attempt ? self::url() : AttemptActions::review_url( $attempt, $args );
		$changes    = array();
		foreach ( Request::posted_array( 'answers' ) as $question_id => $posted ) {
			if ( (int) $question_id <= 0 || ! is_array( $posted ) ) {
				continue;
			}
			$verdict = is_string( $posted['verdict'] ?? null ) ? sanitize_key( $posted['verdict'] ) : '';
			if ( '' !== $verdict ) {
				$changes[ (int) $question_id ] = array(
					'mode'    => 'manual',
					'verdict' => $verdict,
					'points'  => $posted['points'] ?? null,
				);
			} elseif ( ! empty( $posted['editable'] ) ) {
				$changes[ (int) $question_id ] = array(
					'mode'     => 'response',
					'response' => is_array( $posted['response'] ?? null ) ? $posted['response'] : array(),
				);
			}
		}
		$common = array(
			'reason'    => Request::posted_textarea( 'reason', 1000 ),
			'notify'    => Request::posted_flag( 'notify' ),
			'report_id' => $report,
		);
		$result = AdminPost::attempt(
			static function () use ( $attempt_id, $changes, $common ): array {
				if ( array() === $changes ) {
					return array( 'answers_unchanged', array() );
				}
				$rows = Services::answer_corrections()->correct_many( $attempt_id, $changes, $common, Actor::admin( get_current_user_id() ) );
				return array() === $rows ? array( 'answers_unchanged', array() ) : array( 'answers_corrected', array( count( $rows ) ) );
			},
			self::CORRECTION_REASONS
		);
		AdminPost::redirect( 'answers_corrected' === $result[0] || 'answers_unchanged' === $result[0] ? $back : add_query_arg( 'edit', 1, $back ), $result[0], $result[1] );
	}

	public static function may_correct( \RoosterLMS\Assessment\Attempt $attempt ): bool {
		return current_user_can( QuizScreens::CAP ) && \RoosterLMS\Assessment\Reports\AnswerCorrections::may_correct( get_current_user_id(), $attempt );
	}
}
