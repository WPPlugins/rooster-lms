<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Admin\Tables\ScreenTable;
use RoosterLMS\Assessment\AttemptStatus;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Jobs\RunStatus;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class ReleasePage {

	public const ACTIONS = array(
		'rooster_lms_release_now' => 'release_now',
	);

	public const CAP = QuizScreens::CAP;

	public const PAGE = 'release';

	public function render(): void {
		AdminPost::require_cap( self::CAP );
		$item = Request::int( 'item' );
		if ( $item > 0 ) {
			$this->render_item( $item, Request::int( 'org' ), Request::int( 'cohort' ) );
		} else {
			Page::open( self::PAGE, array( 'class' => 'rooster-lms-release' ) );
			$this->render_list();
			Page::close();
		}
	}

	private function render_list(): void {
		Card::open( self::PAGE, 'quizzes', array( 'flush' => true ) );
		$now   = Clock::now();
		$rows  = Db::rows( 'SELECT item_id, MAX(unit_id) AS unit_id, MAX(course_id) AS course_id, COUNT(*) AS n, MIN(release_at) AS next, SUM(release_at <= %s) AS due FROM %i WHERE status IN (%d, %d) AND release_at IS NOT NULL AND released_at IS NULL GROUP BY item_id ORDER BY item_id', $now, Db::table( 'attempts' ), AttemptStatus::GRADED->value, AttemptStatus::NEEDS_REVIEW->value );
		$actor = Actor::admin( get_current_user_id() );
		$rows  = array_values( array_filter( $rows, static fn( array $r ): bool => Services::releases()->can( (int) $r['item_id'], 0, 0, $actor, true ) ) );
		$lang  = \RoosterLMS\I18n\Names::display_language();
		$quiz  = Services::posts()->titles( ObjectType::UNIT, array_map( static fn( array $r ): int => (int) $r['unit_id'], $rows ), $lang );
		$cours = Services::posts()->titles( ObjectType::COURSE, array_map( static fn( array $r ): int => (int) $r['course_id'], $rows ), $lang );
		$out   = array();
		foreach ( $rows as $r ) {
			$title  = (string) ( $quiz[ (int) $r['unit_id'] ]['title'] ?? '' );
			$course = (string) ( $cours[ (int) $r['course_id'] ]['title'] ?? '' );
			$url    = AdminModule::page_url( self::slug(), array( 'item' => (int) $r['item_id'] ) );
			$out[]  = ScreenTable::row_of(
				sprintf(
					'<tr data-item="%1$d"><td><a href="%2$s">%3$s</a></td><td>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td></tr>',
					(int) $r['item_id'],
					esc_url( $url ),
					esc_html( $title ),
					esc_html( $course ),
					esc_html( number_format_i18n( (int) $r['n'] ) ),
					esc_html( QuizScreens::when( (string) $r['next'] ) ),
					esc_html( number_format_i18n( (int) $r['due'] ) )
				),
				array(
					'quiz'     => $title,
					'withheld' => (int) $r['n'],
					'next'     => (string) $r['next'],
					'due'      => (int) $r['due'],
				),
				$title . ' ' . $course
			);
		}
		DataTable::display(
			new ScreenTable(
				'admin.releases',
				array(
					new Column( 'quiz', __( 'Quiz', 'rooster-lms' ), true, 'start', false ),
					new Column( 'course', __( 'Course', 'rooster-lms' ) ),
					new Column( 'withheld', __( 'Not released', 'rooster-lms' ), true, 'end' ),
					new Column( 'next', __( 'Next release', 'rooster-lms' ), true ),
					new Column( 'due', __( 'Due now', 'rooster-lms' ), true, 'end' ),
				),
				$out,
				array(
					'class'   => 'rooster-lms-releases',
					'caption' => __( 'Results not released yet', 'rooster-lms' ),
					'empty'   => __( 'No results are waiting for a release.', 'rooster-lms' ),
					'cap'     => self::CAP,
					'search'  => __( 'Search quizzes', 'rooster-lms' ),
					'base'    => AdminModule::page_url( self::slug() ),
					'paged'   => true,
				)
			)
		);
		Card::footer();
		Card::note( __( 'Quizzes that show results after the exam window keep them from learners until the class period ends; staff see them as they come in. They are released on their own within five minutes of the end; release them earlier here.', 'rooster-lms' ) );
		Card::close();
	}

	private function render_item( int $item_id, int $org_id, int $cohort_id ): void {
		$item = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		$unit = null === $item ? null : ( Services::unit_repo()->get_many( array( $item->unit_id ) )[ $item->unit_id ] ?? null );
		if ( null === $item || null === $unit || UnitType::QUIZ !== $unit->type ) {
			wp_die( esc_html__( 'That quiz does not exist.', 'rooster-lms' ), '', array( 'response' => 404 ) );
		}
		$actor = Actor::admin( get_current_user_id() );
		if ( ! Services::releases()->can( $item_id, $org_id, $cohort_id, $actor, true ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to see these results.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$lang    = \RoosterLMS\I18n\Names::display_language();
		$titles  = Services::posts()->titles( ObjectType::UNIT, array( $unit->id ), $lang );
		$course  = Services::posts()->titles( ObjectType::COURSE, array( $item->course_id ), $lang );
		$actions = '';
		foreach ( array(
			array( __( 'All quizzes', 'rooster-lms' ), AdminModule::page_url( self::slug() ) ),
			array( __( 'Timing report', 'rooster-lms' ), AdminModule::page_url( AdminModule::TIMING_SLUG, array( 'item' => $item_id ) ) ),
			array( __( 'Attempts', 'rooster-lms' ), AdminModule::page_url( AdminModule::ATTEMPTS_SLUG, array( 'quiz' => $unit->id ) ) ),
		) as $action ) {
			$actions .= Ui::button(
				$action[0],
				'outline',
				array(
					'href' => $action[1],
					'size' => 'sm',
				)
			);
		}
		Page::open(
			self::PAGE,
			array(
				'record'  => (string) ( $titles[ $unit->id ]['title'] ?? '' ),
				'meta'    => '<span class="rooster-lms-muted">' . esc_html( (string) ( $course[ $item->course_id ]['title'] ?? '' ) ) . '</span>',
				'actions' => $actions,
				'class'   => 'rooster-lms-release',
			)
		);
		$run = $this->requested_run( $item_id );
		if ( null !== $run ) {
			Card::open( self::PAGE, 'run' );
			echo wp_kses( RunView::html( $run, self::slug(), array( 'item' => $item_id ) ), Kses::admin() );
			Card::close();
		}
		$this->render_scopes( $item->unit_id, $item_id, $org_id, $cohort_id );
		$this->render_preview( $item_id, $org_id, $cohort_id, $actor );
		Page::close();
	}

	private function render_scopes( int $unit_id, int $item_id, int $org_id, int $cohort_id ): void {
		$rows = Db::rows( 'SELECT org_id, cohort_id, COUNT(*) AS n, MIN(release_at) AS next FROM %i WHERE unit_id = %d AND status IN (%d, %d) AND item_id = %d AND release_at IS NOT NULL AND released_at IS NULL GROUP BY org_id, cohort_id ORDER BY org_id, cohort_id', Db::table( 'attempts' ), $unit_id, AttemptStatus::GRADED->value, AttemptStatus::NEEDS_REVIEW->value, $item_id );
		if ( array() === $rows ) {
			Card::open( self::PAGE, 'scopes' );
			Card::empty_state( __( 'No results of this quiz are waiting for a release.', 'rooster-lms' ) );
			Card::close();
			return;
		}
		$orgs    = Services::org_repo()->names( array_values( array_filter( array_map( static fn( array $r ): int => (int) $r['org_id'], $rows ) ) ), \RoosterLMS\I18n\Names::display_language() );
		$cohorts = array();
		foreach ( Services::cohort_repo()->get_many( array_values( array_filter( array_map( static fn( array $r ): int => (int) $r['cohort_id'], $rows ) ) ) ) as $c ) {
			$cohorts[ $c->id ] = $c->name;
		}
		$out   = array();
		$all   = AdminModule::page_url( self::slug(), array( 'item' => $item_id ) );
		$total = 0;
		foreach ( $rows as $r ) {
			$o      = (int) $r['org_id'];
			$c      = (int) $r['cohort_id'];
			$total += (int) $r['n'];
			$name   = 0 === $o ? __( 'No organisation', 'rooster-lms' ) : ( $orgs[ $o ] ?? '#' . $o );
			$cname  = 0 === $c ? '—' : ( $cohorts[ $c ] ?? '#' . $c );
			$url    = AdminModule::page_url(
				self::slug(),
				array_filter(
					array(
						'item'   => $item_id,
						'org'    => $o,
						'cohort' => $c,
					)
				)
			);
			$chosen = $o === $org_id && $c === $cohort_id;
			$out[]  = ScreenTable::row_of(
				sprintf(
					'<tr data-org="%1$d" data-cohort="%2$d"%3$s><td>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td><a href="%8$s">%9$s</a></td></tr>',
					$o,
					$c,
					$chosen ? ' aria-current="true"' : '',
					esc_html( $name ),
					esc_html( $cname ),
					esc_html( number_format_i18n( (int) $r['n'] ) ),
					esc_html( QuizScreens::when( (string) $r['next'] ) ),
					esc_url( $url ),
					esc_html__( 'Preview', 'rooster-lms' )
				),
				array(
					'org'      => $name,
					'withheld' => (int) $r['n'],
					'next'     => (string) $r['next'],
				),
				$name . ' ' . $cname
			);
		}
		$every = '';
		if ( 0 !== $org_id || 0 !== $cohort_id ) {
			$every = Ui::button(
				sprintf(
					/* translators: %s: number of attempts. */
					_n( 'Every organisation (%s attempt)', 'Every organisation (%s attempts)', $total, 'rooster-lms' ),
					number_format_i18n( $total )
				),
				'outline',
				array(
					'href' => $all,
					'size' => 'sm',
				)
			);
		}
		Card::open(
			self::PAGE,
			'scopes',
			array(
				'actions' => $every,
				'flush'   => true,
			)
		);
		DataTable::display(
			new ScreenTable(
				'admin.release-scopes',
				array(
					new Column( 'org', __( 'Organisation', 'rooster-lms' ), true, 'start', false ),
					new Column( 'cohort', __( 'Cohort', 'rooster-lms' ) ),
					new Column( 'withheld', __( 'Not released', 'rooster-lms' ), true, 'end' ),
					new Column( 'next', __( 'Next release', 'rooster-lms' ), true ),
					new Column( 'actions', __( 'Actions', 'rooster-lms' ), false, 'start', false, true, false, true ),
				),
				$out,
				array(
					'class'   => 'rooster-lms-release-scopes',
					'caption' => __( 'Where results are waiting', 'rooster-lms' ),
					'cap'     => self::CAP,
					'search'  => __( 'Search organisations', 'rooster-lms' ),
					'base'    => AdminModule::page_url(
						self::slug(),
						array_filter(
							array(
								'item'   => $item_id,
								'org'    => $org_id,
								'cohort' => $cohort_id,
							)
						)
					),
					'paged'   => true,
				)
			)
		);
		Card::close();
	}

	private function render_preview( int $item_id, int $org_id, int $cohort_id, Actor $actor ): void {
		$scope = $this->scope_label( $org_id, $cohort_id );
		/* translators: %s: the scope, e.g. "Every organisation" or an organisation's name. */
		Card::open( self::PAGE, 'preview', array( 'title' => sprintf( __( 'Preview: %s', 'rooster-lms' ), $scope ) ) );
		$totals = Services::releases()->totals( $item_id, $org_id, $cohort_id );
		$sealed = Services::releases()->sealed( $item_id, $org_id, $cohort_id );
		$facts  = array(
			'withheld' => array( __( 'Not released', 'rooster-lms' ), number_format_i18n( $totals['withheld'] ) ),
			'passed'   => array( __( 'Passed', 'rooster-lms' ), number_format_i18n( $totals['passed'] ) ),
			'failed'   => array( __( 'Failed', 'rooster-lms' ), number_format_i18n( $totals['failed'] ) ),
			'essays'   => array( __( 'Essays waiting for a grade', 'rooster-lms' ), number_format_i18n( $totals['essays_pending'] ) ),
			'next'     => array( __( 'Next release', 'rooster-lms' ), QuizScreens::when( $sealed['next_release_at'] ) ),
		);
		echo '<dl class="rooster-lms-release-totals">';
		foreach ( $facts as $key => $fact ) {
			printf( '<div data-total="%1$s"><dt>%2$s</dt><dd>%3$s</dd></div>', esc_attr( $key ), esc_html( $fact[0] ), esc_html( $fact[1] ) );
		}
		echo '</dl>';
		if ( $totals['withheld'] > 0 ) {
			self::histogram( $totals['histogram'] );
		}
		Card::footer();
		Card::note( __( 'From the stored results: staff see them now; learners see nothing until the release. Nothing is changed by this preview.', 'rooster-lms' ) );
		if ( $totals['essays_pending'] > 0 ) {
			Card::note( __( 'Attempts with an essay still waiting for a grade are released as such: their learners see the result when the grader decides.', 'rooster-lms' ) );
		}
		Card::close();
		if ( $totals['withheld'] <= 0 || ! Services::releases()->can( $item_id, $org_id, $cohort_id, $actor, false ) ) {
			return;
		}
		$fields = array(
			'org'    => $org_id,
			'cohort' => $cohort_id,
		);
		echo wp_kses( AdminPost::form( 'rooster_lms_release_now', $item_id, $fields, 'rooster-lms-release-form' ), Kses::admin() );
		Card::open( self::PAGE, 'release_now' );
		Card::desc(
			sprintf(
				/* translators: 1: number of attempts, 2: the scope. */
				_n( 'Publish the result of %1$s attempt (%2$s) now, before the end of the class period. Learners see it at once; this cannot be undone.', 'Publish the results of %1$s attempts (%2$s) now, before the end of the class period. Learners see them at once; this cannot be undone.', $totals['withheld'], 'rooster-lms' ),
				number_format_i18n( $totals['withheld'] ),
				$scope
			)
		);
		Card::footer();
		echo wp_kses(
			Ui::button(
				__( 'Release now', 'rooster-lms' ),
				'primary',
				array(
					'type'                     => 'submit',
					'data-rooster-lms-confirm' => __( 'Release these results now? Learners see them at once.', 'rooster-lms' ),
				)
			),
			Kses::admin()
		);
		Card::close();
		echo '</form>';
	}

	private static function histogram( array $bins ): void {
		$max  = max( 1, max( $bins ) );
		$body = '';
		foreach ( $bins as $i => $count ) {
			$label = 9 === $i ? '90–100 %' : sprintf( '%d–%d %%', $i * 10, $i * 10 + 9 );
			$body .= sprintf(
				'<tr data-bin="%1$d"><td>%2$s</td><td>%3$s</td><td><meter class="rooster-lms-meter" min="0" max="%4$d" value="%5$d" aria-hidden="true"></meter></td></tr>',
				(int) $i,
				esc_html( $label ),
				esc_html( number_format_i18n( $count ) ),
				(int) $max,
				(int) $count
			);
		}
		echo '<h3>' . esc_html__( 'Scores', 'rooster-lms' ) . '</h3>';
		$heads = array(
			__( 'Score', 'rooster-lms' ),
			new Column( 'count', __( 'Attempts', 'rooster-lms' ), false, 'end' ),
			new Column( 'bar', __( 'Share', 'rooster-lms' ), false, 'start', true, true, false, true ),
		);
		DataTable::display_bare( $heads, $body, 'rooster-lms-histogram' );
	}

	private function scope_label( int $org_id, int $cohort_id ): string {
		if ( $org_id <= 0 ) {
			return __( 'every organisation', 'rooster-lms' );
		}
		$name = Services::org_repo()->names( array( $org_id ), \RoosterLMS\I18n\Names::display_language() )[ $org_id ] ?? '#' . $org_id;
		if ( $cohort_id > 0 ) {
			$c = Services::cohort_repo()->get( $cohort_id );
			/* translators: 1: organisation name, 2: cohort name. */
			return sprintf( __( '%1$s, cohort %2$s', 'rooster-lms' ), $name, null === $c ? '#' . $cohort_id : $c->name );
		}
		return $name;
	}

	private function requested_run( int $item_id ): ?Run {
		$id  = Request::int( 'run' );
		$run = $id > 0 ? Services::runs()->get( $id ) : null;
		return null !== $run && 'release:' . $item_id === $run->kind ? $run : null;
	}

	public function release_now(): void {
		$item_id = AdminPost::verify( 'rooster_lms_release_now', self::CAP );
		$org_id  = Request::posted_int( 'org' );
		$cohort  = Request::posted_int( 'cohort' );
		$back    = array_filter(
			array(
				'item'   => $item_id,
				'org'    => $org_id,
				'cohort' => $cohort,
			)
		);
		if ( Services::releases()->sealed( $item_id, $org_id, $cohort )['count'] <= 0 ) {
			AdminPost::redirect( AdminModule::page_url( self::slug(), $back ), 'release_nothing' );
			return;
		}
		$run    = null;
		$result = AdminPost::attempt(
			static function () use ( $item_id, $org_id, $cohort, &$run ): array|string {
				$run = Services::releases()->release_now( $item_id, $org_id, $cohort, AdminPost::actor() );
				return RunStatus::DONE === $run->status ? array( 'release_done', array( (int) ( $run->totals['released'] ?? 0 ) ) ) : 'release_queued';
			}
		);
		if ( $run instanceof Run ) {
			$back['run'] = $run->id;
		}
		AdminPost::redirect( AdminModule::page_url( self::slug(), $back ), $result[0], $result[1] );
	}

	private static function slug(): string {
		return AdminModule::RELEASE_SLUG;
	}
}
