<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Admin\Tables\AttemptsTable;
use RoosterLMS\Assessment\Attempt;
use RoosterLMS\Assessment\AttemptStatus;
use RoosterLMS\Assessment\ReviewMode;
use RoosterLMS\Content\Unit;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class AttemptsPage {

	public const ACTIONS = array();

	public const PER_PAGE = 50;

	public const PAGE = 'attempts';

	public function render(): void {
		AdminPost::require_cap( QuizScreens::CAP );
		$unit = QuizScreens::requested();
		if ( null === $unit ) {
			Page::open( self::PAGE, array( 'class' => 'rooster-lms-attempts' ) );
			Card::open( self::PAGE, 'quizzes', array( 'flush' => true ) );
			echo wp_kses( QuizScreens::chooser( AdminModule::ATTEMPTS_SLUG ), Kses::admin() );
			Card::close();
			Page::close();
			return;
		}
		Page::open(
			self::PAGE,
			array(
				'record'  => QuizScreens::title( $unit ),
				'actions' => QuizScreens::edit_action( $unit ),
				'class'   => 'rooster-lms-attempts',
			)
		);
		echo wp_kses( QuizScreens::strip_html( $unit, self::PAGE ), Kses::admin() );
		$attempt_id = Request::int( 'attempt' );
		if ( $attempt_id > 0 ) {
			$this->render_attempt( $unit, $attempt_id );
		} else {
			$this->render_list( $unit );
		}
		Page::close();
	}

	private function render_list( Unit $unit ): void {
		Card::open( self::PAGE, 'attempts', array( 'flush' => true ) );
		DataTable::display( new AttemptsTable( $unit->id ) );
		Card::close();
	}

	private function render_attempt( Unit $unit, int $attempt_id ): void {
		$all     = Ui::button(
			__( 'All attempts', 'rooster-lms' ),
			'outline',
			array(
				'href' => AdminModule::page_url( AdminModule::ATTEMPTS_SLUG, array( 'quiz' => $unit->id ) ),
				'size' => 'sm',
			)
		);
		$attempt = Services::attempt_repo()->get( $attempt_id );
		if ( null === $attempt || $attempt->unit_id !== $unit->id ) {
			Card::open( self::PAGE, 'attempt', array( 'actions' => $all ) );
			echo wp_kses( Ui::notice( __( 'That attempt does not belong to this quiz.', 'rooster-lms' ), 'destructive' ), Kses::admin() );
			Card::close();
			return;
		}
		$viewer  = get_current_user_id();
		$named   = current_user_can( AdminModule::REPORT_CAP ) || Services::grade_access()->can_grade( $viewer, $attempt );
		$name    = $named ? ( QuizScreens::names( array( $attempt->user_id ) )[ $attempt->user_id ] ?? '' ) : '';
		$actions = $all;
		if ( AttemptStatus::NEEDS_REVIEW === $attempt->status && Services::grade_access()->can_grade( $viewer, $attempt ) ) {
			$actions .= Ui::button(
				__( 'Grade the essays', 'rooster-lms' ),
				'primary',
				array(
					'href' => AdminModule::page_url( AdminModule::GRADING_SLUG, array( 'attempt' => $attempt->id ) ),
					'size' => 'sm',
				)
			);
		}
		$report = Request::int( 'report' );
		$extra  = $report > 0 ? array( 'report' => $report ) : array();
		$edit   = 1 === Request::int( 'edit' ) && Reports\AttemptActions::may_edit( $attempt, $viewer );
		if ( $edit ) {
			$actions .= Ui::button(
				__( 'Back to the review', 'rooster-lms' ),
				'outline',
				array(
					'href' => Reports\AttemptActions::review_url( $attempt, $extra ),
					'size' => 'sm',
				)
			);
		} elseif ( Reports\AttemptActions::may_edit( $attempt, $viewer ) ) {
			$actions .= Ui::button(
				__( 'Edit answers', 'rooster-lms' ),
				'outline',
				array(
					'href' => Reports\AttemptActions::review_url( $attempt, array( 'edit' => 1 ) + $extra ),
					'size' => 'sm',
				)
			);
		}
		if ( \RoosterLMS\Assessment\Reports\AttemptAllowances::may_grant( $attempt, $viewer ) ) {
			$actions .= Ui::button(
				__( 'Allow another attempt', 'rooster-lms' ),
				'outline',
				array(
					'href' => RowActions::url( Reports\ReportsPage::ALLOW_ACTION, $attempt->id ),
					'size' => 'sm',
				)
			);
		}
		Card::open(
			self::PAGE,
			'attempt',
			array(
				'title'   => $named
					/* translators: 1: learner name, 2: attempt number. */
					? sprintf( __( '%1$s, attempt %2$s', 'rooster-lms' ), $name, number_format_i18n( $attempt->attempt_no ) )
					/* translators: 1: user ID, 2: attempt number. */
					: sprintf( __( 'Learner #%1$d, attempt %2$s', 'rooster-lms' ), $attempt->user_id, number_format_i18n( $attempt->attempt_no ) ),
				'actions' => $actions,
				'host'    => true,
			)
		);
		$review = Services::review();
		if ( $edit ) {
			echo wp_kses( \RoosterLMS\Assessment\Reports\ReviewExtras::edit_form( $attempt, $review->staff_rows( $attempt, Names::display_language() ), $report ), Kses::admin() );
			if ( Ui::kit_markup() ) {
				Card::footer();
				echo wp_kses( \RoosterLMS\Assessment\Reports\ReviewExtras::edit_save_button(), Kses::admin() );
			}
			Card::close();
			return;
		}
		$staff = array(
			'tools'  => Reports\ReportsPage::may_correct( $attempt ),
			'report' => $report,
		);
		echo wp_kses( $review->attempt( $attempt, Names::display_language(), ReviewMode::FULL, $review->is_grader( $attempt, $viewer ), $staff ), Kses::admin() );
		Card::close();
	}

	public static function page( int $unit_id, int $before, int $limit, array $statuses = array(), int $offset = 0, array $user_ids = array() ): array {
		global $wpdb;
		$sql = SqlPart::of( 'SELECT * FROM %i WHERE unit_id = %d', Db::table( 'attempts' ), $unit_id )
			->add( SqlPart::and_in( 'status', array_map( static fn( AttemptStatus $s ): int => $s->value, $statuses ) ) )
			->add( SqlPart::and_in( 'user_id', array_values( array_filter( array_map( 'intval', $user_ids ), static fn( int $id ): bool => $id > 0 ) ) ) );
		if ( $before > 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND id < %d', $before ) );
		}
		$sql = $sql->add( SqlPart::of( ' ORDER BY id DESC LIMIT %d OFFSET %d', max( 1, $limit ), max( 0, $offset ) ) );
		return array_map( array( Attempt::class, 'from_row' ), Db::rows( $sql ) );
	}
}
