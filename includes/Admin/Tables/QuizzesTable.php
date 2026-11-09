<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\QuizScreens;
use RoosterLMS\Assessment\AttemptStatus;
use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Core\InstructorCaps;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Providers;
use RoosterLMS\Import\Lms\TimeRules;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

final class QuizzesTable extends AdminTable {

	public const ID = 'admin.quizzes';

	public const SCREENS = array(
		1 => AdminModule::ATTEMPTS_SLUG,
		2 => AdminModule::VERSIONS_SLUG,
		3 => AdminModule::REGRADE_SLUG,
		4 => AdminModule::REEVALUATE_SLUG,
		5 => AdminModule::TIMING_SLUG,
		6 => AdminModule::ANSWERS_SLUG,
	);

	private const COURSE_LIMIT = 500;

	private array $figures = array(
		'questions' => array(),
		'attempts'  => array(),
		'pending'   => array(),
		'last'      => array(),
		'courses'   => array(),
		'placed'    => array(),
		'titles'    => array(),
		'course_t'  => array(),
		'texts'     => array(),
		'required'  => array(),
	);

	private ?array $course_options = null;

	public function __construct( int $screen = 0 ) {
		if ( $screen > 0 ) {
			$this->context = array( 'screen' => $screen );
		}
	}

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return self::SCREENS[ $this->ctx( 'screen' ) ] ?? AdminModule::ATTEMPTS_SLUG;
	}

	public function screens(): array {
		return array_values( self::SCREENS );
	}

	public function columns(): array {
		return array(
			new Column( 'title', __( 'Quiz', 'rooster-lms' ), true, 'start', false ),
			new Column( 'courses', __( 'Courses', 'rooster-lms' ) ),
			new Column( 'questions', __( 'Questions', 'rooster-lms' ), false, 'end' ),
			new Column( 'attempts', __( 'Attempts', 'rooster-lms' ), false, 'end' ),
			new Column( 'pending', __( 'To grade', 'rooster-lms' ), false, 'end' ),
			new Column( 'last', __( 'Last attempt', 'rooster-lms' ) ),
			new Column( 'date', __( 'Created', 'rooster-lms' ), true, 'start', true, false ),
			new Column( 'status', __( 'Status', 'rooster-lms' ) ),
			new Column( 'actions', _x( 'Open', 'action', 'rooster-lms' ), false, 'start', false, true, false, true ),
			new Column( 'id', __( 'ID', 'rooster-lms' ), true, 'end', true, false ),
		);
	}

	private function course_options(): array {
		if ( null === $this->course_options ) {
			global $wpdb;
			$ids                  = array_map(
				'intval',
				$wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our tables; one read per screen.
					$wpdb->prepare(
						'SELECT DISTINCT i.course_id FROM %i i JOIN %i u ON u.id = i.unit_id WHERE u.unit_type = %d AND i.state = 1 LIMIT %d',
						Db::table( 'items' ),
						Db::table( 'units' ),
						UnitType::QUIZ->value,
						self::COURSE_LIMIT
					)
				)
			);
			$this->course_options = array();
			foreach ( array() === $ids ? array() : Services::posts()->titles( ObjectType::COURSE, $ids, Names::display_language() ) as $id => $entry ) {
				$this->course_options[ (string) $id ] = $entry['title'];
			}
			natcasesort( $this->course_options );
		}
		return $this->course_options;
	}

	public function filters(): array {
		return array(
			new Filter( 'course', __( 'Course', 'rooster-lms' ), array( '' => __( 'All courses', 'rooster-lms' ) ) + $this->course_options() ),
			new Filter(
				'status',
				__( 'Status', 'rooster-lms' ),
				array(
					''        => __( 'Any status', 'rooster-lms' ),
					'publish' => __( 'Published', 'rooster-lms' ),
					'draft'   => __( 'Draft', 'rooster-lms' ),
					'private' => __( 'Private', 'rooster-lms' ),
				)
			),
		);
	}

	public function local_filters(): array {
		return array(
			'course' => array(),
			'status' => array(),
		);
	}

	public function filter_values( mixed $row ): array {
		if ( ! is_array( $row ) ) {
			return array();
		}
		return array(
			'course' => array_map( 'strval', $this->figures['placed'][ (int) $row['id'] ] ?? array() ),
			'status' => array( (string) $row['post_status'] ),
		);
	}

	public function local_sorts(): array {
		return array(
			'title' => array(
				'type' => 'text',
				'tie'  => 'dir',
			),
			'date'  => array(
				'type' => 'date',
				'tie'  => 'dir',
			),
			'id'    => array(
				'type' => 'number',
				'tie'  => '',
			),
		);
	}

	public function sort_values( mixed $row ): array {
		if ( ! is_array( $row ) ) {
			return array();
		}
		$unit = (int) $row['id'];
		return array(
			'_id'   => $unit,
			'title' => (string) ( $row['sort_title'] ?? $row['post_title'] ),
			'date'  => (string) $row['post_date'],
			'id'    => $unit,
		);
	}

	public function search_label(): string {
		return __( 'Search quizzes', 'rooster-lms' );
	}

	public function default_order(): array {
		return array( 'title', 'asc' );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Quizzes', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return $filtered ? __( 'No quizzes match.', 'rooster-lms' ) : __( 'There are no quizzes you can edit yet.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-quizzes-table';
	}

	public function can_view( int $user_id, array $context ): bool {
		$type = get_post_type_object( PostTypes::QUIZ );
		return null !== $type && self::user_can( $user_id, (string) $type->cap->edit_posts );
	}

	public static function scope_sql( int $user_id ): SqlPart {
		global $wpdb;
		$type = get_post_type_object( PostTypes::QUIZ );
		if ( null === $type || InstructorCaps::can_without_staff( $user_id, (string) $type->cap->edit_others_posts ) ) {
			return SqlPart::of( '' );
		}
		$scope = InstructorCaps::admin_list_scope( PostTypes::QUIZ, $user_id );
		if ( null === $scope ) {
			return SqlPart::of( ' AND p.post_author = %d', $user_id );
		}
		if ( array() === $scope ) {
			return SqlPart::of( ' AND 1 = 0' );
		}
		return SqlPart::of( ' AND u.home_post_id IN (' . implode( ',', array_fill( 0, count( $scope ), '%d' ) ) . ')', $scope );
	}

	public function page( TableQuery $q ): TablePage {
		global $wpdb;
		$statuses = array( 'publish', 'draft', 'pending', 'private' );
		$status   = (string) $q->filter( 'status' );
		if ( in_array( $status, $statuses, true ) ) {
			$statuses = array( $status );
		} elseif ( 'trash' === $status ) {
			$statuses = array( 'trash' );
		}
		$where  = SqlPart::of(
			'u.unit_type = %d AND p.post_type = %s AND p.post_status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')',
			array_merge( array( UnitType::QUIZ->value, PostTypes::QUIZ ), $statuses )
		);
		$where  = $where->add( self::scope_sql( get_current_user_id() ) );
		$course = (int) $q->filter( 'course' );
		if ( $course > 0 ) {
			$where = $where->add( SqlPart::of( ' AND EXISTS ( SELECT 1 FROM %i i WHERE i.unit_id = u.id AND i.course_id = %d AND i.state = 1 )', Db::table( 'items' ), $course ) );
		}
		$mode = (string) $q->filter( 'mode' );
		if ( 'quizzes' === $mode ) {
			$where = $where->add( SqlPart::of( ' AND u.quiz_mode <> %d', QuizMode::BANK->value ) );
		} elseif ( null !== QuizMode::from_slug( $mode ) ) {
			$where = $where->add( SqlPart::of( ' AND u.quiz_mode = %d', QuizMode::from_slug( $mode )->value ) );
		}
		$only = array_values( array_filter( array_map( 'intval', explode( ',', (string) $q->filter( 'units' ) ) ) ) );
		if ( array() !== $only ) {
			$where = $where->add( SqlPart::of( ' AND u.id IN (' . implode( ',', array_fill( 0, count( $only ), '%d' ) ) . ')', $only ) );
		}
		if ( 'none' === (string) $q->filter( 'placed' ) ) {
			$where = $where->add( SqlPart::of( ' AND u.quiz_mode <> %d AND NOT EXISTS ( SELECT 1 FROM %i i WHERE i.unit_id = u.id AND i.state = 1 )', QuizMode::BANK->value, Db::table( 'items' ) ) );
		}
		if ( '' !== $q->search ) {
			$like  = '%' . $wpdb->esc_like( $q->search ) . '%';
			$where = $where->add( SqlPart::of( ' AND ( p.post_title LIKE %s OR EXISTS ( SELECT 1 FROM %i os JOIN %i ps ON ps.ID = os.post_id WHERE os.object_type = %d AND os.object_id = u.id AND ps.post_status <> %s AND ps.post_title LIKE %s ) )', $like, Db::table( 'object_posts' ), $wpdb->posts, ObjectType::UNIT->value, 'trash', $like ) );
		}
		$dir   = 'desc' === $q->order ? 'DESC' : 'ASC';
		$title = 'COALESCE( pl.post_title, p.post_title )';
		$order = match ( $q->orderby ) {
			'id'    => 'u.id ' . $dir,
			'date'  => 'p.post_date ' . $dir . ', u.id ' . $dir,
			default => $title . " = '', " . $title . ' ' . $dir . ', u.id ' . $dir,
		};
		$from = SqlPart::of(
			'%i u JOIN %i p ON p.ID = u.home_post_id LEFT JOIN %i ol ON ol.object_type = %d AND ol.object_id = u.id AND ol.lang = %s LEFT JOIN %i pl ON pl.ID = ol.post_id AND pl.post_status IN (%s, %s, %s, %s, %s)',
			Db::table( 'units' ),
			$wpdb->posts,
			Db::table( 'object_posts' ),
			ObjectType::UNIT->value,
			Names::display_language(),
			$wpdb->posts,
			'publish',
			'draft',
			'pending',
			'private',
			'future'
		);
		$rows = Db::rows( SqlPart::of( 'SELECT u.id, u.home_post_id, u.quiz_mode, u.settings, p.post_title, p.post_status, p.post_date_gmt AS post_date, p.post_date AS post_local, ' . $title . ' AS sort_title FROM ' )->add( $from )->add( ' WHERE ' )->add( $where )->add( ' ORDER BY ' . $order )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) ) );
		foreach ( $rows as $i => $row ) {
			$rows[ $i ]['post_date'] = TimeRules::from_utc( $row['post_date'] ) ?? TimeRules::from_local( $row['post_local'] ?? '' ) ?? '';
			unset( $rows[ $i ]['post_local'] );
		}
		if ( null !== $q->known_total ) {
			$total = $q->known_total;
		} elseif ( 1 === $q->page && count( $rows ) < $q->per_page ) {
			$total = count( $rows );
		} else {
			$total = (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM ' )->add( $from )->add( ' WHERE ' )->add( $where ) );
		}
		$this->load_figures( array_map( static fn( array $r ): int => (int) $r['id'], $rows ) );
		return new TablePage( $rows, $total );
	}

	private function load_figures( array $units ): void {
		if ( array() === $units ) {
			return;
		}
		global $wpdb;
		foreach ( Db::rows( 'SELECT unit_id, COUNT(*) AS n, SUM( is_required = 1 ) AS req FROM %i WHERE state = 1 AND unit_id IN (' . implode( ',', array_fill( 0, count( $units ), '%d' ) ) . ') GROUP BY unit_id', array_merge( array( Db::table( 'questions' ) ), $units ) ) as $r ) {
			$this->figures['questions'][ (int) $r['unit_id'] ] = (int) $r['n'];
			$this->figures['required'][ (int) $r['unit_id'] ]  = (int) $r['req'];
		}
		foreach ( Db::rows( 'SELECT unit_id, COUNT(*) AS n, SUM( status = %d ) AS pending, MAX( submitted_at ) AS last FROM %i WHERE unit_id IN (' . implode( ',', array_fill( 0, count( $units ), '%d' ) ) . ') GROUP BY unit_id', array_merge( array( AttemptStatus::NEEDS_REVIEW->value, Db::table( 'attempts' ) ), $units ) ) as $r ) {
			$unit                               = (int) $r['unit_id'];
			$this->figures['attempts'][ $unit ] = (int) $r['n'];
			$this->figures['pending'][ $unit ]  = (int) $r['pending'];
			$this->figures['last'][ $unit ]     = (string) ( $r['last'] ?? '' );
		}
		$placed  = array_fill_keys( $units, array() );
		$courses = array();
		foreach ( Db::rows( 'SELECT unit_id, course_id FROM %i WHERE state = 1 AND unit_id IN (' . implode( ',', array_fill( 0, count( $units ), '%d' ) ) . ') ORDER BY course_id', array_merge( array( Db::table( 'items' ) ), $units ) ) as $r ) {
			$placed[ (int) $r['unit_id'] ][] = (int) $r['course_id'];
			$courses[]                       = (int) $r['course_id'];
		}
		$this->figures['placed'] = array_replace( $this->figures['placed'], $placed );
		$lang                    = Names::display_language();
		$this->figures['titles'] = array_replace( $this->figures['titles'], Services::posts()->titles( ObjectType::UNIT, $units, $lang ) );
		$course_t                = array() === $courses ? array() : Services::posts()->titles( ObjectType::COURSE, array_values( array_unique( $courses ) ), $lang );
		$shown = self::scope_sql( get_current_user_id() )->is_empty() ? null : InstructorCaps::admin_list_scope( PostTypes::COURSE, get_current_user_id() );
		if ( null !== $shown && array() !== $courses ) {
			$keep = array();
			foreach ( $course_t as $course => $t ) {
				if ( in_array( (int) $t['post_id'], $shown, true ) ) {
					$keep[ $course ] = true;
				}
			}
			foreach ( $placed as $unit => $list ) {
				$placed[ $unit ] = array_values( array_filter( $list, static fn( int $c ): bool => isset( $keep[ $c ] ) ) );
			}
			$course_t = array_intersect_key( $course_t, $keep );
		}
		$this->figures['courses']  = array_replace( $this->figures['courses'], $placed );
		$this->figures['course_t'] = array_replace( $this->figures['course_t'], $course_t );
		$texts                     = array_fill_keys( $units, array() );
		if ( 'none' !== Providers::current()->id() ) {
			foreach ( Db::rows( 'SELECT os.object_id, ps.post_title FROM %i os JOIN %i ps ON ps.ID = os.post_id WHERE os.object_type = %d AND ps.post_status <> %s AND os.object_id IN (' . implode( ',', array_fill( 0, count( $units ), '%d' ) ) . ')', array_merge( array( Db::table( 'object_posts' ), $wpdb->posts, ObjectType::UNIT->value, 'trash' ), $units ) ) as $r ) {
				$texts[ (int) $r['object_id'] ][] = (string) $r['post_title'];
			}
		}
		$this->figures['texts'] = array_replace( $this->figures['texts'], $texts );
	}

	public function figures(): array {
		return $this->figures;
	}

	public function search_text( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		$unit = (int) $row['id'];
		return self::search_text_of(
			array_merge(
				array( (string) ( $this->figures['titles'][ $unit ]['title'] ?? '' ), (string) $row['post_title'] ),
				$this->figures['texts'][ $unit ] ?? array()
			)
		);
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		$unit  = (int) $row['id'];
		$title = (string) ( $this->figures['titles'][ $unit ]['title'] ?? '' );
		$title = '' !== trim( wp_strip_all_tags( $title ) ) ? wp_strip_all_tags( $title ) : ( '' !== trim( (string) $row['post_title'] ) ? (string) $row['post_title'] : __( '(no title)', 'rooster-lms' ) );
		$names = array();
		foreach ( $this->figures['courses'][ $unit ] ?? array() as $course ) {
			$names[] = (string) ( $this->figures['course_t'][ $course ]['title'] ?? '#' . $course );
		}
		$extra   = count( $names ) - 3;
		$more    = $extra > 0 ? ' ' . sprintf( /* translators: %s: number of further courses. */ _n( '+%s more course', '+%s more courses', $extra, 'rooster-lms' ), Format::number( $extra ) ) : '';
		$courses = array() === $names ? '—' : esc_html( implode( ', ', array_slice( $names, 0, 3 ) ) . $more );
		$pending = (int) ( $this->figures['pending'][ $unit ] ?? 0 );
		$last    = (string) ( $this->figures['last'][ $unit ] ?? '' );
		$links   = array();
		foreach ( array(
			1 => __( 'Attempts', 'rooster-lms' ),
			2 => __( 'Versions', 'rooster-lms' ),
			3 => __( 'Regrade', 'rooster-lms' ),
			4 => __( 'Re-evaluate', 'rooster-lms' ),
		) as $screen => $label ) {
			$links[] = '<a href="' . esc_url( AdminModule::page_url( self::SCREENS[ $screen ], array( 'quiz' => $unit ) ) ) . '">' . esc_html( $label ) . '</a>';
		}
		$shown = (int) ( $this->figures['titles'][ $unit ]['post_id'] ?? 0 );
		$edit  = (string) get_edit_post_link( $shown > 0 && current_user_can( 'edit_post', $shown ) ? $shown : (int) $row['home_post_id'], 'raw' );
		$edit  = \RoosterLMS\CourseBuilder\EditorPreference::url( get_current_user_id(), $edit, '' !== $edit ? \RoosterLMS\Admin\Lessons\LessonRows::editor_url( $unit ) : '' );
		if ( '' !== $edit ) {
			$links[] = '<a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit', 'rooster-lms' ) . '</a>';
		}
		$status = get_post_status_object( (string) $row['post_status'] );
		return sprintf(
			'<tr data-quiz="%1$d" data-rl-text="%12$s"><td><strong><a class="row-title" href="%2$s">%3$s</a></strong></td><td>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td><td>%9$s</td><td>%10$s</td><td class="rooster-lms-quizzes-table__links">%11$s</td><td>%1$d</td></tr>',
			$unit,
			esc_url( AdminModule::page_url( $this->slug(), array( 'quiz' => $unit ) ) ),
			esc_html( $title ),
			$courses,
			esc_html( Format::number( (int) ( $this->figures['questions'][ $unit ] ?? 0 ) ) ),
			esc_html( Format::number( (int) ( $this->figures['attempts'][ $unit ] ?? 0 ) ) ),
			$pending > 0 ? '<span class="rooster-lms-badge rooster-lms-badge--warning">' . esc_html( Format::number( $pending ) ) . '</span>' : '0',
			esc_html( '' !== $last ? QuizScreens::when( $last ) : '—' ),
			esc_html( QuizScreens::when( (string) $row['post_date'] ) ),
			esc_html( null !== $status ? (string) $status->label : (string) $row['post_status'] ),
			implode( ' · ', $links ),
			esc_attr( $this->search_text( $row ) )
		);
	}
}
