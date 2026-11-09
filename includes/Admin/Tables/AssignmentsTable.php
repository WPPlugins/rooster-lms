<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\Assignments\AssignmentsPage;
use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Assessment\SubmissionStatus;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Core\InstructorCaps;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\UI\ExportLink;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Providers;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class AssignmentsTable extends AdminTable {

	public const ID = 'admin.assignments';

	public const STATUSES = array( 'publish', 'draft', 'pending', 'private' );

	private const COURSE_LIMIT = 500;

	private array $figures = array(
		'courses'  => array(),
		'placed'   => array(),
		'course_t' => array(),
		'titles'   => array(),
		'texts'    => array(),
		'tries'    => array(),
		'waiting'  => array(),
	);

	private ?array $course_options = null;

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return AdminModule::ASSIGNMENTS_SLUG;
	}

	public function view(): string {
		return AssignmentsPage::VIEWS[ $this->ctx( 'view' ) ] ?? 'all';
	}

	public function trash(): bool {
		return 'trash' === $this->view();
	}

	protected function page_args(): array {
		return 'all' === $this->view() ? array() : array( 'view' => $this->view() );
	}

	public function columns(): array {
		return array(
			new Column( 'title', __( 'Assignment', 'rooster-lms' ), true, 'start', false ),
			new Column( 'courses', __( 'Courses', 'rooster-lms' ) ),
			new Column( 'status', __( 'Status', 'rooster-lms' ) ),
			new Column( 'tries', __( 'Submissions', 'rooster-lms' ), false, 'end' ),
			new Column( 'modified', __( 'Last edited', 'rooster-lms' ), true ),
			new Column( 'id', __( 'ID', 'rooster-lms' ), true, 'end', true, false ),
		);
	}

	private function course_options(): array {
		if ( null === $this->course_options ) {
			$ids                  = array_map(
				'intval',
				Db::col(

						'SELECT DISTINCT i.course_id FROM %i i JOIN %i u ON u.id = i.unit_id WHERE u.unit_type = %d AND i.state = 1 LIMIT %d',
						Db::table( 'items' ),
						Db::table( 'units' ),
						UnitType::ASSIGNMENT->value,
						self::COURSE_LIMIT

				)
			);
			$this->course_options = array();
			foreach ( array() === $ids ? array() : Services::posts()->titles( ObjectType::COURSE, $ids, Names::display_language() ) as $id => $entry ) {
				$this->course_options[ (string) $id ] = wp_strip_all_tags( (string) $entry['title'] );
			}
			natcasesort( $this->course_options );
		}
		return $this->course_options;
	}

	public function filters(): array {
		$filters = array( new Filter( 'course', __( 'Course', 'rooster-lms' ), array( '' => __( 'All courses', 'rooster-lms' ) ) + $this->course_options() ) );
		if ( ! $this->trash() ) {
			$statuses = array( '' => __( 'Any status', 'rooster-lms' ) );
			foreach ( self::STATUSES as $status ) {
				$object              = get_post_status_object( $status );
				$statuses[ $status ] = null !== $object ? (string) $object->label : $status;
			}
			$filters[] = new Filter( 'status', __( 'Status', 'rooster-lms' ), $statuses );
		}
		return $filters;
	}

	public function local_filters(): array {
		return $this->trash() ? array( 'course' => array() ) : array(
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
			'title'    => array(
				'type' => 'text',
				'tie'  => 'dir',
			),
			'modified' => array(
				'type' => 'date',
				'tie'  => 'dir',
			),
			'id'       => array(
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
			'_id'      => $unit,
			'title'    => (string) $row['sort_title'],
			'modified' => (string) $row['modified'],
			'id'       => $unit,
		);
	}

	public function search_label(): string {
		return __( 'Search assignments', 'rooster-lms' );
	}

	public function default_order(): array {
		return array( 'title', 'asc' );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Assignments and the courses they are in', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		if ( $filtered ) {
			return __( 'No assignments match.', 'rooster-lms' );
		}
		return $this->trash() ? __( 'The Trash is empty.', 'rooster-lms' ) : __( 'No assignments yet. Add one with “Add assignment”, or turn a lesson into an assignment in the Designer.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-assignments-table';
	}

	public function bulk(): array {
		return $this->trash() ? array( Bulk::item( Bulk::RESTORE ) ) : array( Bulk::item( Bulk::TRASH ) );
	}

	public function bulk_fields(): array {
		return Bulk::fields( AssignmentsPage::BULK );
	}

	public function can_view( int $user_id, array $context ): bool {
		unset( $context );
		$type = get_post_type_object( PostTypes::LESSON );
		return null !== $type && self::user_can( $user_id, (string) $type->cap->edit_posts );
	}

	public static function scope_sql( int $user_id ): SqlPart {
		global $wpdb;
		$type = get_post_type_object( PostTypes::LESSON );
		if ( null === $type || InstructorCaps::can_without_staff( $user_id, (string) $type->cap->edit_others_posts ) ) {
			return SqlPart::of( '' );
		}
		$scope = InstructorCaps::admin_list_scope( PostTypes::LESSON, $user_id );
		if ( null === $scope ) {
			return SqlPart::of( ' AND p.post_author = %d', $user_id );
		}
		if ( array() === $scope ) {
			return SqlPart::of( ' AND 1 = 0' );
		}
		return SqlPart::of( ' AND u.home_post_id IN (' . implode( ',', array_fill( 0, count( $scope ), '%d' ) ) . ')', $scope );
	}

	private static function from_sql(): SqlPart {
		global $wpdb;
		return SqlPart::of( '%i u JOIN %i p ON p.ID = u.home_post_id', Db::table( 'units' ), $wpdb->posts );
	}

	private static function type_sql(): SqlPart {
		global $wpdb;
		return SqlPart::of( 'u.unit_type = %d AND p.post_type = %s', UnitType::ASSIGNMENT->value, PostTypes::LESSON )->add( self::scope_sql( get_current_user_id() ) );
	}

	public function page( TableQuery $q ): TablePage {
		global $wpdb;
		$statuses = self::STATUSES;
		$status   = (string) $q->filter( 'status' );
		if ( $this->trash() ) {
			$statuses = array( 'trash' );
		} elseif ( in_array( $status, self::STATUSES, true ) ) {
			$statuses = array( $status );
		}
		$where  = self::type_sql()->add( SqlPart::of( ' AND p.post_status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')', $statuses ) );
		$course = (int) $q->filter( 'course' );
		if ( $course > 0 ) {
			$where = $where->add( SqlPart::of( ' AND EXISTS ( SELECT 1 FROM %i i WHERE i.unit_id = u.id AND i.course_id = %d AND i.state = 1 )', Db::table( 'items' ), $course ) );
		}
		if ( 'unplaced' === $this->view() ) {
			$where = $where->add( SqlPart::of( ' AND NOT EXISTS ( SELECT 1 FROM %i i WHERE i.unit_id = u.id AND i.state = 1 )', Db::table( 'items' ) ) );
		}
		if ( '' !== $q->search ) {
			$like   = '%' . $wpdb->esc_like( $q->search ) . '%';
			$where = $where->add( SqlPart::of( ' AND ( p.post_title LIKE %s OR EXISTS ( SELECT 1 FROM %i os JOIN %i ps ON ps.ID = os.post_id WHERE os.object_type = %d AND os.object_id = u.id AND ps.post_status <> %s AND ps.post_title LIKE %s ) )', $like, Db::table( 'object_posts' ), $wpdb->posts, ObjectType::UNIT->value, 'trash', $like ) );
		}
		$dir   = 'desc' === $q->order ? 'DESC' : 'ASC';
		$title = 'COALESCE( pl.post_title, p.post_title )';
		$order = match ( $q->orderby ) {
			'id'       => 'u.id ' . $dir,
			'modified' => 'p.post_modified_gmt ' . $dir . ', u.id ' . $dir,
			default    => $title . " = '', " . $title . ' ' . $dir . ', u.id ' . $dir,
		};
		$from = self::from_sql()->add( SqlPart::of(
			' LEFT JOIN %i ol ON ol.object_type = %d AND ol.object_id = u.id AND ol.lang = %s LEFT JOIN %i pl ON pl.ID = ol.post_id AND pl.post_status IN (%s, %s, %s, %s, %s)',
			Db::table( 'object_posts' ),
			ObjectType::UNIT->value,
			Names::display_language(),
			$wpdb->posts,
			'publish',
			'draft',
			'pending',
			'private',
			'future'
		) );
		$rows  = Db::rows( SqlPart::of( 'SELECT u.id, u.home_post_id, p.post_title, p.post_status, p.post_modified_gmt AS modified, ' . $title . ' AS sort_title FROM ' )->add( $from )->add( ' WHERE ' )->add( $where )->add( ' ORDER BY ' . $order )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) ) );
		$total = $this->counted( $q, count( $rows ), static fn(): int => (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM ' )->add( $from )->add( ' WHERE ' )->add( $where ) ) );
		$this->load_figures( array_map( static fn( array $r ): int => (int) $r['id'], $rows ) );
		return new TablePage( $rows, $total );
	}

	private function load_figures( array $units ): void {
		if ( array() === $units ) {
			return;
		}
		global $wpdb;
		foreach ( Db::rows( 'SELECT unit_id, COUNT(*) AS n, SUM( status = %d ) AS waiting FROM %i WHERE status <> %d AND unit_id IN (' . implode( ',', array_fill( 0, count( $units ), '%d' ) ) . ') GROUP BY unit_id', array_merge( array( SubmissionStatus::SUBMITTED->value, Db::table( 'submissions' ), SubmissionStatus::DRAFT->value ), $units ) ) as $r ) {
			$this->figures['tries'][ (int) $r['unit_id'] ]   = (int) $r['n'];
			$this->figures['waiting'][ (int) $r['unit_id'] ] = (int) $r['waiting'];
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

	public function title_of( array $row ): string {
		$title = wp_strip_all_tags( (string) ( $this->figures['titles'][ (int) $row['id'] ]['title'] ?? '' ) );
		if ( '' === trim( $title ) ) {
			$title = (string) $row['post_title'];
		}
		return '' !== trim( $title ) ? $title : __( '(no title)', 'rooster-lms' );
	}

	public function exports(): array {
		$args = 'all' !== $this->view() ? array( 'view' => $this->view() ) : array();
		return array(
			new ExportLink( 'xlsx', __( 'Export to Excel', 'rooster-lms' ), ExportLink::URL, \RoosterLMS\Admin\Lists\ListExports::url( \RoosterLMS\Admin\Lists\ListExports::ASSIGNMENTS, 'xlsx', $args ), shown: true ),
			new ExportLink( 'csv', __( 'Export to CSV', 'rooster-lms' ), ExportLink::URL, \RoosterLMS\Admin\Lists\ListExports::url( \RoosterLMS\Admin\Lists\ListExports::ASSIGNMENTS, 'csv', $args ), shown: true ),
		);
	}

	public static function file_columns(): array {
		return array(
			'title'    => __( 'Assignment', 'rooster-lms' ),
			'courses'  => __( 'Courses', 'rooster-lms' ),
			'status'   => __( 'Status', 'rooster-lms' ),
			'tries'    => __( 'Submissions', 'rooster-lms' ),
			'modified' => __( 'Last edited', 'rooster-lms' ),
			'id'       => __( 'ID', 'rooster-lms' ),
		);
	}

	public function file_row( array $row ): array {
		$unit  = (int) $row['id'];
		$names = array();
		foreach ( $this->figures['courses'][ $unit ] ?? array() as $course ) {
			$names[] = wp_strip_all_tags( (string) ( $this->figures['course_t'][ $course ]['title'] ?? '#' . $course ) );
		}
		$status = get_post_status_object( (string) $row['post_status'] );
		return array(
			'title'    => $this->title_of( $row ),
			'courses'  => implode( "\n", $names ),
			'status'   => null !== $status ? (string) $status->label : (string) $row['post_status'],
			'tries'    => (int) ( $this->figures['tries'][ $unit ] ?? 0 ),
			'modified' => Format::date( (string) ( $row['modified'] ?? '' ) ),
			'id'       => $unit,
		);
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		$unit  = (int) $row['id'];
		$title = $this->title_of( $row );
		$names = array();
		foreach ( $this->figures['courses'][ $unit ] ?? array() as $course ) {
			$names[] = wp_strip_all_tags( (string) ( $this->figures['course_t'][ $course ]['title'] ?? '#' . $course ) );
		}
		$extra   = count( $names ) - 3;
		/* translators: %s: number of further courses. */
		$more    = $extra > 0 ? ' ' . sprintf( _n( '+%s more course', '+%s more courses', $extra, 'rooster-lms' ), Format::number( $extra ) ) : '';
		$courses = array() === $names ? '<span class="rooster-lms-muted">' . esc_html__( 'Not in any course', 'rooster-lms' ) . '</span>' : esc_html( implode( ', ', array_slice( $names, 0, 3 ) ) . $more );
		$tries   = (int) ( $this->figures['tries'][ $unit ] ?? 0 );
		$waiting = (int) ( $this->figures['waiting'][ $unit ] ?? 0 );
		$figure  = esc_html( Format::number( $tries ) );
		if ( $waiting > 0 ) {
			/* translators: %s: number of handed-in tries waiting for a grade. */
			$figure .= ' ' . Ui::badge( sprintf( __( '%s waiting', 'rooster-lms' ), Format::number( $waiting ) ), 'warning sm' );
		}
		$shown   = (int) ( $this->figures['titles'][ $unit ]['post_id'] ?? 0 );
		$actions = AssignmentsPage::row_actions( $row, $shown, $this->trash() );
		$edit    = '';
		foreach ( $actions as $item ) {
			if ( 'edit' === (string) ( $item['key'] ?? '' ) ) {
				$edit = (string) $item['url'];
				break;
			}
		}
		$status = get_post_status_object( (string) $row['post_status'] );
		return sprintf(
			'<tr data-assignment="%1$d" data-rl-text="%9$s">%2$s<td><strong>%3$s</strong>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td><td>%1$d</td></tr>',
			$unit,
			/* translators: %s: the title of an assignment. */
			DataTable::check_cell( $unit, sprintf( __( 'Select %s', 'rooster-lms' ), $title ) ),
			'' !== $edit ? '<a class="row-title" href="' . esc_url( $edit ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title ),
			RowActions::html( $actions ),
			$courses,
			esc_html( null !== $status ? (string) $status->label : (string) $row['post_status'] ),
			$figure,
			esc_html( Format::date( (string) ( $row['modified'] ?? '' ) ) ),
			esc_attr( $this->search_text( $row ) )
		);
	}

	public static function view_counts(): array {
		global $wpdb;
		$in  = "p.post_status IN ('publish', 'draft', 'pending', 'private')";
		$row = Db::row(
			SqlPart::of( 'SELECT SUM( ' . $in . ' ) AS all_n, SUM( ' . $in )->add( SqlPart::of( ' AND NOT EXISTS ( SELECT 1 FROM %i i WHERE i.unit_id = u.id AND i.state = 1 ) ) AS unplaced, SUM( p.post_status = %s ) AS trash FROM ', Db::table( 'items' ), 'trash' ) )->add( self::from_sql() )->add( ' WHERE ' )->add( self::type_sql() )
		);
		return array(
			'all'      => (int) ( $row['all_n'] ?? 0 ),
			'unplaced' => (int) ( $row['unplaced'] ?? 0 ),
			'trash'    => (int) ( $row['trash'] ?? 0 ),
		);
	}
}
