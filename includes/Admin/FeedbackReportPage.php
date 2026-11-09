<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Admin\Tables\ScreenTable;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Feedback\FeedbackForm;
use RoosterLMS\Feedback\FeedbackQuery;
use RoosterLMS\Feedback\FeedbackReport;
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

final class FeedbackReportPage {

	public const CAP = AdminModule::REPORT_CAP;

	public const COMMENTS = 50;

	public const PAGE = 'feedback_report';

	public function render(): void {
		AdminPost::require_cap( self::CAP );
		Page::open(
			self::PAGE,
			array(
				'actions' => current_user_can( AdminModule::SETTINGS_CAP ) // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability.
					? Ui::button(
						__( 'Feedback forms', 'rooster-lms' ),
						'outline',
						array(
							'href' => AdminModule::page_url( AdminModule::FEEDBACK_FORMS_SLUG ),
							'size' => 'sm',
						)
					)
					: '',
				'class'   => 'rooster-lms-feedback-report',
			)
		);
		$q = self::query();
		Card::open( self::PAGE, 'filters' );
		$this->filters_form( $q );
		Card::footer();
		Card::note(
			sprintf(
				/* translators: %s: the smallest group size. */
				__( 'Confidential forms show combined results only for groups of at least %s people, and comments without names.', 'rooster-lms' ),
				number_format_i18n( FeedbackReport::min_group() )
			)
		);
		Card::close();
		$scope = OrgScope::for_user( get_current_user_id() );
		try {
			$report = Services::feedback_report();
			$this->aggregates( $report->aggregates( $q, $scope ), $q );
			$this->calibration( $report->calibration( $q, $scope ) );
			$this->comments( $report->comments( $q, $scope, Request::int( 'after_comment' ), self::COMMENTS ), $q );
		} catch ( DomainError $e ) {
			echo wp_kses( Notices::message_html( 'error', $e->error->message() ), Kses::admin() );
		}
		Page::close();
	}

	public static function query(): FeedbackQuery {
		$section = Request::text( 'section', 12 );
		$day     = static function ( string $key ): ?string {
			$value = Request::text( $key, 10 );
			return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ? $value : null;
		};
		$to      = $day( 'to' );
		return new FeedbackQuery(
			Request::int( 'org' ),
			Request::int( 'course' ),
			'' === $section || ! is_numeric( $section ) ? -1 : max( -1, (int) $section ),
			Request::int( 'form' ),
			Request::int( 'cohort' ),
			$day( 'from' ),
			null === $to ? null : $to . ' 23:59:59',
			Request::int( 'category' )
		);
	}

	private function filters_form( FeedbackQuery $q ): void {
		$lang = Switcher::current();
		echo '<form method="get" action="' . esc_url( admin_url( 'edit.php' ) ) . '" class="' . esc_attr( Ui::filters_class( 'rooster-lms-report-scope' ) ) . '">';
		echo wp_kses( AdminPost::hidden_get( AdminModule::FEEDBACK_REPORT_SLUG ), Kses::admin() );
		echo wp_kses( Ui::filter_start( __( 'Organisation', 'rooster-lms' ), 'rooster-lms-feedback-org' ), Kses::admin() ) . '<select id="rooster-lms-feedback-org" name="org"><option value="0">' . esc_html__( 'Every organisation', 'rooster-lms' ) . '</option>';
		foreach ( Services::org_repo()->names_page( 0, 500, \RoosterLMS\I18n\Names::display_language() ) as $id => $name ) {
			echo '<option value="' . esc_attr( (string) $id ) . '"' . selected( $q->org_id, $id, false ) . '>' . esc_html( $name ) . '</option>';
		}
		echo '</select>' . wp_kses( Ui::filter_end(), Kses::admin() );
		$courses = array_slice( Services::course_repo()->reportable_ids(), 0, 500 );
		$titles  = Services::posts()->titles( ObjectType::COURSE, $courses, $lang );
		echo wp_kses( Ui::filter_start( __( 'Course', 'rooster-lms' ), 'rooster-lms-feedback-course' ), Kses::admin() ) . '<select id="rooster-lms-feedback-course" name="course"><option value="0">' . esc_html__( 'Every course', 'rooster-lms' ) . '</option>';
		foreach ( $courses as $id ) {
			echo '<option value="' . esc_attr( (string) $id ) . '"' . selected( $q->course_id, $id, false ) . '>' . esc_html( (string) ( $titles[ $id ]['title'] ?? '#' . $id ) ) . '</option>';
		}
		echo '</select>' . wp_kses( Ui::filter_end(), Kses::admin() );
		if ( $q->course_id > 0 ) {
			echo wp_kses( Ui::filter_start( __( 'Chapter', 'rooster-lms' ), 'rooster-lms-feedback-section' ), Kses::admin() ) . '<select id="rooster-lms-feedback-section" name="section"><option value="-1">' . esc_html__( 'Every chapter and the course end', 'rooster-lms' ) . '</option><option value="0"' . selected( $q->section_id, 0, false ) . '>' . esc_html__( 'End of the course', 'rooster-lms' ) . '</option>';
			foreach ( Services::curriculum_repo()->outline( $q->course_id )->sections as $section ) {
				echo '<option value="' . esc_attr( (string) $section->id ) . '"' . selected( $q->section_id, $section->id, false ) . '>' . esc_html( $section->title ) . '</option>';
			}
			echo '</select>' . wp_kses( Ui::filter_end(), Kses::admin() );
		}
		$forms = Services::feedback_repo()->all( true );
		$points = self::point_categories( $forms );
		if ( array() !== $points ) {
			echo wp_kses( Ui::filter_start( __( 'Module or programme', 'rooster-lms' ), 'rooster-lms-feedback-category' ), Kses::admin() ) . '<select id="rooster-lms-feedback-category" name="category"><option value="0">' . esc_html__( 'Every point', 'rooster-lms' ) . '</option>';
			foreach ( $points as $id => $name ) {
				echo '<option value="' . esc_attr( (string) $id ) . '"' . selected( $q->category_id, $id, false ) . '>' . esc_html( $name ) . '</option>';
			}
			echo '</select>' . wp_kses( Ui::filter_end(), Kses::admin() );
		}
		$units = Services::posts()->titles( ObjectType::UNIT, array_map( static fn( FeedbackForm $f ): int => $f->unit_id, $forms ), \RoosterLMS\I18n\Names::display_language() );
		echo wp_kses( Ui::filter_start( __( 'Form', 'rooster-lms' ), 'rooster-lms-feedback-form' ), Kses::admin() ) . '<select id="rooster-lms-feedback-form" name="form"><option value="0">' . esc_html__( 'Every form', 'rooster-lms' ) . '</option>';
		foreach ( $forms as $f ) {
			echo '<option value="' . esc_attr( (string) $f->id ) . '"' . selected( $q->form_id, $f->id, false ) . '>' . esc_html( (string) ( $units[ $f->unit_id ]['title'] ?? '#' . $f->id ) ) . '</option>';
		}
		echo '</select>' . wp_kses( Ui::filter_end(), Kses::admin() );
		if ( $q->org_id > 0 ) {
			echo wp_kses( Ui::filter_start( __( 'Cohort', 'rooster-lms' ), 'rooster-lms-feedback-cohort' ), Kses::admin() ) . '<select id="rooster-lms-feedback-cohort" name="cohort"><option value="0">' . esc_html__( 'Every cohort', 'rooster-lms' ) . '</option>';
			foreach ( Services::cohort_repo()->for_org( $q->org_id, $q->course_id, true ) as $c ) {
				echo '<option value="' . esc_attr( (string) $c->id ) . '"' . selected( $q->cohort_id, $c->id, false ) . '>' . esc_html( $c->name ) . '</option>';
			}
			echo '</select>' . wp_kses( Ui::filter_end(), Kses::admin() );
		}
		$date = static fn( string $id, string $name, string $value ): string => '<input type="date"' . ( Ui::kit_markup() ? ' class="rooster-admin-input"' : '' ) . ' id="' . $id . '" name="' . $name . '" value="' . esc_attr( $value ) . '" />';
		echo wp_kses(
			Ui::filter_start( __( 'From', 'rooster-lms' ), 'rooster-lms-feedback-from' ) . $date( 'rooster-lms-feedback-from', 'from', (string) $q->from ) . Ui::filter_end()
			. Ui::filter_start( __( 'To', 'rooster-lms' ), 'rooster-lms-feedback-to' ) . $date( 'rooster-lms-feedback-to', 'to', null === $q->to ? '' : substr( $q->to, 0, 10 ) ) . Ui::filter_end()
			. Ui::filter_actions( Ui::button( __( 'Show', 'rooster-lms' ), 'secondary', array( 'type' => 'submit' ) ) ),
			Kses::admin()
		) . '</form>';
	}

	private function aggregates( array $cells, FeedbackQuery $q ): void {
		$names = self::names( $cells );
		$rows  = array();
		foreach ( $cells as $cell ) {
			$point = self::point( $cell, $names );
			$dist  = array();
			foreach ( $cell['distribution'] as $entry ) {
				$label  = (string) ( $cell['labels'][ $entry['value'] ] ?? $entry['value'] );
				$dist[] = $label . ': ' . number_format_i18n( (int) $entry['count'] );
			}
			if ( array() !== ( $cell['ranks'] ?? array() ) ) {
				$dist = array();
				foreach ( $cell['ranks'] as $uuid => $mean ) {
					/* translators: 1: an item of a ranking, 2: its mean place (1.5). */
					$dist[] = sprintf( __( '%1$s: place %2$s', 'rooster-lms' ), (string) ( $cell['labels'][ $uuid ] ?? $uuid ), number_format_i18n( (float) $mean, 2 ) );
				}
			}
			if ( is_array( $cell['nps'] ?? null ) ) {
				/* translators: 1: the recommend score (−100…+100), 2: promoters, 3: passives, 4: detractors. */
				array_unshift( $dist, sprintf( __( 'NPS %1$s (promoters %2$s, passives %3$s, detractors %4$s)', 'rooster-lms' ), sprintf( '%+d', (int) $cell['nps']['score'] ), number_format_i18n( (int) $cell['nps']['promoters'] ), number_format_i18n( (int) $cell['nps']['passives'] ), number_format_i18n( (int) $cell['nps']['detractors'] ) ) );
			}
			$scale  = is_array( $cell['scale'] ) ? sprintf( '%d–%d', (int) $cell['scale']['min'], (int) $cell['scale']['max'] ) : '';
			$rows[] = ScreenTable::row_of(
				sprintf(
					'<tr data-question="%1$d" data-section="%2$d"%3$s><td>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td><td>%9$s</td></tr>',
					(int) $cell['question_id'],
					(int) $cell['section_id'],
					$cell['suppressed'] ? ' data-suppressed="1"' : '',
					esc_html( $point ),
					esc_html( wp_html_excerpt( (string) $cell['question'], 120, '…' ) ),
					esc_html( $cell['suppressed'] ? __( 'Too few answers to show', 'rooster-lms' ) : number_format_i18n( (int) $cell['n'] ) ),
					esc_html( null === $cell['mean'] ? '—' : number_format_i18n( (float) $cell['mean'], 2 ) . ( '' !== $scale ? ' (' . $scale . ')' : '' ) ),
					esc_html( array() === $dist ? '—' : implode( ' · ', $dist ) ),
					esc_html( 'attributed' === $cell['privacy'] ? __( 'Attributed', 'rooster-lms' ) : __( 'Confidential', 'rooster-lms' ) )
				),
				array(
					'point'    => $point,
					'question' => (string) $cell['question'],
					'n'        => null === $cell['n'] ? -1 : (int) $cell['n'],
					'mean'     => null === $cell['mean'] ? -1.0 : (float) $cell['mean'],
				),
				$point . ' ' . (string) $cell['question'],
				array( 'type' => (string) $cell['type'] )
			);
		}
		Card::open( self::PAGE, 'answers', array( 'flush' => true ) );
		DataTable::display(
			new ScreenTable(
				'admin.feedback-answers',
				array(
					new Column( 'point', __( 'Chapter', 'rooster-lms' ), true, 'start', false ),
					new Column( 'question', __( 'Question', 'rooster-lms' ), true, 'start', false ),
					new Column( 'n', __( 'Answers', 'rooster-lms' ), true, 'end' ),
					new Column( 'mean', __( 'Mean', 'rooster-lms' ), true, 'end' ),
					new Column( 'distribution', __( 'Distribution', 'rooster-lms' ) ),
					new Column( 'privacy', __( 'Privacy', 'rooster-lms' ) ),
				),
				$rows,
				array(
					'class'   => 'rooster-lms-feedback-answers',
					'caption' => __( 'Answers', 'rooster-lms' ),
					'empty'   => __( 'No feedback answers match these filters yet.', 'rooster-lms' ),
					'cap'     => self::CAP,
					'search'  => __( 'Search questions', 'rooster-lms' ),
					'filters' => array(
						new Filter(
							'type',
							__( 'Question type', 'rooster-lms' ),
							array(
								''         => __( 'Any type', 'rooster-lms' ),
								'rating'   => __( 'Rating', 'rooster-lms' ),
								'single'   => __( 'Single choice', 'rooster-lms' ),
								'multiple' => __( 'Multiple choice', 'rooster-lms' ),
							)
						),
					),
					'exports' => self::exports( $q ),
				)
			)
		);
		Card::close();
	}

	private function calibration( array $rows ): void {
		if ( array() === $rows ) {
			return;
		}
		$names = self::names( $rows );
		$out   = array();
		foreach ( $rows as $r ) {
			$point = self::point( $r, $names );
			$out[] = ScreenTable::row_of(
				sprintf(
					'<tr data-section="%1$d"%2$s><td>%3$s</td><td>%4$s</td><td>%5$s</td><td>%6$s</td></tr>',
					(int) $r['section_id'],
					$r['suppressed'] ? ' data-suppressed="1"' : '',
					esc_html( $point ),
					esc_html( $r['suppressed'] ? __( 'Too few learners to show', 'rooster-lms' ) : number_format_i18n( (int) $r['n'] ) ),
					esc_html( null === $r['self_pct'] ? '—' : QuizScreens::score( (float) $r['self_pct'] ) ),
					esc_html( null === $r['score_pct'] ? '—' : QuizScreens::score( (float) $r['score_pct'] ) )
				),
				array(
					'point' => $point,
					'self'  => null === $r['self_pct'] ? -1.0 : (float) $r['self_pct'],
					'score' => null === $r['score_pct'] ? -1.0 : (float) $r['score_pct'],
				),
				$point
			);
		}
		Card::open( self::PAGE, 'calibration', array( 'flush' => true ) );
		DataTable::display(
			new ScreenTable(
				'admin.feedback-calibration',
				array(
					new Column( 'point', __( 'Chapter', 'rooster-lms' ), true, 'start', false ),
					new Column( 'n', __( 'Learners', 'rooster-lms' ), false, 'end' ),
					new Column( 'self', __( 'They think they did', 'rooster-lms' ), true, 'end' ),
					new Column( 'score', __( 'Quiz score', 'rooster-lms' ), true, 'end' ),
				),
				$out,
				array(
					'class'   => 'rooster-lms-feedback-calibration',
					'caption' => __( 'Calibration', 'rooster-lms' ),
					'cap'     => self::CAP,
				)
			)
		);
		Card::footer();
		Card::note( __( 'Per chapter: the mean of the self-assessment ratings (on a 0–100 scale) beside the mean best released score of the same learners in the chapter\'s graded quizzes.', 'rooster-lms' ) );
		Card::close();
	}

	private function comments( array $page, FeedbackQuery $q ): void {
		$items = $page['items'];
		$names = self::names( $items );
		$texts = self::question_texts( array_map( static fn( array $i ): int => (int) $i['form_id'], $items ) );
		$users = QuizScreens::names( array_map( static fn( array $i ): int => (int) ( $i['user_id'] ?? 0 ), $items ) );
		$rows  = array();
		foreach ( $items as $i ) {
			$point  = self::point( $i, $names );
			$who    = isset( $i['user_id'] ) ? ( $users[ (int) $i['user_id'] ] ?? '' ) . ', ' . QuizScreens::when( (string) ( $i['submitted_at'] ?? '' ) ) : __( 'Confidential', 'rooster-lms' );
			$rows[] = ScreenTable::row_of(
				sprintf(
					'<tr data-question="%1$d"><td>%2$s</td><td>%3$s</td><td>%4$s</td><td>%5$s</td></tr>',
					(int) $i['question_id'],
					esc_html( $point ),
					esc_html( wp_html_excerpt( (string) ( $texts[ (int) $i['question_id'] ] ?? '' ), 80, '…' ) ),
					nl2br( esc_html( (string) $i['text'] ) ),
					esc_html( $who )
				),
				array( 'point' => $point ),
				$point . ' ' . (string) $i['text']
			);
		}
		$more = '';
		if ( null !== $page['next'] ) {
			$args = array_filter(
				array(
					'org'           => $q->org_id,
					'course'        => $q->course_id,
					'form'          => $q->form_id,
					'cohort'        => $q->cohort_id,
					'category'      => $q->category_id,
					'after_comment' => (int) $page['next'],
				)
			);
			if ( $q->section_id >= 0 ) {
				$args['section'] = $q->section_id;
			}
			$more = Ui::button(
				__( 'More comments', 'rooster-lms' ),
				'outline',
				array(
					'href' => AdminModule::page_url( AdminModule::FEEDBACK_REPORT_SLUG, $args ),
					'size' => 'sm',
				)
			);
		}
		Card::open(
			self::PAGE,
			'comments',
			array(
				'actions' => $more,
				'flush'   => true,
			)
		);
		DataTable::display(
			new ScreenTable(
				'admin.feedback-comments',
				array(
					new Column( 'point', __( 'Chapter', 'rooster-lms' ), true, 'start', false ),
					new Column( 'question', __( 'Question', 'rooster-lms' ) ),
					new Column( 'text', __( 'Comment', 'rooster-lms' ), false, 'start', false ),
					new Column( 'who', __( 'From', 'rooster-lms' ) ),
				),
				$rows,
				array(
					'class'   => 'rooster-lms-feedback-comments',
					'caption' => __( 'Comments', 'rooster-lms' ),
					'empty'   => __( 'No comments match these filters, or the groups are too small to show them.', 'rooster-lms' ),
					'cap'     => self::CAP,
				)
			)
		);
		Card::close();
	}

	private static function point_categories( array $forms ): array {
		$ids = array();
		foreach ( $forms as $f ) {
			if ( $f->category_id <= 0 ) {
				continue;
			}
			if ( $f->covers( \RoosterLMS\Feedback\FeedbackScope::CATEGORY_END ) ) {
				$ids[] = $f->category_id;
			}
			if ( $f->covers( \RoosterLMS\Feedback\FeedbackScope::MODULE_END ) ) {
				foreach ( Services::category_repo()->subtree_ids( $f->category_id, 1 ) as $id ) {
					if ( $id !== $f->category_id ) {
						$ids[] = $id;
					}
				}
			}
		}
		return self::category_names( $ids );
	}

	private static function category_names( array $ids ): array {
		$out = array();
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( array() === $ids ) {
			return $out;
		}
		foreach ( Services::category_resolver()->nodes( $ids, Switcher::current() ) as $id => $node ) {
			$out[ (int) $id ] = (string) $node->name;
		}
		return $out;
	}

	private static function names( array $rows ): array {
		$courses = array_values( array_filter( array_unique( array_map( static fn( array $r ): int => (int) $r['course_id'], $rows ) ) ) );
		$out     = array(
			'courses'    => array(),
			'sections'   => array(),
			'categories' => self::category_names( array_map( static fn( array $r ): int => (int) ( $r['category_id'] ?? 0 ), $rows ) ),
		);
		if ( array() === $courses ) {
			return $out;
		}
		foreach ( Services::posts()->titles( ObjectType::COURSE, $courses, Switcher::current() ) as $id => $t ) {
			$out['courses'][ (int) $id ] = (string) $t['title'];
		}
		foreach ( Services::curriculum_repo()->sections_of_courses( $courses ) as $list ) {
			foreach ( $list as $section ) {
				$out['sections'][ $section->id ] = $section->title;
			}
		}
		return $out;
	}

	private static function point( array $r, array $names ): string {
		$category = (int) ( $r['category_id'] ?? 0 );
		if ( $category > 0 ) {
			return ( $names['categories'][ $category ] ?? '#' . $category ) . ' — ' . __( 'all its courses completed', 'rooster-lms' );
		}
		$course  = $names['courses'][ (int) $r['course_id'] ] ?? '#' . (int) $r['course_id'];
		$section = 0 === (int) $r['section_id'] ? __( 'end of the course', 'rooster-lms' ) : ( $names['sections'][ (int) $r['section_id'] ] ?? '#' . (int) $r['section_id'] );
		return $course . ' — ' . $section;
	}

	private static function question_texts( array $form_ids ): array {
		$out = array();
		foreach ( array_unique( array_filter( $form_ids ) ) as $form_id ) {
			$form = Services::feedback_repo()->form( (int) $form_id );
			if ( null === $form ) {
				continue;
			}
			$pinned = array();
			foreach ( Services::quiz_repo()->questions( $form->unit_id, false ) as $q ) {
				if ( $q['version_id'] > 0 ) {
					$pinned[ $q['id'] ] = $q['version_id'];
				}
			}
			foreach ( array() === $pinned ? array() : Services::quiz_repo()->displays( $form->unit_id, $pinned, '' ) as $qid => $display ) {
				$out[ (int) $qid ] = trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( (string) $display->text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
			}
		}
		return $out;
	}

	private static function exports( FeedbackQuery $q ): array {
		$args = array(
			'org'        => $q->org_id,
			'course_id'  => $q->course_id,
			'section_id' => $q->section_id,
			'form_id'    => $q->form_id,
			'cohort'     => $q->cohort_id,
		);
		if ( $q->category_id > 0 ) {
			$args['category_id'] = $q->category_id;
		}
		if ( null !== $q->from ) {
			$args['from'] = substr( $q->from, 0, 10 );
		}
		if ( null !== $q->to ) {
			$args['to'] = substr( $q->to, 0, 10 );
		}
		$path = add_query_arg( $args, 'reports/feedback/exports' );
		return array(
			new ExportLink( 'xlsx', __( 'Export to Excel', 'rooster-lms' ), ExportLink::REST_TOKEN, $path ),
			new ExportLink( 'csv', __( 'Export to CSV', 'rooster-lms' ), ExportLink::REST_TOKEN, $path ),
		);
	}
}
