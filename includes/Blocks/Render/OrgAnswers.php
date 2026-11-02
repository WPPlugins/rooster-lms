<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Admin\QuizScreens;
use RoosterLMS\Assessment\Reports\AnswersViews;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\OrgContext;
use RoosterLMS\Blocks\OrgView;
use RoosterLMS\Blocks\PortalViews;
use RoosterLMS\Blocks\Request as BlocksRequest;
use RoosterLMS\Content\Item;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\Rest\DownloadRoute;

defined( 'ABSPATH' ) || exit;

final class OrgAnswers {

	public const ARG = 'rl_answers';

	public const COHORT_ARG = 'rl_answers_cohort';

	public const LEARNER_ARG = 'rl_answers_learner';

	public const EVERY_ARG = 'rl_answers_every';

	public const VIEW_ARG = 'rl_answers_view';

	public const ARGS = array( self::ARG, self::COHORT_ARG, self::LEARNER_ARG, self::EVERY_ARG, self::VIEW_ARG );

	public static function requested(): int {
		return max( 0, BlocksRequest::int( self::ARG ) );
	}

	public static function render( OrgContext $ctx, int $item_id, ?\WP_Block $block ): string {
		$org    = $ctx->org->id;
		$back   = '<p class="rooster-lms-org-answers__back"><a href="' . esc_url( BlocksRequest::url( array(), self::ARGS ) ) . '">' . self::icon( 'arrow-left' ) . esc_html__( 'Back to the assessments', 'rooster-lms' ) . '</a></p>';
		$cohort = max( 0, BlocksRequest::int( self::COHORT_ARG ) );
		$every  = 1 === BlocksRequest::int( self::EVERY_ARG );
		try {
			$report = Services::answers_report()->read( $item_id, $org, $cohort, $ctx->scope, 0, $every );
		} catch ( DomainError $e ) {
			return OrgView::wrap( 'org-assessments', $block, $ctx, '<div class="rooster-lms-org-answers"' . Markup::ui_attr( 'quiz-answers' ) . '>' . $back . '<p class="rooster-lms-notice rooster-lms-notice--warning">' . esc_html( $e->getMessage() ) . '</p></div>' );
		}
		$item    = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		$names   = QuizScreens::names( array_keys( $report['learners'] ) );
		$learner = max( 0, BlocksRequest::int( self::LEARNER_ARG ) );
		$learner = isset( $report['learners'][ $learner ] ) ? $learner : 0;
		$shown   = self::only( $report, $learner );
		$view    = PortalViews::current( self::VIEW_ARG, AnswersViews::VIEWS );
		$title   = null === $item ? '' : self::quiz_title( $item );
		$course  = null === $item ? '' : (string) ( OrgAssessments::course_titles( array( $item->course_id ), \RoosterLMS\I18n\Switcher::current() )[ $item->course_id ] ?? '' );
		$query   = array(
			'item_id' => $item_id,
			'org'     => $org,
			'cohort'  => $cohort,
			'user'    => $learner,
			'every'   => $every ? 1 : 0,
			'group'   => 'learners' === $view ? 'learner' : 'question',
		);
		$html    = '<div class="rooster-lms-org-answers"' . Markup::ui_attr( 'quiz-answers' ) . '>' . $back
			. '<h3>' . esc_html( sprintf( /* translators: %s: quiz title. */ __( 'Answers: %s', 'rooster-lms' ), $title ) ) . '</h3>'
			. ( '' !== $course ? '<p class="rooster-lms-org-answers__course">' . esc_html( $course ) . '</p>' : '' )
			. self::filters( $org, null === $item ? 0 : $item->course_id, $cohort, $report, $names, $learner, $every )
			. '<p class="rooster-lms-org-answers__summary">' . esc_html( self::summary( $shown, $every ) ) . '</p>'
			. '<div class="rooster-lms-org-answers__bar">'
			. self::views( $view, $shown )
			. self::tools( $query, 'learners' === $view )
			. '</div>'
			. '<div class="rooster-lms-org-answers__questions">' . AnswersViews::sections( $shown, $names, 'learners' === $view, 'rooster-lms-table rooster-lms-org-answers__table', 4 ) . '</div>'
			. '</div>';
		return OrgView::wrap( 'org-assessments', $block, $ctx, $html, array( 'answers' => $query ) );
	}

	public static function only( array $report, int $user ): array {
		if ( $user <= 0 ) {
			return $report;
		}
		$report['learners'] = array_intersect_key( $report['learners'], array( $user => true ) );
		$report['answers']  = array_values( array_filter( $report['answers'], static fn( array $a ): bool => $user === (int) $a['user_id'] ) );
		return $report;
	}

	private static function quiz_title( Item $item ): string {
		$unit = Services::unit_repo()->get_many( array( $item->unit_id ) )[ $item->unit_id ] ?? null;
		return null === $unit ? '' : (string) get_the_title( $unit->home_post_id );
	}

	private static function filters( int $org, int $course, int $cohort, array $report, array $names, int $learner, bool $every ): string {
		$hidden = '';
		foreach ( BlocksRequest::view_args() as $key => $value ) {
			if ( ! in_array( $key, array( self::COHORT_ARG, self::LEARNER_ARG, self::EVERY_ARG ), true ) ) {
				$hidden .= '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '">';
			}
		}
		$cohorts = array( '0' => __( 'Every cohort', 'rooster-lms' ) );
		foreach ( Services::cohort_repo()->for_org( $org, $course, true, 0, 0, null, 0 ) as $c ) {
			$cohorts[ (string) $c->id ] = $c->name . ( $c->is_active() ? '' : ' (' . __( 'archived', 'rooster-lms' ) . ')' );
		}
		$people = array( '0' => __( 'Every learner', 'rooster-lms' ) );
		$sorted = array_intersect_key( $names, $report['learners'] );
		natcasesort( $sorted );
		foreach ( $sorted as $id => $name ) {
			$people[ (string) $id ] = $name;
		}
		return '<form class="rooster-lms-org-answers__filters" method="get" action="' . esc_url( BlocksRequest::base() ) . '">' . $hidden
			. ( count( $cohorts ) > 1 ? self::select( self::COHORT_ARG, \RoosterLMS\Orgs\CohortWords::singular( $org ) ?? __( 'Cohort', 'rooster-lms' ), $cohorts, (string) $cohort ) : '' )
			. self::select( self::LEARNER_ARG, __( 'Learner', 'rooster-lms' ), $people, (string) $learner )
			. '<label class="rooster-lms-toggle rooster-lms-org-answers__every" title="' . esc_attr__( 'Off: each learner’s best attempt only.', 'rooster-lms' ) . '"><input class="rooster-lms-toggle__input" type="checkbox" role="switch" name="' . esc_attr( self::EVERY_ARG ) . '" value="1"' . checked( $every, true, false ) . '><span class="rooster-lms-toggle__label">' . esc_html__( 'Every attempt', 'rooster-lms' ) . '</span></label>'
			. '<button type="submit" class="rooster-lms-button">' . esc_html__( 'Show', 'rooster-lms' ) . '</button>'
			. '</form>';
	}

	private static function select( string $name, string $label, array $options, string $selected ): string {
		$html = '';
		foreach ( $options as $value => $text ) {
			$html .= '<option value="' . esc_attr( (string) $value ) . '"' . selected( (string) $value, $selected, false ) . '>' . esc_html( $text ) . '</option>';
		}
		return '<label class="rooster-lms-field"><span class="rooster-lms-field__label">' . esc_html( $label ) . '</span> <select class="rooster-lms-select" name="' . esc_attr( $name ) . '">' . $html . '</select></label> ';
	}

	private static function summary( array $report, bool $every ): string {
		$learners  = count( $report['learners'] );
		$questions = count( $report['questions'] );
		return implode(
			' · ',
			array(
				/* translators: %s: number of learners. */
				sprintf( _n( '%s learner', '%s learners', $learners, 'rooster-lms' ), Format::number( $learners ) ),
				/* translators: %s: number of questions. */
				sprintf( _n( '%s question', '%s questions', $questions, 'rooster-lms' ), Format::number( $questions ) ),
				$every ? __( 'every attempt', 'rooster-lms' ) : __( 'each learner’s best attempt', 'rooster-lms' ),
			)
		);
	}

	private static function views( string $view, array $report ): string {
		return PortalViews::html(
			self::VIEW_ARG,
			array(
				'answers'  => array(
					'label' => __( 'By answer', 'rooster-lms' ),
					'count' => count( $report['questions'] ),
				),
				'learners' => array(
					'label' => __( 'By learner', 'rooster-lms' ),
					'count' => count( $report['learners'] ),
				),
			),
			$view,
			__( 'Answers by answer or by learner', 'rooster-lms' )
		);
	}

	private static function tools( array $query, bool $learners ): string {
		$print  = DownloadRoute::url(
			'answers_print',
			'/reports/answers/print',
			$query + array(
				'mode' => $learners ? 'learners' : 'answers',
				'lang' => \RoosterLMS\I18n\Switcher::current(),
			)
		);
		$button = static fn( string $format, string $label ): string => '<button type="button" class="rooster-lms-button rooster-lms-button--outline rooster-lms-button--sm" data-format="' . esc_attr( $format ) . '" data-wp-on--click="actions.exportAnswers" data-wp-bind--disabled="context.busy">' . self::icon( 'download' ) . esc_html( $label ) . '</button>';
		return '<div class="rooster-lms-org-answers__tools">'
			. $button( 'xlsx', __( 'Export to Excel', 'rooster-lms' ) )
			. $button( 'csv', __( 'Export to CSV', 'rooster-lms' ) )
			. '<a class="rooster-lms-button rooster-lms-button--outline rooster-lms-button--sm" href="' . esc_url( $print ) . '" target="_blank" rel="noopener">' . self::icon( 'printer' ) . esc_html__( 'Print', 'rooster-lms' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'rooster-lms' ) . '</span></a>'
			. '</div>';
	}

	private static function icon( string $slug ): string {
		if ( function_exists( 'rooster_icon' ) && \RoosterLMS\UI\Theme::declares( 'C11' ) ) {
			$icon = (string) rooster_icon(
				$slug,
				array(
					'width'  => 16,
					'height' => 16,
				)
			);
			if ( '' !== $icon ) {
				return '<span class="rooster-lms-org-answers__icon" aria-hidden="true">' . $icon . '</span>';
			}
		}
		$paths = array(
			'arrow-left' => '<path d="m12 19-7-7 7-7"/><path d="M19 12H5"/>',
			'download'   => '<path d="M12 15V3"/><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m7 10 5 5 5-5"/>',
			'printer'    => '<path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 9V3a1 1 0 0 1 1-1h10a1 1 0 0 1 1 1v6"/><rect x="6" y="14" width="12" height="8" rx="1"/>',
		);
		return '<span class="rooster-lms-org-answers__icon" aria-hidden="true"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . ( $paths[ $slug ] ?? '' ) . '</svg></span>';
	}
}
