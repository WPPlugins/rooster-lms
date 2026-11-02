<?php

namespace RoosterLMS\Blocks\Tables;

use RoosterLMS\Blocks\Markup;
use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Progress\ProgressStatus;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TableDefinition;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\TableSource;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class AccountCourseLearnersTable extends TableDefinition implements TableSource {

	private array $titles = array();

	public function id(): string {
		return 'account.course_learners';
	}

	private function courses(): array {
		return Services::course_staff()->course_ids_of( get_current_user_id() );
	}

	private function titles(): array {
		if ( array() === $this->titles && array() !== $this->courses() ) {
			foreach ( Services::posts()->titles( ObjectType::COURSE, $this->courses(), Switcher::current() ) as $course_id => $title ) {
				$this->titles[ (int) $course_id ] = (string) ( $title['title'] ?? '' );
			}
			asort( $this->titles, SORT_NATURAL | SORT_FLAG_CASE );
		}
		return $this->titles;
	}

	public function columns(): array {
		return array(
			new Column( 'learner', __( 'Learner', 'rooster-lms' ), true, 'start', false ),
			new Column( 'course', __( 'Course', 'rooster-lms' ) ),
			new Column( 'status', __( 'Status', 'rooster-lms' ) ),
			new Column( 'percent', __( 'Progress', 'rooster-lms' ), true, 'end' ),
			new Column( 'enrolled', __( 'Enrolled', 'rooster-lms' ), true ),
			new Column( 'completed', __( 'Completed', 'rooster-lms' ) ),
		);
	}

	public function filters(): array {
		$courses = array( '' => __( 'Every course', 'rooster-lms' ) );
		foreach ( $this->titles() as $course_id => $title ) {
			$courses[ (string) $course_id ] = '' !== $title ? $title : '#' . $course_id;
		}
		return array(
			new Filter( 'course', __( 'Course', 'rooster-lms' ), $courses ),
			new Filter(
				'status',
				__( 'Status', 'rooster-lms' ),
				array(
					''            => __( 'Any status', 'rooster-lms' ),
					'not_started' => ProgressStatus::NOT_STARTED->label(),
					'in_progress' => ProgressStatus::IN_PROGRESS->label(),
					'completed'   => ProgressStatus::COMPLETED->label(),
				)
			),
		);
	}

	public function default_order(): array {
		return array( 'enrolled', 'desc' );
	}

	public function arg_prefix(): string {
		return 'rl_';
	}

	public function mode(): string {
		return 'none';
	}

	public function caption(): string {
		return __( 'Learners of my courses', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return $filtered ? __( 'No learners match these filters.', 'rooster-lms' ) : __( 'Your courses have no learners yet.', 'rooster-lms' );
	}

	public function source(): TableSource {
		return $this;
	}

	public function can_view( int $user_id, array $context ): bool {
		unset( $context );
		return $user_id > 0 && get_current_user_id() === $user_id && array() !== $this->courses();
	}

	public function page( TableQuery $q ): TablePage {
		$courses = CourseRepository::ids( $this->courses() );
		$course  = (int) $q->filter( 'course' );
		if ( $course > 0 ) {
			$courses = in_array( $course, $courses, true ) ? array( $course ) : array();
		}
		if ( array() === $courses ) {
			return new TablePage( array(), 0 );
		}
		global $wpdb;
		$from   = SqlPart::of(
			' FROM %i e JOIN %i p ON p.user_id = e.user_id AND p.course_id = e.course_id AND p.cycle = e.cycle LEFT JOIN %i u ON u.ID = e.user_id WHERE e.status = %d AND e.course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ')',
			array_merge( array( Db::table( 'enrolments' ), Db::table( 'progress' ), $wpdb->users, EnrolmentStatus::ACTIVE->value ), $courses )
		);
		$status = ProgressStatus::from_slug( (string) $q->filter( 'status' ) );
		if ( null !== $status ) {
			$from = $from->add( SqlPart::of( ' AND p.status = %d', $status->value ) );
		}
		$dir   = 'asc' === $q->order ? 'ASC' : 'DESC';
		$order = match ( $q->orderby ) {
			'learner' => 'u.display_name ' . $dir . ', e.id ' . $dir,
			'percent' => 'p.percent ' . $dir . ', e.id ' . $dir,
			default => 'e.enrolled_at ' . $dir . ', e.id ' . $dir,
		};
		$rows  = Db::rows( SqlPart::of( 'SELECT e.id, e.user_id, e.course_id, e.enrolled_at, p.status, p.percent, p.completed_at, u.display_name' )->add( $from )->add( ' ORDER BY ' . $order )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) ) );
		$total = $q->known_total ?? ( 1 === $q->page && count( $rows ) < $q->per_page ? count( $rows ) : (int) Db::value( SqlPart::of( 'SELECT COUNT(*)' )->add( $from ) ) );
		return new TablePage( $rows, $total );
	}

	public function row( mixed $row ): string {
		$row    = (array) $row;
		$status = ProgressStatus::tryFrom( (int) $row['status'] ) ?? ProgressStatus::NOT_STARTED;
		$tone   = match ( $status ) {
			ProgressStatus::COMPLETED => 'success',
			ProgressStatus::IN_PROGRESS => 'info',
			default => 'secondary',
		};
		$name = '' !== (string) ( $row['display_name'] ?? '' ) ? (string) $row['display_name'] : '#' . (int) $row['user_id'];
		return '<tr data-user="' . esc_attr( (string) (int) $row['user_id'] ) . '" data-course="' . esc_attr( (string) (int) $row['course_id'] ) . '">'
			. '<th scope="row">' . esc_html( $name ) . '</th>'
			. '<td>' . esc_html( $this->titles()[ (int) $row['course_id'] ] ?? '#' . (int) $row['course_id'] ) . '</td>'
			. '<td>' . Ui::badge( $status->label(), $tone . ' sm' ) . '</td>'
			. '<td>' . Markup::bar( (int) $row['percent'] ) . '</td>'
			. '<td>' . esc_html( Format::date( (string) $row['enrolled_at'] ) ) . '</td>'
			. '<td>' . esc_html( Format::date( null === $row['completed_at'] ? null : (string) $row['completed_at'] ) ) . '</td></tr>';
	}
}
