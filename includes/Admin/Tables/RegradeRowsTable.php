<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\QuizScreens;
use RoosterLMS\Admin\RegradePage;
use RoosterLMS\Assessment\RegradeRow;
use RoosterLMS\UI\Column;

defined( 'ABSPATH' ) || exit;

final class RegradeRowsTable extends RunRowsTable {

	public const ID = 'admin.regrade-rows';

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return AdminModule::REGRADE_SLUG;
	}

	protected function kinds(): array {
		return array( 'regrade', 'regrade_apply' );
	}

	public function columns(): array {
		return array(
			new Column( 'learner', __( 'Learner', 'rooster-lms' ), false, 'start', false ),
			new Column( 'attempt', __( 'Attempt', 'rooster-lms' ) ),
			new Column( 'before', __( 'Score before', 'rooster-lms' ), false, 'end' ),
			new Column( 'after', __( 'Score after', 'rooster-lms' ), false, 'end' ),
			new Column( 'result_before', __( 'Result before', 'rooster-lms' ), priority: 'low' ),
			new Column( 'result_after', __( 'Result after', 'rooster-lms' ) ),
			new Column( 'applied', __( 'Applied', 'rooster-lms' ), priority: 'low' ),
		);
	}

	public function kind(): string {
		return 'wide';
	}

	public function caption(): string {
		return __( 'Changed', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return __( 'No attempt changes.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-regrade-rows';
	}

	public function row( mixed $row ): string {
		if ( ! $row instanceof RegradeRow ) {
			return '';
		}
		return sprintf(
			'<tr data-attempt="%1$d" class="%2$s"><td>%3$s</td><td><a href="%4$s">#%1$d</a></td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td><td>%9$s</td></tr>',
			(int) $row->attempt_id,
			esc_attr( RegradePage::flipped( $row ) ? 'rooster-lms-result-changed' : '' ),
			esc_html( $this->names[ $row->user_id ] ?? '' ),
			esc_url( $this->attempt_url( $row ) ),
			esc_html( QuizScreens::score( $row->before_pct ) ),
			esc_html( QuizScreens::score( $row->after_pct ) ),
			esc_html( $row->before_result->label() ),
			esc_html( $row->after_result->label() ),
			esc_html( QuizScreens::when( $row->applied_at ) )
		);
	}
}
