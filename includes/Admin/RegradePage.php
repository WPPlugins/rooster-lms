<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Assessment\QuizResult;
use RoosterLMS\Assessment\RegradeRow;
use RoosterLMS\Assessment\RegradeService;
use RoosterLMS\Content\Unit;
use RoosterLMS\Domain\Services;
use RoosterLMS\Admin\Tables\RegradeKeptTable;
use RoosterLMS\Admin\Tables\RegradeRowsTable;
use RoosterLMS\Admin\Tables\RegradeHistoryTable;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Jobs\RunStatus;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class RegradePage {

	public const ACTIONS = array(
		'rooster_lms_regrade_preview' => 'preview',
		'rooster_lms_regrade_apply'   => 'apply',
	);

	public const PER_PAGE = 50;

	public const PAGE = 'regrade';

	public function render(): void {
		AdminPost::require_cap( QuizScreens::CAP );
		$unit = QuizScreens::requested();
		if ( null === $unit ) {
			Page::open( self::PAGE, array( 'class' => 'rooster-lms-regrade' ) );
			Card::open( self::PAGE, 'quizzes', array( 'flush' => true ) );
			echo wp_kses( QuizScreens::chooser( AdminModule::REGRADE_SLUG ), Kses::admin() );
			Card::close();
			Page::close();
			return;
		}
		Page::open(
			self::PAGE,
			array(
				'record'  => QuizScreens::title( $unit ),
				'actions' => QuizScreens::edit_action( $unit ),
				'class'   => 'rooster-lms-regrade',
			)
		);
		echo wp_kses( QuizScreens::strip_html( $unit, self::PAGE ), Kses::admin() );
		$run = $this->requested_run( $unit );
		if ( null !== $run ) {
			$this->render_run( $unit, $run );
		} else {
			$this->render_questions( $unit );
		}
		$this->render_history( $unit );
		Page::close();
	}

	private function requested_run( Unit $unit ): ?Run {
		$id  = Request::int( 'run' );
		$run = $id > 0 ? Services::runs()->get( $id ) : null;
		if ( null === $run || ! in_array( $run->kind, array( 'regrade:' . $unit->id, 'regrade_apply:' . $unit->id ), true ) ) {
			return null;
		}
		return $run;
	}

	public static function realigned_text( int $unit_id ): string {
		$last = \RoosterLMS\Assessment\Realign::last( $unit_id );
		if ( null === $last ) {
			return '';
		}
		$when = \RoosterLMS\I18n\Format::datetime( gmdate( 'Y-m-d H:i:s', (int) $last['time'] ) );
		if ( (int) ( $last['queued'] ?? 0 ) > 0 ) {
			/* translators: %s: date and time. */
			return sprintf( __( 'A save on %s re-aligns the past attempts in the background: its run is below.', 'rooster-lms' ), $when );
		}
		/* translators: 1: date and time, 2: past attempts, 3: with a new score, 4: now passed, 5: no longer passed. */
		return sprintf( _n( 'Last re-aligned automatically on %1$s: %2$s past attempt (%3$s with a new score, %4$s now passed, %5$s no longer passed).', 'Last re-aligned automatically on %1$s: %2$s past attempts (%3$s with a new score, %4$s now passed, %5$s no longer passed).', (int) $last['aligned'], 'rooster-lms' ), $when, number_format_i18n( (int) $last['aligned'] ), number_format_i18n( (int) $last['recalculated'] ), number_format_i18n( (int) $last['now_pass'] ), number_format_i18n( (int) $last['no_longer_pass'] ) );
	}

	private function render_questions( Unit $unit ): void {
		$listed = self::earlier_questions( $unit->id );
		$stale  = array_values( array_filter( $listed, static fn( array $q ): bool => $q['regradable'] + $q['partly'] > 0 ) );
		$nothing = trim( __( 'Every past attempt is aligned with the current answer keys of its questions: there is nothing to regrade.', 'rooster-lms' ) . ' ' . self::realigned_text( $unit->id ) );
		if ( array() === $listed ) {
			Card::open( self::PAGE, 'questions' );
			Card::empty_state( $nothing );
			Card::close();
			return;
		}
		$chosen = Request::int( 'question' );
		echo wp_kses( AdminPost::form( 'rooster_lms_regrade_preview', $unit->id ), Kses::admin() );
		Card::open( self::PAGE, 'questions' );
		if ( array() === $stale ) {
			echo wp_kses( Ui::notice( $nothing, 'info' ), Kses::admin() );
		}
		$kit = Ui::kit_markup();
		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Questions to regrade', 'rooster-lms' ) . '</legend><ul class="' . ( $kit ? 'rooster-admin-checks' : 'rooster-lms-checklist' ) . ' rooster-lms-regrade-questions">';
		$texts = QuizScreens::question_texts( $unit->id );
		foreach ( $listed as $q ) {
			$checked = $chosen > 0 ? $chosen === $q['id'] : $q['regradable'] + $q['partly'] > 0;
			$text    = $texts[ $q['id'] ] ?? '';
			printf(
				$kit ? '<li data-question="%1$d" data-class="%2$s"><label class="rooster-admin-check"><input type="checkbox" name="questions[]" value="%1$d"%3$s /><span>%4$s</span></label>%6$s <span class="rooster-lms-regrade-class">%5$s</span></li>'
					: '<li data-question="%1$d" data-class="%2$s"><label><input type="checkbox" name="questions[]" value="%1$d"%3$s /> %4$s</label>%6$s <span class="rooster-lms-regrade-class">%5$s</span></li>',
				(int) $q['id'],
				esc_attr( $q['class'] ),
				$checked ? ' checked="checked"' : '',
				esc_html(
					sprintf(
						/* translators: 1: question number, 2: question type, 3: current version number. */
						__( 'Question %1$s (%2$s), answer key version %3$s', 'rooster-lms' ),
						number_format_i18n( $q['number'] ),
						$q['type'],
						number_format_i18n( $q['version_no'] )
					)
				),
				esc_html( self::class_text( $q ) ),
				'' === $text ? '' : ' <span class="rooster-lms-question-text">' . esc_html( $text ) . '</span>'
			);
		}
		echo '</ul></fieldset>';
		echo wp_kses( self::grading_fields( RegradeService::KEEP, false ), Kses::admin() );
		Card::footer();
		echo wp_kses( Ui::button( __( 'Preview the regrade', 'rooster-lms' ), 'primary', array( 'type' => 'submit' ) ), Kses::admin() );
		Card::note( __( 'These questions have a newer version than some of the answers given. Preview shows which attempts would change; nothing changes until you apply it. Essays, imported answers and answers whose question changed in a way that cannot be mapped keep their grades: the preview lists them and lets you award them full points instead.', 'rooster-lms' ) );
		Card::close();
		echo '</form>';
	}

	public static function grading_fields( string $mode, bool $keep_right ): string {
		$kit  = Ui::kit_markup();
		$item = $kit ? '<li><label class="rooster-admin-check">%1$s<span>%2$s</span></label> <span class="description">%3$s</span></li>' : '<li><label>%1$s %2$s</label> <span class="description">%3$s</span></li>';
		$html = '<fieldset class="rooster-lms-regrade-grading"><legend>' . esc_html__( 'When a question changed type', 'rooster-lms' ) . '</legend><ul class="' . ( $kit ? 'rooster-admin-checks' : 'rooster-lms-checklist' ) . '">';
		foreach ( array(
			RegradeService::KEEP    => array( __( 'Keep each answer right or wrong', 'rooster-lms' ), __( 'Every earlier answer moves to the new type and stays right, partly right or wrong as it was graded; its points follow the question\'s points now.', 'rooster-lms' ) ),
			RegradeService::REGRADE => array( __( 'Grade the answers again with the new answer key', 'rooster-lms' ), __( 'Every earlier answer moves to the new type and is graded with the correct answers of the new version.', 'rooster-lms' ) ),
		) as $value => $text ) {
			$html .= sprintf(
				$item,
				'<input type="radio" name="grading" value="' . esc_attr( $value ) . '"' . ( $value === $mode ? ' checked="checked"' : '' ) . ' />',
				esc_html( $text[0] ),
				esc_html( $text[1] )
			);
		}
		$html .= sprintf(
			$item,
			'<input type="checkbox" name="keep_right" value="1"' . ( $keep_right ? ' checked="checked"' : '' ) . ' />',
			esc_html__( 'Answers that were right stay right', 'rooster-lms' ),
			esc_html__( 'Also when the correct answers changed: nobody loses the points of a right answer.', 'rooster-lms' )
		);
		return $html . '</ul></fieldset>';
	}

	public static function grading_text( Run $preview ): string {
		$grading = RegradeService::grading_of( $preview );
		$text    = RegradeService::KEEP === $grading['mode']
			? __( 'Questions that changed type: each earlier answer keeps its right or wrong.', 'rooster-lms' )
			: __( 'Questions that changed type: the earlier answers are graded again with the new answer key.', 'rooster-lms' );
		if ( $grading['keep_right'] ) {
			$text .= ' ' . __( 'Answers that were right stay right.', 'rooster-lms' );
		}
		return $text;
	}

	public static function class_text( array $q ): string {
		$parts = array();
		if ( $q['regradable'] > 0 ) {
			/* translators: %s: number of answers. */
			$parts[] = sprintf( _n( 'Can be regraded: %s earlier answer.', 'Can be regraded: %s earlier answers.', $q['regradable'], 'rooster-lms' ), number_format_i18n( $q['regradable'] ) );
		}
		if ( $q['partly'] > 0 ) {
			/* translators: %s: number of answers. */
			$parts[] = sprintf( _n( 'Partly: %s earlier answer can be regraded unless the learner chose several options (those keep their grades).', 'Partly: %s earlier answers can be regraded unless the learner chose several options (those keep their grades).', $q['partly'], 'rooster-lms' ), number_format_i18n( $q['partly'] ) );
		}
		if ( $q['kept'] > 0 ) {
			/* translators: %s: number of answers. */
			$parts[] = sprintf( _n( 'Cannot be regraded: %s earlier answer keeps its grade (the question changed in a way that cannot be mapped, or the answer was imported). Preview to award full points instead.', 'Cannot be regraded: %s earlier answers keep their grades (the question changed in a way that cannot be mapped, or the answers were imported). Preview to award full points instead.', $q['kept'], 'rooster-lms' ), number_format_i18n( $q['kept'] ) );
		}
		if ( $q['awarded'] > 0 ) {
			/* translators: %s: number of answers. */
			$parts[] = sprintf( _n( '%s earlier answer was given full points.', '%s earlier answers were given full points.', $q['awarded'], 'rooster-lms' ), number_format_i18n( $q['awarded'] ) );
		}
		return implode( ' ', $parts );
	}

	public static function earlier_questions( int $unit_id ): array {
		$active   = Services::quiz_repo()->questions( $unit_id );
		$counts   = Services::quiz_versions()->stale( $unit_id );
		$versions = Services::quiz_repo()->versions( array_map( static fn( array $q ): int => $q['version_id'], $active ) );
		$out      = array();
		foreach ( $active as $i => $q ) {
			$c = $counts[ $q['id'] ] ?? array();
			$n = array(
				'regradable' => (int) ( $c['regradable'] ?? 0 ),
				'partly'     => (int) ( $c['partly'] ?? 0 ),
				'kept'       => (int) ( $c['kept'] ?? 0 ),
				'awarded'    => (int) ( $c['awarded'] ?? 0 ),
			);
			if ( 0 === array_sum( $n ) ) {
				continue;
			}
			$class   = $n['regradable'] > 0 ? 'regradable' : ( $n['partly'] > 0 ? 'partly' : ( $n['kept'] > 0 ? 'kept' : 'awarded' ) );
			$version = $versions[ $q['version_id'] ] ?? null;
			$out[]   = array(
				'id'         => (int) $q['id'],
				'number'     => (int) $i + 1,
				'type'       => ( null === $version ? $q['type'] : $version['key']->type )->label(),
				'version_no' => (int) ( $version['version_no'] ?? 0 ),
				'class'      => $class,
			) + $n;
		}
		return $out;
	}

	private function render_run( Unit $unit, Run $run ): void {
		$apply   = 'regrade_apply' === $run->handler_kind();
		$preview = $apply ? Services::runs()->get( $run->parent_id ) : $run;
		Card::open( self::PAGE, $apply ? 'applying' : 'preview' );
		echo wp_kses( RunView::html( $run, AdminModule::REGRADE_SLUG, array( 'quiz' => $unit->id ) ), Kses::admin() );
		if ( null === $preview || RunStatus::DONE !== $preview->status ) {
			Card::close();
			return;
		}
		$totals = $preview->totals;
		echo '<p class="rooster-lms-regrade-grading-used">' . esc_html( self::grading_text( $preview ) ) . '</p>';
		echo '<ul class="rooster-lms-counts rooster-lms-regrade-totals">';
		foreach ( array(
			'scanned'      => __( 'Attempts checked', 'rooster-lms' ),
			'changed'      => __( 'Attempts that change', 'rooster-lms' ),
			'fail_to_pass' => __( 'Failed → passed', 'rooster-lms' ),
			'pass_to_fail' => __( 'Passed → failed', 'rooster-lms' ),
			'carried'      => __( 'Attempts whose answers move to the new key, same score', 'rooster-lms' ),
			'held'         => __( 'Answers moved to the new version with their right or wrong kept', 'rooster-lms' ),
			'kept'         => __( 'Answers that keep their grades', 'rooster-lms' ),
			'awarded'      => __( 'Answers given full points', 'rooster-lms' ),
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
		Card::open( self::PAGE, 'changed', array( 'flush' => true ) );
		$this->render_rows( $unit, $run, $preview );
		Card::close();
		$this->render_kept( $unit, $run, $preview, $apply );
		if ( ! $apply && (int) ( $totals['changed'] ?? 0 ) + (int) ( $totals['carried'] ?? 0 ) > 0 ) {
			echo wp_kses( AdminPost::form( 'rooster_lms_regrade_apply', $preview->id ), Kses::admin() );
			Card::open( self::PAGE, 'apply' );
			Card::rows( array( self::notify_row( 'rooster-lms-regrade-notify' ) ) );
			Card::footer();
			echo wp_kses(
				Ui::button(
					__( 'Apply the regrade', 'rooster-lms' ),
					'primary',
					array(
						'type'                     => 'submit',
						'data-rooster-lms-confirm' => __( 'Apply the regrade to these attempts?', 'rooster-lms' ),
					)
				),
				Kses::admin()
			);
			Card::note( __( 'Applying updates the scores and results above. Completed lessons and courses stay completed, completion dates and certificates are not changed.', 'rooster-lms' ) );
			Card::close();
			echo '</form>';
		}
	}

	public static function notify_row( string $id ): string {
		return Field::row(
			__( 'Notifications', 'rooster-lms' ),
			Ui::check( '<input type="checkbox" name="notify" value="1" />', esc_html__( 'Notify the learners whose result changed', 'rooster-lms' ) ),
			\RoosterLMS\Core\Settings::get( 'points_enabled' ) ? __( 'Applying also sets the Quiz passed and Perfect quiz points of each learner to what their new results give.', 'rooster-lms' ) : '',
			array(
				'id'     => $id,
				'layout' => 'check',
			)
		);
	}

	private function render_rows( Unit $unit, Run $run, Run $preview ): void {
		unset( $preview );
		DataTable::display( new RegradeRowsTable( $unit->id, $run->id ) );
	}

	private function render_kept( Unit $unit, Run $run, Run $preview, bool $apply ): void {
		$summary = array_filter( Services::regrades()->kept_summary( $preview->id ), static fn( array $q ): bool => $q['kept'] + $q['awarded'] > 0 );
		if ( array() === $summary ) {
			return;
		}
		$numbers = array();
		$types   = array();
		foreach ( Services::quiz_repo()->questions( $unit->id ) as $i => $q ) {
			$numbers[ $q['id'] ] = (int) $i + 1;
			$types[ $q['id'] ]   = $q['type'];
		}
		$award = array_flip( RegradeService::award_of( $preview ) );
		$texts = QuizScreens::question_texts( $unit->id );
		if ( ! $apply ) {
			$hidden = array();
			foreach ( array_keys( RegradeService::versions_of( $preview ) ) as $question_id ) {
				$hidden[] = '<input type="hidden" name="questions[]" value="' . esc_attr( (string) $question_id ) . '" />';
			}
			$grading  = RegradeService::grading_of( $preview );
			$hidden[] = '<input type="hidden" name="grading" value="' . esc_attr( $grading['mode'] ) . '" />';
			$hidden[] = $grading['keep_right'] ? '<input type="hidden" name="keep_right" value="1" />' : '';
			echo wp_kses( AdminPost::form( 'rooster_lms_regrade_preview', $unit->id, array(), 'rooster-lms-regrade-again' ) . implode( '', $hidden ), Kses::admin() );
		}
		Card::open( self::PAGE, 'kept' );
		$body = '';
		foreach ( $summary as $question_id => $q ) {
			$reasons = array();
			foreach ( $q['reasons'] as $code => $n ) {
				$reasons[] = sprintf(
					/* translators: 1: why an answer keeps its grade, 2: number of answers. */
					__( '%1$s (answers: %2$s)', 'rooster-lms' ),
					QuizScreens::reason( (string) $code, null, $types[ $question_id ] ?? null ),
					number_format_i18n( (int) $n )
				);
			}
			$choice = '';
			if ( ! $apply ) {
				$choice = sprintf(
					'<br /><label><input type="checkbox" name="award_full[]" value="%1$d"%2$s /> %3$s</label>',
					(int) $question_id,
					isset( $award[ $question_id ] ) ? ' checked="checked"' : '',
					esc_html__( 'Award full points for this question to every affected attempt', 'rooster-lms' )
				);
			}
			$body .= sprintf(
				'<tr data-question="%1$d"><td>%2$s</td><td>%3$s</td><td>%4$s</td><td>%5$s</td><td>%6$s%7$s</td></tr>',
				(int) $question_id,
				esc_html(
					sprintf(
						/* translators: 1: question number, 2: question type. */
						__( 'Question %1$s (%2$s)', 'rooster-lms' ),
						number_format_i18n( $numbers[ $question_id ] ?? 0 ),
						isset( $types[ $question_id ] ) ? $types[ $question_id ]->label() : ''
					)
				) . ( '' === ( $texts[ $question_id ] ?? '' ) ? '' : '<br /><span class="rooster-lms-question-text">' . esc_html( $texts[ $question_id ] ) . '</span>' ),
				esc_html( number_format_i18n( $q['mapped'] ) ),
				esc_html( number_format_i18n( $q['kept'] ) ),
				esc_html( implode( '; ', $reasons ) ),
				esc_html( number_format_i18n( $q['awarded'] ) ),
				$choice
			);
		}
		DataTable::display_bare(
			array(
				__( 'Question', 'rooster-lms' ),
				new Column( 'mapped', __( 'Regraded on the new version', 'rooster-lms' ), false, 'end' ),
				new Column( 'kept', __( 'Keep their grades', 'rooster-lms' ), false, 'end' ),
				__( 'Why', 'rooster-lms' ),
				__( 'Given full points', 'rooster-lms' ),
			),
			$body,
			'rooster-lms-regrade-kept-summary'
		);
		Card::footer();
		if ( ! $apply ) {
			echo wp_kses( Ui::button( __( 'Preview again', 'rooster-lms' ), 'secondary', array( 'type' => 'submit' ) ), Kses::admin() );
		}
		Card::note( __( 'These answers cannot be regraded on the current version of their question, so they keep the grade they were given. Nothing changes for them unless you award full points for their question and preview again.', 'rooster-lms' ) );
		Card::close();
		if ( ! $apply ) {
			echo '</form>';
		}
		$table = new RegradeKeptTable( $unit->id, $run->id );
		$html  = DataTable::render( $table );
		if ( $table->total() > 0 ) {
			Card::open( self::PAGE, 'kept_attempts', array( 'flush' => true ) );
			echo wp_kses( $html, Kses::admin() );
			Card::close();
		}
	}

	private function render_history( Unit $unit ): void {
		$table = new RegradeHistoryTable( $unit->id );
		$html  = DataTable::render( $table );
		if ( $table->found_nothing() ) {
			Card::open( self::PAGE, 'history' );
			Card::empty_state( __( 'No regrade has been applied to this quiz.', 'rooster-lms' ) );
			Card::close();
			return;
		}
		Card::open( self::PAGE, 'history', array( 'flush' => true ) );
		echo wp_kses( $html, Kses::admin() );
		Card::close();
	}

	public static function stale_questions( int $unit_id ): array {
		$out = array();
		foreach ( self::earlier_questions( $unit_id ) as $q ) {
			if ( $q['regradable'] + $q['partly'] > 0 ) {
				$out[] = array(
					'id'         => $q['id'],
					'number'     => $q['number'],
					'type'       => $q['type'],
					'version_no' => $q['version_no'],
				);
			}
		}
		return $out;
	}

	public function preview(): void {
		$unit_id = AdminPost::verify( 'rooster_lms_regrade_preview', QuizScreens::CAP );
		$unit    = QuizScreens::require_quiz( $unit_id );
		$ids     = Request::posted_ints( 'questions' );
		$award   = Request::posted_ints( 'award_full' );
		$grading = RegradeService::REGRADE === Request::posted_key( 'grading' ) ? RegradeService::REGRADE : RegradeService::KEEP;
		$right   = Request::posted_flag( 'keep_right' );
		$back    = array( 'quiz' => $unit->id );
		if ( array() === $ids && array() === self::earlier_questions( $unit->id ) ) {
			AdminPost::redirect( AdminModule::page_url( AdminModule::REGRADE_SLUG, $back ), 'regrade_nothing' );
			return;
		}
		$run    = null;
		$result = AdminPost::attempt(
			static function () use ( $unit, $ids, $award, $grading, $right, &$run ): string {
				$run = Services::regrades()->preview( $unit->id, $ids, AdminPost::actor(), $award, $grading, $right );
				return RunStatus::DONE === $run->status ? 'regrade_previewed' : 'regrade_preview_queued';
			}
		);
		if ( $run instanceof Run ) {
			$back['run'] = $run->id;
		}
		AdminPost::redirect( AdminModule::page_url( AdminModule::REGRADE_SLUG, $back ), $result[0] );
	}

	public function apply(): void {
		$preview_id = AdminPost::verify( 'rooster_lms_regrade_apply', QuizScreens::CAP );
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
				$run         = Services::regrades()->apply( $preview_id, $notify, AdminPost::actor() );
				$back['run'] = $run->id;
				return 'regrade_apply_started';
			}
		);
		AdminPost::redirect( AdminModule::page_url( AdminModule::REGRADE_SLUG, $back ), $result[0] );
	}

	public static function flipped( RegradeRow $r ): bool {
		return QuizResult::NONE !== $r->before_result && $r->before_result !== $r->after_result;
	}
}
