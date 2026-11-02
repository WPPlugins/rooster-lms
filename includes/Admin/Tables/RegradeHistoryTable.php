<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\QuizScreens;
use RoosterLMS\Domain\Services;
use RoosterLMS\UI\Column;

defined( 'ABSPATH' ) || exit;

final class RegradeHistoryTable extends QuizHistoryTable {

	public const ID = 'admin.regrade-history';

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return AdminModule::REGRADE_SLUG;
	}

	protected function history( int $quiz, int $limit, int $offset, bool $oldest_first ): array {
		return Services::regrades()->history_page( $quiz, $limit, $offset, $oldest_first );
	}

	protected function history_total( int $quiz ): int {
		return Services::regrades()->history_total( $quiz );
	}

	public function kind(): string {
		return 'wide';
	}

	public function columns(): array {
		return array(
			new Column( 'applied', __( 'Applied', 'rooster-lms' ), true, 'start', false ),
			new Column( 'by', __( 'By', 'rooster-lms' ) ),
			new Column( 'checked', __( 'Attempts checked', 'rooster-lms' ), false, 'end' ),
			new Column( 'changed', __( 'Attempts changed', 'rooster-lms' ), false, 'end' ),
			new Column( 'fail_to_pass', __( 'Failed → passed', 'rooster-lms' ), false, 'end', priority: 'low' ),
			new Column( 'pass_to_fail', __( 'Passed → failed', 'rooster-lms' ), false, 'end', priority: 'low' ),
		);
	}

	public function empty_text( bool $filtered ): string {
		return __( 'No regrade has been applied to this quiz.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-regrade-history';
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		return sprintf(
			'<tr data-run="%1$d"><td><a href="%2$s">%3$s</a></td><td>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td></tr>',
			(int) $row['run_id'],
			esc_url(
				AdminModule::page_url(
					AdminModule::REGRADE_SLUG,
					array(
						'quiz' => $this->ctx( 'quiz' ),
						'run'  => (int) $row['run_id'],
					)
				)
			),
			esc_html( QuizScreens::when( $row['applied_at'] ) ),
			esc_html( self::author( $row ) ),
			esc_html( number_format_i18n( (int) $row['scanned'] ) ),
			esc_html( number_format_i18n( (int) $row['changed'] ) ),
			esc_html( number_format_i18n( (int) $row['fail_to_pass'] ) ),
			esc_html( number_format_i18n( (int) $row['pass_to_fail'] ) )
		);
	}
}
