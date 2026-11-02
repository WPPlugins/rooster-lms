<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AttemptsPage;
use RoosterLMS\Admin\QuizScreens;
use RoosterLMS\Admin\TimingPage;
use RoosterLMS\Assessment\Attempt;
use RoosterLMS\Assessment\AttemptStatus;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TableDefinition;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\TableSource;

defined( 'ABSPATH' ) || exit;

final class AttemptsTable extends TableDefinition implements TableSource {

	public const ID = 'admin.attempts';

	public const LEARNER_LIMIT = 1000;

	private ?array $learners = null;

	public function __construct( int $quiz = 0 ) {
		if ( $quiz > 0 ) {
			$this->context = array( 'quiz' => $quiz );
		}
	}

	public function id(): string {
		return self::ID;
	}

	private function quiz(): int {
		return (int) ( $this->context['quiz'] ?? 0 );
	}

	public function columns(): array {
		return array(
			new Column( 'learner', __( 'Learner', 'rooster-lms' ), false, 'start', false ),
			new Column( 'course', __( 'Course', 'rooster-lms' ) ),
			new Column( 'attempt', __( 'Attempt', 'rooster-lms' ) ),
			new Column( 'status', __( 'Status', 'rooster-lms' ) ),
			new Column( 'score', __( 'Score', 'rooster-lms' ), false, 'end' ),
			new Column( 'result', __( 'Result', 'rooster-lms' ) ),
			new Column( 'mode', __( 'Mode', 'rooster-lms' ) ),
			new Column( 'pass_mark', __( 'Pass mark used', 'rooster-lms' ), false, 'end' ),
			new Column( 'started', __( 'Started', 'rooster-lms' ) ),
			new Column( 'submitted', __( 'Submitted', 'rooster-lms' ) ),
		);
	}

	public function filters(): array {
		$options = array( '' => __( 'Any status', 'rooster-lms' ) );
		foreach ( AttemptStatus::cases() as $status ) {
			$options[ $status->slug() ] = $status->label();
		}
		return array(
			new Filter( 'status', __( 'Status', 'rooster-lms' ), $options ),
			new Filter( 'learner', __( 'Learner', 'rooster-lms' ), array( '' => __( 'Any learner', 'rooster-lms' ) ) + $this->learners() ),
		);
	}

	private function learners(): array {
		if ( null === $this->learners ) {
			$ids   = $this->quiz() > 0 ? array_map( 'intval', Db::col( 'SELECT user_id FROM %i WHERE unit_id = %d GROUP BY user_id ORDER BY MAX(id) DESC LIMIT %d', Db::table( 'attempts' ), $this->quiz(), self::LEARNER_LIMIT ) ) : array();
			$names = current_user_can( AdminModule::REPORT_CAP ) ? QuizScreens::names( $ids ) : array();
			$out   = array();
			foreach ( $ids as $id ) {
				/* translators: %d: user ID. */
				$out[ (string) $id ] = $names[ $id ] ?? sprintf( __( 'Learner #%d', 'rooster-lms' ), $id );
			}
			natcasesort( $out );
			$this->learners = $out;
		}
		return $this->learners;
	}

	public function local_filters(): array {
		return array(
			'status'  => array(),
			'learner' => array(),
		);
	}

	public function filter_values( mixed $row ): array {
		if ( ! is_array( $row ) || ! ( $row['attempt'] ?? null ) instanceof Attempt ) {
			return array();
		}
		return array(
			'status'  => array( $row['attempt']->status->slug() ),
			'learner' => array( (string) $row['attempt']->user_id ),
		);
	}

	public function source(): TableSource {
		return $this;
	}

	public function per_page_options(): array {
		return array( 25, AttemptsPage::PER_PAGE, 100 );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Quiz attempts', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return $filtered ? __( 'No attempts match these filters.', 'rooster-lms' ) : __( 'Nobody has taken this quiz yet.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-attempts-table';
	}

	public function base_url(): string {
		return AdminModule::page_url( AdminModule::ATTEMPTS_SLUG, array( 'quiz' => $this->quiz() ) );
	}

	public function screens(): array {
		return array( AdminModule::ATTEMPTS_SLUG );
	}

	public function can_view( int $user_id, array $context ): bool {
		$unit_id = (int) ( $context['quiz'] ?? 0 );
		if ( $user_id <= 0 || $unit_id <= 0 || ! user_can( $user_id, QuizScreens::CAP ) ) {
			return false;
		}
		$unit = Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null;
		return null !== $unit && UnitType::QUIZ === $unit->type && (int) $unit->home_post_id > 0 && user_can( $user_id, 'edit_post', (int) $unit->home_post_id );
	}

	public function page( TableQuery $q ): TablePage {
		$unit   = $this->quiz();
		$slug   = (string) $q->filter( 'status' );
		$status = null;
		foreach ( AttemptStatus::cases() as $case ) {
			if ( $case->slug() === $slug ) {
				$status = $case;
			}
		}
		$learner = max( 0, (int) $q->filter( 'learner' ) );
		$rows    = AttemptsPage::page( $unit, 0, $q->per_page, $status, $q->offset(), $learner );
		$total   = $q->known_total ?? ( 1 === $q->page && count( $rows ) < $q->per_page ? count( $rows ) : self::count( $unit, $status, $learner ) );
		if ( array() === $rows ) {
			return new TablePage( array(), $total );
		}
		$viewer = get_current_user_id();
		$all    = current_user_can( AdminModule::REPORT_CAP );
		$graded  = $all ? array() : Services::grade_access()->gradable( $viewer, $rows );
		$names   = QuizScreens::names( array_map( static fn( Attempt $a ): int => $a->user_id, $rows ) );
		$courses = Services::posts()->titles( ObjectType::COURSE, array_map( static fn( Attempt $a ): int => $a->course_id, $rows ), Switcher::current() );
		$out     = array();
		foreach ( $rows as $a ) {
			$named = $all || ! empty( $graded[ $a->id ] );
			$out[] = array(
				'attempt' => $a,
				/* translators: %d: user ID. */
				'learner' => $named ? ( $names[ $a->user_id ] ?? '' ) : sprintf( __( 'Learner #%d', 'rooster-lms' ), $a->user_id ),
				'course'  => (string) ( $courses[ $a->course_id ]['title'] ?? '' ),
			);
		}
		return new TablePage( $out, $total );
	}

	private static function count( int $unit_id, ?AttemptStatus $status, int $user_id = 0 ): int {
		global $wpdb;
		$sql = SqlPart::of( 'SELECT COUNT(*) FROM %i WHERE unit_id = %d', Db::table( 'attempts' ), $unit_id );
		if ( null !== $status ) {
			$sql = $sql->add( SqlPart::of( ' AND status = %d', $status->value ) );
		}
		if ( $user_id > 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND user_id = %d', $user_id ) );
		}
		return (int) Db::value( $sql );
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) || ! ( $row['attempt'] ?? null ) instanceof Attempt ) {
			return '';
		}
		$a   = $row['attempt'];
		$url = AdminModule::page_url(
			AdminModule::ATTEMPTS_SLUG,
			array(
				'quiz'    => $a->unit_id,
				'attempt' => $a->id,
			)
		);
		return sprintf(
			'<tr data-attempt="%1$d" data-status="%2$s"%15$s><td><a href="%3$s">%4$s</a>%16$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td><td>%9$s</td><td data-mode="%12$s">%13$s</td><td>%14$s</td><td>%10$s</td><td>%11$s</td></tr>',
			(int) $a->id,
			esc_attr( $a->status->slug() ),
			esc_url( $url ),
			esc_html( (string) $row['learner'] ),
			esc_html( (string) $row['course'] ),
			esc_html(
				/* translators: 1: attempt number, 2: round (cycle) of the course. */
				sprintf( __( '#%1$s (round %2$s)', 'rooster-lms' ), number_format_i18n( $a->attempt_no ), number_format_i18n( $a->cycle ) )
			),
			esc_html( $a->status->label() ) . ( $a->withheld() ? ' ' . TimingPage::withheld_badge( $a->release_at ) : '' ),
			esc_html( QuizScreens::score( $a->score_pct ) ),
			esc_html( $a->result->label() ),
			esc_html( QuizScreens::when( $a->started_at ) ),
			esc_html( QuizScreens::when( $a->submitted_at ) ),
			esc_attr( $a->mode->slug() ),
			esc_html( $a->mode->label() ),
			esc_html( QuizScreens::pass_mark( $a->mode, $a->pass_percent ) ),
			$a->withheld() ? ' data-withheld="1"' : '',
			\RoosterLMS\Admin\RowActions::html( \RoosterLMS\Admin\Reports\AttemptActions::items( $a ) )
		);
	}
}
