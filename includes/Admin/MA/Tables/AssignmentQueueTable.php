<?php

namespace RoosterLMS\Admin\MA\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\GradingPage;
use RoosterLMS\Admin\MA\AssignmentsTab;
use RoosterLMS\Admin\MA\Screen;
use RoosterLMS\Admin\Tables\AdminTable;
use RoosterLMS\Assessment\SubmissionStatus;
use RoosterLMS\Domain\Services;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class AssignmentQueueTable extends AdminTable {

	public const ID = 'admin.assignment-queue';

	private array $labels = array(
		'names'   => array(),
		'courses' => array(),
		'units'   => array(),
		'items'   => array(),
	);

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return AdminModule::GRADING_SLUG;
	}

	public function all(): bool {
		return $this->ctx( 'all' ) > 0;
	}

	protected function page_args(): array {
		return array( 'tab' => 'assignments' ) + ( $this->all() ? array( 'tries' => 'all' ) : array() );
	}

	public function columns(): array {
		return array(
			new Column( 'learner', __( 'Learner', 'rooster-lms' ), false, 'start', false ),
			new Column( 'course', __( 'Course', 'rooster-lms' ) ),
			new Column( 'assignment', __( 'Assignment', 'rooster-lms' ) ),
			new Column( 'try', __( 'Try', 'rooster-lms' ), false, 'end' ),
			new Column( 'submitted', __( 'Handed in', 'rooster-lms' ) ),
			new Column( 'files', __( 'Files', 'rooster-lms' ), false, 'end' ),
			new Column( 'status', __( 'Status', 'rooster-lms' ) ),
			new Column( 'actions', __( 'Actions', 'rooster-lms' ), false, 'start', false, true, false, true ),
		);
	}

	public function filters(): array {
		$scope = GradingPage::scope( get_current_user_id() );
		if ( $scope->site ) {
			$options = Screen::course_options( __( 'All courses', 'rooster-lms' ) );
		} else {
			$options = array( '' => __( 'All courses', 'rooster-lms' ) );
			foreach ( Screen::course_titles( $scope->course_ids ) as $id => $title ) {
				$options[ (string) $id ] = $title;
			}
		}
		return array( new Filter( 'course', __( 'Course', 'rooster-lms' ), $options ) );
	}

	public function local_filters(): array {
		return array( 'course' => array() );
	}

	public function filter_values( mixed $row ): array {
		return is_array( $row ) ? array( 'course' => array( (string) (int) $row['course_id'] ) ) : array();
	}

	public function per_page_options(): array {
		return array( 25, 50, 100 );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Assignments waiting for a grade', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return $this->all() ? __( 'No assignment has been handed in yet.', 'rooster-lms' ) : __( 'No assignments are waiting for a grade.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-ma-assignment-queue';
	}

	public function can_view( int $user_id, array $context ): bool {
		return $user_id > 0 && ! GradingPage::scope( $user_id )->is_empty();
	}

	public function page( TableQuery $q ): TablePage {
		$out   = Services::assignments()->queue( get_current_user_id(), (int) $q->filter( 'course' ), $this->all(), $q->page, $q->per_page );
		$rows  = $out['items'];
		$items = array();
		foreach ( Services::curriculum_repo()->items( array_map( static fn( array $r ): int => (int) $r['item_id'], $rows ) ) as $id => $item ) {
			if ( null !== $item ) {
				$items[ (int) $id ] = $item->unit_id;
			}
		}
		$this->labels = array(
			'names'   => array_replace( $this->labels['names'], array() === $rows ? array() : Screen::names( array_map( static fn( array $r ): int => (int) $r['user_id'], $rows ) ) ),
			'courses' => array_replace( $this->labels['courses'], Screen::course_titles( array_map( static fn( array $r ): int => (int) $r['course_id'], $rows ) ) ),
			'units'   => array_replace( $this->labels['units'], Screen::unit_titles( array_values( $items ) ) ),
			'items'   => array_replace( $this->labels['items'], $items ),
		);
		$total = $out['has_more'] ? null : ( $q->page - 1 ) * $q->per_page + count( $rows );
		return new TablePage( $rows, $total, $out['has_more'] );
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		$id     = (int) $row['id'];
		$user   = (int) ( $row['user_id'] ?? 0 );
		$unit   = $this->labels['items'][ (int) $row['item_id'] ] ?? 0;
		$status = AssignmentsTab::status_of( (string) $row['status'] );
		$badge  = null === $status ? '' : Ui::badge( $status->label(), SubmissionStatus::SUBMITTED === $status ? 'warning' : ( SubmissionStatus::PASSED === $status ? 'success' : 'secondary' ) );
		$name   = (string) ( $this->labels['names'][ $user ] ?? '' );
		$label  = SubmissionStatus::SUBMITTED === $status ? __( 'Grade', 'rooster-lms' ) : _x( 'Open', 'action', 'rooster-lms' );
		$open = Ui::button(
			$label,
			'secondary',
			array(
				'href' => AssignmentsTab::url( $id ),
				'size' => 'sm',
			) + ( '' !== $name ? array( 'aria-label' => $label . ' ' . $name ) : array() )
		);
		return '<tr data-submission="' . esc_attr( (string) $id ) . '">'
			. '<td>' . esc_html( $name ) . '</td>'
			. '<td>' . esc_html( $this->labels['courses'][ (int) $row['course_id'] ] ?? '#' . (int) $row['course_id'] ) . '</td>'
			. '<td>' . esc_html( $this->labels['units'][ $unit ] ?? '#' . $unit ) . '</td>'
			. '<td>' . esc_html( number_format_i18n( (int) $row['try_no'] ) ) . '</td>'
			. '<td>' . esc_html( Screen::when( null === $row['submitted_at'] ? null : (string) $row['submitted_at'] ) ) . '</td>'
			. '<td>' . esc_html( number_format_i18n( count( (array) $row['files'] ) ) ) . '</td>'
			. '<td>' . $badge . '</td>'
			. '<td>' . $open . '</td></tr>';
	}
}
