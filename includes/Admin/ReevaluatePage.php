<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Assessment\AttemptStatus;
use RoosterLMS\Assessment\QuizCompletion;
use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Assessment\ReevaluateService;
use RoosterLMS\Content\Unit;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Admin\Tables\ReevalRowsTable;
use RoosterLMS\Admin\Tables\ReevalHistoryTable;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Jobs\RunStatus;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class ReevaluatePage {

	public const ACTIONS = array(
		'rooster_lms_reeval_preview' => 'preview',
		'rooster_lms_reeval_apply'   => 'apply',
	);

	public const PER_PAGE = 50;

	public const PAGE = 'reevaluate';

	public function render(): void {
		AdminPost::require_cap( QuizScreens::CAP );
		$unit = QuizScreens::requested();
		if ( null === $unit ) {
			Page::open( self::PAGE, array( 'class' => 'rooster-lms-reevaluate' ) );
			Card::open( self::PAGE, 'quizzes', array( 'flush' => true ) );
			echo wp_kses( QuizScreens::chooser( AdminModule::REEVALUATE_SLUG ), Kses::admin() );
			Card::close();
			Page::close();
			return;
		}
		Page::open(
			self::PAGE,
			array(
				'record'  => QuizScreens::title( $unit ),
				'actions' => QuizScreens::edit_action( $unit ),
				'class'   => 'rooster-lms-reevaluate',
			)
		);
		echo wp_kses( QuizScreens::strip_html( $unit, self::PAGE ), Kses::admin() );
		$run = $this->requested_run( $unit );
		if ( null !== $run ) {
			$this->render_run( $unit, $run );
		} else {
			$this->render_rules( $unit );
		}
		$this->render_history( $unit );
		Page::close();
	}

	private function requested_run( Unit $unit ): ?Run {
		$id  = Request::int( 'run' );
		$run = $id > 0 ? Services::runs()->get( $id ) : null;
		if ( null === $run || ! in_array( $run->kind, array( 'reeval:' . $unit->id, 'reeval_apply:' . $unit->id ), true ) ) {
			return null;
		}
		return $run;
	}

	private function render_rules( Unit $unit ): void {
		$s     = Services::quizzes()->settings( $unit->id );
		$rules = ReevaluateService::rules( $unit->id );
		Card::open( self::PAGE, 'rules' );
		echo '<ul class="rooster-lms-reeval-rules">';
		printf( '<li data-rule="mode" data-value="%1$s">%2$s</li>', esc_attr( $s->mode->slug() ), esc_html( sprintf( /* translators: %s: quiz mode, e.g. Graded. */ __( 'Mode: %s', 'rooster-lms' ), $s->mode->label() ) ) );
		printf( '<li data-rule="pass_percent" data-value="%1$s">%2$s</li>', esc_attr( null === $s->pass_percent ? '' : (string) $s->pass_percent ), esc_html( sprintf( /* translators: %s: pass mark in percent, e.g. 70%. */ __( 'Pass mark: %s', 'rooster-lms' ), QuizScreens::pass_mark( $s->mode, $s->pass_percent ) ) ) );
		$by_rule = array();
		foreach ( (array) $rules['items'] as $completion ) {
			$case                    = QuizCompletion::tryFrom( (int) $completion ) ?? QuizCompletion::PASS;
			$by_rule[ $case->value ] = ( $by_rule[ $case->value ] ?? 0 ) + 1;
		}
		foreach ( $by_rule as $value => $n ) {
			$text = QuizCompletion::ATTEMPT->value === $value || $s->mode->completes_on_submit()
				/* translators: %s: number of lessons (places in courses). */
				? _n( 'Completes when an attempt is submitted (%s place in a course)', 'Completes when an attempt is submitted (%s places in courses)', $n, 'rooster-lms' )
				/* translators: %s: number of lessons (places in courses). */
				: _n( 'Completes when the quiz is passed (%s place in a course)', 'Completes when the quiz is passed (%s places in courses)', $n, 'rooster-lms' );
			printf( '<li data-rule="completion" data-value="%1$d">%2$s</li>', (int) $value, esc_html( sprintf( $text, number_format_i18n( $n ) ) ) );
		}
		echo '</ul>';
		Card::close();

		$graded = self::graded_with( $unit->id );
		Card::open( self::PAGE, 'graded' );
		if ( array() === $graded ) {
			Card::empty_state( __( 'Nobody has submitted this quiz yet.', 'rooster-lms' ) );
		} else {
			$body = '';
			foreach ( $graded as $row ) {
				$body .= sprintf(
					'<tr data-mode="%1$s" data-pass="%2$s"><td>%3$s</td><td>%4$s</td><td>%5$s</td></tr>',
					esc_attr( $row['mode']->slug() ),
					esc_attr( null === $row['pass_percent'] ? '' : (string) $row['pass_percent'] ),
					esc_html( $row['mode']->label() ),
					esc_html( QuizScreens::pass_mark( $row['mode'], $row['pass_percent'] ) ),
					esc_html( number_format_i18n( $row['n'] ) )
				);
			}
			DataTable::display_bare( array( __( 'Mode', 'rooster-lms' ), __( 'Pass mark', 'rooster-lms' ), new Column( 'attempts', __( 'Submitted attempts', 'rooster-lms' ), false, 'end' ) ), $body, 'rooster-lms-reeval-graded' );
		}
		Card::close();

		$pending = Services::reevaluations()->pending( $unit->id );
		if ( ! self::has_pending( $pending ) ) {
			Card::open( self::PAGE, 'pending' );
			echo wp_kses( self::pending_html( $pending ), Kses::admin() );
			Card::close();
			return;
		}
		echo wp_kses( AdminPost::form( 'rooster_lms_reeval_preview', $unit->id ), Kses::admin() );
		Card::open( self::PAGE, 'pending' );
		echo wp_kses( self::pending_html( $pending ), Kses::admin() );
		Card::footer();
		echo wp_kses( Ui::button( __( 'Preview the re-evaluation', 'rooster-lms' ), 'primary', array( 'type' => 'submit' ) ), Kses::admin() );
		Card::note( __( 'Preview lists the attempts whose result changes and the lessons that would complete; nothing changes until you apply it. A pass is never taken back; completion dates and certificates of completed courses are never rewritten.', 'rooster-lms' ) );
		Card::close();
		echo '</form>';
	}

	public static function pending_html( array $pending ): string {
		$lines       = array();
		$n           = static fn( string $key ): int => (int) ( $pending[ $key ] ?? 0 );
		$upgradable  = $n( 'upgradable' );
		$practice    = $n( 'practice' );
		$completable = $n( 'completable' );
		$released    = $n( 'released' );
		$kept_passed = $n( 'kept_passed' );
		$survey      = $n( 'survey' );
		if ( $upgradable > 0 ) {
			/* translators: %s: number of attempts. */
			$lines['upgradable'] = sprintf( _n( '%s failed attempt would pass with the current pass mark.', '%s failed attempts would pass with the current pass mark.', $upgradable, 'rooster-lms' ), number_format_i18n( $upgradable ) );
		}
		if ( $practice > 0 ) {
			/* translators: %s: number of attempts. */
			$lines['practice'] = sprintf( _n( '%s practice attempt would get a result (passed or failed by its score).', '%s practice attempts would get a result (passed or failed by their scores).', $practice, 'rooster-lms' ), number_format_i18n( $practice ) );
		}
		if ( $completable > 0 ) {
			/* translators: %s: number of learners. */
			$lines['completable'] = sprintf( _n( '%s learner would complete the quiz lesson.', '%s learners would complete the quiz lesson.', $completable, 'rooster-lms' ), number_format_i18n( $completable ) );
		}
		if ( $released > 0 ) {
			/* translators: %s: number of attempts. */
			$lines['released'] = sprintf( _n( '%s failed attempt from when the quiz was graded would become a practice attempt without a result; until then it still decides its learner\'s final quiz.', '%s failed attempts from when the quiz was graded would become practice attempts without a result; until then they still decide their learners\' final quiz.', $released, 'rooster-lms' ), number_format_i18n( $released ) );
		}
		if ( $kept_passed > 0 ) {
			/* translators: %s: number of attempts. */
			$lines['kept_passed'] = sprintf( _n( '%s passed attempt is below the current pass mark: it stays passed (a raised pass mark applies to new attempts).', '%s passed attempts are below the current pass mark: they stay passed (a raised pass mark applies to new attempts).', $kept_passed, 'rooster-lms' ), number_format_i18n( $kept_passed ) );
		}
		if ( $survey > 0 ) {
			/* translators: %s: number of attempts. */
			$lines['survey'] = sprintf( _n( '%s survey attempt is never re-evaluated.', '%s survey attempts are never re-evaluated.', $survey, 'rooster-lms' ), number_format_i18n( $survey ) );
		}
		if ( ! self::has_pending( $pending ) ) {
			$lines = array( 'none' => __( 'Nothing to re-evaluate: earlier attempts keep their results, and they already agree with the current rules.', 'rooster-lms' ) ) + $lines;
		}
		$html = '<ul class="rooster-lms-reeval-pending">';
		foreach ( $lines as $key => $line ) {
			$html .= '<li data-pending="' . esc_attr( (string) $key ) . '">' . esc_html( $line ) . '</li>';
		}
		return $html . '</ul>';
	}

	public static function has_pending( array $pending ): bool {
		return (int) ( $pending['upgradable'] ?? 0 ) + (int) ( $pending['practice'] ?? 0 ) + (int) ( $pending['completable'] ?? 0 ) + (int) ( $pending['released'] ?? 0 ) > 0;
	}

	public static function graded_with( int $unit_id ): array {
		$out = array();
		foreach ( Db::rows( 'SELECT mode, pass_percent, COUNT(*) AS n FROM %i WHERE unit_id = %d AND status IN (%d, %d) GROUP BY mode, pass_percent ORDER BY n DESC, mode, pass_percent', Db::table( 'attempts' ), $unit_id, AttemptStatus::GRADED->value, AttemptStatus::NEEDS_REVIEW->value ) as $row ) {
			$out[] = array(
				'mode'         => QuizMode::tryFrom( (int) $row['mode'] ) ?? QuizMode::GRADED,
				'pass_percent' => null === $row['pass_percent'] ? null : (int) $row['pass_percent'],
				'n'            => (int) $row['n'],
			);
		}
		return $out;
	}

	private function render_run( Unit $unit, Run $run ): void {
		$apply   = 'reeval_apply' === $run->handler_kind();
		$preview = $apply ? Services::runs()->get( $run->parent_id ) : $run;
		$done    = null !== $preview && RunStatus::DONE === $preview->status;
		Card::open( self::PAGE, $apply ? 'applying' : 'preview' );
		if ( $done ) {
			$rules = (array) ( $preview->options['rules'] ?? array() );
			$mode  = QuizMode::tryFrom( (int) ( $rules['mode'] ?? 1 ) ) ?? QuizMode::GRADED;
			$pass  = isset( $rules['pass_percent'] ) && is_numeric( $rules['pass_percent'] ) ? (int) $rules['pass_percent'] : null;
			Card::desc(
				sprintf(
					/* translators: 1: quiz mode, 2: pass mark. */
					__( 'Rules used: mode %1$s, pass mark %2$s.', 'rooster-lms' ),
					$mode->label(),
					QuizScreens::pass_mark( $mode, $pass )
				)
			);
		}
		echo wp_kses( RunView::html( $run, AdminModule::REEVALUATE_SLUG, array( 'quiz' => $unit->id ) ), Kses::admin() );
		if ( ! $done ) {
			Card::close();
			return;
		}
		$totals = $preview->totals;
		echo '<ul class="rooster-lms-counts rooster-lms-reeval-totals">';
		foreach ( array(
			'scanned'      => __( 'Attempts checked', 'rooster-lms' ),
			'upgraded'     => __( 'Attempts that pass now', 'rooster-lms' ),
			'newly_failed' => __( 'Practice attempts that get a failed result', 'rooster-lms' ),
			'completes'    => __( 'Lessons that complete', 'rooster-lms' ),
			'released'     => __( 'Failed attempts that become practice attempts', 'rooster-lms' ),
			'kept_passed'  => __( 'Passed attempts that stay passed', 'rooster-lms' ),
			'survey'       => __( 'Survey attempts (never re-evaluated)', 'rooster-lms' ),
		) as $key => $label ) {
			printf(
				'<li data-count="%1$s"><span class="rooster-lms-count-label">%2$s</span> <strong class="rooster-lms-count-value">%3$s</strong></li>',
				esc_attr( $key ),
				esc_html( $label ),
				esc_html( number_format_i18n( (int) ( $totals[ $key ] ?? 0 ) ) )
			);
		}
		echo '</ul>';
		Card::close();
		Card::open( self::PAGE, 'changes', array( 'flush' => true ) );
		$rows = $this->render_rows( $unit, $run, $preview );
		Card::close();
		if ( ! $apply && $rows > 0 ) {
			echo wp_kses( AdminPost::form( 'rooster_lms_reeval_apply', $preview->id ), Kses::admin() );
			Card::open( self::PAGE, 'apply' );
			Card::rows( array( RegradePage::notify_row( 'rooster-lms-reeval-notify' ) ) );
			Card::footer();
			echo wp_kses(
				Ui::button(
					__( 'Apply the re-evaluation', 'rooster-lms' ),
					'primary',
					array(
						'type'                     => 'submit',
						'data-rooster-lms-confirm' => __( 'Apply the re-evaluation to these attempts?', 'rooster-lms' ),
					)
				),
				Kses::admin()
			);
			Card::note( __( 'Applying gives these attempts their new result under the current rules and completes the lessons listed. Nobody loses a pass or a completion; completion dates and certificates already issued are not changed. A learner whose course completes now gets the course certificate.', 'rooster-lms' ) );
			Card::close();
			echo '</form>';
		}
	}

	private function render_rows( Unit $unit, Run $run, Run $preview ): int {
		unset( $preview );
		$table = new ReevalRowsTable( $unit->id, $run->id );
		DataTable::display( $table );
		return $table->total();
	}

	private function render_history( Unit $unit ): void {
		$table = new ReevalHistoryTable( $unit->id );
		$html  = DataTable::render( $table );
		if ( $table->found_nothing() ) {
			Card::open( self::PAGE, 'history' );
			Card::empty_state( __( 'No re-evaluation has been applied to this quiz.', 'rooster-lms' ) );
			Card::close();
			return;
		}
		Card::open( self::PAGE, 'history', array( 'flush' => true ) );
		echo wp_kses( $html, Kses::admin() );
		Card::close();
	}

	public function preview(): void {
		$unit_id = AdminPost::verify( 'rooster_lms_reeval_preview', QuizScreens::CAP );
		$unit    = QuizScreens::require_quiz( $unit_id );
		$back    = array( 'quiz' => $unit->id );
		if ( ! self::has_pending( Services::reevaluations()->pending( $unit->id ) ) ) {
			AdminPost::redirect( AdminModule::page_url( AdminModule::REEVALUATE_SLUG, $back ), 'reeval_nothing' );
			return;
		}
		$run    = null;
		$result = AdminPost::attempt(
			static function () use ( $unit, &$run ): string {
				$run = Services::reevaluations()->preview( $unit->id, AdminPost::actor() );
				return RunStatus::DONE === $run->status ? 'reeval_previewed' : 'reeval_preview_queued';
			}
		);
		if ( $run instanceof Run ) {
			$back['run'] = $run->id;
		}
		AdminPost::redirect( AdminModule::page_url( AdminModule::REEVALUATE_SLUG, $back ), $result[0] );
	}

	public function apply(): void {
		$preview_id = AdminPost::verify( 'rooster_lms_reeval_apply', QuizScreens::CAP );
		$preview    = Services::runs()->get( $preview_id );
		$unit_id    = null === $preview ? 0 : (int) ( $preview->options['unit_id'] ?? 0 );
		$unit       = QuizScreens::require_quiz( $unit_id );
		$notify     = Request::posted_flag( 'notify' );
		$back       = array(
			'quiz' => $unit->id,
			'run'  => $preview_id,
		);
		$result     = AdminPost::attempt(
			static function () use ( $preview_id, $notify, &$back ): string {
				$run         = Services::reevaluations()->apply( $preview_id, $notify, AdminPost::actor() );
				$back['run'] = $run->id;
				return 'reeval_apply_started';
			}
		);
		AdminPost::redirect( AdminModule::page_url( AdminModule::REEVALUATE_SLUG, $back ), $result[0] );
	}
}
