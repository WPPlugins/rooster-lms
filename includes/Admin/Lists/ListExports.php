<?php

namespace RoosterLMS\Admin\Lists;

use Rooster\Admin\Export;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\Assignments\AssignmentsPage;
use RoosterLMS\Admin\Lessons\LessonRows;
use RoosterLMS\Admin\Lessons\LessonsFilter;
use RoosterLMS\Admin\Lessons\LessonsPage;
use RoosterLMS\Admin\Lessons\LessonsQuery;
use RoosterLMS\Admin\Quizzes\QuizList;
use RoosterLMS\Admin\Quizzes\QuizzesPage;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Admin\Tables\AssignmentsTable;
use RoosterLMS\Admin\View;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Names;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\TableRequest;

defined( 'ABSPATH' ) || exit;

final class ListExports {

	public const QUIZZES     = 'rooster_lms_quizzes_export';
	public const LESSONS     = 'rooster_lms_lessons_export';
	public const ASSIGNMENTS = 'rooster_lms_assignments_export';

	public const ACTIONS = array(
		self::QUIZZES     => 'quizzes',
		self::LESSONS     => 'lessons',
		self::ASSIGNMENTS => 'assignments',
	);

	public const MAX = 5000;

	public static function url( string $action, string $format, array $args = array() ): string {
		return View::url( RowActions::url( $action, 0, array( 'format' => $format ) + $args ) );
	}

	public static function pair( string $action, array $args ): string {
		if ( ! class_exists( '\Rooster\Admin\Guidance' ) ) {
			return '';
		}
		return \Rooster\Admin\Guidance::export(
			array(
				'csv'   => self::url( $action, 'csv', $args ),
				'xlsx'  => self::url( $action, 'xlsx', $args ),
				'scope' => __( 'Exports every row the view, the filters and the search keep, every column', 'rooster-lms' ),
				'attrs' => array( 'data-rl-tree-export' => '' ),
			)
		);
	}

	public function quizzes(): void {
		AdminPost::verify( self::QUIZZES, QuizzesPage::CAP );
		$list = new QuizList( QuizList::from_request() );
		$list->load_whole( self::MAX );
		self::send( self::QUIZZES, 'quizzes', __( 'Quizzes', 'rooster-lms' ), QuizList::file_columns(), $list->file_rows() );
	}

	public function lessons(): void {
		AdminPost::verify( self::LESSONS, LessonsPage::CAP );
		self::send( self::LESSONS, 'lessons', __( 'Lessons', 'rooster-lms' ), self::lesson_columns(), self::lesson_rows( LessonsFilter::from_request(), Names::display_language() ) );
	}

	public static function lesson_columns(): array {
		return array(
			'title'      => __( 'Lesson', 'rooster-lms' ),
			'type'       => __( 'Type', 'rooster-lms' ),
			'categories' => __( 'Lesson categories', 'rooster-lms' ),
			'courses'    => __( 'Courses', 'rooster-lms' ),
			'in_course'  => __( 'In a course', 'rooster-lms' ),
			'status'     => __( 'Status', 'rooster-lms' ),
			'created'    => __( 'Created', 'rooster-lms' ),
			'id'         => __( 'ID', 'rooster-lms' ),
		);
	}

	public static function lesson_rows( LessonsFilter $f, string $lang ): array {
		$query = new LessonsQuery();
		$page  = $query->page( new LessonsFilter( $f->view, $f->course, $f->category, $f->type, $f->orphans, $f->search, 1, $f->orderby, $f->order ), $lang, self::MAX );
		$cats  = $query->categories( $lang );
		$types = LessonRows::type_labels();
		$rows  = array();
		foreach ( $page['lessons'] as $id => $lesson ) {
			$courses = array();
			foreach ( $page['placements'][ $id ] ?? array() as $p ) {
				$courses[ (int) $p['course'] ] = (string) $p['course_title'];
			}
			$status = get_post_status_object( (string) $lesson['status'] );
			$rows[] = array(
				'title'      => '' !== trim( (string) $lesson['title'] ) ? (string) $lesson['title'] : __( '(no title)', 'rooster-lms' ),
				'type'       => (string) ( $types[ $lesson['type'] ] ?? $lesson['type'] ),
				'categories' => implode( "\n", array_filter( array_map( static fn( int $c ): string => (string) ( $cats[ $c ]['title'] ?? '' ), $lesson['cats'] ) ) ),
				'courses'    => implode( "\n", $courses ),
				'in_course'  => array() !== $courses ? __( 'Yes', 'rooster-lms' ) : __( 'No', 'rooster-lms' ),
				'status'     => null !== $status ? (string) $status->label : (string) $lesson['status'],
				'created'    => '' !== (string) $lesson['created'] ? Format::datetime( (string) $lesson['created'] ) : '',
				'id'         => (int) $id,
			);
		}
		return $rows;
	}

	public function assignments(): void {
		AdminPost::verify( self::ASSIGNMENTS, AssignmentsPage::CAP );
		$table = ( new AssignmentsTable() )->with_context( array( 'view' => (int) array_search( AssignmentsPage::view(), AssignmentsPage::VIEWS, true ) ) );
		$q     = TableQuery::from_args( $table, TableRequest::args( $table ) );
		$page  = $table->page( new TableQuery( 1, self::MAX, $q->orderby, $q->order, $q->search, $q->filters ) );
		$req   = Export::request(
			AssignmentsTable::file_columns(),
			array(),
			array(
				'nonce'  => AdminPost::nonce_action( self::ASSIGNMENTS ),
				'prefix' => $table->arg_prefix(),
			)
		);
		$rows  = array();
		foreach ( $page->rows as $row ) {
			if ( is_array( $row ) && ( array() === $req['ids'] || in_array( (string) $row['id'], $req['ids'], true ) ) ) {
				$rows[] = $table->file_row( $row );
			}
		}
		self::write( 'assignments', __( 'Assignments', 'rooster-lms' ), $req, $rows );
	}

	private static function send( string $action, string $name, string $sheet, array $columns, array $rows ): void {
		self::write( $name, $sheet, Export::request( $columns, array(), array( 'nonce' => AdminPost::nonce_action( $action ) ) ), $rows );
	}

	private static function write( string $name, string $sheet, array $req, array $rows ): void {
		$file = $name . '-' . gmdate( 'Y-m-d' );
		if ( 'xlsx' === $req['format'] ) {
			Export::xlsx(
				$file,
				array(
					array(
						'name'    => $sheet,
						'columns' => $req['columns'],
						'rows'    => $rows,
					),
				)
			);
		} else {
			Export::csv( $file, $req['columns'], $rows );
		}
		exit;
	}
}
