<?php

namespace RoosterLMS\Admin\Quizzes;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\TranslationLinks;
use RoosterLMS\Admin\Tables\QuizzesTable;
use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Assessment\QuizService;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\UnitType;
use RoosterLMS\CourseBuilder\EditorPreference;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Providers;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class QuizList {

	public const PER_PAGE = 100;

	public const COURSE_LIMIT = 500;

	public const LOCAL_CAP = 500;

	private bool $local = false;

	private ?QuizzesTable $table = null;

	public const VIEWS = array( 'all', 'banks', 'unplaced', 'trash' );

	public const MODES = array( 'graded', 'practice', 'survey' );

	public const STATUSES = array( 'publish', 'draft', 'pending', 'private' );

	public array $state;

	private array $rows = array();

	private int $total = 0;

	private array $figures = array();

	private array $placements = array();

	private array $drawers = array();

	private array $drawer_titles = array();

	private array $languages = array();

	private array $types = array();

	private array $only = array();

	private int $whole = 0;

	public function load_whole( int $max ): void {
		$this->whole = max( 1, $max );
		$this->load();
	}

	public static function file_columns(): array {
		return array(
			'title'     => __( 'Quiz', 'rooster-lms' ),
			'mode'      => __( 'Mode', 'rooster-lms' ),
			'courses'   => __( 'Courses', 'rooster-lms' ),
			'in_course' => __( 'In a course', 'rooster-lms' ),
			'questions' => __( 'Questions', 'rooster-lms' ),
			'attempts'  => __( 'Attempts', 'rooster-lms' ),
			'pending'   => __( 'To grade', 'rooster-lms' ),
			'last'      => __( 'Last attempt', 'rooster-lms' ),
			'status'    => __( 'Status', 'rooster-lms' ),
			'created'   => __( 'Created', 'rooster-lms' ),
			'id'        => __( 'ID', 'rooster-lms' ),
		);
	}

	public function file_rows(): array {
		$out = array();
		foreach ( $this->rows as $row ) {
			$unit    = (int) $row['id'];
			$mode    = QuizMode::tryFrom( (int) $row['quiz_mode'] ) ?? QuizMode::GRADED;
			$courses = QuizMode::BANK === $mode ? array() : array_values( array_unique( array_map( static fn( array $chip ): string => (string) $chip['title'], $this->chip_list( $unit ) ) ) );
			$status  = get_post_status_object( (string) $row['post_status'] );
			$last    = (string) ( $this->figures['last'][ $unit ] ?? '' );
			$out[]   = array(
				'title'     => $this->title( $row ),
				'mode'      => $mode->label(),
				'courses'   => implode( "\n", $courses ),
				'in_course' => array() !== $courses ? __( 'Yes', 'rooster-lms' ) : __( 'No', 'rooster-lms' ),
				'questions' => (int) ( $this->figures['questions'][ $unit ] ?? 0 ),
				'attempts'  => QuizMode::BANK === $mode ? '' : (int) ( $this->figures['attempts'][ $unit ] ?? 0 ),
				'pending'   => QuizMode::BANK === $mode ? '' : (int) ( $this->figures['pending'][ $unit ] ?? 0 ),
				'last'      => '' !== $last ? Format::datetime( $last ) : '',
				'status'    => null !== $status ? (string) $status->label : (string) $row['post_status'],
				'created'   => '' !== (string) ( $row['post_date'] ?? '' ) ? Format::datetime( (string) $row['post_date'] ) : '',
				'id'        => $unit,
			);
		}
		return $out;
	}

	public function only( array $units ): self {
		$this->only = array_values( array_filter( array_map( 'intval', $units ) ) );
		return $this;
	}

	public function __construct( array $state = array() ) {
		$this->state = self::clean( $state );
	}

	public static function from_request(): array {
		return self::clean(
			array(
				'view'   => \RoosterLMS\Admin\Request::key( 'view' ),
				'course' => \RoosterLMS\Admin\Request::int( 'course' ),
				'mode'   => \RoosterLMS\Admin\Request::key( 'mode' ),
				'status' => \RoosterLMS\Admin\Request::key( 'status' ),
				's'      => \RoosterLMS\Admin\Request::text( 's' ),
				'paged'  => \RoosterLMS\Admin\Request::int( 'paged' ),
			)
		);
	}

	private static function clean( array $in ): array {
		$view   = (string) ( $in['view'] ?? '' );
		$mode   = (string) ( $in['mode'] ?? '' );
		$status = (string) ( $in['status'] ?? '' );
		$search = trim( (string) ( $in['s'] ?? '' ) );
		return array(
			'view'   => in_array( $view, self::VIEWS, true ) ? $view : 'all',
			'course' => max( 0, (int) ( $in['course'] ?? 0 ) ),
			'mode'   => in_array( $mode, self::MODES, true ) ? $mode : '',
			'status' => in_array( $status, self::STATUSES, true ) ? $status : '',
			's'      => function_exists( 'mb_substr' ) ? mb_substr( $search, 0, TableQuery::SEARCH_MAX ) : substr( $search, 0, TableQuery::SEARCH_MAX ),
			'paged'  => max( 1, (int) ( $in['paged'] ?? 1 ) ),
		);
	}

	public function load(): void {
		$filters = array();
		if ( $this->state['course'] > 0 ) {
			$filters['course'] = (string) $this->state['course'];
		}
		$filters['status'] = 'trash' === $this->state['view'] ? 'trash' : $this->state['status'];
		$filters['mode']   = match ( $this->state['view'] ) {
			'banks' => 'bank',
			default => '' !== $this->state['mode'] ? $this->state['mode'] : '',
		};
		if ( 'unplaced' === $this->state['view'] ) {
			$filters['placed'] = 'none';
		}
		if ( array() !== $this->only ) {
			$filters = array(
				'units'  => implode( ',', $this->only ),
				'status' => '',
			);
		}
		$table       = new QuizzesTable();
		$this->table = $table;
		$page        = null;
		if ( array() === $this->only && 0 === $this->whole ) {
			$view = array_intersect_key( $filters, array_flip( array( 'placed' ) ) ) + array(
				'status' => 'trash' === $this->state['view'] ? 'trash' : '',
				'mode'   => 'banks' === $this->state['view'] ? 'bank' : '',
			);
			$all  = $table->page( new TableQuery( 1, self::LOCAL_CAP, 'title', 'asc', '', $view ) );
			if ( null !== $all->total && $all->total <= self::LOCAL_CAP ) {
				$page        = $all;
				$this->local = true;
			}
		}
		$query = $this->whole > 0
			? new TableQuery( 1, $this->whole, 'title', 'asc', $this->state['s'], $filters )
			: new TableQuery( $this->state['paged'], self::PER_PAGE, 'title', 'asc', $this->state['s'], $filters );
		$page  = $page ?? $table->page( $query );
		if ( ! $this->local && array() === $page->rows && $this->state['paged'] > 1 && $page->total > 0 ) {
			$this->state['paged'] = (int) ceil( $page->total / self::PER_PAGE );
			$page                 = $table->page( new TableQuery( $this->state['paged'], self::PER_PAGE, 'title', 'asc', $this->state['s'], $filters, '', array(), $page->total ) );
		}
		$this->rows    = array_values( array_filter( $page->rows, 'is_array' ) );
		$this->total   = $page->total;
		$this->figures = $table->figures();
		$units         = array_map( static fn( array $r ): int => (int) $r['id'], $this->rows );
		$this->load_positions();
		if ( $this->state['course'] > 0 ) {
			$this->rows = self::in_course_order( $this->rows, $this->placements, $this->state['course'] );
		}
		$banks = array();
		foreach ( $this->rows as $row ) {
			if ( QuizMode::BANK->value === (int) $row['quiz_mode'] ) {
				$banks[] = (int) $row['id'];
			}
		}
		$this->load_drawers( $banks );
		$this->load_languages( $units );
		$this->types = \RoosterLMS\Admin\Questions\QuestionRows::type_counts( $units );
	}

	public static function in_course_order( array $rows, array $placements, int $course ): array {
		$keyed = array();
		foreach ( array_values( $rows ) as $i => $row ) {
			$at = PHP_INT_MAX;
			foreach ( $placements[ (int) $row['id'] ] ?? array() as $p ) {
				if ( (int) $p['course'] === $course ) {
					$at = min( $at, (int) $p['index'] );
				}
			}
			$keyed[] = array( $at, $i, $row );
		}
		usort( $keyed, static fn( array $a, array $b ): int => array( $a[0], $a[1] ) <=> array( $b[0], $b[1] ) );
		return array_map( static fn( array $k ): array => $k[2], $keyed );
	}

	private function load_positions(): void {
		$courses = array();
		foreach ( $this->figures['courses'] ?? array() as $list ) {
			foreach ( (array) $list as $course ) {
				$courses[ (int) $course ] = true;
			}
		}
		$this->placements = self::positions( array_keys( $courses ), array_map( static fn( array $r ): int => (int) $r['id'], $this->rows ) );
	}

	public static function positions( array $courses, array $units ): array {
		$courses = array_values( array_unique( array_filter( array_map( 'intval', $courses ) ) ) );
		if ( array() === $courses || array() === $units ) {
			return array();
		}
		$rows   = Db::rows(

				'SELECT i.id, i.course_id, i.unit_id, COALESCE(i.section_id, 0) AS section_id, s.title AS section_title FROM %i i LEFT JOIN %i s ON s.id = i.section_id
				WHERE i.state = 1 AND i.course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ')
				ORDER BY i.course_id, i.section_id IS NOT NULL, s.position, s.id, i.position, i.id',
				array_merge( array( Db::table( 'items' ), Db::table( 'sections' ) ), $courses )

		);
		$counts = array();
		$found  = array();
		$in     = array();
		foreach ( $rows as $row ) {
			$course            = (int) $row['course_id'];
			$key               = $course . ':' . (int) $row['section_id'];
			$counts[ $course ] = ( $counts[ $course ] ?? 0 ) + 1;
			$in[ $key ]        = ( $in[ $key ] ?? 0 ) + 1;
			$found[]           = array(
				'item'          => (int) $row['id'],
				'course'        => $course,
				'unit'          => (int) $row['unit_id'],
				'section'       => (int) $row['section_id'],
				'section_title' => trim( wp_strip_all_tags( (string) ( $row['section_title'] ?? '' ) ) ),
				'index'         => $counts[ $course ],
				'at'            => $in[ $key ],
				'key'           => $key,
			);
		}
		$wanted = array_fill_keys( array_map( 'intval', $units ), true );
		$out    = array();
		foreach ( $found as $f ) {
			if ( isset( $wanted[ $f['unit'] ] ) ) {
				$out[ $f['unit'] ][] = array(
					'item'          => $f['item'],
					'course'        => $f['course'],
					'section'       => $f['section'],
					'index'         => $f['index'],
					'of'            => $counts[ $f['course'] ],
					'section_title' => $f['section_title'],
					'at'            => $f['at'],
					'in_section'    => $in[ $f['key'] ],
				);
			}
		}
		return $out;
	}

	private function load_drawers( array $banks ): void {
		if ( array() === $banks ) {
			return;
		}
		$quizzes = array();
		foreach ( Db::rows( 'SELECT DISTINCT bank_unit_id, quiz_unit_id FROM %i WHERE bank_unit_id IN (' . implode( ',', array_fill( 0, count( $banks ), '%d' ) ) . ') ORDER BY quiz_unit_id', array_merge( array( Db::table( 'question_draws' ) ), $banks ) ) as $row ) {
			$this->drawers[ (int) $row['bank_unit_id'] ][] = (int) $row['quiz_unit_id'];
			$quizzes[ (int) $row['quiz_unit_id'] ]         = true;
		}
		if ( array() !== $quizzes ) {
			$this->drawer_titles = Services::posts()->titles( ObjectType::UNIT, array_keys( $quizzes ), Names::display_language() );
		}
	}

	public static function other_languages(): array {
		$all = array_values( array_unique( array_map( array( Language::class, 'normalize' ), Providers::current()->languages() ) ) );
		if ( count( $all ) < 2 ) {
			return array();
		}
		$shown = Language::normalize( Names::display_language() );
		return array_values( array_filter( $all, static fn( string $lang ): bool => '' !== $lang && $lang !== $shown ) );
	}

	private function load_languages( array $units ): void {
		if ( array() === $units || array() === self::other_languages() ) {
			return;
		}
		global $wpdb;
		foreach ( Db::rows( 'SELECT op.object_id, op.lang, op.post_id, p.post_status FROM %i op JOIN %i p ON p.ID = op.post_id WHERE op.object_type = %d AND op.object_id IN (' . implode( ',', array_fill( 0, count( $units ), '%d' ) ) . ')', array_merge( array( Db::table( 'object_posts' ), $wpdb->posts, ObjectType::UNIT->value ), $units ) ) as $row ) {
			$this->languages[ (int) $row['object_id'] ][ Language::normalize( (string) $row['lang'] ) ] = array(
				'post'   => (int) $row['post_id'],
				'status' => (string) $row['post_status'],
			);
		}
	}

	public function total(): int {
		return $this->total;
	}

	public function local(): bool {
		return $this->local;
	}

	private function facets( array $row ): array {
		if ( ! $this->local || null === $this->table ) {
			return array();
		}
		$mode = QuizMode::tryFrom( (int) $row['quiz_mode'] );
		return $this->table->filter_values( $row ) + array( 'mode' => null !== $mode ? array( $mode->slug() ) : array() );
	}

	public function raw_rows(): array {
		return $this->rows;
	}

	public function placements( int $unit ): array {
		return $this->placements[ $unit ] ?? array();
	}

	private function title( array $row ): string {
		$title = wp_strip_all_tags( (string) ( $this->figures['titles'][ (int) $row['id'] ]['title'] ?? '' ) );
		if ( '' === trim( $title ) ) {
			$title = (string) $row['post_title'];
		}
		return '' !== trim( $title ) ? $title : __( '(no title)', 'rooster-lms' );
	}

	private function course_title( int $course ): string {
		$title = wp_strip_all_tags( (string) ( $this->figures['course_t'][ $course ]['title'] ?? '' ) );
		/* translators: %d: course ID. */
		return '' !== trim( $title ) ? $title : sprintf( __( 'Course #%d', 'rooster-lms' ), $course );
	}

	public function tree_rows(): array {
		$out   = array();
		$trash = 'trash' === $this->state['view'];
		foreach ( $this->rows as $row ) {
			$unit       = (int) $row['id'];
			$mode       = QuizMode::tryFrom( (int) $row['quiz_mode'] ) ?? QuizMode::GRADED;
			$bank       = QuizMode::BANK === $mode;
			$title      = $this->title( $row );
			$post       = (int) $row['home_post_id'];
			$shown      = (int) ( $this->figures['titles'][ $unit ]['post_id'] ?? 0 );
			$edit_post  = $shown > 0 && current_user_can( 'edit_post', $shown ) ? $shown : $post;
			$edit       = $trash ? '' : (string) get_edit_post_link( $edit_post, 'raw' );
			$designer   = '' !== $edit ? \RoosterLMS\Admin\Lessons\LessonRows::editor_url( $unit ) : '';
			$placements = $this->placements( $unit );
			$children   = $bank ? count( $this->drawers[ $unit ] ?? array() ) : count( $placements );
			$out[]      = array(
				'id'      => 'q' . $unit,
				'kind'    => $bank ? 'bank' : 'quiz',
				'title'   => $title,
				'icon'    => $bank ? '' : 'quiz',
				'href'    => EditorPreference::url( get_current_user_id(), $edit, $designer ),
				'cells'   => $this->cells( $row, $mode, $title ),
				'actions' => $this->actions( $row, $bank, $trash, $edit, $designer ),
				'search'  => implode( ' ', (array) ( $this->figures['texts'][ $unit ] ?? array() ) ) . ' ' . \RoosterLMS\Admin\Questions\QuestionRows::types_search( $this->types[ $unit ]['types'] ?? array() ),
				'data'    => array(
					'unit'   => (string) $unit,
					'post'   => (string) $post,
					'bank'   => $bank ? '1' : '0',
					'trash'  => $trash ? '1' : '0',
					'survey' => QuizMode::SURVEY === $mode ? '1' : '0',
				),
				'count'   => $children,
				'facets'  => $this->facets( $row ),
			);
			if ( ! $trash && '' !== $edit ) {
				$out[] = \RoosterLMS\Admin\Questions\QuestionRows::group_row( $unit, (int) ( $this->types[ $unit ]['total'] ?? 0 ) );
			}
			if ( $bank ) {
				foreach ( $this->drawers[ $unit ] ?? array() as $quiz ) {
					$quiz_post = (int) ( $this->drawer_titles[ $quiz ]['post_id'] ?? 0 );
					$quiz_edit = $quiz_post > 0 && current_user_can( 'edit_post', $quiz_post ) ? (string) get_edit_post_link( $quiz_post, 'raw' ) : '';
					$out[]     = array(
						'id'         => 'd' . $unit . '-' . $quiz,
						'parent'     => 'q' . $unit,
						'kind'       => 'drawer',
						'title'      => '' !== trim( (string) ( $this->drawer_titles[ $quiz ]['title'] ?? '' ) ) ? wp_strip_all_tags( (string) $this->drawer_titles[ $quiz ]['title'] ) : __( '(no title)', 'rooster-lms' ),
						'href'       => EditorPreference::url( get_current_user_id(), $quiz_edit, '' !== $quiz_edit ? \RoosterLMS\Admin\Lessons\LessonRows::editor_url( $quiz ) : '' ),
						'cells'      => array( 'courses' => __( 'Draws questions from this bank', 'rooster-lms' ) ),
						'selectable' => false,
						'edit'       => false,
					);
				}
				continue;
			}
			foreach ( $placements as $p ) {
				$out[] = $this->placement_row( $unit, $p, $title, $trash );
			}
		}
		return $out;
	}

	public function placement_row( int $unit, array $p, string $quiz, bool $trash = false ): array {
		return self::placement_row_of( $unit, $p, $quiz, $this->course_title( $p['course'] ), (int) ( $this->figures['course_t'][ $p['course'] ]['post_id'] ?? 0 ), $trash );
	}

	public static function placement_row_of( int $unit, array $p, string $quiz, string $course, int $cpost, bool $trash = false ): array {
		/* translators: 1: position of the quiz in the course, 2: items of the course. */
		$where = sprintf( __( '%1$s of %2$s', 'rooster-lms' ), Format::number( $p['index'] ), Format::number( $p['of'] ) );
		if ( '' !== (string) ( $p['section_title'] ?? '' ) ) {
			$where = sprintf(
				/* translators: 1: section title, 2: "item 2 of 5". */
				__( '%1$s › %2$s', 'rooster-lms' ),
				(string) $p['section_title'],
				sprintf(
					/* translators: 1: the item's place in its section (or course), 2: items there. */
					__( 'item %1$s of %2$s', 'rooster-lms' ),
					Format::number( (int) ( $p['at'] ?? $p['index'] ) ),
					Format::number( (int) ( $p['in_section'] ?? $p['of'] ) )
				)
			);
		}
		$block = $cpost > 0 && current_user_can( 'edit_post', $cpost ) ? (string) get_edit_post_link( $cpost, 'raw' ) : '';
		return array(
			'id'         => 'p' . $p['item'],
			'parent'     => 'q' . $unit,
			'kind'       => 'placement',
			'title'      => $course,
			'href'       => EditorPreference::url( get_current_user_id(), $block, '' !== $block ? \RoosterLMS\Admin\Courses\CoursesTree::builder_url( (int) $p['course'] ) : '' ),
			'cells'      => array( 'courses' => $where ),
			'actions'    => $trash ? array() : array(
				array(
					'id'     => 'remove-placement',
					/* translators: %s: quiz title. */
					'label'  => __( 'Remove from this course', 'rooster-lms' ),
					'danger' => true,
				),
			),
			'data'       => array(
				'item'   => (string) $p['item'],
				'course' => (string) $p['course'],
				'unit'   => (string) $unit,
				'quiz'   => $quiz,
			),
			'selectable' => false,
			'edit'       => false,
		);
	}

	private function cells( array $row, QuizMode $mode, string $title ): array {
		$unit     = (int) $row['id'];
		$settings = QuizService::from_row(
			array(
				'settings'  => $row['settings'] ?? null,
				'quiz_mode' => $row['quiz_mode'] ?? 1,
			)
		);
		$required = (int) ( $this->figures['required'][ $unit ] ?? 0 );
		$scale    = '';
		if ( null !== $settings->grade_scale_id ) {
			$found = Services::grade_scales()->get( $settings->grade_scale_id );
			$scale = null !== $found ? $found->name : '';
		}
		$status = get_post_status_object( (string) $row['post_status'] );
		$cells  = array(
			'courses'   => array( 'html' => QuizMode::BANK === $mode ? '<span class="rooster-lms-muted">(' . esc_html__( 'Never in a course', 'rooster-lms' ) . ')</span>' : self::chips_html( $unit, $title, $this->chip_list( $unit ), 'trash' !== $this->state['view'] ) ),
			'mode'      => array( 'html' => self::mode_html( $mode ) ),
			'questions' => Format::number( (int) ( $this->figures['questions'][ $unit ] ?? 0 ) ),
			'required'  => $settings->require_all ? __( 'All', 'rooster-lms' ) : ( $required > 0 ? Format::number( $required ) : '—' ),
			'scale'     => '' !== $scale ? $scale : '—',
			'attempts'  => QuizMode::BANK === $mode ? '—' : Format::number( (int) ( $this->figures['attempts'][ $unit ] ?? 0 ) ),
			'status'    => null !== $status ? (string) $status->label : (string) $row['post_status'],
		) + \RoosterLMS\Admin\Questions\QuestionRows::count_cells( $this->types[ $unit ] ?? null );
		if ( array() !== self::other_languages() ) {
			$shown              = (int) ( $this->figures['titles'][ $unit ]['post_id'] ?? 0 );
			$cells['languages'] = array( 'html' => $this->languages_html( $unit, $shown > 0 ? $shown : (int) $row['home_post_id'] ) );
		}
		return $cells;
	}

	public function chip_list( int $unit ): array {
		$out = array();
		foreach ( $this->placements( $unit ) as $p ) {
			$out[] = self::chip_of( $p, $this->course_title( $p['course'] ), (int) ( $this->figures['course_t'][ $p['course'] ]['post_id'] ?? 0 ) );
		}
		return $out;
	}

	public static function chip_of( array $p, string $title, int $post = 0 ): array {
		return array(
			'item'          => (int) $p['item'],
			'course'        => (int) $p['course'],
			'title'         => $title,
			'post'          => $post,
			'index'         => (int) $p['index'],
			'of'            => (int) $p['of'],
			'section_title' => (string) ( $p['section_title'] ?? '' ),
			'at'            => (int) ( $p['at'] ?? $p['index'] ),
			'in_section'    => (int) ( $p['in_section'] ?? $p['of'] ),
		);
	}

	public static function chip_label( array $chip ): array {
		if ( '' === (string) ( $chip['section_title'] ?? '' ) ) {
			/* translators: 1: course title, 2: position, 3: items in the course. */
			$label = sprintf( __( '%1$s · %2$s of %3$s', 'rooster-lms' ), $chip['title'], Format::number( (int) $chip['index'] ), Format::number( (int) $chip['of'] ) );
			return array( $label, $label );
		}
		$p = array(
			'course_title'  => (string) $chip['title'],
			'section_title' => (string) $chip['section_title'],
			'at'            => (int) $chip['at'],
			'of'            => (int) $chip['in_section'],
		);
		return array( \RoosterLMS\Admin\Questions\QuestionRows::place_label( $p ), \RoosterLMS\Admin\Questions\QuestionRows::place_path( $p ) );
	}

	public static function chips_html( int $unit, string $quiz, array $chips, bool $add = true ): string {
		if ( \RoosterLMS\UI\Ui::kit_markup() || class_exists( '\Rooster\Admin\Ui', false ) ) {
			return self::chips_kit( $unit, $quiz, $chips, $add );
		}
		if ( array() === $chips ) {
			return '<span class="rooster-lms-quiz-chips is-empty" data-rl-quiz-chips="' . (int) $unit . '"><span class="rooster-lms-muted">(' . esc_html__( 'Not in any course', 'rooster-lms' ) . ')</span></span>';
		}
		$html = '<span class="rooster-lms-quiz-chips" data-rl-quiz-chips="' . (int) $unit . '">';
		foreach ( $chips as $chip ) {
			list( , $path ) = self::chip_label( $chip );
			/* translators: 1: quiz title, 2: course title. */
			$remove = sprintf( __( 'Remove “%1$s” from “%2$s”', 'rooster-lms' ), $quiz, $chip['title'] );
			$place = array(
				'course'        => (int) $chip['course'],
				'course_title'  => (string) $chip['title'],
				'course_post'   => (int) ( $chip['post'] ?? 0 ),
				'section_title' => (string) ( $chip['section_title'] ?? '' ),
				'at'            => (int) ( $chip['at'] ?? $chip['index'] ),
				'of'            => (int) ( $chip['in_section'] ?? $chip['of'] ),
			);
			$after = '' === $place['section_title']
				/* translators: 1: position of the quiz in the course, 2: items of the course. */
				? ' <span class="rooster-lms-muted">· ' . esc_html( sprintf( __( '%1$s of %2$s', 'rooster-lms' ), Format::number( (int) $chip['index'] ), Format::number( (int) $chip['of'] ) ) ) . '</span>'
				: '';
			$html .= '<span class="rooster-lms-quiz-chip" data-rl-quiz-chip="' . (int) $chip['item'] . '" data-course="' . (int) $chip['course'] . '" data-unit="' . (int) $unit . '" title="' . esc_attr( $path ) . '">'
				. \RoosterLMS\Admin\Questions\QuestionRows::place_links_html( $place, $after )
				. '<button type="button" class="rooster-lms-quiz-chip__remove" data-rl-quiz-chip-remove="' . (int) $chip['item'] . '" aria-label="' . esc_attr( $remove ) . '" title="' . esc_attr( $remove ) . '">×</button></span>';
		}
		return $html . '</span>';
	}

	private static function chips_kit( int $unit, string $quiz, array $chips, bool $add = true ): string {
		$action = $add ? '<span class="rooster-admin-chips__action">' . \Rooster\Admin\Ui::button(
			__( 'Add to course', 'rooster-lms' ),
			array(
				'size'  => 'sm',
				'icon'  => 'plus',
				'attrs' => array(
					'data-rl-quiz-add' => (string) $unit,
					'aria-haspopup'    => 'dialog',
					/* translators: %s: quiz title. */
					'aria-label'       => sprintf( __( 'Add “%s” to a course', 'rooster-lms' ), $quiz ),
				),
			)
		) . '</span>' : '';
		if ( array() === $chips ) {
			return '<span class="rooster-admin-chips is-empty" data-rl-quiz-chips="' . (int) $unit . '"><span class="rooster-admin-chips__list"><span class="rooster-lms-muted">(' . esc_html__( 'Not in any course', 'rooster-lms' ) . ')</span></span>' . $action . '</span>';
		}
		$html = '<span class="rooster-admin-chips" data-rl-quiz-chips="' . (int) $unit . '"><span class="rooster-admin-chips__list">';
		foreach ( $chips as $chip ) {
			list( , $path ) = self::chip_label( $chip );
			$links          = \RoosterLMS\Admin\Questions\QuestionRows::course_links( (int) $chip['course'], (int) ( $chip['post'] ?? 0 ) );
			$section        = (string) ( $chip['section_title'] ?? '' );
			$of             = (int) ( $chip['in_section'] ?? $chip['of'] );
			$at             = (int) ( $chip['at'] ?? $chip['index'] );
			$label          = (string) $chip['title'];
			$inner          = '<a class="rooster-admin-chip__link" href="' . esc_url( $links['admin'] ) . '">' . esc_html( (string) $chip['title'] ) . '</a>';
			if ( '' !== $section ) {
				/* translators: %s: the item's place in its section. */
				$section .= $of > 1 ? ' · ' . sprintf( __( 'item %s', 'rooster-lms' ), Format::number( $at ) ) : '';
				$label   .= ' › ' . $section;
				$inner   .= '<span class="rooster-admin-chip__sep" aria-hidden="true">›</span><a class="rooster-admin-chip__link" href="' . esc_url( $links['curriculum'] ) . '">' . esc_html( $section ) . '</a>';
			} else {
				/* translators: 1: position of the quiz in the course, 2: items of the course. */
				$where  = sprintf( __( '%1$s of %2$s', 'rooster-lms' ), Format::number( (int) $chip['index'] ), Format::number( (int) $chip['of'] ) );
				$label .= ' · ' . $where;
				$inner .= '<span class="rooster-admin-chip__sep" aria-hidden="true">·</span>' . esc_html( $where );
			}
			$after = '';
			if ( '' !== $links['view'] ) {
				/* translators: %s: course title. */
				$view  = sprintf( __( 'View “%s” on the site (opens in a new tab)', 'rooster-lms' ), (string) $chip['title'] );
				$after = '<a class="rooster-admin-chip__action" href="' . esc_url( $links['view'] ) . '" target="_blank" rel="noopener" aria-label="' . esc_attr( $view ) . '">' . \Rooster\Admin\Icons::svg( 'eye', 13 ) . '</a>';
			}
			$html .= \Rooster\Admin\Ui::badge(
				$label,
				'mono',
				array(
					'chip'         => true,
					'clip'         => 24,
					'html'         => $inner,
					'tip'          => $path,
					'after'        => $after,
					/* translators: 1: quiz title, 2: course title. */
					'remove'       => sprintf( __( 'Remove “%1$s” from “%2$s”', 'rooster-lms' ), $quiz, (string) $chip['title'] ),
					'remove_attrs' => array( 'data-rl-quiz-chip-remove' => (string) (int) $chip['item'] ),
					'attrs'        => array(
						'data-rl-quiz-chip' => (string) (int) $chip['item'],
						'data-course'       => (string) (int) $chip['course'],
						'data-unit'         => (string) $unit,
					),
				)
			);
		}
		return $html . '</span>' . $action . '</span>';
	}

	public static function mode_html( QuizMode $mode ): string {
		return Ui::badge(
			$mode->label(),
			match ( $mode ) {
				QuizMode::BANK => 'warning sm',
				QuizMode::GRADED => 'info sm',
				default => 'secondary sm',
			}
		);
	}

	private function languages_html( int $unit, int $source ): string {
		$create = $source > 0 && TranslationLinks::can_create( PostTypes::QUIZ ) && current_user_can( 'edit_post', $source );
		$out = '';
		foreach ( self::other_languages() as $lang ) {
			$post = $this->languages[ $unit ][ $lang ] ?? null;
			$name = Names::native_name( $lang );
			if ( null !== $post && 'trash' !== $post['status'] && current_user_can( 'edit_post', $post['post'] ) ) {
				/* translators: %s: language name, e.g. "English". */
				$label = sprintf( __( 'Edit the %s version', 'rooster-lms' ), $name );
				$out  .= '<a class="rooster-lms-lang-link" href="' . esc_url( (string) get_edit_post_link( $post['post'], 'raw' ) ) . '" aria-label="' . esc_attr( $label ) . '" title="' . esc_attr( $label ) . '" data-lang="' . esc_attr( $lang ) . '"><span class="dashicons dashicons-edit" aria-hidden="true"></span></a> ';
			} elseif ( $create && null === $post ) {
				$out .= TranslationLinks::chip( $source, $lang, 'rooster-lms-lang-chip' ) . ' ';
			} else {
				/* translators: %s: language name, e.g. "English". */
				$label = sprintf( __( 'No %s version yet: translate it from the quiz editor', 'rooster-lms' ), $name );
				$out  .= '<span class="rooster-lms-muted" title="' . esc_attr( $label ) . '" data-lang="' . esc_attr( $lang ) . '"><span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html( $label ) . '</span></span> ';
			}
		}
		return trim( $out );
	}

	private function actions( array $row, bool $bank, bool $trash, string $edit, string $designer = '' ): array {
		$unit = (int) $row['id'];
		if ( $trash ) {
			return array(
				array(
					'id'    => 'restore',
					'label' => __( 'Restore', 'rooster-lms' ),
				),
			);
		}
		$out = '' !== $edit ? EditorPreference::actions( get_current_user_id(), $edit, $designer ) : array();
		if ( '' !== $edit ) {
			$out[] = array(
				'id'    => 'questions',
				'label' => __( 'Questions', 'rooster-lms' ),
				'href'  => \RoosterLMS\Admin\Questions\QuestionRows::url( $unit ),
			);
		}
		if ( ! $bank ) {
			$placements  = $this->placements( $unit );
			$course_post = 1 === count( $placements ) ? (int) ( $this->figures['course_t'][ (int) $placements[0]['course'] ]['post_id'] ?? 0 ) : 0;
			$view        = \RoosterLMS\Admin\Lessons\LessonRows::view_action( (int) $row['home_post_id'], (string) $row['post_status'], $course_post );
			if ( null !== $view ) {
				$out[] = $view;
			}
			if ( current_user_can( \RoosterLMS\Admin\QuizScreens::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- the quiz screens' capability.
				$out[] = array(
					'id'    => 'attempts',
					'label' => __( 'Attempts', 'rooster-lms' ),
					'href'  => AdminModule::page_url( AdminModule::ATTEMPTS_SLUG, array( 'quiz' => $unit ) ),
				);
			}
			$out[] = array(
				'id'    => 'add-to-course',
				'label' => __( 'Add to course…', 'rooster-lms' ),
			);
		}
		$out[] = array(
			'id'    => 'duplicate',
			'label' => __( 'Duplicate', 'rooster-lms' ),
		);
		$out[] = array(
			'id'     => 'trash',
			'label'  => __( 'Move to Trash', 'rooster-lms' ),
			'danger' => true,
		);
		return $out;
	}

	public static function view_counts(): array {
		global $wpdb;
		$where = SqlPart::of( 'u.unit_type = %d AND p.post_type = %s', UnitType::QUIZ->value, PostTypes::QUIZ )->add( QuizzesTable::scope_sql( get_current_user_id() ) );
		$row   = Db::row(
			SqlPart::of(
				'SELECT SUM( p.post_status IN (%s, %s, %s, %s) ) AS all_n,
					SUM( p.post_status IN (%s, %s, %s, %s) AND u.quiz_mode = %d ) AS banks,
					SUM( p.post_status IN (%s, %s, %s, %s) AND u.quiz_mode <> %d AND NOT EXISTS ( SELECT 1 FROM %i i WHERE i.unit_id = u.id AND i.state = 1 ) ) AS unplaced,
					SUM( p.post_status = %s ) AS trash
				FROM %i u JOIN %i p ON p.ID = u.home_post_id WHERE ',
				'publish',
				'draft',
				'pending',
				'private',
				'publish',
				'draft',
				'pending',
				'private',
				QuizMode::BANK->value,
				'publish',
				'draft',
				'pending',
				'private',
				QuizMode::BANK->value,
				Db::table( 'items' ),
				'trash',
				Db::table( 'units' ),
				$wpdb->posts
			)->add( $where )
		);
		return array(
			'all'      => (int) ( $row['all_n'] ?? 0 ),
			'banks'    => (int) ( $row['banks'] ?? 0 ),
			'unplaced' => (int) ( $row['unplaced'] ?? 0 ),
			'trash'    => (int) ( $row['trash'] ?? 0 ),
		);
	}

	public static function course_choices(): array {
		$rows = Db::rows( 'SELECT id, home_post_id FROM %i WHERE state <> %d AND home_post_id IS NOT NULL ORDER BY id DESC LIMIT %d', Db::table( 'courses' ), ObjectState::TRASHED->value, self::COURSE_LIMIT );
		if ( array() === $rows ) {
			return array();
		}
		$type = get_post_type_object( PostTypes::COURSE );
		$all  = null !== $type && current_user_can( (string) $type->cap->edit_others_posts ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the course type's own capability.
		if ( ! $all ) {
			_prime_post_caches( array_map( static fn( array $r ): int => (int) $r['home_post_id'], $rows ), false, false );
		}
		$ids = array();
		foreach ( $rows as $row ) {
			if ( $all || current_user_can( 'edit_post', (int) $row['home_post_id'] ) ) {
				$ids[] = (int) $row['id'];
			}
		}
		$out = array();
		foreach ( array() === $ids ? array() : Services::posts()->titles( ObjectType::COURSE, $ids, Names::display_language() ) as $id => $entry ) {
			$title = wp_strip_all_tags( (string) $entry['title'] );
			/* translators: %d: course ID. */
			$out[ (int) $id ] = '' !== trim( $title ) ? $title : sprintf( __( 'Course #%d', 'rooster-lms' ), (int) $id );
		}
		natcasesort( $out );
		return $out;
	}
}
