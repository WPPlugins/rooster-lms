<?php

namespace RoosterLMS\Admin\MA;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\GradingPage;
use RoosterLMS\Admin\MA\Tables\AssignmentQueueTable;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\StateViews;
use RoosterLMS\Assessment\AssignmentService;
use RoosterLMS\Assessment\SubmissionStatus;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Admin\Tabs;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class AssignmentsTab {

	public const GRADE = 'rooster_lms_w2_assignment_grade';

	public const ACTIONS = array(
		self::GRADE => 'grade',
	);

	private const REASONS = array(
		'score'    => 'grade_points_invalid',
		'feedback' => 'grade_feedback_invalid',
	);

	public static function tabs(): array {
		return array(
			'queue'       => __( 'Quizzes', 'rooster-lms' ),
			'assignments' => _x( 'Assignments', 'homework', 'rooster-lms' ),
		);
	}

	public static function current(): string {
		return Tabs::current( self::tabs(), array( 'default' => 'queue' ) );
	}

	public static function handles(): bool {
		return 'assignments' === self::current() || Request::int( 'submission' ) > 0;
	}

	public static function strip( string $tab ): void {
		Tabs::strip( GradingPage::PAGE, self::tabs(), $tab, array( 'pin' => 0 === Request::int( 'submission' ) ) );
	}

	public static function url( int $submission ): string {
		return AdminModule::page_url(
			AdminModule::GRADING_SLUG,
			array(
				'tab'        => 'assignments',
				'submission' => $submission,
			)
		);
	}

	public static function status_of( string $slug ): ?SubmissionStatus {
		foreach ( SubmissionStatus::cases() as $case ) {
			if ( $case->slug() === $slug ) {
				return $case;
			}
		}
		return null;
	}

	public static function render(): void {
		$submission = Request::int( 'submission' );
		if ( $submission > 0 ) {
			self::render_try( $submission );
			return;
		}
		$all = 'all' === Request::key( 'tries' );
		Page::open( GradingPage::PAGE, array( 'class' => 'rooster-lms-grading' ) );
		self::strip( 'assignments' );
		$views = StateViews::table(
			AdminModule::page_url( AdminModule::GRADING_SLUG, array( 'tab' => 'assignments' ) ),
			'tries',
			array(
				'waiting' => array(
					'label' => __( 'Waiting for a grade', 'rooster-lms' ),
					'count' => self::count( false ),
				),
				'all'     => array(
					'label' => __( 'All handed in', 'rooster-lms' ),
					'count' => self::count( true ),
				),
			),
			$all ? 'all' : 'waiting'
		);
		Card::open( GradingPage::PAGE, 'assignments', array( 'flush' => true ) );
		DataTable::display( ( new AssignmentQueueTable() )->with_context( $all ? array( 'all' => 1 ) : array() )->with_views( $views ) );
		Card::close();
		Page::close();
	}

	private static function count( bool $all ): int {
		global $wpdb;
		$scope = GradingPage::scope( get_current_user_id() );
		$where = $all ? SqlPart::of( 'status <> %d', SubmissionStatus::DRAFT->value ) : SqlPart::of( 'status = %d', SubmissionStatus::SUBMITTED->value );
		if ( ! $scope->site ) {
			$ids = \RoosterLMS\Content\CourseRepository::ids( $scope->course_ids );
			if ( array() === $ids ) {
				return 0;
			}
			$where = $where->add( SqlPart::of( ' AND user_id <> %d AND course_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( get_current_user_id() ), $ids ) ) );
		}
		return (int) \RoosterLMS\Data\Db::value( SqlPart::of( 'SELECT COUNT(*) FROM %i WHERE ', \RoosterLMS\Data\Db::table( 'submissions' ) )->add( $where ) );
	}

	private static function render_try( int $id ): void {
		$viewer = get_current_user_id();
		try {
			$try = Services::assignments()->view( $id, $viewer );
		} catch ( DomainError $e ) {
			unset( $e );
			wp_die( esc_html__( 'Sorry, you are not allowed to grade this assignment.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$row    = Services::assignments()->get_row( $id ) ?? array();
		$user   = (int) ( $try['user_id'] ?? 0 );
		$name   = Screen::names( array( $user ) )[ $user ] ?? '';
		$unit   = (int) ( $row['unit_id'] ?? 0 );
		$title  = Screen::unit_titles( array( $unit ) )[ $unit ] ?? '#' . $unit;
		$course = Screen::course_titles( array( (int) $try['course_id'] ) )[ (int) $try['course_id'] ] ?? '';
		$status = self::status_of( (string) $try['status'] );
		Page::open(
			GradingPage::PAGE,
			array(
				/* translators: 1: learner name, 2: assignment title, 3: try number. */
				'record'  => sprintf( __( '%1$s, %2$s, try %3$s', 'rooster-lms' ), $name, $title, number_format_i18n( (int) $try['try_no'] ) ),
				'meta'    => null === $status ? '' : Ui::badge( $status->label(), SubmissionStatus::SUBMITTED === $status ? 'warning' : 'secondary' ),
				'back'    => AdminModule::page_url( AdminModule::GRADING_SLUG, array( 'tab' => 'assignments' ) ),
				'actions' => Ui::button(
					__( 'Back to the queue', 'rooster-lms' ),
					'outline',
					array(
						'href' => AdminModule::page_url( AdminModule::GRADING_SLUG, array( 'tab' => 'assignments' ) ),
						'size' => 'sm',
					)
				),
				'class'   => 'rooster-lms-grading',
			)
		);
		self::strip( 'assignments' );
		Card::open( GradingPage::PAGE, 'answer', array( 'pin' => false ) );
		/* translators: 1: course title, 2: date and time the try was handed in. */
		Card::desc( sprintf( __( 'Course: %1$s. Handed in: %2$s.', 'rooster-lms' ), $course, Screen::when( null === $try['submitted_at'] ? null : (string) $try['submitted_at'] ) ) );
		$body = (string) $try['body'];
		if ( '' === trim( $body ) ) {
			echo wp_kses( Ui::empty_state( __( 'No written answer', 'rooster-lms' ), __( 'The learner handed in files only.', 'rooster-lms' ) ), Kses::admin() );
		} elseif ( Ui::kit_markup() && method_exists( '\Rooster\Admin\Ui', 'quote' ) ) {
			$quote = \Rooster\Admin\Ui::quote(
				'',
				array(
					'html'  => wp_kses_post( $body ),
					'cite'  => trim( $name . ', ' . Screen::when( null === $try['submitted_at'] ? null : (string) $try['submitted_at'] ), ', ' ),
					'attrs' => array( 'class' => 'rooster-lms-ma-answer' ),
				)
			);
			echo wp_kses( $quote, Kses::admin() );
		} else {
			echo '<div class="rooster-lms-ma-answer">' . wp_kses_post( $body ) . '</div>';
		}
		$files = self::files_html( $id, (array) $try['files'] );
		if ( '' !== $files ) {
			echo '<h3>' . esc_html__( 'Files', 'rooster-lms' ) . '</h3>' . wp_kses( $files, Kses::admin() );
		}
		Card::close();
		if ( null === $status || SubmissionStatus::DRAFT === $status ) {
			Page::close();
			return;
		}
		echo wp_kses( AdminPost::form( self::GRADE, $id ), Kses::admin() );
		Card::open( GradingPage::PAGE, 'assignment_grade', array( 'pin' => false ) );
		$pass   = Services::assignments()->settings( $unit )['pass_percent'] ?? null;
		$result = SubmissionStatus::PASSED === $status ? 'passed' : ( SubmissionStatus::FAILED === $status ? 'failed' : ( null === $pass ? 'passed' : 'score' ) );
		$radio  = static function ( string $value, string $label ) use ( $result ): string {
			return '<label class="rooster-lms-radio"><input type="radio" name="result" value="' . esc_attr( $value ) . '"' . checked( $result, $value, false ) . ' /> ' . esc_html( $label ) . '</label><br />';
		};
		$choice = $radio( 'passed', __( 'Passed', 'rooster-lms' ) ) . $radio( 'failed', __( 'Not passed: the learner may try again', 'rooster-lms' ) );
		if ( null !== $pass ) {
			/* translators: %s: the assignment's pass mark in percent. */
			$choice .= $radio( 'score', sprintf( __( 'By the score (pass mark %s)', 'rooster-lms' ), Screen::percent( (float) $pass ) ) );
		}
		Card::rows(
			array(
				Field::row( __( 'Result', 'rooster-lms' ), $choice, '', array( 'layout' => 'wide' ) ),
				Field::row(
					__( 'Score (percent)', 'rooster-lms' ),
					'<input type="number" id="rooster-lms-ma-score" name="score" min="0" max="100" step="0.01" class="' . esc_attr( Ui::input_class( 'small-text', array( 'short' => true ) ) ) . '" value="' . esc_attr( null === $try['score'] ? '' : (string) $try['score'] ) . '" />',
					__( 'Optional, unless the result follows the score.', 'rooster-lms' ),
					array( 'for' => 'rooster-lms-ma-score' )
				),
				Field::row(
					__( 'Feedback to the learner', 'rooster-lms' ),
					'<textarea id="rooster-lms-ma-feedback" name="feedback" rows="5" class="' . esc_attr( Ui::textarea_class( 'large-text' ) ) . '" maxlength="' . esc_attr( (string) AssignmentService::FEEDBACK_MAX ) . '">' . esc_textarea( (string) $try['feedback'] ) . '</textarea>',
					'',
					array(
						'for'    => 'rooster-lms-ma-feedback',
						'layout' => 'wide',
					)
				),
			)
		);
		Card::footer();
		echo wp_kses( Ui::button( __( 'Save the grade', 'rooster-lms' ), 'primary', array( 'type' => 'submit' ) ), Kses::admin() );
		Card::close();
		echo '</form>';
		Page::close();
	}

	public static function files_html( int $id, array $files ): string {
		if ( array() === $files ) {
			return '';
		}
		$html = '<ul class="rooster-lms-ma-files">';
		foreach ( $files as $file ) {
			$fid   = (int) $file['id'];
			$name  = wp_basename( (string) get_attached_file( $fid ) );
			$kind  = match ( (int) ( $file['kind'] ?? AssignmentService::KIND_FILE ) ) {
				AssignmentService::KIND_AUDIO => __( 'Audio answer', 'rooster-lms' ),
				AssignmentService::KIND_VIDEO => __( 'Video answer', 'rooster-lms' ),
				default => __( 'File', 'rooster-lms' ),
			};
			$url   = \RoosterLMS\Live\Lesson\Links::submission_file( $id, $fid );
			$html .= '<li><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( '' !== $name ? $name : '#' . $fid ) . '</a> <span class="rooster-lms-ma-muted">' . esc_html( $kind ) . '</span></li>';
		}
		return $html . '</ul>';
	}

	public static function grade(): void {
		$id     = AdminPost::verify( self::GRADE, GradingPage::CAP );
		$back   = self::url( $id );
		$score  = str_replace( ',', '.', Request::posted_text( 'score', 20 ) );
		$result = Request::posted_key( 'result' );
		if ( '' !== $score && ! is_numeric( $score ) ) {
			AdminPost::redirect( $back, 'grade_points_invalid' );
			return;
		}
		$row    = Services::assignments()->get_row( $id );
		$kept   = null === $row ? array() : AssignmentService::files_of( $row['staff_files'] ?? null );
		$passed = 'passed' === $result ? true : ( 'failed' === $result ? false : null );
		$out    = AdminPost::attempt(
			static function () use ( $id, $passed, $score, $kept ): string {
				Services::assignments()->grade( $id, $passed, '' === $score ? null : (float) $score, Request::posted_textarea( 'feedback', AssignmentService::FEEDBACK_MAX + 1 ), $kept, Actor::admin( get_current_user_id() ) );
				return 'w2_saved';
			},
			self::REASONS
		);
		AdminPost::redirect( 'w2_saved' === $out[0] ? AdminModule::page_url( AdminModule::GRADING_SLUG, array( 'tab' => 'assignments' ) ) : $back, $out[0] );
	}
}
