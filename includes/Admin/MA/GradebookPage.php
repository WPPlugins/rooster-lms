<?php

namespace RoosterLMS\Admin\MA;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\MA\Tables\GradebookTable;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Spreadsheet\CsvWriter;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class GradebookPage {

	public const SLUG = 'rooster-lms-gradebook';

	public const PAGE = 'gradebook';

	public const CAP = AdminModule::REPORT_CAP;

	public const EXPORT = 'rooster_lms_w2_gradebook_csv';

	public const ACTIONS = array(
		self::EXPORT => 'export',
	);

	private const BATCH = 200;

	public static function url( array $args = array() ): string {
		return AdminModule::page_url( self::SLUG, $args );
	}

	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- a Rooster site capability.
			wp_die( esc_html__( 'Sorry, you are not allowed to see the gradebook.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$courses = Screen::courses();
		$course  = Request::int( 'course' );
		$course  = isset( $courses[ $course ] ) ? $course : 0;
		Page::open( self::PAGE, array( 'class' => 'rooster-lms-ma-gradebook-page' ) );
		$options = '<option value="">' . esc_html__( 'Choose a course', 'rooster-lms' ) . '</option>';
		foreach ( $courses as $id => $title ) {
			$options .= '<option value="' . esc_attr( (string) $id ) . '"' . selected( $id, $course, false ) . '>' . esc_html( $title ) . '</option>';
		}
		$picker = Ui::kit_markup()
			? '<form method="get" action="' . esc_url( admin_url( AdminModule::PARENT ) ) . '" class="' . esc_attr( Ui::filters_class( 'rooster-lms-ma-course-picker' ) ) . '">'
				. AdminPost::hidden_get( self::SLUG )
				. Ui::filter_start( __( 'Course', 'rooster-lms' ), 'rooster-lms-gradebook-course' ) . '<select id="rooster-lms-gradebook-course" name="course" class="' . esc_attr( Ui::select_class() ) . '" required>' . $options . '</select>' . Ui::filter_end()
				. Ui::filter_actions( Ui::button( __( 'Show the gradebook', 'rooster-lms' ), 'secondary', array( 'type' => 'submit' ) ) ) . '</form>'
			: '<form method="get" action="' . esc_url( admin_url( AdminModule::PARENT ) ) . '" class="rooster-lms-ma-inline-form rooster-lms-ma-course-picker">'
				. AdminPost::hidden_get( self::SLUG )
				. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-gradebook-course">' . esc_html__( 'Course', 'rooster-lms' ) . '</label>'
				. '<select id="rooster-lms-gradebook-course" name="course" class="rooster-lms-select" required>' . $options . '</select></p>'
				. Ui::button( __( 'Show the gradebook', 'rooster-lms' ), 'secondary', array( 'type' => 'submit' ) ) . '</form>';
		Card::open( self::PAGE, 'course' );
		echo wp_kses( $picker, Kses::admin() );
		Card::close();
		if ( $course <= 0 ) {
			Card::open( self::PAGE, 'grid' );
			Card::empty_state( __( 'Choose a course', 'rooster-lms' ), __( 'Its learners appear with their scores in every quiz and assignment, with the letters of the grade scale.', 'rooster-lms' ) );
			Card::close();
			Page::close();
			return;
		}
		echo wp_kses( self::grid_html( ( new GradebookTable() )->with_context( array( 'course' => $course ) ), self::PAGE, 'grid', $courses[ $course ] ), Kses::admin() );
		Page::close();
	}

	public static function grid_html( GradebookTable $table, string $page, string $card, string $title = '' ): string {
		$html = Card::open_html(
			$page,
			$card,
			array(
				'flush' => true,
				'title' => $title,
			)
		) . DataTable::render( $table );
		if ( count( $table->items() ) > GradebookTable::COLUMNS ) {
			/* translators: %s: the number of quizzes and assignments shown as columns. */
			$html .= Card::footer_html() . Card::note_html( sprintf( __( 'The first %s quizzes and assignments are shown; the CSV export has every one.', 'rooster-lms' ), number_format_i18n( GradebookTable::COLUMNS ) ) );
		} elseif ( array() === $table->items() ) {
			$html .= Card::footer_html() . Card::note_html( __( 'This course has no quizzes or assignments yet: the grid shows its progress and score only.', 'rooster-lms' ) );
		}
		return $html . Card::close_html();
	}

	public static function export_url( int $course ): string {
		$args = array();
		foreach ( array( 'org', 'cohort' ) as $key ) {
			if ( array() !== Request::ints( $key ) ) {
				$args[ $key ] = implode( ',', Request::ints( $key ) );
			}
		}
		if ( '' !== Request::search() ) {
			$args['s'] = Request::search();
		}
		return \RoosterLMS\Admin\View::url( RowActions::url( self::EXPORT, $course, $args ) );
	}

	public function export(): void {
		$course = AdminPost::verify( self::EXPORT, 'read' );
		if ( ! \RoosterLMS\Admin\CourseLearners\CourseLearnersPage::can_view( $course, get_current_user_id() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="gradebook-' . $course . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );
		self::write( $course, Request::ints( 'org' ), Request::ints( 'cohort' ), Request::search(), fopen( 'php://output', 'wb' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- the download stream.
		exit;
	}

	public static function write( int $course, array $orgs, array $cohorts, string $search, $out ): void {
		$table  = ( new GradebookTable() )->with_context( array( 'course' => $course ) );
		$items  = $table->items();
		$titles = Screen::unit_titles( array_column( $items, 'unit' ) );
		$head   = array( __( 'Learner', 'rooster-lms' ), __( 'Account ID', 'rooster-lms' ) );
		foreach ( $items as $info ) {
			$head[] = $titles[ $info['unit'] ] ?? '#' . $info['unit'];
		}
		$head[] = __( 'Progress', 'rooster-lms' );
		$head[] = __( 'Course score', 'rooster-lms' );
		$csv    = new CsvWriter( $out, $head );
		$where  = $table->where( $orgs, $cohorts, $search );
		$offset = 0;
		do {
			$learners = $table->learners( $where, 'name', 'asc', self::BATCH, $offset );
			$grid     = $table->grid_of( $learners, array_keys( $items ) );
			foreach ( $learners as $l ) {
				$user = $l['user_id'];
				$row  = array( $grid['names'][ $user ] ?? '', $user );
				foreach ( $items as $item => $info ) {
					$row[] = $table->cell_text( $grid['scores'][ $user ][ $item ] ?? null, $info['unit'] );
				}
				$course_row = $grid['course'][ $user ] ?? null;
				$row[]      = null === $course_row ? '' : $course_row['percent'];
				$row[]      = null === $course_row || null === $course_row['score'] ? '' : $course_row['score'];
				$csv->add_row( $row );
			}
			$offset += self::BATCH;
		} while ( count( $learners ) >= self::BATCH );
	}
}
