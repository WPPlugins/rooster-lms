<?php

namespace RoosterLMS\Admin\MA\Tables;

use RoosterLMS\Admin\MA\GradebookPage;
use RoosterLMS\Admin\MA\Screen;
use RoosterLMS\Admin\Tables\AdminTable;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\Grades\GradeScales;
use RoosterLMS\Progress\ProgressStatus;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\ExportLink;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

final class GradebookTable extends AdminTable {

	public const ID = 'admin.gradebook';

	public const COLUMNS = 16;

	private const CHOICES = 200;

	private ?array $items = null;

	private array $grid = array(
		'scores' => array(),
		'course' => array(),
		'names'  => array(),
	);

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return $this->hosted() ? \RoosterLMS\Admin\CourseLearners\CourseLearnersPage::SLUG : GradebookPage::SLUG;
	}

	public function hosted(): bool {
		return $this->ctx( 'host' ) > 0;
	}

	public function course(): int {
		return $this->ctx( 'course' );
	}

	protected function page_args(): array {
		return array( 'course' => $this->course() ) + ( $this->hosted() ? array( 'tab' => 'grades' ) : array() );
	}

	public function items(): array {
		if ( null === $this->items ) {
			$this->items = array();
			if ( $this->course() > 0 ) {
				foreach ( Db::rows(

						'SELECT i.id, i.unit_id, u.unit_type FROM %i i JOIN %i u ON u.id = i.unit_id LEFT JOIN %i s ON s.id = i.section_id WHERE i.course_id = %d AND i.state = 1 AND u.unit_type IN (%d, %d) ORDER BY COALESCE(s.position, 0), i.position, i.id',
						Db::table( 'items' ),
						Db::table( 'units' ),
						Db::table( 'sections' ),
						$this->course(),
						UnitType::QUIZ->value,
						UnitType::ASSIGNMENT->value

				) as $row ) {
					$this->items[ (int) $row['id'] ] = array(
						'unit' => (int) $row['unit_id'],
						'type' => (int) $row['unit_type'],
					);
				}
			}
		}
		return $this->items;
	}

	public function shown_items(): array {
		return array_slice( $this->items(), 0, self::COLUMNS, true );
	}

	public function columns(): array {
		$cols   = array( new Column( 'name', __( 'Learner', 'rooster-lms' ), true, 'start', false ) );
		$items  = $this->shown_items();
		$titles = Screen::unit_titles( array_column( $items, 'unit' ) );
		foreach ( $items as $item => $info ) {
			$title  = $titles[ $info['unit'] ] ?? '#' . $info['unit'];
			$cols[] = new Column( 'i' . $item, UnitType::ASSIGNMENT->value === $info['type'] ? sprintf( /* translators: %s: assignment title. */ __( '%s (assignment)', 'rooster-lms' ), $title ) : $title, false, 'end', group: __( 'Graded items', 'rooster-lms' ) );
		}
		$cols[] = new Column( 'progress', __( 'Progress', 'rooster-lms' ), false, 'end' );
		$cols[] = new Column( 'score', __( 'Course score', 'rooster-lms' ), false, 'end' );
		return $cols;
	}

	public function filters(): array {
		$course = $this->course();
		if ( $course <= 0 ) {
			return array();
		}
		$org_ids = array_map( 'intval', Db::col( 'SELECT DISTINCT org_id FROM %i WHERE course_id = %d AND org_id > 0 AND revoked_at IS NULL LIMIT %d', Db::table( 'grants' ), $course, self::CHOICES ) );
		$orgs    = array( '' => __( 'All organisations', 'rooster-lms' ) );
		foreach ( array() === $org_ids ? array() : Services::org_repo()->names( $org_ids ) as $id => $name ) {
			$orgs[ (string) $id ] = $name;
		}
		$cohorts = array( '' => __( 'All cohorts', 'rooster-lms' ) );
		foreach ( Db::rows( 'SELECT id, name FROM %i WHERE course_id = %d ORDER BY starts_at DESC, id DESC LIMIT %d', Db::table( 'cohorts' ), $course, self::CHOICES ) as $row ) {
			$cohorts[ (string) (int) $row['id'] ] = (string) $row['name'];
		}
		return array(
			new Filter( 'org', __( 'Organisation', 'rooster-lms' ), $orgs, Filter::MULTI ),
			new Filter( 'cohort', __( 'Cohort', 'rooster-lms' ), $cohorts, Filter::MULTI ),
		);
	}

	public function search_label(): string {
		return __( 'Search learners', 'rooster-lms' );
	}

	public function per_page_options(): array {
		return array( 25, 50, 100 );
	}

	public function default_order(): array {
		return array( 'name', 'asc' );
	}

	public function exports(): array {
		return $this->course() > 0 ? array( new ExportLink( 'csv', __( 'Export to CSV', 'rooster-lms' ), ExportLink::URL, GradebookPage::export_url( $this->course() ) ) ) : array();
	}

	public function kind(): string {
		return 'grid';
	}

	public function caption(): string {
		return __( 'Gradebook', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return $filtered ? __( 'No learner matches these filters.', 'rooster-lms' ) : __( 'No learners are enrolled in this course yet.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-ma-gradebook';
	}

	public function can_view( int $user_id, array $context ): bool {
		if ( ! empty( $context['host'] ) ) {
			return \RoosterLMS\Admin\CourseLearners\CourseLearnersPage::can_view( (int) ( $context['course'] ?? 0 ), $user_id );
		}
		return self::user_can( $user_id, GradebookPage::CAP );
	}

	public function where( array $orgs, array $cohorts, string $search ): SqlPart {
		global $wpdb;
		$orgs    = array_values( array_filter( array_map( 'intval', $orgs ), static fn( int $id ): bool => $id > 0 ) );
		$cohorts = array_values( array_filter( array_map( 'intval', $cohorts ), static fn( int $id ): bool => $id > 0 ) );
		$where   = SqlPart::of( 'e.course_id = %d AND e.status <> %d', $this->course(), EnrolmentStatus::PENDING->value );
		if ( array() !== $orgs ) {
			$where = $where->add( SqlPart::of( ' AND EXISTS ( SELECT 1 FROM %i m WHERE m.user_id = e.user_id AND m.left_at IS NULL', Db::table( 'org_members' ) ) )->add( SqlPart::and_in( 'm.org_id', $orgs ) )->add( ' )' );
		}
		if ( array() !== $cohorts ) {
			$where = $where->add( SqlPart::of( ' AND EXISTS ( SELECT 1 FROM %i cm WHERE cm.user_id = e.user_id AND cm.left_at IS NULL', Db::table( 'cohort_members' ) ) )->add( SqlPart::and_in( 'cm.cohort_id', $cohorts ) )->add( ' )' );
		}
		if ( '' !== $search ) {
			$where = $where->add( SqlPart::of( ' AND u.display_name LIKE %s', '%' . $wpdb->esc_like( $search ) . '%' ) );
		}
		return $where;
	}

	public function learners( SqlPart $where, string $orderby, string $order, int $limit, int $offset ): array {
		global $wpdb;
		$dir = 'desc' === $order ? 'DESC' : 'ASC';
		$by  = 'enrolled' === $orderby ? 'e.enrolled_at ' . $dir . ', e.id ' . $dir : 'u.display_name ' . $dir . ', e.user_id ' . $dir;
		$out = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT e.user_id, e.cycle FROM %i e JOIN %i u ON u.ID = e.user_id WHERE ', Db::table( 'enrolments' ), $wpdb->users )->add( $where )->add( ' ORDER BY ' . $by )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $limit, $offset ) ) ) as $row ) {
			$out[] = array(
				'user_id' => (int) $row['user_id'],
				'cycle'   => (int) $row['cycle'],
			);
		}
		return $out;
	}

	public function page( TableQuery $q ): TablePage {
		global $wpdb;
		if ( $this->course() <= 0 ) {
			return new TablePage( array(), 0 );
		}
		$where = $this->where( $q->ints( 'org' ), $q->ints( 'cohort' ), $q->search );
		$rows  = $this->learners( $where, $q->orderby, $q->order, $q->per_page, $q->offset() );
		$total = $this->counted( $q, count( $rows ), static fn(): int => (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM %i e JOIN %i u ON u.ID = e.user_id WHERE ', Db::table( 'enrolments' ), $wpdb->users )->add( $where ) ) );
		$this->grid = $this->grid_of( $rows, array_keys( $this->shown_items() ) );
		return new TablePage( $rows, $total );
	}

	public function grid_of( array $learners, array $items ): array {
		$out = array(
			'scores' => array(),
			'course' => array(),
			'names'  => array(),
		);
		if ( array() === $learners ) {
			return $out;
		}
		$cycles = array();
		foreach ( $learners as $l ) {
			$cycles[ $l['user_id'] ] = $l['cycle'];
		}
		$users = array_keys( $cycles );
		if ( array() !== $items ) {
			foreach ( Db::rows( 'SELECT user_id, item_id, cycle, score, status FROM %i WHERE user_id IN (' . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ') AND item_id IN (' . implode( ',', array_fill( 0, count( $items ), '%d' ) ) . ')', array_merge( array( Db::table( 'item_progress' ) ), $users, $items ) ) as $row ) {
				if ( ( $cycles[ (int) $row['user_id'] ] ?? 0 ) === (int) $row['cycle'] ) {
					$out['scores'][ (int) $row['user_id'] ][ (int) $row['item_id'] ] = array(
						'score'  => null === $row['score'] ? null : (float) $row['score'],
						'status' => (int) $row['status'],
					);
				}
			}
		}
		foreach ( Db::rows( 'SELECT user_id, cycle, percent, score, status FROM %i WHERE course_id = %d AND user_id IN (' . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ')', array_merge( array( Db::table( 'progress' ), $this->course() ), $users ) ) as $row ) {
			if ( ( $cycles[ (int) $row['user_id'] ] ?? 0 ) === (int) $row['cycle'] ) {
				$out['course'][ (int) $row['user_id'] ] = array(
					'percent' => (int) $row['percent'],
					'score'   => null === $row['score'] ? null : (float) $row['score'],
					'status'  => (int) $row['status'],
				);
			}
		}
		$out['names'] = Screen::names( $users );
		if ( GradeScales::in_use() ) {
			$units = array();
			foreach ( $items as $item ) {
				$units[] = $this->items()[ $item ]['unit'] ?? 0;
			}
			Services::grade_scales()->prime( $units, array( $this->course() ) );
		}
		return $out;
	}

	public function cell_text( ?array $cell, int $unit ): string {
		if ( null === $cell ) {
			return '—';
		}
		if ( null === $cell['score'] ) {
			return ProgressStatus::COMPLETED->value === $cell['status'] ? '✓' : '—';
		}
		$letter = Services::grade_scales()->letter_for( $unit, $this->course(), $cell['score'] );
		return GradeScales::with_letter( Screen::percent( $cell['score'] ), $letter );
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		$user  = (int) $row['user_id'];
		$cells = '<td>' . esc_html( $this->grid['names'][ $user ] ?? '' ) . '</td>';
		foreach ( $this->shown_items() as $item => $info ) {
			$cells .= '<td class="is-score">' . esc_html( $this->cell_text( $this->grid['scores'][ $user ][ $item ] ?? null, $info['unit'] ) ) . '</td>';
		}
		$course = $this->grid['course'][ $user ] ?? null;
		$cells .= '<td class="is-score">' . esc_html( null === $course ? '—' : \RoosterLMS\I18n\Format::percent( $course['percent'] ) ) . '</td>';
		$cells .= '<td class="is-score">' . esc_html( null === $course || null === $course['score'] ? '—' : GradeScales::with_letter( Screen::percent( $course['score'] ), Services::grade_scales()->letter_for( 0, $this->course(), $course['score'] ) ) ) . '</td>';
		return '<tr data-learner="' . esc_attr( (string) $user ) . '">' . $cells . '</tr>';
	}
}
