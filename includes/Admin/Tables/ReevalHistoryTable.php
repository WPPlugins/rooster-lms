<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\QuizScreens;
use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Domain\Services;
use RoosterLMS\UI\Column;

defined( 'ABSPATH' ) || exit;

final class ReevalHistoryTable extends QuizHistoryTable {

	public const ID = 'admin.reeval-history';

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return AdminModule::REEVALUATE_SLUG;
	}

	protected function history( int $quiz, int $limit, int $offset, bool $oldest_first ): array {
		return Services::reevaluations()->history_page( $quiz, $limit, $offset, $oldest_first );
	}

	protected function history_total( int $quiz ): int {
		return Services::reevaluations()->history_total( $quiz );
	}

	public function kind(): string {
		return 'wide';
	}

	public function columns(): array {
		return array(
			new Column( 'applied', __( 'Applied', 'rooster-lms' ), true, 'start', false ),
			new Column( 'by', __( 'By', 'rooster-lms' ) ),
			new Column( 'rules', __( 'Rules used', 'rooster-lms' ), priority: 'low' ),
			new Column( 'checked', __( 'Attempts checked', 'rooster-lms' ), false, 'end' ),
			new Column( 'upgraded', __( 'Attempts that pass now', 'rooster-lms' ), false, 'end' ),
			new Column( 'completes', __( 'Lessons completed', 'rooster-lms' ), false, 'end', priority: 'low' ),
		);
	}

	public function empty_text( bool $filtered ): string {
		return __( 'No re-evaluation has been applied to this quiz.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-reeval-history';
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		$rules = (array) $row['rules'];
		$mode  = QuizMode::tryFrom( (int) ( $rules['mode'] ?? 1 ) ) ?? QuizMode::GRADED;
		$pass  = isset( $rules['pass_percent'] ) && is_numeric( $rules['pass_percent'] ) ? (int) $rules['pass_percent'] : null;
		return sprintf(
			'<tr data-run="%1$d"><td><a href="%2$s">%3$s</a></td><td>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td></tr>',
			(int) $row['run_id'],
			esc_url(
				AdminModule::page_url(
					AdminModule::REEVALUATE_SLUG,
					array(
						'quiz' => $this->ctx( 'quiz' ),
						'run'  => (int) $row['run_id'],
					)
				)
			),
			esc_html( QuizScreens::when( $row['applied_at'] ) ),
			esc_html( self::author( $row ) ),
			esc_html( $mode->label() . ', ' . QuizScreens::pass_mark( $mode, $pass ) ),
			esc_html( number_format_i18n( (int) $row['scanned'] ) ),
			esc_html( number_format_i18n( (int) $row['upgraded'] ) ),
			esc_html( number_format_i18n( (int) $row['completes'] ) )
		);
	}
}
