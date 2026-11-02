<?php

namespace RoosterLMS\Admin;

use Rooster\Admin\Export;
use RoosterLMS\Admin\Tables\ScreenTable;
use RoosterLMS\Assessment\AttemptStatus;
use RoosterLMS\Assessment\AnswerVerdict;
use RoosterLMS\Assessment\Reports\AnswersReport;
use RoosterLMS\Assessment\Reports\AnswersViews;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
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

final class AnswersPage {

	private const PRINT_CSS = 'body{font:11pt/1.4 Georgia,Times New Roman,serif;color:#111;margin:2cm auto;max-width:18cm}h1{font-size:17pt;margin:0}h2{font-size:12.5pt;margin:1.2em 0 .3em;break-after:avoid}.meta{color:#555;font-size:10pt;margin:.2em 0 1em}.question{break-inside:avoid-page}.right{margin:0 0 .4em}table{border-collapse:collapse;width:100%}th,td{border-bottom:1px solid #ccc;padding:.25em .4em;text-align:start;vertical-align:top;font-weight:400}th{width:40%}.n{width:3em;text-align:end}.v{width:9em;color:#444}.r{color:#555;font-style:italic}.bar{margin:0 0 1em}@media print{.bar{display:none}body{margin:0}}';

	public const CAP = QuizScreens::CAP;

	public const PAGE = 'quiz_answers';

	public const ORG_LIMIT = 500;

	public const EXPORT = 'rooster_lms_quiz_answers_export';
	public const PRINT  = 'rooster_lms_quiz_answers_print';

	public const ACTIONS = array(
		self::EXPORT => 'export',
		self::PRINT  => 'print',
	);

	public function render(): void {
		AdminPost::require_cap( self::CAP );
		$item = Request::int( 'item' );
		$quiz = Request::int( 'quiz' );
		if ( $item > 0 ) {
			$this->render_report( $item );
		} elseif ( $quiz > 0 ) {
			$this->render_placements( QuizScreens::require_quiz( $quiz ) );
		} else {
			Page::open( self::PAGE, array( 'class' => 'rooster-lms-answers' ) );
			Card::open( self::PAGE, 'quizzes', array( 'flush' => true ) );
			echo wp_kses( QuizScreens::chooser( AdminModule::ANSWERS_SLUG ), Kses::admin() );
			Card::footer();
			Card::note( __( 'What every learner answered to every question of a quiz: each answer with the learners who gave it, or each learner with their answers. Choose a quiz.', 'rooster-lms' ) );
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
				'class'   => 'rooster-lms-answers',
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
				esc_url( AdminModule::page_url( AdminModule::ANSWERS_SLUG, array( 'item' => $item->id ) ) ),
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
		$scope  = OrgScope::for_user( get_current_user_id() );
		$f      = self::filters( $item, $scope );
		$orgs   = self::orgs( $item, $scope );
		$course = Services::posts()->titles( ObjectType::COURSE, array( $item->course_id ), Switcher::current() );
		if ( ! $f['all_orgs'] && array() === $orgs ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to see this report.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		Page::open(
			self::PAGE,
			array(
				'record'  => QuizScreens::title( $unit ),
				'meta'    => '<span class="rooster-lms-muted">' . esc_html( (string) ( $course[ $item->course_id ]['title'] ?? '' ) ) . '</span>',
				'actions' => QuizScreens::edit_action( $unit ),
				'class'   => 'rooster-lms-answers',
			)
		);
		echo wp_kses( QuizScreens::strip_html( $unit, self::PAGE ), Kses::admin() );
		try {
			$report = Services::answers_report()->read( $item_id, $f['org'], $f['cohort'], $scope, $f['learner'], $f['every'] );
		} catch ( DomainError $e ) {
			Card::open( self::PAGE, 'filters' );
			Card::empty_state( $e->getMessage() );
			Card::close();
			Page::close();
			return;
		}
		$names = QuizScreens::names( array_keys( $report['learners'] ) );
		Card::open( self::PAGE, 'filters' );
		self::filter_form( $item, $f, $orgs, $report, $names );
		Card::footer();
		Card::note( __( 'Each learner\'s best attempt, or every attempt. Results not released to learners yet are included and marked.', 'rooster-lms' ) );
		Card::close();
		$prints  = Ui::button(
			__( 'Print: answers with their learners', 'rooster-lms' ),
			'secondary',
			array(
				'href'   => self::action_url( self::PRINT, $item_id, $f, array( 'mode' => 'answers' ) ),
				'size'   => 'sm',
				'target' => '_blank',
			)
		) . ' ' . Ui::button(
			__( 'Print: learners with their answers', 'rooster-lms' ),
			'secondary',
			array(
				'href'   => self::action_url( self::PRINT, $item_id, $f, array( 'mode' => 'learners' ) ),
				'size'   => 'sm',
				'target' => '_blank',
			)
		);
		$exports = array(
			new ExportLink(
				'xlsx',
				__( 'Export to Excel', 'rooster-lms' ),
				ExportLink::URL,
				self::action_url(
					self::EXPORT,
					$item_id,
					$f,
					array(
						'format' => 'xlsx',
						'sheets' => 1,
					)
				),
				shown: true,
				sheets: true
			),
			new ExportLink( 'csv', __( 'Export to CSV', 'rooster-lms' ), ExportLink::URL, self::action_url( self::EXPORT, $item_id, $f, array( 'format' => 'csv' ) ), shown: true ),
		);
		if ( 'learners' === $f['view'] ) {
			Card::open(
				self::PAGE,
				'learners',
				array(
					'flush'   => true,
					'actions' => $prints,
				)
			);
			DataTable::display( self::learner_table( $report, $names, $exports ) );
		} else {
			Card::open(
				self::PAGE,
				'answers',
				array(
					'flush'   => true,
					'actions' => $prints,
				)
			);
			DataTable::display( self::answer_table( $report, $names, $exports ) );
		}
		Card::close();
		Page::close();
	}

	private static function filters( $item, OrgScope $scope ): array {
		$all  = Services::timing_report()->can_view( $item->id, 0, $scope );
		$org  = Request::int( 'org' );
		$orgs = $all ? array() : self::orgs( $item, $scope );
		if ( ! $all && ( $org <= 0 || ! isset( $orgs[ $org ] ) ) ) {
			$org = (int) ( array_key_first( $orgs ) ?? 0 );
		}
		return array(
			'org'      => $org,
			'cohort'   => $org > 0 ? Request::int( 'cohort' ) : 0,
			'learner'  => Request::int( 'learner' ),
			'every'    => Request::flag( 'every' ),
			'view'     => 'learners' === Request::key( 'view' ) ? 'learners' : 'answers',
			'all_orgs' => $all,
		);
	}

	private static function orgs( $item, OrgScope $scope ): array {
		$ids    = array_map( 'intval', Db::col( 'SELECT DISTINCT org_id FROM %i WHERE unit_id = %d AND status IN (%d, %d) AND item_id = %d AND org_id > 0 LIMIT %d', Db::table( 'attempts' ), $item->unit_id, AttemptStatus::GRADED->value, AttemptStatus::NEEDS_REVIEW->value, $item->id, self::ORG_LIMIT ) );
		$timing = Services::timing_report();
		$out    = array();
		foreach ( Services::org_repo()->get_many( $ids ) as $org ) {
			if ( $timing->can_view( $item->id, $org->id, $scope ) ) {
				$out[ $org->id ] = $org->name;
			}
		}
		asort( $out, SORT_NATURAL | SORT_FLAG_CASE );
		return $out;
	}

	private static function filter_form( $item, array $f, array $orgs, array $report, array $names ): void {
		echo '<form method="get" action="' . esc_url( admin_url( 'edit.php' ) ) . '" class="' . esc_attr( Ui::filters_class( 'rooster-lms-report-scope' ) ) . '">';
		echo wp_kses( AdminPost::hidden_get( AdminModule::ANSWERS_SLUG, array( 'item' => $item->id ) ), Kses::admin() );
		echo wp_kses( Ui::filter_start( __( 'Organisation', 'rooster-lms' ), 'rooster-lms-answers-org' ), Kses::admin() ) . '<select id="rooster-lms-answers-org" name="org">';
		if ( $f['all_orgs'] ) {
			echo '<option value="0">' . esc_html__( 'Every organisation', 'rooster-lms' ) . '</option>';
		}
		foreach ( $orgs as $id => $name ) {
			echo '<option value="' . esc_attr( (string) $id ) . '"' . selected( $f['org'], $id, false ) . '>' . esc_html( $name ) . '</option>';
		}
		echo '</select>' . wp_kses( Ui::filter_end(), Kses::admin() );
		if ( $f['org'] > 0 ) {
			echo wp_kses( Ui::filter_start( __( 'Cohort', 'rooster-lms' ), 'rooster-lms-answers-cohort' ), Kses::admin() ) . '<select id="rooster-lms-answers-cohort" name="cohort"><option value="0">' . esc_html__( 'Every cohort', 'rooster-lms' ) . '</option>';
			foreach ( Services::cohort_repo()->for_org( $f['org'], $item->course_id, true ) as $c ) {
				echo '<option value="' . esc_attr( (string) $c->id ) . '"' . selected( $f['cohort'], $c->id, false ) . '>' . esc_html( $c->name ) . '</option>';
			}
			echo '</select>' . wp_kses( Ui::filter_end(), Kses::admin() );
		}
		echo wp_kses( Ui::filter_start( __( 'Learner', 'rooster-lms' ), 'rooster-lms-answers-learner' ), Kses::admin() ) . '<select id="rooster-lms-answers-learner" name="learner"><option value="0">' . esc_html__( 'Every learner', 'rooster-lms' ) . '</option>';
		$people = $names;
		natcasesort( $people );
		foreach ( $people as $id => $name ) {
			echo '<option value="' . esc_attr( (string) $id ) . '"' . selected( $f['learner'], $id, false ) . '>' . esc_html( $name ) . '</option>';
		}
		echo '</select>' . wp_kses( Ui::filter_end(), Kses::admin() );
		echo wp_kses( Ui::filter_start( __( 'Show', 'rooster-lms' ), 'rooster-lms-answers-view' ), Kses::admin() ) . '<select id="rooster-lms-answers-view" name="view">';
		foreach ( array(
			'answers'  => __( 'Each answer with its learners', 'rooster-lms' ),
			'learners' => __( 'Each learner with their answers', 'rooster-lms' ),
		) as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $f['view'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>' . wp_kses( Ui::filter_end(), Kses::admin() );
		$tip   = __( 'Off: each learner\'s best attempt only.', 'rooster-lms' );
		$every = Ui::kit_toggle(
			'every',
			$f['every'],
			array(
				'id'     => 'rooster-lms-answers-every',
				'label'  => __( 'Every attempt', 'rooster-lms' ),
				'tip'    => $tip,
				'hidden' => false,
			)
		) ?? '<p class="rooster-lms-form-row__check"><label class="rooster-lms-toggle" title="' . esc_attr( $tip ) . '"><input class="rooster-lms-toggle__input" type="checkbox" role="switch" name="every" value="1"' . checked( $f['every'], true, false ) . '><span class="rooster-lms-toggle__label">' . esc_html__( 'Every attempt', 'rooster-lms' ) . '</span></label></p>';
		echo wp_kses( $every, Kses::admin() );
		echo wp_kses( Ui::filter_actions( Ui::button( __( 'Show', 'rooster-lms' ), 'secondary', array( 'type' => 'submit' ) ) ), Kses::admin() ) . '</form>';
		unset( $report );
	}

	public static function answer_table( array $report, array $names, array $exports ): ScreenTable {
		$rows      = array();
		$questions = array( '' => __( 'Every question', 'rooster-lms' ) );
		foreach ( AnswersViews::groups( $report ) as $g ) {
			$q                                    = $g['question'];
			$questions[ (string) $q['position'] ] = Format::number( $q['position'] ) . '. ' . wp_html_excerpt( $q['question'], 80, '…' );
			$who                                  = AnswersViews::who( $g, $names );
			$rows[]                               = ScreenTable::row_of(
				static fn(): string => '<tr><td>' . esc_html( Format::number( $q['position'] ) ) . '</td><td>' . esc_html( wp_html_excerpt( $q['question'], 160, '…' ) ) . '</td><td>' . esc_html( $g['text'] ) . '</td><td>' . ( $g['right'] ? esc_html__( 'Yes', 'rooster-lms' ) : '—' ) . '</td><td>' . esc_html( Format::number( count( $g['learners'] ) ) ) . '</td><td>' . esc_html( implode( ', ', $who ) ) . '</td></tr>',
				array(
					'position' => (int) $q['position'],
					'answer'   => $g['text'],
					'count'    => count( $g['learners'] ),
				),
				$q['question'] . ' ' . $g['text'] . ' ' . implode( ' ', $who ),
				array( 'question' => (string) $q['position'] )
			) + array(
				'data' => AnswersViews::answer_row( $g, $who ),
			);
		}
		return new ScreenTable(
			'admin.quiz-answers',
			array(
				new Column( 'position', '#', true, 'end', false ),
				new Column( 'question', __( 'Question', 'rooster-lms' ) ),
				new Column( 'answer', __( 'Answer', 'rooster-lms' ), true ),
				new Column( 'right', __( 'Right', 'rooster-lms' ) ),
				new Column( 'count', __( 'Learners', 'rooster-lms' ), true, 'end' ),
				new Column( 'names', __( 'Who', 'rooster-lms' ) ),
			),
			$rows,
			array(
				'class'     => 'rooster-lms-quiz-answers',
				'caption'   => __( 'Each answer with its learners', 'rooster-lms' ),
				'empty'     => __( 'No submitted attempts in this scope yet.', 'rooster-lms' ),
				'cap'       => self::CAP,
				'search'    => __( 'Search questions, answers and learners', 'rooster-lms' ),
				'filters'   => array( new Filter( 'question', __( 'Question', 'rooster-lms' ), $questions ) ),
				'exports'   => $exports,
				'paged'     => array() !== $exports,
				'text_size' => true,
			)
		);
	}

	public static function learner_table( array $report, array $names, array $exports ): ScreenTable {
		$questions = array();
		$options   = array( '' => __( 'Every question', 'rooster-lms' ) );
		foreach ( $report['questions'] as $q ) {
			$questions[ $q['id'] ]              = $q;
			$options[ (string) $q['position'] ] = Format::number( $q['position'] ) . '. ' . wp_html_excerpt( $q['question'], 80, '…' );
		}
		$rows = array();
		foreach ( $report['answers'] as $a ) {
			$q       = $questions[ $a['question_id'] ] ?? null;
			$learner = $report['learners'][ $a['user_id'] ] ?? array();
			if ( null === $q ) {
				continue;
			}
			$name   = (string) ( $names[ $a['user_id'] ] ?? '#' . $a['user_id'] );
			$date   = null === $a['submitted_at'] ? '' : Format::datetime( $a['submitted_at'] );
			$state  = $a['verdict_label'] . ( $a['withheld'] ? ' · ' . __( 'not released', 'rooster-lms' ) : '' );
			$points = null === $a['points'] ? '' : number_format_i18n( $a['points'], floor( $a['points'] ) === $a['points'] ? 0 : 2 );
			$rows[] = ScreenTable::row_of(
				static fn(): string => '<tr data-user="' . esc_attr( (string) $a['user_id'] ) . '"><td>' . esc_html( $name ) . '</td><td>' . esc_html( (string) ( $learner['org'] ?? '' ) ) . '</td><td>' . esc_html( (string) ( $learner['cohort'] ?? '' ) ) . '</td><td>' . esc_html( Format::number( $q['position'] ) ) . '</td><td>' . esc_html( wp_html_excerpt( $q['question'], 120, '…' ) ) . '</td><td>' . esc_html( '' !== $a['text'] ? $a['text'] : '—' ) . '</td><td>' . esc_html( $state ) . '</td><td>' . esc_html( $points ) . '</td><td>' . esc_html( Format::number( $a['attempt_no'] ) ) . '</td><td>' . esc_html( $date ) . '</td></tr>',
				array(
					'learner'  => $name . ' ' . str_pad( (string) $q['position'], 5, '0', STR_PAD_LEFT ),
					'position' => (int) $q['position'],
					'verdict'  => $a['verdict']->value,
					'points'   => (float) ( $a['points'] ?? -1 ),
					'date'     => (string) $a['submitted_at'],
				),
				$name . ' ' . $q['question'] . ' ' . $a['text'],
				array(
					'question' => (string) $q['position'],
					'verdict'  => (string) $a['verdict']->value,
				)
			) + array(
				'data' => AnswersViews::learner_row( $a, $q, $learner, $name ),
			);
		}
		$verdicts = array( '' => __( 'Any result', 'rooster-lms' ) );
		foreach ( AnswerVerdict::cases() as $v ) {
			$verdicts[ (string) $v->value ] = $v->label();
		}
		return new ScreenTable(
			'admin.quiz-answers-learners',
			array(
				new Column( 'learner', __( 'Learner', 'rooster-lms' ), true, 'start', false ),
				new Column( 'org', __( 'Organisation', 'rooster-lms' ) ),
				new Column( 'cohort', __( 'Cohort', 'rooster-lms' ) ),
				new Column( 'position', '#', true, 'end' ),
				new Column( 'question', __( 'Question', 'rooster-lms' ) ),
				new Column( 'answer', __( 'Answer', 'rooster-lms' ) ),
				new Column( 'verdict', __( 'Result', 'rooster-lms' ), true ),
				new Column( 'points', __( 'Points', 'rooster-lms' ), true, 'end' ),
				new Column( 'attempt', __( 'Attempt', 'rooster-lms' ), false, 'end', true, false ),
				new Column( 'date', __( 'Submitted', 'rooster-lms' ), true, 'start', true, false ),
			),
			$rows,
			array(
				'class'     => 'rooster-lms-quiz-answers',
				'caption'   => __( 'Each learner with their answers', 'rooster-lms' ),
				'empty'     => __( 'No submitted attempts in this scope yet.', 'rooster-lms' ),
				'cap'       => self::CAP,
				'search'    => __( 'Search learners, questions and answers', 'rooster-lms' ),
				'filters'   => array(
					new Filter( 'question', __( 'Question', 'rooster-lms' ), $options ),
					new Filter( 'verdict', __( 'Result', 'rooster-lms' ), $verdicts ),
				),
				'exports'   => $exports,
				'paged'     => array() !== $exports,
				'text_size' => true,
			)
		);
	}

	public function export(): void {
		$item_id = AdminPost::verify( self::EXPORT, self::CAP );
		$item    = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		if ( null === $item ) {
			wp_die( esc_html__( 'That quiz does not exist.', 'rooster-lms' ), '', array( 'response' => 404 ) );
		}
		$scope = OrgScope::for_user( get_current_user_id() );
		$f     = self::filters( $item, $scope );
		try {
			$report = Services::answers_report()->read( $item_id, $f['org'], $f['cohort'], $scope, $f['learner'], $f['every'] );
		} catch ( DomainError $e ) {
			wp_die( esc_html( $e->getMessage() ), '', array( 'response' => 403 ) );
		}
		$names   = QuizScreens::names( array_keys( $report['learners'] ) );
		$columns = AnswersViews::columns();
		$labels  = AnswersViews::labels();
		$request = Export::request(
			$columns[ $f['view'] ],
			$labels,
			array(
				'nonce' => AdminPost::nonce_action( self::EXPORT ),
				'view'  => $f['view'],
			)
		);
		$rows    = static fn( string $view ): array => self::all_rows( 'learners' === $view ? self::learner_table( $report, $names, array() ) : self::answer_table( $report, $names, array() ) );
		$name    = 'quiz-answers-' . $item_id . '-' . gmdate( 'Y-m-d' );
		if ( 'xlsx' === $request['format'] ) {
			$sheets = array();
			foreach ( $request['views'] as $view ) {
				$sheets[] = array(
					'name'    => $labels[ $view ],
					'columns' => $view === $request['view'] ? $request['columns'] : $columns[ $view ],
					'rows'    => $rows( $view ),
				);
			}
			Export::xlsx( $name, $sheets );
		} else {
			Export::csv( $name, $request['columns'], $rows( $request['view'] ) );
		}
		exit;
	}

	public function print(): void {
		$item_id = AdminPost::verify( self::PRINT, self::CAP );
		$item    = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		$unit    = null === $item ? null : ( Services::unit_repo()->get_many( array( $item->unit_id ) )[ $item->unit_id ] ?? null );
		if ( null === $item || null === $unit ) {
			wp_die( esc_html__( 'That quiz does not exist.', 'rooster-lms' ), '', array( 'response' => 404 ) );
		}
		$scope = OrgScope::for_user( get_current_user_id() );
		$f     = self::filters( $item, $scope );
		try {
			$report = Services::answers_report()->read( $item_id, $f['org'], $f['cohort'], $scope, $f['learner'], $f['every'] );
		} catch ( DomainError $e ) {
			wp_die( esc_html( $e->getMessage() ), '', array( 'response' => 403 ) );
		}
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		self::print_page( $report, QuizScreens::names( array_keys( $report['learners'] ) ), 'learners' === Request::key( 'mode' ), $item_id );
		exit;
	}

	public static function print_page( array $report, array $names, bool $learners, int $item_id ): void {
		$item  = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		$unit  = null === $item ? null : ( Services::unit_repo()->get_many( array( $item->unit_id ) )[ $item->unit_id ] ?? null );
		$title = null === $unit ? '' : (string) get_the_title( $unit->home_post_id );
		PrintPage::out(
			( $learners ? __( 'Learners with their answers', 'rooster-lms' ) : __( 'Answers with their learners', 'rooster-lms' ) ) . ' — ' . $title,
			self::PRINT_CSS,
			self::print_html( $report, $names, $learners, $title )
		);
	}

	public static function print_html( array $report, array $names, bool $learners, string $title ): string {
		$body    = AnswersViews::sections( $report, $names, $learners );
		$heading = $learners ? __( 'Learners with their answers', 'rooster-lms' ) : __( 'Answers with their learners', 'rooster-lms' );
		return '<h1>' . esc_html( $title ) . '</h1><p class="meta">' . esc_html( $heading ) . '</p>' . $body;
	}

	private static function all_rows( ScreenTable $table ): array {
		$page = $table->page( \RoosterLMS\UI\TableQuery::from_args( $table, \RoosterLMS\UI\TableRequest::args( $table ) ) );
		return array_values( array_map( static fn( array $row ): array => $row['data'], $page->rows ) );
	}

	private static function action_url( string $action, int $item, array $f, array $more ): string {
		$args = array_filter(
			array(
				'org'     => $f['org'],
				'cohort'  => $f['cohort'],
				'learner' => $f['learner'],
				'every'   => $f['every'] ? 1 : 0,
				'view'    => $f['view'],
			)
		) + $more;
		return View::url( RowActions::url( $action, $item, $args ) );
	}
}
