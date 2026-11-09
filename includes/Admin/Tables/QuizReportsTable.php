<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\MA\Screen;
use RoosterLMS\Admin\QuizScreens;
use RoosterLMS\Admin\Reports\ReportsPage;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Assessment\Reports\ReportReason;
use RoosterLMS\Assessment\Reports\ReportStatus;
use RoosterLMS\Assessment\Reports\ReviewExtras;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class QuizReportsTable extends AdminTable {

	public const ID = 'admin.quiz_reports';

	private array $labels = array(
		'names'     => array(),
		'quizzes'   => array(),
		'questions' => array(),
		'texts'     => array(),
	);

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return ReportsPage::SLUG;
	}

	protected function page_args(): array {
		$report = $this->ctx( 'report' );
		return $report > 0 ? array( 'report' => $report ) : array();
	}

	public function columns(): array {
		return array(
			new Column( 'when', __( 'Date', 'rooster-lms' ), true ),
			new Column( 'quiz', __( 'Quiz', 'rooster-lms' ) ),
			new Column( 'question', __( 'Question', 'rooster-lms' ), false, 'start', false ),
			new Column( 'learner', __( 'Learner', 'rooster-lms' ) ),
			new Column( 'reason', __( 'Reason', 'rooster-lms' ) ),
			new Column( 'status', __( 'Status', 'rooster-lms' ) ),
		);
	}

	public function default_order(): array {
		return array( '', 'desc' );
	}

	public function filters(): array {
		$statuses = array( '' => __( 'Any status', 'rooster-lms' ) );
		foreach ( ReportStatus::cases() as $status ) {
			$statuses[ $status->slug() ] = $status->label();
		}
		return array(
			new Filter( 'course', __( 'Course', 'rooster-lms' ), Screen::course_options( __( 'All courses', 'rooster-lms' ) ), Filter::MULTI ),
			new Filter( 'quiz', __( 'Quiz', 'rooster-lms' ), $this->quiz_options(), Filter::MULTI ),
			new Filter( 'status', __( 'Status', 'rooster-lms' ), $statuses, Filter::MULTI ),
		);
	}

	private function quiz_options(): array {
		$out   = array( '' => __( 'All quizzes', 'rooster-lms' ) );
		$where = Services::quiz_reports()->scope_sql( get_current_user_id() );
		if ( null === $where ) {
			return $out;
		}
		global $wpdb;
		$ids = array_map( 'intval', Db::col( SqlPart::of( 'SELECT DISTINCT r.unit_id FROM %i r JOIN %i a ON a.id = r.attempt_id', Db::table( 'quiz_reports' ), Db::table( 'attempts' ) )->add( $where->is_empty() ? '' : SqlPart::of( ' WHERE ' )->add( $where ) )->add( ' LIMIT 500 /* outside-tx */' ) ) );
		foreach ( array() === $ids ? array() : Services::posts()->titles( ObjectType::UNIT, $ids, Switcher::current() ) as $id => $entry ) {
			$out[ (string) $id ] = (string) $entry['title'];
		}
		return $out;
	}

	public function local_filters(): array {
		return array(
			'status' => array(),
			'quiz'   => array(),
			'course' => array(),
		);
	}

	public function filter_values( mixed $row ): array {
		if ( ! is_array( $row ) ) {
			return array();
		}
		$status = ReportStatus::tryFrom( (int) $row['status'] );
		return array(
			'status' => null === $status ? array() : array( $status->slug() ),
			'quiz'   => array( (string) (int) $row['unit_id'] ),
			'course' => array( (string) (int) $row['course_id'] ),
		);
	}

	public function local_sorts(): array {
		return array(
			'when' => array(
				'type' => 'date',
				'tie'  => 'dir',
			),
		);
	}

	public function sort_values( mixed $row ): array {
		if ( ! is_array( $row ) ) {
			return array();
		}
		return array(
			'_id'  => (int) $row['id'],
			'when' => (string) $row['created_at'],
		);
	}

	public function search_label(): string {
		return __( 'Search problem reports', 'rooster-lms' );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Problem reports', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return $filtered ? __( 'No report matches these filters.', 'rooster-lms' ) : __( 'No problem reports yet. Learners report problems from the review of their quiz attempts.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-quiz-reports';
	}

	public function can_view( int $user_id, array $context ): bool {
		return Services::quiz_reports()->visible( $user_id );
	}

	private function where( TableQuery $q ): SqlPart {
		global $wpdb;
		$scope = Services::quiz_reports()->scope_sql( get_current_user_id() );
		$where = array( null === $scope ? '1 = 0' : ( $scope->is_empty() ? '1 = 1' : $scope ) );
		$one   = $this->ctx( 'report' );
		if ( $one > 0 ) {
			$where[] = SqlPart::of( 'r.id = %d', $one );
		}
		$statuses = array();
		foreach ( $q->values( 'status' ) as $slug ) {
			$status = ReportStatus::from_slug( $slug );
			if ( null !== $status ) {
				$statuses[] = $status->value;
			}
		}
		foreach ( array(
			'r.status'    => $statuses,
			'r.unit_id'   => $q->ints( 'quiz' ),
			'a.course_id' => $q->ints( 'course' ),
		) as $column => $ids ) {
			if ( array() !== $ids ) {
				$where[] = SqlPart::and_in( $column, $ids )->strip_prefix( ' AND ' );
			}
		}
		if ( '' !== $q->search ) {
			if ( ctype_digit( $q->search ) ) {
				$where[] = SqlPart::of( '( r.id = %d OR r.attempt_id = %d )', (int) $q->search, (int) $q->search );
			} else {
				$like    = '%' . $wpdb->esc_like( $q->search ) . '%';
				$where[] = SqlPart::of( '( r.message LIKE %s OR r.reply LIKE %s )', $like, $like );
			}
		}
		return SqlPart::join( ' AND ', $where );
	}

	public function page( TableQuery $q ): TablePage {
		global $wpdb;
		$where = $this->where( $q );
		$dir   = 'asc' === $q->order ? 'ASC' : 'DESC';
		$order = 'when' === $q->orderby ? 'r.created_at ' . $dir . ', r.id ' . $dir : 'r.status = ' . ReportStatus::OPEN->value . ' DESC, r.created_at DESC, r.id DESC';
		$from  = SqlPart::of( ' FROM %i r JOIN %i a ON a.id = r.attempt_id WHERE ', Db::table( 'quiz_reports' ), Db::table( 'attempts' ) );
		$rows  = Db::rows( SqlPart::of( 'SELECT r.*, a.course_id, a.item_id, a.attempt_no' )->add( $from )->add( $where )->add( ' ORDER BY ' . $order )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) )->add( ' /* outside-tx */' ) );
		$total = $this->counted( $q, count( $rows ), static fn(): int => (int) Db::value( SqlPart::of( 'SELECT COUNT(*)' )->add( $from )->add( $where )->add( ' /* outside-tx */' ) ) );
		if ( array() !== $rows ) {
			$this->labels['names'] = array_replace( $this->labels['names'], Screen::names( array_map( static fn( array $r ): int => (int) $r['user_id'], $rows ) ) );
			$units                 = array_values( array_unique( array_map( static fn( array $r ): int => (int) $r['unit_id'], $rows ) ) );
			foreach ( Services::posts()->titles( ObjectType::UNIT, $units, Switcher::current() ) as $id => $entry ) {
				$this->labels['quizzes'][ (int) $id ] = (string) $entry['title'];
			}
			$questions = array_values( array_filter( array_unique( array_map( static fn( array $r ): int => (int) $r['question_id'], $rows ) ) ) );
			if ( array() !== $questions ) {
				foreach ( Db::rows( 'SELECT q.id, q.uuid, ( SELECT COUNT(*) FROM %i p WHERE p.unit_id = q.unit_id AND p.state = 1 AND p.position < q.position ) + 1 AS n FROM %i q WHERE q.id IN (' . implode( ',', array_fill( 0, count( $questions ), '%d' ) ) . ') /* outside-tx */', array_merge( array( Db::table( 'questions' ), Db::table( 'questions' ) ), $questions ) ) as $row ) {
					$this->labels['questions'][ (int) $row['id'] ] = array(
						'n'    => (int) $row['n'],
						'uuid' => (string) $row['uuid'],
					);
				}
				$versions = array_values( array_filter( array_unique( array_map( static fn( array $r ): int => (int) $r['version_id'], $rows ) ) ) );
				$displays = Services::snapshots()->home( $versions );
				foreach ( $rows as $r ) {
					$display = $displays[ (int) $r['version_id'] ] ?? null;
					if ( null !== $display ) {
						$this->labels['texts'][ (int) $r['id'] ] = QuizScreens::excerpt( $display->text, 60 );
					}
				}
			}
		}
		return new TablePage( $rows, $total );
	}

	public static function actions( array $row, string $uuid ): array {
		$id       = (int) $row['id'];
		$unit     = (int) $row['unit_id'];
		$question = (int) $row['question_id'];
		$items    = array();
		$editor   = current_user_can( QuizScreens::CAP );
		$anchor   = $question > 0 ? '#' . ReviewExtras::anchor( $question ) : '';
		if ( $editor ) {
			$items[] = RowActions::link(
				__( 'Open the attempt', 'rooster-lms' ),
				AdminModule::page_url(
					AdminModule::ATTEMPTS_SLUG,
					array(
						'quiz'    => $unit,
						'attempt' => (int) $row['attempt_id'],
						'report'  => $id,
					)
				) . $anchor,
				false,
				'attempt'
			);
		} else {
			$items[] = RowActions::link( __( 'Open the attempt', 'rooster-lms' ), AdminModule::page_url( AdminModule::GRADING_SLUG, array( 'attempt' => (int) $row['attempt_id'] ) ) . $anchor, false, 'attempt' );
		}
		if ( $editor && $question > 0 ) {
			$items[] = RowActions::link(
				__( 'Edit the question', 'rooster-lms' ),
				AdminModule::page_url(
					\RoosterLMS\Admin\MA\BanksPage::SLUG,
					array(
						'tab'      => 'questions',
						'quiz'     => $unit,
						'question' => $uuid,
					)
				),
				false,
				'question'
			);
			$items[] = RowActions::link(
				__( 'Regrade…', 'rooster-lms' ),
				AdminModule::page_url(
					AdminModule::REGRADE_SLUG,
					array(
						'quiz'     => $unit,
						'question' => $question,
					)
				),
				false,
				'regrade'
			);
		}
		$closed  = ReportStatus::CLOSED->value === (int) $row['status'];
		$items[] = RowActions::action( $closed ? __( 'Reopen', 'rooster-lms' ) : __( 'Close', 'rooster-lms' ), ReportsPage::STATUS_ACTION, $id, array( 'to' => $closed ? 'open' : 'closed' ) );
		return $items;
	}

	public static function reply_button( array $row ): string {
		$reply = (string) ( $row['reply'] ?? '' );
		$class = Ui::kit_markup() ? 'rooster-admin-table__action' : 'button-link';
		return '<button type="button" class="' . esc_attr( $class ) . ' rooster-lms-ma-reply-open" data-rl-ma-open="' . esc_attr( ReportsPage::REPLY_DIALOG ) . '" data-rl-ma-save="' . esc_attr( 'quiz-reports/' . (int) $row['id'] ) . '" data-rl-ma-method="PATCH" data-rl-ma-values="' . esc_attr( (string) wp_json_encode( array( 'reply' => $reply ) ) ) . '">'
			. esc_html( '' === $reply ? __( 'Reply…', 'rooster-lms' ) : __( 'Edit the reply…', 'rooster-lms' ) ) . '</button>';
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		$id       = (int) $row['id'];
		$status   = ReportStatus::tryFrom( (int) $row['status'] ) ?? ReportStatus::OPEN;
		$reason   = ReportReason::tryFrom( (int) $row['reason'] ) ?? ReportReason::OTHER;
		$question = (int) $row['question_id'];
		$info     = $this->labels['questions'][ $question ] ?? null;
		if ( 0 === $question ) {
			$label = __( 'Whole attempt', 'rooster-lms' );
		} elseif ( null === $info ) {
			/* translators: %d: question ID. */
			$label = sprintf( __( 'Question #%d (deleted)', 'rooster-lms' ), $question );
		} else {
			/* translators: %s: question number in the quiz. */
			$label = sprintf( __( 'Question %s', 'rooster-lms' ), number_format_i18n( $info['n'] ) );
		}
		$text = $this->labels['texts'][ $id ] ?? '';
		$cell = '<strong>' . esc_html( $label ) . '</strong>' . ( '' !== $text ? ' <span class="rooster-lms-question-text">' . esc_html( $text ) . '</span>' : '' );
		if ( '' !== (string) ( $row['reply'] ?? '' ) ) {
			/* translators: %s: the beginning of the staff's reply. */
			$cell .= '<p class="rooster-lms-ma-reply">' . esc_html( sprintf( __( 'Reply: %s', 'rooster-lms' ), Screen::excerpt( (string) $row['reply'], 160 ) ) ) . '</p>';
		}
		$line  = RowActions::html( self::actions( $row, null === $info ? '' : $info['uuid'] ) );
		$reply = self::reply_button( $row );
		$cell  .= Ui::kit_markup() && str_ends_with( $line, '</div>' ) ? substr( $line, 0, -strlen( '</div>' ) ) . $reply . '</div>' : $line . $reply;
		$user   = (int) $row['user_id'];
		$reason_cell = esc_html( $reason->label() );
		if ( '' !== (string) $row['message'] ) {
			$reason_cell .= '<p class="rooster-lms-ma-post__body">' . esc_html( Screen::excerpt( (string) $row['message'], 200 ) ) . '</p>';
		}
		$cells = '<td>' . esc_html( Screen::when( (string) $row['created_at'] ) ) . '</td>'
			. '<td>' . esc_html( $this->labels['quizzes'][ (int) $row['unit_id'] ] ?? '#' . (int) $row['unit_id'] ) . '</td>'
			. '<td>' . $cell . '</td>'
			. '<td>' . esc_html( $this->labels['names'][ $user ] ?? '#' . $user ) . '</td>'
			. '<td>' . $reason_cell . '</td>'
			. '<td>' . Ui::badge( $status->label(), $status->variant() ) . '</td>';
		return '<tr data-report="' . esc_attr( (string) $id ) . '" data-status="' . esc_attr( $status->slug() ) . '" data-question="' . esc_attr( (string) $question ) . '">' . $cells . '</tr>';
	}
}
