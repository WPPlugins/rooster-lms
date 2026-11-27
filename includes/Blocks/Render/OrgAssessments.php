<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Assessment\PolicyLevel;
use RoosterLMS\Assessment\PolicyValues;
use RoosterLMS\Blocks\OrgContext;
use RoosterLMS\Blocks\OrgView;
use RoosterLMS\Blocks\PortalData;
use RoosterLMS\Blocks\PortalViews;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Blocks\Request as BlocksRequest;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\Cohort;
use RoosterLMS\UI\Pager;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class OrgAssessments {

	public const PER_PAGE = 50;

	public const QUIZZES_ARG = 'rl_quizzes_page';

	public const COHORTS_ARG = 'rl_cohorts_page';

	public const TIME_ARG = 'rl_time_page';

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$ctx = OrgView::open( 'org-assessments', $attributes, $block );
		if ( is_string( $ctx ) ) {
			return $ctx;
		}
		$answers = $ctx->reports ? OrgAnswers::requested() : 0;
		if ( $answers > 0 ) {
			return OrgAnswers::render( $ctx, $answers, $block );
		}
		$org  = $ctx->org->id;
		$lang = Switcher::current();
		$zone = self::zone( $ctx );
		$page   = max( 1, min( 1000000, BlocksRequest::int( self::QUIZZES_ARG ) ) );
		$items  = PortalData::assessment_placements( $org, $lang, self::PER_PAGE, $ctx->scope, ( $page - 1 ) * self::PER_PAGE );
		$placed = null;
		if ( $page > 1 || count( $items ) >= self::PER_PAGE ) {
			$placed = PortalData::assessment_courses( $org );
			$last   = Pager::clamp( $page, self::PER_PAGE, (int) array_sum( $placed ) );
			if ( array() === $items && $last < $page ) {
				$page  = $last;
				$items = PortalData::assessment_placements( $org, $lang, self::PER_PAGE, $ctx->scope, ( $page - 1 ) * self::PER_PAGE );
			}
		}
		$total   = null === $placed ? count( $items ) : (int) array_sum( $placed );
		$choices = null === $placed ? array_values( array_unique( array_map( static fn( array $i ): int => (int) $i['course_id'], $items ) ) ) : array_keys( $placed );
		$cview  = PortalViews::current( self::COHORT_VIEW_ARG, array( 'active', 'archived' ) );
		$states = Services::cohort_repo()->state_counts( $org );
		$all     = 'archived' === $cview ? self::archived_cohorts( $org ) : Services::cohort_repo()->for_org( $org, 0, false, 0, 0, null, 0 );
		$cpage   = Pager::clamp( BlocksRequest::int( self::COHORTS_ARG ), self::PER_PAGE, count( $all ) );
		$cohorts = array_slice( $all, ( $cpage - 1 ) * self::PER_PAGE, self::PER_PAGE );
		$counts  = array() === $cohorts ? array() : Services::cohort_repo()->member_counts( array_map( static fn( Cohort $c ): int => $c->id, $cohorts ) );
		$courses = self::course_titles( array_merge( $choices, array_map( static fn( Cohort $c ): int => $c->course_id, $cohorts ) ), $lang );
		$html    = '<h3>' . esc_html__( 'Assessments', 'rooster-lms' ) . '</h3>'
			. '<p>' . esc_html__( 'Your quizzes follow the site’s settings. Change them for your organisation or for one cohort; whatever you do not change stays inherited.', 'rooster-lms' ) . '</p>'
			. self::org_all( $org, $items )
			. self::placements_table( $items, $courses, Pager::with_summary( $page, self::PER_PAGE, count( $items ), $total, static fn( int $n ): string => add_query_arg( self::QUIZZES_ARG, $n ) ), $ctx->reports )
			. self::cohorts( $cohorts, $counts, $courses, $choices, $zone, Pager::with_summary( $cpage, self::PER_PAGE, count( $cohorts ), count( $all ), static fn( int $n ): string => add_query_arg( self::COHORTS_ARG, $n ) ), self::cohort_views( $states, $cview, $org ), 'archived' === $cview, $org )
			. self::accommodations( $org )
			. self::policy_dialog()
			. self::cohort_dialog( $org )
			. self::members_dialog( $org );
		return OrgView::wrap(
			'org-assessments',
			$block,
			$ctx,
			$html,
			array(
				'timezone'  => $zone->getName(),
				'policy'    => array(
					'item'   => 0,
					'cohort' => 0,
					'title'  => '',
					'locks'  => array(),
				),
				'cohort'    => array(
					'id'     => 0,
					'name'   => '',
					'course' => 0,
					'starts' => '',
					'ends'   => '',
				),
				'search'    => '',
				'found'     => array(),
				'messages'  => array_merge( OrgView::messages(), self::messages() ),
				'lifecycle' => self::lifecycle_texts(),
			)
		);
	}

	public const COHORT_VIEW_ARG = 'rl_cohorts';

	private static function archived_cohorts( int $org ): array {
		return array_values( array_filter( Services::cohort_repo()->for_org( $org, 0, true, 0, 0, null, 0 ), static fn( Cohort $c ): bool => ! $c->is_active() ) );
	}

	private static function cohort_views( array $states, string $current, int $org = 0 ): string {
		return PortalViews::html(
			self::COHORT_VIEW_ARG,
			array(
				'active'   => array(
					'label' => __( 'Active', 'rooster-lms' ),
					'count' => (int) ( $states[ Cohort::ACTIVE ] ?? 0 ),
				),
				'archived' => array(
					'label' => __( 'Archived', 'rooster-lms' ),
					'count' => (int) ( $states[ Cohort::ARCHIVED ] ?? 0 ),
				),
			),
			$current,
			\RoosterLMS\Orgs\CohortWords::plural( $org ) ?? __( 'Active and archived cohorts', 'rooster-lms' ),
			array( self::COHORTS_ARG )
		);
	}

	private static function archived_rows( array $cohorts, array $courses, \DateTimeZone $zone, string $pages, int $org = 0 ): string {
		if ( array() === $cohorts ) {
			return '<p class="rooster-lms-muted">' . esc_html__( 'No archived cohorts.', 'rooster-lms' ) . '</p>';
		}
		$rows = '';
		foreach ( $cohorts as $c ) {
			$data  = ' data-id="' . esc_attr( (string) $c->id ) . '"';
			$rows .= '<tr data-cohort="' . esc_attr( (string) $c->id ) . '" data-state="archived" data-status="archived">'
				. '<th scope="row">' . esc_html( $c->name ) . '</th>'
				. '<td>' . esc_html( $courses[ $c->course_id ] ?? '' ) . '</td>'
				. '<td>' . esc_html( self::local( $c->starts_at, $zone ) . ' – ' . self::local( $c->ends_at, $zone ) ) . '</td>'
				. '<td class="rooster-lms-org-assessments__actions">'
				. '<button type="button" class="rooster-lms-button rooster-lms-button--outline rooster-lms-button--sm" data-wp-on--click="actions.restoreCohort" data-wp-bind--disabled="context.busy"' . $data . '>' . esc_html__( 'Restore', 'rooster-lms' ) . '</button> '
				. '<button type="button" class="rooster-lms-button rooster-lms-button--dim rooster-lms-button--destructive rooster-lms-button--sm" data-wp-on--click="actions.deleteCohort" data-wp-bind--disabled="context.busy"' . $data
				. ' data-confirm="' . esc_attr( \RoosterLMS\Admin\RowActions::delete_question( $c->name ) ) . '">' . esc_html__( 'Delete', 'rooster-lms' ) . '</button>'
				. '</td></tr>';
		}
		return Ui::table_scroll( '', 'rooster-lms-assess-cohorts' ) . '<table class="rooster-lms-table rooster-lms-org-assessments__archived"><thead><tr><th scope="col">' . esc_html( \RoosterLMS\Orgs\CohortWords::singular( $org ) ?? __( 'Name', 'rooster-lms' ) ) . '</th><th scope="col">' . esc_html__( 'Course', 'rooster-lms' ) . '</th><th scope="col">' . esc_html__( 'Class period', 'rooster-lms' ) . '</th><th scope="col">' . esc_html__( 'Actions', 'rooster-lms' ) . '</th></tr></thead><tbody>' . $rows . '</tbody></table></div>' . $pages;
	}

	private static function lifecycle_texts(): array {
		return array(
			'keepArchived' => __( 'Keep it archived, or remove its uses first.', 'rooster-lms' ),
			'reasons'      => array(
				'unit' => __( 'Nothing was restored: the cohort\'s part of the organisation is archived. Restore that first.', 'rooster-lms' ),
			),
		);
	}

	private static function zone( OrgContext $ctx ): \DateTimeZone {
		if ( '' !== $ctx->org->timezone ) {
			try {
				return new \DateTimeZone( $ctx->org->timezone );
			} catch ( \Exception $e ) {
				unset( $e );
			}
		}
		return wp_timezone();
	}

	private static function local( ?string $utc, \DateTimeZone $zone ): string {
		if ( null === $utc || '' === $utc ) {
			return '';
		}
		$time = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $utc, new \DateTimeZone( 'UTC' ) );
		return false === $time ? '' : $time->setTimezone( $zone )->format( 'Y-m-d H:i' );
	}

	public static function course_titles( array $ids, string $lang ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$out = array();
		foreach ( array() === $ids ? array() : Services::posts()->titles( ObjectType::COURSE, $ids, $lang ) as $id => $row ) {
			$out[ (int) $id ] = $row['title'];
		}
		return $out;
	}

	private static function org_all( int $org, array $items ): string {
		$scope  = array() === $items ? 0 : (int) $items[0]['item_id'];
		$row    = Services::policy_repo()->rows( $scope, $org, 0 )[ PolicyLevel::ORG_ALL->value ] ?? null;
		$values = null === $row ? array() : $row['values']->at_level( PolicyLevel::ORG_ALL )->to_array( false );
		$extras = PolicyValues::extra_fields();
		$list   = '';
		foreach ( $values as $field => $value ) {
			if ( in_array( $field, PolicyValues::FIELDS, true ) ) {
				$list .= '<li data-field="' . esc_attr( $field ) . '"><strong>' . esc_html( self::field_label( $field ) ) . ':</strong> ' . esc_html( self::value_text( $field, $value ) ) . '</li>';
			} elseif ( isset( $extras[ $field ] ) && ! $extras[ $field ]['hidden'] ) {
				$list .= '<li data-field="' . esc_attr( $field ) . '" data-extra="1"><strong>' . esc_html( $extras[ $field ]['label'] ) . ':</strong> ' . esc_html( \RoosterLMS\Admin\PolicyForm::extra_text( $extras[ $field ], $value ) ) . '</li>';
			}
		}
		return '<section class="rooster-lms-card rooster-lms-org-assessments__all" aria-labelledby="rooster-lms-assess-all">'
			. '<h4 id="rooster-lms-assess-all">' . esc_html__( 'All our quizzes', 'rooster-lms' ) . '</h4>'
			. ( '' === $list ? '<p>' . esc_html__( 'Nothing changed: every quiz follows the site.', 'rooster-lms' ) . '</p>' : '<ul>' . $list . '</ul>' )
			. '<p><button type="button" class="rooster-lms-button rooster-lms-button--outline" data-wp-on--click="actions.openPolicy" data-item="0" data-cohort="0" data-title="' . esc_attr__( 'All our quizzes', 'rooster-lms' ) . '">' . esc_html__( 'Change for all our quizzes', 'rooster-lms' ) . '</button></p>'
			. '</section>';
	}

	private static function placements_table( array $items, array $courses, string $pages = '', bool $answers = false ): string {
		$html = '<section class="rooster-lms-org-assessments__quizzes" aria-labelledby="rooster-lms-assess-quizzes"><h4 id="rooster-lms-assess-quizzes">' . esc_html__( 'Quizzes', 'rooster-lms' ) . '</h4>';
		if ( array() === $items ) {
			return $html . '<p class="rooster-lms-notice">' . esc_html__( 'Your catalogue has no quizzes yet.', 'rooster-lms' ) . '</p></section>';
		}
		$head = '';
		foreach ( array( __( 'Quiz', 'rooster-lms' ), __( 'Timing', 'rooster-lms' ), __( 'Results', 'rooster-lms' ), __( 'Exam window', 'rooster-lms' ), __( 'Attempts', 'rooster-lms' ), __( 'Withheld', 'rooster-lms' ), __( 'Actions', 'rooster-lms' ) ) as $label ) {
			$head .= '<th scope="col">' . esc_html( $label ) . '</th>';
		}
		$rows = '';
		foreach ( $items as $item ) {
			$e        = (array) $item['effective'];
			$sources  = (array) ( $item['sources'] ?? array() );
			$locks    = (array) ( $e['locks'] ?? array() );
			$title    = (string) $item['quiz_title'];
			$withheld = (int) $item['sealed'] > 0
				? sprintf(
					/* translators: 1: number of withheld attempts, 2: date of the next release. */
					_n( '%1$s attempt, next release %2$s', '%1$s attempts, next release %2$s', (int) $item['sealed'], 'rooster-lms' ),
					Format::number( (int) $item['sealed'] ),
					Format::date( (string) $item['next_release_at'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) )
				)
				: '—';
			$rows .= '<tr data-item="' . esc_attr( (string) $item['item_id'] ) . '">'
				. '<th scope="row"><span class="rooster-lms-org-assessments__quiz">' . esc_html( $title ) . '</span><br><span class="rooster-lms-org-assessments__course">' . esc_html( $courses[ (int) $item['course_id'] ] ?? '' ) . '</span></th>'
				. '<td>' . self::cell( self::timing_text( $e ), array( 'timed', 'time_factor' ), $sources, $locks ) . '</td>'
				. '<td>' . self::cell( self::results_text( $e ), array( 'disclosure', 'sealed_progress' ), $sources, $locks ) . '</td>'
				. '<td>' . self::cell( self::value_text( 'window', $e['window'] ?? null ), array( 'window' ), $sources, $locks ) . '</td>'
				. '<td>' . self::cell( self::value_text( 'max_attempts', $e['max_attempts'] ?? null ), array( 'max_attempts' ), $sources, $locks ) . '</td>'
				. '<td>' . esc_html( $withheld ) . '</td>'
				. '<td><span class="rooster-lms-org-assessments__quiz-actions"><button type="button" class="rooster-lms-button rooster-lms-button--outline rooster-lms-button--sm" data-wp-on--click="actions.openPolicy" data-item="' . esc_attr( (string) $item['item_id'] ) . '" data-cohort="0" data-title="' . esc_attr( $title ) . '">' . esc_html__( 'Change for our organisation', 'rooster-lms' ) . '</button>'
				. ( $answers ? '<a class="rooster-lms-button rooster-lms-button--outline rooster-lms-button--sm" href="' . esc_url( BlocksRequest::url( array( OrgAnswers::ARG => (int) $item['item_id'] ), array( self::QUIZZES_ARG ) ) ) . '">' . esc_html__( 'Answers', 'rooster-lms' ) . '<span class="screen-reader-text"> ' . esc_html( $title ) . '</span></a>' : '' )
				. '</span></td>'
				. '</tr>';
		}
		return $html . Ui::table_scroll( '', 'rooster-lms-assess-quizzes' ) . '<table class="rooster-lms-table rooster-lms-org-assessments__table"><thead><tr>' . $head . '</tr></thead><tbody>' . $rows . '</tbody></table></div>' . $pages . '</section>';
	}

	private static function cell( string $text, array $fields, array $sources, array $locks ): string {
		$rank   = array(
			'built_in'   => 0,
			'quiz'       => 1,
			'placement'  => 2,
			'org_all'    => 3,
			'org'        => 4,
			'cohort_all' => 5,
			'cohort'     => 6,
		);
		$source = 'built_in';
		foreach ( $fields as $field ) {
			$slug = (string) ( $sources[ $field ] ?? 'built_in' );
			if ( ( $rank[ $slug ] ?? 0 ) > ( $rank[ $source ] ?? 0 ) ) {
				$source = $slug;
			}
		}
		$badge = match ( $source ) {
			'org_all', 'org' => array( 'organisation', __( 'Organisation', 'rooster-lms' ) ),
			'cohort_all', 'cohort' => array( 'cohort', __( 'Cohort', 'rooster-lms' ) ),
			default => array( 'site', __( 'Site', 'rooster-lms' ) ),
		};
		$locked = array() !== array_intersect( $fields, $locks );
		return '<span class="rooster-lms-org-assessments__value">' . esc_html( $text ) . '</span> '
			. '<span class="rooster-lms-badge rooster-lms-org-assessments__source" data-source="' . esc_attr( $badge[0] ) . '">' . esc_html( $badge[1] ) . '</span>'
			. ( $locked ? ' <span class="rooster-lms-badge rooster-lms-org-assessments__locked" data-locked="1"><span class="rooster-lms-lock" aria-hidden="true"></span>' . esc_html__( 'Locked by the site', 'rooster-lms' ) . '</span>' : '' );
	}

	private static function timing_text( array $e ): string {
		if ( empty( $e['timed'] ) || 0 === (int) ( $e['time_factor'] ?? 100 ) ) {
			return __( 'Off', 'rooster-lms' );
		}
		$text = null !== ( $e['question_time_sec'] ?? null )
			? sprintf(
				/* translators: %s: seconds per question. */
				__( '%s s per question', 'rooster-lms' ),
				Format::number( (int) $e['question_time_sec'] )
			)
			: __( 'Question limits', 'rooster-lms' );
		if ( 'sequential' !== ( $e['delivery'] ?? '' ) ) {
			$text = __( 'All on one page', 'rooster-lms' );
		}
		$factor = (int) ( $e['time_factor'] ?? 100 );
		if ( 100 !== $factor ) {
			$text .= ' · ' . self::factor_label( $factor );
		}
		return $text;
	}

	private static function results_text( array $e ): string {
		$text = self::value_text( 'disclosure', $e['disclosure'] ?? 'after_attempt' );
		if ( 'after_window' === ( $e['disclosure'] ?? '' ) ) {
			$text .= ' · ' . self::value_text( 'sealed_progress', $e['sealed_progress'] ?? 'continue' );
		}
		return $text;
	}

	public static function field_label( string $field ): string {
		return match ( $field ) {
			'delivery' => __( 'Delivery', 'rooster-lms' ),
			'allow_back' => __( 'Going back to earlier questions', 'rooster-lms' ),
			'timed' => __( 'Timing', 'rooster-lms' ),
			'question_time_sec' => __( 'Time per question', 'rooster-lms' ),
			'time_factor' => __( 'Time for everyone', 'rooster-lms' ),
			'disclosure' => __( 'Results', 'rooster-lms' ),
			'review' => __( 'Review after the results', 'rooster-lms' ),
			'max_attempts' => __( 'Attempts', 'rooster-lms' ),
			'retake_after_pass' => __( 'Retake after a pass', 'rooster-lms' ),
			'window' => __( 'Exam window', 'rooster-lms' ),
			'sealed_progress' => __( 'While results are withheld', 'rooster-lms' ),
			default => $field,
		};
	}

	public static function value_text( string $field, $value ): string {
		if ( null === $value ) {
			return __( 'Inherited', 'rooster-lms' );
		}
		switch ( $field ) {
			case 'allow_back':
			case 'retake_after_pass':
				return $value ? __( 'Allowed', 'rooster-lms' ) : __( 'Not allowed', 'rooster-lms' );
			case 'timed':
				return $value ? __( 'On', 'rooster-lms' ) : __( 'Off', 'rooster-lms' );
			case 'time_factor':
				return self::factor_label( (int) $value );
			case 'question_time_sec':
				/* translators: %s: number of seconds, e.g. 12.3. */
				return sprintf( __( '%s s', 'rooster-lms' ), Format::number( (int) $value ) );
			case 'max_attempts':
				return 0 === (int) $value ? __( 'Unlimited', 'rooster-lms' ) : Format::number( (int) $value );
			case 'disclosure':
				return match ( (string) $value ) {
					'after_each_question' => __( 'After each question', 'rooster-lms' ),
					'after_window' => __( 'After the exam window, for the whole class', 'rooster-lms' ),
					default => __( 'After the attempt', 'rooster-lms' ),
				};
			case 'sealed_progress':
				return match ( (string) $value ) {
					'wait' => __( 'next lesson waits for the results', 'rooster-lms' ),
					'if_passed' => __( 'next lesson opens when passed', 'rooster-lms' ),
					default => __( 'learners continue', 'rooster-lms' ),
				};
			case 'review':
				return match ( (string) $value ) {
					'score' => __( 'Score only', 'rooster-lms' ),
					'full_after_pass' => __( 'Correct answers after a pass', 'rooster-lms' ),
					'full' => __( 'Correct answers', 'rooster-lms' ),
					default => __( 'Their answers', 'rooster-lms' ),
				};
			case 'delivery':
				return 'sequential' === $value ? __( 'One question at a time', 'rooster-lms' ) : __( 'All on one page', 'rooster-lms' );
			case 'window':
				return self::window_text( is_array( $value ) ? $value : array() );
		}
		return is_scalar( $value ) ? (string) $value : '';
	}

	private static function window_text( array $w ): string {
		$kind = (string) ( $w['kind'] ?? 'none' );
		if ( 'dates' === $kind ) {
			$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
			return sprintf(
				/* translators: 1: opening date and time, 2: closing date and time. */
				__( '%1$s to %2$s', 'rooster-lms' ),
				Format::date( (string) ( $w['opens_at'] ?? '' ), $format ),
				Format::date( (string) ( $w['closes_at'] ?? '' ), $format )
			);
		}
		if ( 'relative' === $kind ) {
			$anchor = match ( (string) ( $w['anchor'] ?? '' ) ) {
				'item_available' => __( 'the quiz became available', 'rooster-lms' ),
				'enrolment' => __( 'enrolment', 'rooster-lms' ),
				'cohort_start' => __( 'the cohort started', 'rooster-lms' ),
				default => __( 'the chapter became available', 'rooster-lms' ),
			};
			return null === ( $w['close_days'] ?? null )
				? sprintf(
					/* translators: 1: days, 2: the event the window counts from. */
					__( 'From %1$s days after %2$s', 'rooster-lms' ),
					Format::number( (int) ( $w['open_days'] ?? 0 ) ),
					$anchor
				)
				: sprintf(
					/* translators: 1: first day, 2: last day, 3: the event the window counts from. */
					__( '%1$s to %2$s days after %3$s', 'rooster-lms' ),
					Format::number( (int) ( $w['open_days'] ?? 0 ) ),
					Format::number( (int) $w['close_days'] ),
					$anchor
				);
		}
		return __( 'No window', 'rooster-lms' );
	}

	public static function factor_label( int $factor ): string {
		return match ( true ) {
			0 === $factor => __( 'No time limit', 'rooster-lms' ),
			100 === $factor => __( 'None', 'rooster-lms' ),
			200 === $factor => __( 'Double time', 'rooster-lms' ),
			300 === $factor => __( 'Triple time', 'rooster-lms' ),
			/* translators: %s: extra time in percent, e.g. 50%. */
			default => sprintf( __( '+%s', 'rooster-lms' ), Format::percent( $factor - 100 ) ),
		};
	}

	private static function cohorts( array $cohorts, array $counts, array $courses, array $choices, \DateTimeZone $zone, string $pages = '', string $views = '', bool $archived = false, int $org = 0 ): string {
		$html = '<section class="rooster-lms-org-assessments__cohorts" aria-labelledby="rooster-lms-assess-cohorts"><h4 id="rooster-lms-assess-cohorts">' . esc_html( \RoosterLMS\Orgs\CohortWords::plural( $org ) ?? __( 'Cohorts', 'rooster-lms' ) ) . '</h4>'
			. '<p>' . esc_html__( 'A cohort is one intake of a course with its class period. Withheld results are published for the whole cohort when its period ends; without a cohort your organisation is the class.', 'rooster-lms' ) . '</p>';
		$html .= $views;
		if ( $archived ) {
			return $html . self::archived_rows( $cohorts, $courses, $zone, $pages, $org ) . '</section>';
		}
		if ( array() !== $cohorts ) {
			$rows = '';
			foreach ( $cohorts as $c ) {
				$starts = self::local( $c->starts_at, $zone );
				$ends   = self::local( $c->ends_at, $zone );
				$data   = ' data-cohort="' . esc_attr( (string) $c->id ) . '" data-name="' . esc_attr( $c->name ) . '" data-course="' . esc_attr( (string) $c->course_id ) . '" data-starts="' . esc_attr( str_replace( ' ', 'T', $starts ) ) . '" data-ends="' . esc_attr( str_replace( ' ', 'T', $ends ) ) . '"';
				$rows  .= '<tr data-cohort="' . esc_attr( (string) $c->id ) . '">'
					. '<th scope="row">' . esc_html( $c->name ) . '</th>'
					. '<td>' . esc_html( $courses[ $c->course_id ] ?? '' ) . '</td>'
					. '<td>' . esc_html( $starts . ' – ' . $ends ) . '</td>'
					. '<td>' . esc_html( Format::number( (int) ( $counts[ $c->id ] ?? 0 ) ) ) . '</td>'
					. '<td class="rooster-lms-org-assessments__actions">'
					. '<button type="button" class="rooster-lms-button rooster-lms-button--outline rooster-lms-button--sm" data-wp-on--click="actions.editCohort"' . $data . '>' . esc_html__( 'Edit', 'rooster-lms' ) . '</button> '
					. '<button type="button" class="rooster-lms-button rooster-lms-button--outline rooster-lms-button--sm" data-wp-on--click="actions.cohortMembers"' . $data . '>' . esc_html__( 'Members', 'rooster-lms' ) . '</button> '
					. '<button type="button" class="rooster-lms-button rooster-lms-button--outline rooster-lms-button--sm" data-wp-on--click="actions.openPolicy" data-item="0" data-cohort="' . esc_attr( (string) $c->id ) . '" data-title="' . esc_attr( $c->name ) . '">' . esc_html__( 'Settings', 'rooster-lms' ) . '</button> '
					. '<button type="button" class="rooster-lms-button rooster-lms-button--dim rooster-lms-button--destructive rooster-lms-button--sm" data-wp-on--click="actions.archiveCohort"' . $data . '>' . esc_html__( 'Archive', 'rooster-lms' ) . '</button>'
					. '</td></tr>';
			}
			$html .= Ui::table_scroll( '', 'rooster-lms-assess-cohorts' ) . '<table class="rooster-lms-table"><thead><tr><th scope="col">' . esc_html( \RoosterLMS\Orgs\CohortWords::singular( $org ) ?? __( 'Cohort', 'rooster-lms' ) ) . '</th><th scope="col">' . esc_html__( 'Course', 'rooster-lms' ) . '</th><th scope="col">' . esc_html__( 'Class period', 'rooster-lms' ) . '</th><th scope="col">' . esc_html__( 'Members', 'rooster-lms' ) . '</th><th scope="col">' . esc_html__( 'Actions', 'rooster-lms' ) . '</th></tr></thead><tbody>' . $rows . '</tbody></table></div>' . $pages;
		}
		$html .= '<p><button type="button" class="rooster-lms-button wp-element-button" data-wp-on--click="actions.newCohort"' . ( array() === $choices ? ' disabled' : '' ) . '>' . esc_html( \RoosterLMS\Orgs\CohortWords::add( $org ) ?? __( 'Add a cohort', 'rooster-lms' ) ) . '</button></p>';
		$options = '';
		foreach ( $choices as $id ) {
			$options .= '<option value="' . esc_attr( (string) $id ) . '">' . esc_html( $courses[ $id ] ?? '#' . $id ) . '</option>';
		}
		return $html . '<template id="rooster-lms-cohort-courses">' . $options . '</template></section>';
	}

	private static function accommodations( int $org ): string {
		$factors = Services::accommodations()->factors();
		$page  = max( 1, min( 1000000, BlocksRequest::int( self::TIME_ARG ) ) );
		$list  = PortalData::accommodations( $org, self::PER_PAGE, null, ( $page - 1 ) * self::PER_PAGE );
		$total = 1 === $page && count( $list ) < self::PER_PAGE ? count( $list ) : PortalData::accommodations_total( $org );
		if ( array() === $list && $total > 0 && Pager::clamp( $page, self::PER_PAGE, $total ) < $page ) {
			$page = Pager::clamp( $page, self::PER_PAGE, $total );
			$list = PortalData::accommodations( $org, self::PER_PAGE, null, ( $page - 1 ) * self::PER_PAGE );
		}
		$html = '<section class="rooster-lms-org-assessments__accommodations" aria-labelledby="rooster-lms-assess-time"><h4 id="rooster-lms-assess-time">' . esc_html__( 'Extra time', 'rooster-lms' ) . '</h4>'
			. '<p>' . esc_html__( 'Members who need more time get it on every timed question. Only managers see this; no reason is stored.', 'rooster-lms' ) . '</p>';
		if ( array() !== $list ) {
			$rows = '';
			foreach ( $list as $user_id => $row ) {
				$rows .= '<tr data-user="' . esc_attr( (string) $user_id ) . '"><th scope="row">' . esc_html( $row['name'] ) . '</th><td>'
					. '<label class="screen-reader-text" for="' . esc_attr( 'rooster-lms-factor-' . $user_id ) . '">' . esc_html__( 'Extra time', 'rooster-lms' ) . '</label>'
					. self::factor_select( 'rooster-lms-factor-' . $user_id, $factors, $row['factor'] ) . ' '
					. '<button type="button" class="rooster-lms-button rooster-lms-button--outline rooster-lms-button--sm" data-wp-on--click="actions.saveFactor" data-user="' . esc_attr( (string) $user_id ) . '" data-field="' . esc_attr( 'rooster-lms-factor-' . $user_id ) . '" data-wp-bind--disabled="context.busy">' . esc_html__( 'Save', 'rooster-lms' ) . '</button>'
					. '</td></tr>';
			}
			$html .= Ui::table_scroll( '', 'rooster-lms-assess-time' ) . '<table class="rooster-lms-table"><thead><tr><th scope="col">' . esc_html__( 'Member', 'rooster-lms' ) . '</th><th scope="col">' . esc_html__( 'Extra time', 'rooster-lms' ) . '</th></tr></thead><tbody>' . $rows . '</tbody></table></div>'
				. Pager::with_summary( $page, self::PER_PAGE, count( $list ), $total, static fn( int $n ): string => add_query_arg( self::TIME_ARG, $n ) );
		} else {
			$html .= '<p class="rooster-lms-notice">' . esc_html__( 'No member has extra time.', 'rooster-lms' ) . '</p>';
		}
		$html .= '<form class="rooster-lms-org-assessments__find" data-wp-on--submit="actions.findMembers">'
			. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-assess-find">' . esc_html__( 'Give a member extra time', 'rooster-lms' ) . '</label>'
			. '<input class="rooster-lms-input" type="search" id="rooster-lms-assess-find" name="search" autocomplete="off" placeholder="' . esc_attr__( 'Name or e-mail', 'rooster-lms' ) . '"> '
			. '<button type="submit" class="rooster-lms-button rooster-lms-button--outline" data-wp-bind--disabled="context.busy">' . esc_html__( 'Find', 'rooster-lms' ) . '</button></p></form>'
			. '<ul class="rooster-lms-org-assessments__found" role="list">'
			. '<template data-wp-each--member="context.found" data-wp-each-key="context.member.user_id"><li>'
			. '<span data-wp-text="context.member.display_name"></span> '
			. '<label class="screen-reader-text" data-wp-bind--for="context.member.field">' . esc_html__( 'Extra time', 'rooster-lms' ) . '</label>'
			. self::factor_select( '', $factors, 100, 'data-wp-bind--id="context.member.field"' ) . ' '
			. '<button type="button" class="rooster-lms-button rooster-lms-button--outline rooster-lms-button--sm" data-wp-on--click="actions.saveFactor" data-wp-bind--data-user="context.member.user_id" data-wp-bind--data-field="context.member.field" data-wp-bind--disabled="context.busy">' . esc_html__( 'Save', 'rooster-lms' ) . '</button>'
			. '</li></template></ul>';
		return $html . '</section>';
	}

	private static function factor_select( string $id, array $factors, int $selected, string $attrs = '' ): string {
		$options = '';
		foreach ( $factors as $factor ) {
			$options .= '<option value="' . esc_attr( (string) $factor ) . '"' . selected( $selected, $factor, false ) . '>' . esc_html( self::factor_label( (int) $factor ) ) . '</option>';
		}
		return '<select class="rooster-lms-select"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . ( '' !== $attrs ? ' ' . $attrs : '' ) . '>' . $options . '</select>';
	}

	private static function policy_dialog(): string {
		$yes_no = static fn( string $yes, string $no ): array => array(
			''      => __( 'Inherit', 'rooster-lms' ),
			'true'  => $yes,
			'false' => $no,
		);
		$fields = array(
			'timed'             => $yes_no( __( 'On', 'rooster-lms' ), __( 'Off: no time limits', 'rooster-lms' ) ),
			'time_factor'       => array( '' => __( 'Inherit', 'rooster-lms' ) ),
			'disclosure'        => array(
				''                    => __( 'Inherit', 'rooster-lms' ),
				'after_each_question' => __( 'After each question (one question at a time only)', 'rooster-lms' ),
				'after_attempt'       => __( 'After the attempt', 'rooster-lms' ),
				'after_window'        => __( 'After the exam window, for the whole class', 'rooster-lms' ),
			),
			'sealed_progress'   => array(
				''          => __( 'Inherit', 'rooster-lms' ),
				'continue'  => __( 'Learners continue with the next lesson', 'rooster-lms' ),
				'wait'      => __( 'The next lesson waits for the results', 'rooster-lms' ),
				'if_passed' => __( 'The next lesson opens when passed (this reveals pass or fail)', 'rooster-lms' ),
			),
			'review'            => array(
				''                => __( 'Inherit', 'rooster-lms' ),
				'score'           => __( 'Score only', 'rooster-lms' ),
				'answers'         => __( 'Their answers', 'rooster-lms' ),
				'full_after_pass' => __( 'Correct answers after a pass', 'rooster-lms' ),
				'full'            => __( 'Correct answers', 'rooster-lms' ),
			),
			'allow_back'        => $yes_no( __( 'Allowed (untimed, one question at a time)', 'rooster-lms' ), __( 'Not allowed', 'rooster-lms' ) ),
			'retake_after_pass' => $yes_no( __( 'Allowed', 'rooster-lms' ), __( 'Not allowed', 'rooster-lms' ) ),
		);
		foreach ( Services::accommodations()->factors() as $factor ) {
			$fields['time_factor'][ (string) $factor ] = self::factor_label( (int) $factor );
		}
		$body = '';
		foreach ( $fields as $field => $options ) {
			$body .= self::policy_select( $field, $options, false, 'allow_back' === $field ? ' <span class="rooster-lms-field__help" data-note="adaptive" hidden>' . esc_html( wp_strip_all_tags( \RoosterLMS\Admin\PolicyForm::adaptive_note() ) ) . '</span>' : '' );
		}
		$id    = 'rooster-lms-policy-field-max_attempts';
		$body .= '<p class="rooster-lms-field" data-field="max_attempts"><label class="rooster-lms-field__label" for="' . esc_attr( $id ) . '">' . esc_html( self::field_label( 'max_attempts' ) ) . '</label>'
			. '<input class="rooster-lms-input" type="number" min="0" max="100" id="' . esc_attr( $id ) . '" name="max_attempts" placeholder="' . esc_attr__( 'Inherit', 'rooster-lms' ) . '"> '
			. '<span class="rooster-lms-field__help">' . esc_html__( 'Empty: inherit. 0: unlimited.', 'rooster-lms' ) . '</span>'
			. '<span class="rooster-lms-org-assessments__lock" hidden>' . esc_html__( 'Locked by the site', 'rooster-lms' ) . '</span></p>';
		$body .= '<fieldset class="rooster-lms-field" data-field="window"><legend class="rooster-lms-field__label">' . esc_html( self::field_label( 'window' ) ) . '</legend>'
			. self::policy_select(
				'window',
				array(
					''         => __( 'Inherit', 'rooster-lms' ),
					'none'     => __( 'Off: no exam window', 'rooster-lms' ),
					'dates'    => __( 'Between two dates', 'rooster-lms' ),
					'relative' => __( 'Some days after an event', 'rooster-lms' ),
				),
				true
			)
			. '<span class="rooster-lms-org-assessments__dates"><label>' . esc_html__( 'Opens', 'rooster-lms' ) . ' <input class="rooster-lms-input" type="datetime-local" name="window_opens"></label> '
			. '<label>' . esc_html__( 'Closes', 'rooster-lms' ) . ' <input class="rooster-lms-input" type="datetime-local" name="window_closes"></label> '
			. '<span class="rooster-lms-field__help" data-wp-text="context.timezone"></span></span>'
			. '<span class="rooster-lms-org-assessments__relative"><label>' . esc_html__( 'From day', 'rooster-lms' ) . ' <input class="rooster-lms-input" type="number" min="0" max="3650" name="window_open_days"></label> '
			. '<label>' . esc_html__( 'to day', 'rooster-lms' ) . ' <input class="rooster-lms-input" type="number" min="1" max="3650" name="window_close_days"></label> '
			. '<label>' . esc_html__( 'after', 'rooster-lms' ) . ' <select class="rooster-lms-select" name="window_anchor">'
			. '<option value="chapter_available">' . esc_html__( 'the chapter became available', 'rooster-lms' ) . '</option>'
			. '<option value="item_available">' . esc_html__( 'the quiz became available', 'rooster-lms' ) . '</option>'
			. '<option value="enrolment">' . esc_html__( 'enrolment', 'rooster-lms' ) . '</option>'
			. '<option value="cohort_start">' . esc_html__( 'the cohort started', 'rooster-lms' ) . '</option>'
			. '</select></label></span></fieldset>';
		$body .= self::extras_html();
		return '<dialog class="rooster-lms rooster-lms-dialog rooster-lms-org-assessments__dialog" id="rooster-lms-policy-edit" aria-labelledby="rooster-lms-policy-edit-title">'
			. '<form method="post" data-wp-on--submit="actions.savePolicy">'
			. '<div class="rooster-lms-dialog__header"><h2 id="rooster-lms-policy-edit-title">' . esc_html__( 'Change the settings', 'rooster-lms' ) . ': <span data-wp-text="context.policy.title"></span></h2></div>'
			. '<div class="rooster-lms-dialog__body"><p>' . esc_html__( '“Inherit” keeps what the site (or your organisation, for a cohort) set. Delivery, the pass mark and the questions stay the site’s.', 'rooster-lms' ) . '</p>' . $body . '</div>'
			. '<div class="rooster-lms-dialog__footer">'
			. '<button type="button" class="rooster-lms-button rooster-lms-button--outline" data-wp-on--click="actions.closePolicy">' . esc_html__( 'Cancel', 'rooster-lms' ) . '</button>'
			. '<button type="button" class="rooster-lms-button rooster-lms-button--outline" data-wp-on--click="actions.resetPolicy" data-wp-bind--disabled="context.busy">' . esc_html__( 'Inherit everything', 'rooster-lms' ) . '</button>'
			. '<button type="submit" class="rooster-lms-button rooster-lms-button--primary" data-wp-bind--disabled="context.busy">' . esc_html__( 'Save', 'rooster-lms' ) . '</button>'
			. '</div></form></dialog>';
	}

	public const DIALOG_LEVELS = array( 'org_all', 'org', 'cohort_all' );

	private static function extras_html(): string {
		$fields = PolicyValues::extra_fields();
		$groups = array();
		foreach ( $fields as $key => $f ) {
			$at = array_values( array_intersect( self::DIALOG_LEVELS, $f['levels'] ) );
			if ( $f['hidden'] || array() === $at ) {
				continue;
			}
			$groups[ '' !== $f['group'] ? $f['group'] : __( 'More settings', 'rooster-lms' ) ][ $key ] = $at;
		}
		$html = '';
		foreach ( $groups as $legend => $keys ) {
			$union = array_values( array_intersect( self::DIALOG_LEVELS, array_merge( ...array_values( $keys ) ) ) );
			$html .= '<h3 class="rooster-lms-org-assessments__group" data-extra-group="1" data-levels="' . esc_attr( implode( ' ', $union ) ) . '">' . esc_html( (string) $legend ) . '</h3>';
			foreach ( $keys as $key => $at ) {
				$html .= self::extra_field( $fields[ $key ], $at );
			}
		}
		return $html;
	}

	private static function extra_field( array $f, array $at ): string {
		$key   = (string) $f['key'];
		$id    = 'rooster-lms-policy-x-' . $key;
		$name  = 'x_' . $key;
		$data  = ' data-field="' . esc_attr( $key ) . '" data-extra="1" data-type="' . esc_attr( (string) $f['type'] ) . '" data-levels="' . esc_attr( implode( ' ', $at ) ) . '"';
		$lock  = ' <span class="rooster-lms-org-assessments__lock" hidden><span class="rooster-lms-lock" aria-hidden="true"></span>' . esc_html__( 'Locked by the site', 'rooster-lms' ) . '</span>';
		$text  = 'int' === $f['type'] || 'float' === $f['type'] ? trim( $f['help'] . ' ' . __( 'Empty: inherit.', 'rooster-lms' ) ) : (string) $f['help'];
		$help  = '' === $text ? '' : ' <span class="rooster-lms-field__help" id="' . esc_attr( $id . '-help' ) . '">' . esc_html( $text ) . '</span>';
		$aria  = '' === $text ? '' : ' aria-describedby="' . esc_attr( $id . '-help' ) . '"';
		$label = (string) $f['label'];
		if ( 'set' === $f['type'] ) {
			$boxes = '';
			foreach ( $f['values'] as $value ) {
				$boxes .= ' ' . \RoosterLMS\UI\Ui::check( '<input type="checkbox" name="' . esc_attr( $name . '[]' ) . '" value="' . esc_attr( $value ) . '">', esc_html( $f['labels'][ $value ] ?? $value ), array( 'markup' => 'lms' ) );
			}
			return '<fieldset class="rooster-lms-field"' . $data . '><legend class="rooster-lms-field__label">' . esc_html( $label ) . '</legend>'
				. '<select class="rooster-lms-select" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" aria-label="' . esc_attr( $label ) . '"' . $aria . '>'
				. '<option value="">' . esc_html__( 'Inherit', 'rooster-lms' ) . '</option><option value="set">' . esc_html__( 'Only the ones ticked:', 'rooster-lms' ) . '</option></select>'
				. $boxes . $help . $lock . '</fieldset>';
		}
		$open = '<p class="rooster-lms-field"' . $data . '><label class="rooster-lms-field__label" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		if ( 'int' === $f['type'] || 'float' === $f['type'] ) {
			return $open . '<input class="rooster-lms-input" type="number" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"'
				. ( null === $f['min'] ? '' : ' min="' . esc_attr( (string) $f['min'] ) . '"' )
				. ( null === $f['max'] ? '' : ' max="' . esc_attr( (string) $f['max'] ) . '"' )
				. ' step="' . ( 'int' === $f['type'] ? '1' : 'any' ) . '" placeholder="' . esc_attr__( 'Inherit', 'rooster-lms' ) . '"' . $aria . '>'
				. $help . $lock . '</p>';
		}
		$options = '<option value="">' . esc_html__( 'Inherit', 'rooster-lms' ) . '</option>';
		if ( 'bool' === $f['type'] ) {
			$options .= '<option value="true">' . esc_html__( 'Yes', 'rooster-lms' ) . '</option><option value="false">' . esc_html__( 'No', 'rooster-lms' ) . '</option>';
		} else {
			foreach ( $f['values'] as $value ) {
				$options .= '<option value="' . esc_attr( $value ) . '">' . esc_html( $f['labels'][ $value ] ?? $value ) . '</option>';
			}
		}
		return $open . '<select class="rooster-lms-select" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . $aria . '>' . $options . '</select>' . $help . $lock . '</p>';
	}

	private static function policy_select( string $field, array $options, bool $bare = false, string $after = '' ): string {
		$id   = 'rooster-lms-policy-field-' . $field;
		$opts = '';
		foreach ( $options as $value => $label ) {
			$opts .= '<option value="' . esc_attr( (string) $value ) . '">' . esc_html( $label ) . '</option>';
		}
		$select = '<select class="rooster-lms-select" id="' . esc_attr( $id ) . '" name="' . esc_attr( $field ) . '"' . ( $bare ? ' aria-label="' . esc_attr( self::field_label( $field ) ) . '"' : '' ) . '>' . $opts . '</select>';
		if ( $bare ) {
			return $select;
		}
		return '<p class="rooster-lms-field" data-field="' . esc_attr( $field ) . '"><label class="rooster-lms-field__label" for="' . esc_attr( $id ) . '">' . esc_html( self::field_label( $field ) ) . '</label>'
			. $select . $after . ' <span class="rooster-lms-org-assessments__lock" hidden><span class="rooster-lms-lock" aria-hidden="true"></span>' . esc_html__( 'Locked by the site', 'rooster-lms' ) . '</span></p>';
	}

	private static function cohort_dialog( int $org = 0 ): string {
		return '<dialog class="rooster-lms rooster-lms-dialog" id="rooster-lms-cohort-edit" aria-labelledby="rooster-lms-cohort-edit-title">'
			. '<form method="post" data-wp-on--submit="actions.saveCohort">'
			. '<div class="rooster-lms-dialog__header"><h2 id="rooster-lms-cohort-edit-title">' . esc_html( \RoosterLMS\Orgs\CohortWords::singular( $org ) ?? __( 'Cohort', 'rooster-lms' ) ) . '</h2></div>'
			. '<div class="rooster-lms-dialog__body">'
			. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-cohort-name">' . esc_html__( 'Name', 'rooster-lms' ) . '</label><input class="rooster-lms-input" type="text" id="rooster-lms-cohort-name" name="name" maxlength="190" required></p>'
			. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-cohort-course">' . esc_html__( 'Course', 'rooster-lms' ) . '</label><select class="rooster-lms-select" id="rooster-lms-cohort-course" name="course_id"></select></p>'
			. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-cohort-starts">' . esc_html__( 'Class period starts', 'rooster-lms' ) . '</label><input class="rooster-lms-input" type="datetime-local" id="rooster-lms-cohort-starts" name="starts_at" required></p>'
			. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-cohort-ends">' . esc_html__( 'Class period ends', 'rooster-lms' ) . '</label><input class="rooster-lms-input" type="datetime-local" id="rooster-lms-cohort-ends" name="ends_at" required>'
			. '<span class="rooster-lms-field__help">' . esc_html__( 'Times in your organisation’s time zone:', 'rooster-lms' ) . ' <span data-wp-text="context.timezone"></span></span></p>'
			. '</div><div class="rooster-lms-dialog__footer">'
			. '<button type="button" class="rooster-lms-button rooster-lms-button--outline" data-wp-on--click="actions.closeCohort">' . esc_html__( 'Cancel', 'rooster-lms' ) . '</button>'
			. '<button type="submit" class="rooster-lms-button rooster-lms-button--primary" data-wp-bind--disabled="context.busy">' . esc_html__( 'Save', 'rooster-lms' ) . '</button>'
			. '</div></form></dialog>';
	}

	private static function members_dialog( int $org = 0 ): string {
		return '<dialog class="rooster-lms rooster-lms-dialog" id="rooster-lms-cohort-members" aria-labelledby="rooster-lms-cohort-members-title">'
			. '<form method="post" data-wp-on--submit="actions.findMembers">'
			. '<div class="rooster-lms-dialog__header"><h2 id="rooster-lms-cohort-members-title">' . esc_html( \RoosterLMS\Orgs\CohortWords::members( $org ) ?? __( 'Cohort members', 'rooster-lms' ) ) . ': <span data-wp-text="context.cohort.name"></span></h2></div>'
			. '<div class="rooster-lms-dialog__body">'
			. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-cohort-find">' . esc_html__( 'Find learners', 'rooster-lms' ) . '</label>'
			. '<input class="rooster-lms-input" type="search" id="rooster-lms-cohort-find" name="search" autocomplete="off" placeholder="' . esc_attr__( 'Name or e-mail', 'rooster-lms' ) . '"> '
			. '<button type="submit" class="rooster-lms-button rooster-lms-button--outline" data-wp-bind--disabled="context.busy">' . esc_html__( 'Find', 'rooster-lms' ) . '</button></p>'
			. '<ul class="rooster-lms-org-assessments__picked" role="list"><template data-wp-each--member="context.found" data-wp-each-key="context.member.user_id"><li>' . \RoosterLMS\UI\Ui::check( '<input type="checkbox" name="cohort_user_ids" data-wp-bind--value="context.member.user_id">', '<span data-wp-text="context.member.display_name"></span>', array( 'markup' => 'lms' ) ) . '</li></template></ul>'
			. '</div><div class="rooster-lms-dialog__footer">'
			. '<button type="button" class="rooster-lms-button rooster-lms-button--outline" data-wp-on--click="actions.closeMembers">' . esc_html__( 'Close', 'rooster-lms' ) . '</button>'
			. '<button type="button" class="rooster-lms-button rooster-lms-button--outline" data-wp-on--click="actions.assignCohort" data-assign="out" data-wp-bind--disabled="context.busy">' . esc_html__( 'Take out of the cohort', 'rooster-lms' ) . '</button>'
			. '<button type="button" class="rooster-lms-button rooster-lms-button--primary" data-wp-on--click="actions.assignCohort" data-assign="in" data-wp-bind--disabled="context.busy">' . esc_html__( 'Add to the cohort', 'rooster-lms' ) . '</button>'
			. '</div></form></dialog>';
	}

	private static function messages(): array {
		return array(
			'saved'                       => __( 'Saved.', 'rooster-lms' ),
			'archiveCohort'               => __( 'Archive this cohort? Its members keep their history; new attempts no longer use it.', 'rooster-lms' ),
			'noneFound'                   => __( 'No member found.', 'rooster-lms' ),
			'pickSome'                    => __( 'Tick at least one learner.', 'rooster-lms' ),
			'warning_release_falls_back'  => __( 'Results after the exam window need a class end (a cohort or an exam window with dates): without one, results show after the attempt.', 'rooster-lms' ),
			'warning_per_learner_release' => __( 'Without a cohort, a window counted from an event closes at a different time for each learner: early finishers see their results first.', 'rooster-lms' ),
			'warning_retake_reveals_keys' => __( 'Retakes with a review that shows the correct answers let learners learn the answers from a first attempt.', 'rooster-lms' ),
			'repinned'                    => __( 'The release date of withheld attempts moved with the change.', 'rooster-lms' ),
			'reloadHint'                  => __( 'Reload the page to see the new values.', 'rooster-lms' ),
		);
	}
}
