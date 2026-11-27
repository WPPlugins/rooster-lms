<?php

namespace RoosterLMS\Blocks\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Assessment\Attempt;
use RoosterLMS\Assessment\AttemptStatus;
use RoosterLMS\Assessment\QuizResult;
use RoosterLMS\Blocks\PortalData;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\MemberRepository;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\Branch;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\TableSource;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class PortalQuizResultsTable extends PortalTable implements TableSource {

	public const ID = 'portal.quiz-results';

	private const FINISHED = array( AttemptStatus::SUBMITTED, AttemptStatus::GRADED, AttemptStatus::NEEDS_REVIEW );

	private ?array $courses = null;

	private array $quizzes = array();

	private array $data = array();

	public function id(): string {
		return self::ID;
	}

	protected function live_definition(): static { // phpcs:ignore Universal.CodeAnalysis.StaticInFinalClass.ReturnType -- the parent's signature (PortalTable::live_definition(): static).
		return $this->for_courses( $this->request_query()->ints( 'course' ) );
	}

	public function for_course( int $course_id ): self {
		return $this->for_courses( array( $course_id ) );
	}

	public function for_courses( array $course_ids ): self {
		$copy          = clone $this;
		$chosen        = array_values( array_filter( $course_ids, static fn( $id ): bool => isset( $copy->courses()[ (int) $id ] ) ) );
		$copy->quizzes = array() !== $chosen ? self::quizzes_of( $chosen ) : array();
		return $copy;
	}

	public function courses(): array {
		if ( null === $this->courses ) {
			$this->courses = array();
			try {
				$ids = Services::catalogue_repo()->course_ids( $this->scope(), $this->org_id() );
			} catch ( DomainError $e ) {
				$ids = array();
			}
			foreach ( array() === $ids ? array() : Services::posts()->titles( ObjectType::COURSE, $ids, Switcher::current() ) as $id => $title ) {
				$this->courses[ (int) $id ] = (string) $title['title'];
			}
			asort( $this->courses, SORT_NATURAL | SORT_FLAG_CASE );
		}
		return $this->courses;
	}

	private static function quizzes_of( array $course_ids ): array {
		$units = array();
		foreach ( PortalData::course_items( $course_ids ) as $items ) {
			foreach ( $items as $item ) {
				$units[] = (int) $item['unit_id'];
			}
		}
		$units = array_values( array_unique( $units ) );
		$quiz  = array();
		foreach ( Services::unit_repo()->get_many( $units ) as $id => $unit ) {
			if ( UnitType::QUIZ === $unit->type ) {
				$quiz[] = (int) $id;
			}
		}
		$out = array();
		foreach ( array() === $quiz ? array() : Services::posts()->titles( ObjectType::UNIT, $quiz, Switcher::current() ) as $id => $title ) {
			$out[ (int) $id ] = (string) $title['title'];
		}
		return $out;
	}

	public function columns(): array {
		return array(
			new Column( 'learner', __( 'Learner', 'rooster-lms' ), false, 'start', false ),
			new Column( 'course', __( 'Course', 'rooster-lms' ) ),
			new Column( 'quiz', __( 'Quiz', 'rooster-lms' ) ),
			new Column( 'attempt', __( 'Attempt', 'rooster-lms' ) ),
			new Column( 'score', __( 'Score', 'rooster-lms' ), false, 'end' ),
			new Column( 'result', __( 'Result', 'rooster-lms' ) ),
			new Column( 'submitted', __( 'Submitted', 'rooster-lms' ), array() !== $this->quizzes ),
			new Column( 'review', __( 'Review', 'rooster-lms' ), false, 'end', true, true, false, true ),
		);
	}

	public function filters(): array {
		$out = array();
		if ( array() !== $this->courses() ) {
			$courses = array( '' => __( 'All courses', 'rooster-lms' ) );
			foreach ( $this->courses() as $id => $title ) {
				$courses[ (string) $id ] = $title;
			}
			$out[] = new Filter( 'course', __( 'Course', 'rooster-lms' ), $courses, Filter::MULTI );
		}
		if ( array() !== $this->quizzes ) {
			$quizzes = array( '' => __( 'All quizzes', 'rooster-lms' ) );
			foreach ( $this->quizzes as $id => $title ) {
				$quizzes[ (string) $id ] = $title;
			}
			$out[] = new Filter( 'quiz', __( 'Quiz', 'rooster-lms' ), $quizzes, Filter::MULTI );
		}
		$results = array( '' => __( 'Any result', 'rooster-lms' ) );
		foreach ( QuizResult::cases() as $case ) {
			$results[ $case->slug() ] = $case->label();
		}
		$out[] = new Filter( 'result', __( 'Result', 'rooster-lms' ), $results, Filter::MULTI );
		return $out;
	}

	public function default_order(): array {
		return array( '', 'desc' );
	}

	public function search_label(): string {
		return '';
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Quiz results', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return $filtered ? __( 'No quiz results match these filters.', 'rooster-lms' ) : __( 'No quiz has been submitted yet.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-org-quiz-results__table';
	}

	public function source(): TableSource {
		return $this;
	}

	public function can_view( int $user_id, array $context ): bool {
		$org = (int) ( $context['org'] ?? 0 );
		if ( $user_id <= 0 || $org <= 0 ) {
			return false;
		}
		$scope = OrgScope::for_user( $user_id );
		return $scope->can_grade( $org ) || $scope->can_view_reports( $org );
	}

	private function from( TableQuery $q ): SqlPart {
		global $wpdb;
		$status  = array_map( static fn( AttemptStatus $s ): int => $s->value, self::FINISHED );
		$sql     = SqlPart::of(
			'FROM %i m JOIN %i a ON a.user_id = m.user_id JOIN %i g ON g.org_id = m.org_id AND g.user_id = a.user_id AND g.course_id = a.course_id AND g.revoked_at IS NULL
			WHERE m.org_id = %d AND m.left_at IS NULL AND a.status IN (' . implode( ',', array_fill( 0, count( $status ), '%d' ) ) . ')',
			array_merge( array( Db::table( 'org_members' ), Db::table( 'attempts' ), Db::table( 'grants' ), $this->org_id() ), $status )
		);
		$results = array();
		foreach ( QuizResult::cases() as $case ) {
			if ( in_array( $case->slug(), $q->values( 'result' ), true ) ) {
				$results[] = $case->value;
			}
		}
		$sql = $sql->add( \RoosterLMS\Assessment\SteeredAttempts::for_org( 'a', $this->org_id(), $this->scope()->multi_org( $this->org_id() ) ) );
		return $sql->add( $this->unit_where() )->add( SqlPart::and_in( 'a.course_id', $q->ints( 'course' ) ) )->add( SqlPart::and_in( 'a.unit_id', $q->ints( 'quiz' ) ) )->add( SqlPart::and_in( 'a.result', $results ) );
	}

	private function unit_where(): SqlPart {
		$scope  = $this->scope();
		$grade  = $scope->unit_scope( $this->org_id(), OrgScope::GRADE_MASK );
		$report = $scope->unit_scope( $this->org_id(), OrgScope::REPORT_MASK );
		$units  = null === $grade || null === $report ? null : array_values( array_unique( array_merge( $grade, $report ) ) );
		return Branch::where_units( $this->org_id(), 'm', $units, null, null !== $units && $scope->multi_unit( $this->org_id() ) );
	}

	public function page( TableQuery $q ): TablePage {
		global $wpdb;
		$from  = $this->from( $q );
		$dir   = 'submitted' === $q->orderby && 'asc' === $q->order ? 'ASC' : 'DESC';
		$rows  = Db::rows( SqlPart::of( 'SELECT a.* ' )->add( $from )->add( ' ORDER BY a.submitted_at ' . $dir . ', a.id ' . $dir )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) ) );
		$total = $q->known_total ?? (int) Db::value( SqlPart::of( 'SELECT COUNT(*) ' )->add( $from ) );
		$out   = array();
		foreach ( $rows as $row ) {
			$out[] = Attempt::from_row( $row );
		}
		$this->prepare( $out );
		return new TablePage( $out, $total );
	}

	private function prepare( array $attempts ): void {
		$this->data = array(
			'names'   => array(),
			'courses' => array(),
			'quizzes' => array(),
			'review'  => array(),
		);
		if ( array() === $attempts ) {
			return;
		}
		foreach ( MemberRepository::users( array_map( static fn( Attempt $a ): int => $a->user_id, $attempts ) ) as $id => $user ) {
			$this->data['names'][ (int) $id ] = $user['display_name'];
		}
		$lang = Switcher::current();
		foreach ( Services::posts()->titles( ObjectType::COURSE, array_map( static fn( Attempt $a ): int => $a->course_id, $attempts ), $lang ) as $id => $title ) {
			$this->data['courses'][ (int) $id ] = (string) $title['title'];
		}
		$units = array_values( array_unique( array_map( static fn( Attempt $a ): int => $a->unit_id, $attempts ) ) );
		foreach ( Services::posts()->titles( ObjectType::UNIT, $units, $lang ) as $id => $title ) {
			$this->data['quizzes'][ (int) $id ] = (string) $title['title'];
		}
		foreach ( Services::unit_repo()->get_many( $units ) as $id => $unit ) {
			if ( (int) $unit->home_post_id > 0 && current_user_can( 'edit_post', (int) $unit->home_post_id ) ) {
				$this->data['review'][ (int) $id ] = 1;
			}
		}
		Services::grade_scales()->prime( $units, array_map( static fn( Attempt $a ): int => $a->course_id, $attempts ) );
	}

	public function row( mixed $row ): string {
		if ( ! $row instanceof Attempt ) {
			return '';
		}
		$a       = $row;
		$variant = QuizResult::PASSED === $a->result ? 'success' : ( QuizResult::FAILED === $a->result ? 'destructive' : 'secondary' );
		$label   = AttemptStatus::NEEDS_REVIEW === $a->status ? $a->status->label() : $a->result->label();
		$review  = '';
		$own   = Services::learner_view()->hides( $a, get_current_user_id() );
		$score = null === $a->score_pct || $own ? '—' : \RoosterLMS\Grades\GradeScales::with_letter( Format::percent( (int) round( $a->score_pct ) ), Services::grade_scales()->letter_for( $a->unit_id, $a->course_id, (float) $a->score_pct ) );
		$badge = $own ? '' : Ui::badge( $label, $variant );
		if ( $a->withheld() ) {
			$badge .= ' <span class="rooster-lms-badge rooster-lms-org-quiz-results__withheld" data-withheld="1">' . esc_html__( 'Not released to the learner', 'rooster-lms' ) . '</span>'
				. ' <span class="rooster-lms-org-quiz-results__release">' . esc_html(
					sprintf(
						/* translators: %s: date the quiz results are published. */
						__( 'Results on %s', 'rooster-lms' ),
						Format::date( (string) $a->release_at )
					)
				) . '</span>';
		}
		if ( isset( $this->data['review'][ $a->unit_id ] ) ) {
			$url    = AdminModule::page_url(
				AdminModule::ATTEMPTS_SLUG,
				array(
					'quiz'    => $a->unit_id,
					'attempt' => $a->id,
				)
			);
			$review = '<a class="rooster-lms-button rooster-lms-button--ghost rooster-lms-button--sm" href="' . esc_url( $url ) . '">' . esc_html__( 'Review', 'rooster-lms' ) . '</a>';
		}
		return '<tr data-attempt="' . (int) $a->id . '" data-user="' . (int) $a->user_id . '" data-result="' . esc_attr( $own ? 'withheld' : $a->result->slug() ) . '"' . \RoosterLMS\UI\States::status_beside( $own ? 'withheld' : $a->result->slug() ) . '>'
			/* translators: %d: user ID. */
			. '<th scope="row">' . esc_html( $this->data['names'][ $a->user_id ] ?? sprintf( __( 'Deleted user #%d', 'rooster-lms' ), $a->user_id ) ) . '</th>'
			. '<td>' . esc_html( $this->data['courses'][ $a->course_id ] ?? '' ) . '</td>'
			. '<td>' . esc_html( $this->data['quizzes'][ $a->unit_id ] ?? '' ) . '</td>'
			/* translators: 1: attempt number, 2: round (cycle) of the course. */
			. '<td>' . esc_html( sprintf( __( '#%1$s (round %2$s)', 'rooster-lms' ), Format::number( $a->attempt_no ), Format::number( $a->cycle ) ) ) . '</td>'
			. '<td>' . esc_html( $score ) . '</td>'
			. '<td>' . $badge . '</td>'
			. '<td>' . esc_html( Format::date( $a->submitted_at ) ) . '</td>'
			. '<td>' . $review . '</td>'
			. '</tr>';
	}
}
