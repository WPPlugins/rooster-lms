<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\CurriculumMetaBox;
use RoosterLMS\Admin\GradingPage;
use RoosterLMS\Admin\QuizScreens;
use RoosterLMS\Assessment\GradingRow;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class GradingTable extends AdminTable {

	public const ID = 'admin.grading';

	private const ORG_LIMIT = 500;

	private ?array $courses = null;

	private array $labels = array(
		'names'   => array(),
		'courses' => array(),
		'quizzes' => array(),
	);

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return AdminModule::GRADING_SLUG;
	}

	public function columns(): array {
		return array(
			new Column( 'learner', __( 'Learner', 'rooster-lms' ), false, 'start', false ),
			new Column( 'course', __( 'Course', 'rooster-lms' ) ),
			new Column( 'quiz', __( 'Quiz', 'rooster-lms' ) ),
			new Column( 'submitted', __( 'Submitted', 'rooster-lms' ) ),
			new Column( 'pending', __( 'Answers to grade', 'rooster-lms' ), false, 'end' ),
			new Column( 'actions', __( 'Actions', 'rooster-lms' ), false, 'start', false, true, false, true ),
		);
	}

	private function courses(): array {
		if ( null === $this->courses ) {
			$scope         = GradingPage::scope( get_current_user_id() );
			$ids           = $scope->site ? Services::course_repo()->reportable_ids( CurriculumMetaBox::COURSE_LIMIT ) : $scope->course_ids;
			$this->courses = array() === $ids ? array() : Services::posts()->titles( ObjectType::COURSE, $ids, Switcher::current() );
		}
		return $this->courses;
	}

	public function filters(): array {
		$options = array( '' => __( 'All courses', 'rooster-lms' ) );
		foreach ( $this->courses() as $id => $entry ) {
			$options[ (string) $id ] = $entry['title'];
		}
		$filters = array( new Filter( 'course', __( 'Course', 'rooster-lms' ), $options, Filter::MULTI ) );
		if ( GradingPage::scope( get_current_user_id() )->site ) {
			$orgs = array( '' => __( 'All organisations', 'rooster-lms' ) );
			foreach ( Services::org_repo()->names_page( 0, self::ORG_LIMIT, \RoosterLMS\I18n\Names::display_language() ) as $id => $name ) {
				$orgs[ (string) $id ] = $name;
			}
			$filters[] = new Filter( 'org', __( 'Organisation', 'rooster-lms' ), $orgs, Filter::MULTI );
		}
		return $filters;
	}

	public function local_filters(): array {
		return array( 'course' => array() );
	}

	public function filter_values( mixed $row ): array {
		return $row instanceof GradingRow ? array( 'course' => array( (string) $row->course_id ) ) : array();
	}

	public function per_page_options(): array {
		return array( 25, GradingPage::PER_PAGE );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Essays waiting for a grade', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return __( 'No essays are waiting for a grade.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-grading-queue';
	}

	public function can_view( int $user_id, array $context ): bool {
		return $user_id > 0 && ! GradingPage::scope( $user_id )->is_empty();
	}

	public function page( TableQuery $q ): TablePage {
		$scope  = GradingPage::scope( get_current_user_id() );
		$org    = $q->ints( 'org' );
		$course = $q->ints( 'course' );
		$rows   = Services::grading_queue()->page( $scope, $org, $course, '', $q->per_page, $q->offset() )['rows'];
		$total  = $q->known_total ?? ( 1 === $q->page && count( $rows ) < $q->per_page ? count( $rows ) : Services::grading_queue()->count( $scope, $org, $course ) );
		if ( array() !== $rows ) {
			$this->labels = array(
				'names'   => QuizScreens::names( array_map( static fn( GradingRow $r ): int => $r->user_id, $rows ) ),
				'courses' => Services::posts()->titles( ObjectType::COURSE, array_map( static fn( GradingRow $r ): int => $r->course_id, $rows ), Switcher::current() ),
				'quizzes' => Services::posts()->titles( ObjectType::UNIT, array_map( static fn( GradingRow $r ): int => $r->unit_id, $rows ), \RoosterLMS\I18n\Names::display_language() ),
			);
		}
		return new TablePage( $rows, $total );
	}

	public function row( mixed $row ): string {
		if ( ! $row instanceof GradingRow ) {
			return '';
		}
		$name  = (string) ( $this->labels['names'][ $row->user_id ] ?? '' );
		$label = __( 'Grade', 'rooster-lms' );
		$grade = Ui::button(
			$label,
			'secondary',
			array(
				'href' => AdminModule::page_url( AdminModule::GRADING_SLUG, array( 'attempt' => $row->attempt_id ) ),
				'size' => 'sm',
			) + ( '' !== $name ? array( 'aria-label' => $label . ' ' . $name ) : array() )
		);
		return sprintf(
			'<tr data-attempt="%1$d"><td>%2$s</td><td>%3$s</td><td>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td></tr>',
			(int) $row->attempt_id,
			esc_html( $name ),
			esc_html( $this->labels['courses'][ $row->course_id ]['title'] ?? '' ),
			esc_html( $this->labels['quizzes'][ $row->unit_id ]['title'] ?? '' ),
			esc_html( QuizScreens::when( $row->submitted_at ) ),
			esc_html( number_format_i18n( $row->pending ) ),
			$grade
		);
	}
}
