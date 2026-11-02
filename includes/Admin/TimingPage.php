<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Admin\Tables\ScreenTable;
use RoosterLMS\Assessment\AttemptStatus;
use RoosterLMS\Assessment\TimingReport;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\ExportLink;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class TimingPage {

	public const CAP = QuizScreens::CAP;

	public const PAGE = 'timing';

	public const ORG_LIMIT = 500;

	public function render(): void {
		AdminPost::require_cap( self::CAP );
		$item = Request::int( 'item' );
		$quiz = Request::int( 'quiz' );
		if ( $item > 0 ) {
			$this->render_report( $item );
		} elseif ( $quiz > 0 ) {
			$this->render_placements( QuizScreens::require_quiz( $quiz ) );
		} else {
			Page::open( self::PAGE, array( 'class' => 'rooster-lms-timing' ) );
			Card::open( self::PAGE, 'quizzes', array( 'flush' => true ) );
			echo wp_kses( QuizScreens::chooser( AdminModule::TIMING_SLUG ), Kses::admin() );
			Card::footer();
			Card::note( __( 'How long learners take per question, split by correct, wrong and timed-out answers. Only quizzes shown one question at a time record the time of every answer. Choose a quiz.', 'rooster-lms' ) );
			Card::close();
			Page::close();
		}
	}

	private function render_placements( $unit ): void {
		$rows = Services::curriculum_repo()->placements_of_unit( $unit->id );
		Page::open(
			self::PAGE,
			array(
				'record'  => QuizScreens::title( $unit ),
				'actions' => QuizScreens::edit_action( $unit ),
				'class'   => 'rooster-lms-timing',
			)
		);
		Card::open( self::PAGE, 'placements' );
		if ( array() === $rows ) {
			Card::empty_state( __( 'This quiz is not in any course yet.', 'rooster-lms' ) );
			Card::close();
			Page::close();
			return;
		}
		$titles = Services::posts()->titles( ObjectType::COURSE, array_map( static fn( array $r ): int => $r['item']->course_id, $rows ), Switcher::current() );
		echo '<ul class="rooster-lms-placements">';
		foreach ( $rows as $row ) {
			$item = $row['item'];
			printf(
				'<li data-item="%1$d"><a href="%2$s">%3$s</a></li>',
				(int) $item->id,
				esc_url( AdminModule::page_url( AdminModule::TIMING_SLUG, array( 'item' => $item->id ) ) ),
				esc_html( (string) ( $titles[ $item->course_id ]['title'] ?? '' ) . ( null === $row['section_title'] ? '' : ' — ' . $row['section_title'] ) )
			);
		}
		echo '</ul>';
		Card::close();
		Page::close();
	}

	private function render_report( int $item_id ): void {
		$item = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		$unit = null === $item ? null : ( Services::unit_repo()->get_many( array( $item->unit_id ) )[ $item->unit_id ] ?? null );
		if ( null === $item || null === $unit || UnitType::QUIZ !== $unit->type ) {
			wp_die( esc_html__( 'That quiz does not exist.', 'rooster-lms' ), '', array( 'response' => 404 ) );
		}
		$org    = Request::int( 'org' );
		$cohort = Request::int( 'cohort' );
		$group  = in_array( Request::key( 'group' ), TimingReport::GROUPS, true ) ? Request::key( 'group' ) : 'question';
		$all    = Request::flag( 'every' );
		$scope  = OrgScope::for_user( get_current_user_id() );
		if ( ! Services::timing_report()->can_view( $item_id, $org, $scope ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to see this report.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$course = Services::posts()->titles( ObjectType::COURSE, array( $item->course_id ), Switcher::current() );
		Page::open(
			self::PAGE,
			array(
				'record'  => QuizScreens::title( $unit ),
				'meta'    => '<span class="rooster-lms-muted">' . esc_html( (string) ( $course[ $item->course_id ]['title'] ?? '' ) ) . '</span>',
				'actions' => QuizScreens::edit_action( $unit ),
				'class'   => 'rooster-lms-timing',
			)
		);
		echo wp_kses(
			QuizScreens::strip_html(
				$unit,
				self::PAGE,
				array(
					self::PAGE => array(
						'label' => __( 'Timing', 'rooster-lms' ),
						'url'   => AdminModule::page_url( AdminModule::TIMING_SLUG, array( 'item' => $item->id ) ),
						'pin'   => false,
					),
				)
			),
			Kses::admin()
		);
		Card::open( self::PAGE, 'filters' );
		$this->scope_form( $item, $org, $cohort, $group, $all );
		Card::footer();
		Card::note( __( 'Measured by the server for every answer of quizzes shown one question at a time: from showing the question to receiving the answer. A question that ran out of time counts as timed out, at the learner\'s full limit. Results not released to learners yet are included and counted.', 'rooster-lms' ) );
		Card::close();
		try {
			switch ( $group ) {
				case 'learner':
					$this->learner_tables( $item_id, $org, $cohort, $scope, $all );
					break;
				case 'cohort':
					$this->cohort_table( $item_id, $org, $scope );
					break;
				default:
					$this->question_table( $item_id, $org, $cohort, $scope );
			}
		} catch ( DomainError $e ) {
			echo wp_kses( Notices::message_html( 'error', $e->error->message() ), Kses::admin() );
		}
		Page::close();
	}

	private function scope_form( $item, int $org, int $cohort, string $group, bool $all ): void {
		$ids  = array_map( 'intval', Db::col( 'SELECT DISTINCT org_id FROM %i WHERE unit_id = %d AND status IN (%d, %d) AND item_id = %d AND org_id > 0 LIMIT %d', Db::table( 'attempts' ), $item->unit_id, AttemptStatus::GRADED->value, AttemptStatus::NEEDS_REVIEW->value, $item->id, self::ORG_LIMIT ) );
		$orgs = Services::org_repo()->get_many( $ids );
		echo '<form method="get" action="' . esc_url( admin_url( 'edit.php' ) ) . '" class="' . esc_attr( Ui::filters_class( 'rooster-lms-report-scope' ) ) . '">';
		echo wp_kses( AdminPost::hidden_get( AdminModule::TIMING_SLUG, array( 'item' => $item->id ) ), Kses::admin() );
		echo wp_kses( Ui::filter_start( __( 'Organisation', 'rooster-lms' ), 'rooster-lms-timing-org' ), Kses::admin() ) . '<select id="rooster-lms-timing-org" name="org"><option value="0">' . esc_html__( 'Every organisation', 'rooster-lms' ) . '</option>';
		foreach ( $orgs as $o ) {
			echo '<option value="' . esc_attr( (string) $o->id ) . '"' . selected( $org, $o->id, false ) . '>' . esc_html( $o->name ) . '</option>';
		}
		echo '</select>' . wp_kses( Ui::filter_end(), Kses::admin() );
		if ( $org > 0 ) {
			echo wp_kses( Ui::filter_start( __( 'Cohort', 'rooster-lms' ), 'rooster-lms-timing-cohort' ), Kses::admin() ) . '<select id="rooster-lms-timing-cohort" name="cohort"><option value="0">' . esc_html__( 'Every cohort', 'rooster-lms' ) . '</option>';
			foreach ( Services::cohort_repo()->for_org( $org, $item->course_id, true ) as $c ) {
				echo '<option value="' . esc_attr( (string) $c->id ) . '"' . selected( $cohort, $c->id, false ) . '>' . esc_html( $c->name ) . '</option>';
			}
			echo '</select>' . wp_kses( Ui::filter_end(), Kses::admin() );
		}
		echo wp_kses( Ui::filter_start( __( 'Rows', 'rooster-lms' ), 'rooster-lms-timing-group' ), Kses::admin() ) . '<select id="rooster-lms-timing-group" name="group">';
		foreach ( array(
			'question' => __( 'Per question', 'rooster-lms' ),
			'learner'  => __( 'Per learner', 'rooster-lms' ),
			'cohort'   => __( 'Per cohort', 'rooster-lms' ),
		) as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $group, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>' . wp_kses( Ui::filter_end(), Kses::admin() );
		$every = Ui::check( '<input type="checkbox" name="every" value="1"' . checked( $all, true, false ) . ' />', esc_html__( 'Every attempt (per learner; otherwise each learner\'s best)', 'rooster-lms' ) );
		echo wp_kses( Ui::kit_markup() ? Ui::checks( $every, array( 'inline' => true ) ) : '<p class="rooster-lms-form-row__check">' . $every . '</p>', Kses::admin() );
		echo wp_kses( Ui::filter_actions( Ui::button( __( 'Show', 'rooster-lms' ), 'secondary', array( 'type' => 'submit' ) ) ), Kses::admin() ) . '</form>';
	}

	private function question_table( int $item_id, int $org, int $cohort, OrgScope $scope ): void {
		$report = Services::timing_report()->per_question( $item_id, $org, $cohort, $scope );
		$rows   = array();
		foreach ( $report['rows'] as $r ) {
			$rows[] = self::question_row( $r, '' );
		}
		Card::open( self::PAGE, 'questions' );
		self::totals_line( $report['totals'] );
		self::render_table( 'admin.timing-questions', self::question_columns( false ), $rows, __( 'Per question', 'rooster-lms' ), self::exports( $item_id, $org, $cohort, 'question' ), array(), __( 'Search questions', 'rooster-lms' ) );
		Card::close();
	}

	private function cohort_table( int $item_id, int $org, OrgScope $scope ): void {
		$report  = Services::timing_report()->per_cohort( $item_id, $org, $scope );
		$rows    = array();
		$options = array( '' => __( 'Every cohort', 'rooster-lms' ) );
		foreach ( $report['cohorts'] as $c ) {
			$name                                = 0 === $c['cohort_id'] ? __( 'No cohort', 'rooster-lms' ) : $c['name'];
			$options[ (string) $c['cohort_id'] ] = $name;
			foreach ( $c['rows'] as $r ) {
				$rows[] = self::question_row( $r, $name, (string) $c['cohort_id'] );
			}
		}
		Card::open( self::PAGE, 'cohorts', array( 'flush' => true ) );
		self::render_table(
			'admin.timing-cohorts',
			self::question_columns( true ),
			$rows,
			__( 'Per cohort', 'rooster-lms' ),
			self::exports( $item_id, $org, 0, 'cohort' ),
			array( new Filter( 'tcohort', __( 'Cohort', 'rooster-lms' ), $options ) ),
			__( 'Search questions', 'rooster-lms' )
		);
		Card::close();
	}

	private function learner_tables( int $item_id, int $org, int $cohort, OrgScope $scope, bool $all ): void {
		$report    = Services::timing_report()->per_learner( $item_id, $org, $cohort, $scope, 0, $all );
		$names     = QuizScreens::names( array_map( static fn( array $l ): int => (int) $l['user_id'], $report['learners'] ) );
		$questions = array();
		foreach ( $report['questions'] as $q ) {
			$questions[ (int) $q['question_id'] ] = $q;
		}
		$summary = array();
		$answers = array();
		foreach ( $report['learners'] as $l ) {
			$user      = (int) $l['user_id'];
			$name      = $names[ $user ] ?? '';
			$badge     = $l['withheld'] > 0 ? ' ' . self::withheld_badge() : '';
			$summary[] = ScreenTable::row_of(
				sprintf(
					'<tr data-user="%1$d"><td>%2$s%3$s</td><td>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td><td>%9$s</td></tr>',
					$user,
					esc_html( $name ),
					$badge,
					esc_html( number_format_i18n( (int) $l['n'] ) ),
					esc_html( self::share( $l['share_correct'] ) ),
					esc_html( self::seconds( $l['mean_correct_ms'] ) ),
					esc_html( self::seconds( $l['mean_wrong_ms'] ) ),
					esc_html( number_format_i18n( (int) $l['outcomes']['timed_out']['count'] ) ),
					esc_html( number_format_i18n( count( $l['attempts'] ) ) )
				),
				array(
					'learner'      => $name,
					'n'            => (int) $l['n'],
					'correct'      => (float) ( $l['share_correct'] ?? -1 ),
					'mean_correct' => (int) ( $l['mean_correct_ms'] ?? -1 ),
					'mean_wrong'   => (int) ( $l['mean_wrong_ms'] ?? -1 ),
					'timed_out'    => (int) $l['outcomes']['timed_out']['count'],
				),
				$name
			);
			foreach ( $l['attempts'] as $attempt ) {
				foreach ( $attempt['answers'] as $answer ) {
					$q         = $questions[ (int) $answer['question_id'] ] ?? array(
						'position' => 0,
						'text'     => '',
					);
					$answers[] = ScreenTable::row_of(
						sprintf(
							'<tr data-attempt="%1$d" data-question="%2$d" data-outcome="%3$s"><td>%4$s%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td><td>%9$s</td></tr>',
							(int) $attempt['attempt_id'],
							(int) $answer['question_id'],
							esc_attr( (string) $answer['outcome'] ),
							esc_html( $name ),
							$attempt['withheld'] ? ' ' . self::withheld_badge( $attempt['release_at'] ) : '',
							/* translators: %s: attempt number. */
							esc_html( sprintf( __( '#%s', 'rooster-lms' ), number_format_i18n( (int) $attempt['attempt_no'] ) ) ),
							esc_html( number_format_i18n( (int) $q['position'] + 1 ) . '. ' . wp_html_excerpt( (string) $q['text'], 80, '…' ) ),
							esc_html( self::outcome_label( (string) $answer['outcome'] ) ),
							esc_html( self::seconds( (int) $answer['response_ms'] ) )
						),
						array(
							'learner'  => $name,
							'question' => (int) $q['position'],
							'time'     => (int) $answer['response_ms'],
						),
						$name . ' ' . (string) $q['text'],
						array( 'outcome' => (string) $answer['outcome'] )
					);
				}
			}
		}
		Card::open( self::PAGE, 'learners', array( 'flush' => true ) );
		self::render_table(
			'admin.timing-learners',
			array(
				new Column( 'learner', __( 'Learner', 'rooster-lms' ), true, 'start', false ),
				new Column( 'n', __( 'Answers', 'rooster-lms' ), true, 'end' ),
				new Column( 'correct', __( 'Correct', 'rooster-lms' ), true, 'end' ),
				new Column( 'mean_correct', __( 'Mean time, correct', 'rooster-lms' ), true, 'end' ),
				new Column( 'mean_wrong', __( 'Mean time, wrong', 'rooster-lms' ), true, 'end' ),
				new Column( 'timed_out', __( 'Timed out', 'rooster-lms' ), true, 'end' ),
				new Column( 'attempts', __( 'Attempts', 'rooster-lms' ), false, 'end' ),
			),
			$summary,
			__( 'Per learner', 'rooster-lms' ),
			self::exports( $item_id, $org, $cohort, 'learner' ),
			array(),
			__( 'Search learners', 'rooster-lms' )
		);
		Card::close();
		$outcomes = array( '' => __( 'Any outcome', 'rooster-lms' ) );
		foreach ( TimingReport::OUTCOMES as $slug ) {
			$outcomes[ $slug ] = self::outcome_label( $slug );
		}
		Card::open( self::PAGE, 'answers', array( 'flush' => true ) );
		self::render_table(
			'admin.timing-answers',
			array(
				new Column( 'learner', __( 'Learner', 'rooster-lms' ), true, 'start', false ),
				new Column( 'attempt', __( 'Attempt', 'rooster-lms' ) ),
				new Column( 'question', __( 'Question', 'rooster-lms' ), true ),
				new Column( 'outcome', __( 'Outcome', 'rooster-lms' ) ),
				new Column( 'time', __( 'Time', 'rooster-lms' ), true, 'end' ),
			),
			$answers,
			__( 'Every answer', 'rooster-lms' ),
			array(),
			array( new Filter( 'outcome', __( 'Outcome', 'rooster-lms' ), $outcomes ) ),
			__( 'Search learners or questions', 'rooster-lms' )
		);
		Card::close();
	}

	private static function question_columns( bool $cohort ): array {
		$cols = $cohort ? array( new Column( 'cohort', __( 'Cohort', 'rooster-lms' ), true, 'start', false ) ) : array();
		return array_merge(
			$cols,
			array(
				new Column( 'position', '#', true, 'end' ),
				new Column( 'question', __( 'Question', 'rooster-lms' ), false, 'start', false ),
				new Column( 'n', __( 'Answers', 'rooster-lms' ), true, 'end' ),
				new Column( 'correct', __( 'Correct', 'rooster-lms' ), true, 'end' ),
				new Column( 'mean_correct', __( 'Mean time, correct', 'rooster-lms' ), true, 'end' ),
				new Column( 'partial', __( 'Partly correct', 'rooster-lms' ), false, 'end' ),
				new Column( 'mean_wrong', __( 'Mean time, wrong', 'rooster-lms' ), true, 'end' ),
				new Column( 'timed_out', __( 'Timed out', 'rooster-lms' ), true, 'end' ),
				new Column( 'range', __( 'Fastest – slowest', 'rooster-lms' ), false, 'end', true, false ),
				new Column( 'withheld', __( 'Not released', 'rooster-lms' ), true, 'end' ),
			)
		);
	}

	private static function question_row( array $r, string $cohort, string $key = '' ): array {
		$o   = $r['outcomes'];
		$min = null;
		$max = null;
		foreach ( array( 'correct', 'partial', 'wrong' ) as $slug ) {
			if ( null !== $o[ $slug ]['min_ms'] ) {
				$min = null === $min ? $o[ $slug ]['min_ms'] : min( $min, $o[ $slug ]['min_ms'] );
				$max = null === $max ? $o[ $slug ]['max_ms'] : max( $max, $o[ $slug ]['max_ms'] );
			}
		}
		$count = static fn( string $slug ): string => number_format_i18n( (int) $o[ $slug ]['count'] );
		$html  = '<tr data-question="' . esc_attr( (string) $r['question_id'] ) . '">';
		if ( '' !== $cohort ) {
			$html .= '<td>' . esc_html( $cohort ) . '</td>';
		}
		$html .= sprintf(
			'<td>%1$s</td><td>%2$s</td><td>%3$s</td><td>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td><td>%9$s</td><td>%10$s</td></tr>',
			esc_html( number_format_i18n( (int) $r['position'] + 1 ) ),
			esc_html( wp_html_excerpt( (string) $r['text'], 120, '…' ) ),
			esc_html( number_format_i18n( (int) $r['n'] ) ),
			esc_html( self::share( $r['share_correct'] ) . ' (' . $count( 'correct' ) . ')' ),
			esc_html( self::seconds( $r['mean_correct_ms'] ) ),
			esc_html( $count( 'partial' ) . ' · ' . self::seconds( $o['partial']['mean_ms'] ) ),
			esc_html( self::seconds( $r['mean_wrong_ms'] ) . ' (' . $count( 'wrong' ) . ')' ),
			esc_html( $count( 'timed_out' ) . ' · ' . self::seconds( $o['timed_out']['mean_ms'] ) ),
			esc_html( null === $min ? '—' : self::seconds( $min ) . ' – ' . self::seconds( $max ) ),
			esc_html( number_format_i18n( (int) $r['withheld'] ) )
		);
		return ScreenTable::row_of(
			$html,
			array(
				'cohort'       => $cohort,
				'position'     => (int) $r['position'],
				'n'            => (int) $r['n'],
				'correct'      => (float) ( $r['share_correct'] ?? -1 ),
				'mean_correct' => (int) ( $r['mean_correct_ms'] ?? -1 ),
				'mean_wrong'   => (int) ( $r['mean_wrong_ms'] ?? -1 ),
				'timed_out'    => (int) $o['timed_out']['count'],
				'withheld'     => (int) $r['withheld'],
			),
			(string) $r['text'] . ' ' . $cohort,
			'' === $key ? array() : array( 'tcohort' => $key )
		);
	}

	private static function totals_line( array $t ): void {
		printf(
			'<p class="' . ( Ui::kit_markup() ? 'rooster-admin-card__desc' : 'rooster-lms-card__desc' ) . ' rooster-lms-timing-totals" data-n="%1$d" data-withheld="%2$d">%3$s</p>',
			(int) $t['n'],
			(int) $t['withheld'],
			esc_html(
				sprintf(
					/* translators: 1: number of answers, 2: share correct, 3: mean time of correct answers, 4: mean time of wrong answers, 5: number of timed-out answers, 6: answers not released yet. */
					__( '%1$s answers: %2$s correct; mean time %3$s when correct, %4$s when wrong; %5$s timed out; %6$s not released to the learners yet.', 'rooster-lms' ),
					number_format_i18n( (int) $t['n'] ),
					self::share( $t['share_correct'] ),
					self::seconds( $t['mean_correct_ms'] ),
					self::seconds( $t['mean_wrong_ms'] ),
					number_format_i18n( (int) $t['outcomes']['timed_out']['count'] ),
					number_format_i18n( (int) $t['withheld'] )
				)
			)
		);
	}

	private static function render_table( string $id, array $cols, array $rows, string $caption, array $exports, array $filters, string $search ): void {
		$table = new ScreenTable(
			$id,
			$cols,
			$rows,
			array(
				'class'   => 'rooster-lms-timing-table',
				'caption' => $caption,
				'empty'   => __( 'No timed answers yet: only quizzes shown one question at a time record the time of every answer.', 'rooster-lms' ),
				'cap'     => self::CAP,
				'search'  => $search,
				'filters' => $filters,
				'exports' => $exports,
			)
		);
		DataTable::display( $table );
	}

	public static function exports( int $item_id, int $org, int $cohort, string $group ): array {
		$path = add_query_arg(
			array(
				'item_id' => $item_id,
				'org'     => $org,
				'cohort'  => $cohort,
				'group'   => $group,
			),
			'reports/timing/exports'
		);
		return array(
			new ExportLink( 'xlsx', __( 'Export to Excel', 'rooster-lms' ), ExportLink::REST_TOKEN, $path ),
			new ExportLink( 'csv', __( 'Export to CSV', 'rooster-lms' ), ExportLink::REST_TOKEN, $path ),
		);
	}

	public static function seconds( ?int $ms ): string {
		if ( null === $ms || $ms < 0 ) {
			return '—';
		}
		/* translators: %s: number of seconds, e.g. 12.3. */
		return sprintf( __( '%s s', 'rooster-lms' ), number_format_i18n( $ms / 1000, 1 ) );
	}

	private static function share( ?float $share ): string {
		return null === $share ? '—' : QuizScreens::score( $share * 100 );
	}

	public static function outcome_label( string $slug ): string {
		return match ( $slug ) {
			'correct' => __( 'Correct', 'rooster-lms' ),
			'partial' => __( 'Partly correct', 'rooster-lms' ),
			'wrong' => __( 'Wrong', 'rooster-lms' ),
			'timed_out' => __( 'Timed out', 'rooster-lms' ),
			default => '—',
		};
	}

	public static function withheld_badge( ?string $release_at = null ): string {
		$html = Ui::kit_badge( __( 'Not released to the learner', 'rooster-lms' ), 'warning', array( 'class' => 'rooster-lms-not-released' ) )
			?? '<span class="rooster-lms-badge rooster-lms-badge--warning rooster-lms-not-released">' . esc_html__( 'Not released to the learner', 'rooster-lms' ) . '</span>';
		if ( null !== $release_at && '' !== $release_at ) {
			/* translators: %s: date and time. */
			$html .= ' <span class="rooster-lms-muted">' . esc_html( sprintf( __( 'results on %s', 'rooster-lms' ), QuizScreens::when( $release_at ) ) ) . '</span>';
		}
		return $html;
	}
}
