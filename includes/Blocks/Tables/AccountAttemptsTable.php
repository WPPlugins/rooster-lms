<?php

namespace RoosterLMS\Blocks\Tables;

use RoosterLMS\Assessment\Attempt;
use RoosterLMS\Assessment\AttemptStatus;
use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Routing\Urls;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\TableDefinition;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\TableSource;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class AccountAttemptsTable extends TableDefinition implements TableSource {

	private array $titles = array(
		'units'   => array(),
		'courses' => array(),
	);

	public function id(): string {
		return 'account.attempts';
	}

	public function columns(): array {
		return array(
			new Column( 'quiz', __( 'Quiz', 'rooster-lms' ), false, 'start', false ),
			new Column( 'course', __( 'Course', 'rooster-lms' ) ),
			new Column( 'attempt', __( 'Attempt', 'rooster-lms' ), false, 'end' ),
			new Column( 'submitted', __( 'Submitted', 'rooster-lms' ) ),
			new Column( 'status', __( 'Status', 'rooster-lms' ) ),
			new Column( 'score', __( 'Score', 'rooster-lms' ), false, 'end' ),
		);
	}

	public function per_page_options(): array {
		return array( 50 );
	}

	public function arg_prefix(): string {
		return 'rl_';
	}

	public function mode(): string {
		return 'none';
	}

	public function caption(): string {
		return __( 'My quiz attempts', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		unset( $filtered );
		return __( 'You have not taken a quiz yet.', 'rooster-lms' );
	}

	public function source(): TableSource {
		return $this;
	}

	public function can_view( int $user_id, array $context ): bool {
		unset( $context );
		return $user_id > 0 && get_current_user_id() === $user_id;
	}

	public function page( TableQuery $q ): TablePage {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return new TablePage( array(), 0 );
		}
		$attempts = array_map( array( Attempt::class, 'from_row' ), Db::rows( 'SELECT * FROM %i WHERE user_id = %d ORDER BY id DESC LIMIT %d OFFSET %d', Db::table( 'attempts' ), $user_id, $q->per_page, $q->offset() ) );
		$total    = $q->known_total ?? ( 1 === $q->page && count( $attempts ) < $q->per_page ? count( $attempts ) : (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', Db::table( 'attempts' ), $user_id ) );
		$lang     = Switcher::current();
		$units    = array_values( array_unique( array_map( static fn( Attempt $a ): int => $a->unit_id, $attempts ) ) );
		$courses  = array_values( array_unique( array_map( static fn( Attempt $a ): int => $a->course_id, $attempts ) ) );
		foreach ( array() === $units ? array() : Services::posts()->titles( ObjectType::UNIT, $units, $lang ) as $id => $title ) {
			$this->titles['units'][ (int) $id ] = (string) ( $title['title'] ?? '' );
		}
		foreach ( array() === $courses ? array() : Services::posts()->titles( ObjectType::COURSE, $courses, $lang ) as $id => $title ) {
			$this->titles['courses'][ (int) $id ] = (string) ( $title['title'] ?? '' );
		}
		Services::grade_scales()->prime( $units, $courses );
		return new TablePage( $attempts, $total );
	}

	public function row( mixed $row ): string {
		if ( ! $row instanceof Attempt ) {
			return '';
		}
		$lang  = Switcher::current();
		$quiz  = $this->titles['units'][ $row->unit_id ] ?? '';
		$quiz  = '' !== $quiz ? $quiz : __( 'Quiz', 'rooster-lms' );
		$url   = Urls::item_url( $row->course_id, $row->item_id, $lang );
		$score = '';
		$badge = $row->status->label();
		$tone  = 'secondary';
		if ( Services::learner_view()->hides( $row, $row->user_id ) ) {
			$badge = __( 'Results not published yet', 'rooster-lms' );
			$tone  = 'warning';
			if ( null !== $row->release_at ) {
				$score = esc_html(
					sprintf(
						/* translators: %s: date the quiz results are published. */
						__( 'Results on %s', 'rooster-lms' ),
						Format::date( $row->release_at )
					)
				);
			}
		} elseif ( AttemptStatus::GRADED === $row->status ) {
			$tone = 'success';
			if ( QuizMode::SURVEY !== $row->mode && null !== $row->score_pct ) {
				$score = esc_html( \RoosterLMS\Grades\GradeScales::with_letter( Format::percent( (int) round( $row->score_pct ) ), Services::grade_scales()->letter_for( $row->unit_id, $row->course_id, (float) $row->score_pct ) ) ) . ( 'none' !== $row->result->slug() ? ' ' . Ui::badge( $row->result->label(), ( 'passed' === $row->result->slug() ? 'success' : 'destructive' ) . ' sm' ) : '' );
			}
		} elseif ( AttemptStatus::NEEDS_REVIEW === $row->status ) {
			$tone = 'info';
		}
		return '<tr data-attempt="' . esc_attr( (string) $row->id ) . '">'
			. '<th scope="row">' . ( '' !== $url ? '<a href="' . esc_url( $url ) . '">' . esc_html( $quiz ) . '</a>' : esc_html( $quiz ) ) . '</th>'
			. '<td>' . esc_html( $this->titles['courses'][ $row->course_id ] ?? '' ) . '</td>'
			. '<td>' . esc_html( Format::number( $row->attempt_no ) ) . '</td>'
			. '<td>' . esc_html( Format::date( $row->submitted_at ) ) . '</td>'
			. '<td>' . Ui::badge( $badge, $tone . ' sm' ) . '</td>'
			. '<td>' . $score . '</td></tr>';
	}
}
