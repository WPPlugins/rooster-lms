<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\QuizScreens;
use RoosterLMS\Assessment\RegradeRow;
use RoosterLMS\UI\Column;

defined( 'ABSPATH' ) || exit;

final class RegradeKeptTable extends RunRowsTable {

	public const ID = 'admin.regrade-kept';

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return AdminModule::REGRADE_SLUG;
	}

	protected function kinds(): array {
		return array( 'regrade', 'regrade_apply' );
	}

	protected function row_kind(): int {
		return RegradeRow::KEPT;
	}

	public function arg_prefix(): string {
		return 'kept_';
	}

	public function columns(): array {
		return array(
			new Column( 'learner', __( 'Learner', 'rooster-lms' ), false, 'start', false ),
			new Column( 'attempt', __( 'Attempt', 'rooster-lms' ) ),
			new Column( 'score', __( 'Score (unchanged)', 'rooster-lms' ), false, 'end' ),
			new Column( 'result', __( 'Result (unchanged)', 'rooster-lms' ), priority: 'low' ),
		);
	}

	public function kind(): string {
		return 'wide';
	}

	public function caption(): string {
		return __( 'Attempts that keep their grades', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return __( 'No attempt only keeps its grades.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-regrade-kept';
	}

	public function labels(): array {
		return array(
			'more'  => __( 'More attempts that keep their grades', 'rooster-lms' ),
			'first' => __( 'First attempts', 'rooster-lms' ),
		);
	}

	public function row( mixed $row ): string {
		if ( ! $row instanceof RegradeRow ) {
			return '';
		}
		return sprintf(
			'<tr data-attempt="%1$d" data-kind="kept"><td>%2$s</td><td><a href="%3$s">#%1$d</a></td><td>%4$s</td><td>%5$s</td></tr>',
			(int) $row->attempt_id,
			esc_html( $this->names[ $row->user_id ] ?? '' ),
			esc_url( $this->attempt_url( $row ) ),
			esc_html( QuizScreens::score( $row->before_pct ) ),
			esc_html( $row->before_result->label() )
		);
	}
}
