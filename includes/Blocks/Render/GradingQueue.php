<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Assessment\AttemptService;
use RoosterLMS\Assessment\GradingRow;
use RoosterLMS\Blocks\BlockRegistry;
use RoosterLMS\Blocks\GradingData;
use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;

defined( 'ABSPATH' ) || exit;

final class GradingQueue {

	public const PER_PAGE = 50;

	public static function attributes( array $attributes ): array {
		return array( 'orgId' => isset( $attributes['orgId'] ) ? max( 0, (int) $attributes['orgId'] ) : 0 );
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$attributes = self::attributes( $attributes );
		$user_id    = get_current_user_id();
		if ( $user_id <= 0 ) {
			return '<div ' . Markup::wrapper( 'grading-queue', $block ) . '>' . Markup::login_prompt( __( 'Log in to grade answers.', 'rooster-lms' ) ) . '</div>';
		}
		Interactivity::no_page_cache();
		$scope = Services::grade_access()->scope_for( $user_id );
		if ( $scope->is_empty() ) {
			return '<div ' . Markup::wrapper( 'grading-queue', $block ) . '>' . Markup::notice( __( 'You have no answers to grade.', 'rooster-lms' ) ) . '</div>';
		}
		$org_id = $attributes['orgId'];
		if ( $org_id > 0 && ! $scope->covers( $org_id ) ) {
			return '<div ' . Markup::wrapper( 'grading-queue', $block ) . '>' . Markup::notice( __( 'You may not grade the answers of this organisation.', 'rooster-lms' ) ) . '</div>';
		}
		$after = Request::cursor( 'rl_after' );
		$page  = Services::grading_queue()->page( $scope, $org_id, Request::int( 'rl_course' ), $after, self::PER_PAGE );
		$rows  = array_values(
			array_filter(
				$page['rows'],
				static fn( GradingRow $row ): bool => $scope->site || $row->user_id !== $user_id
			)
		);
		$wrapper_extra = array( 'data-org' => $org_id );
		if ( array() === $rows ) {
			$none = '' !== $after ? Markup::notice( __( 'No more answers to grade.', 'rooster-lms' ) ) : \RoosterLMS\UI\Ui::empty_state( __( 'Nothing to grade', 'rooster-lms' ), __( 'Answers that wait for a grade show here.', 'rooster-lms' ) );
			return '<div ' . Markup::wrapper( 'grading-queue', $block, $wrapper_extra ) . '>' . $none . self::pager( $after, null ) . '</div>';
		}
		$lang = Switcher::current();
		$data = GradingData::page( $rows, $lang );
		$html = '<ol class="rooster-lms-grading-queue__list">';
		foreach ( $rows as $row ) {
			$html .= self::row( $row, $data );
		}
		$html .= '</ol>' . self::pager( $after, $page['next'] );
		Interactivity::quiz_config();
		BlockRegistry::enqueue_view_module( 'grading-queue' );
		$wrapper = Markup::wrapper(
			'grading-queue',
			$block,
			array_merge(
				$wrapper_extra,
				array( 'data-wp-interactive' => Interactivity::QUIZ_STORE )
			)
		);
		$context = array(
			'busy'     => false,
			'error'    => '',
			'notice'   => '',
			'done'     => false,
			'messages' => self::messages(),
		);
		return '<div ' . $wrapper . ' ' . wp_interactivity_data_wp_context( $context ) . '>' . $html . '</div>';
	}

	private static function row( GradingRow $row, array $data ): string {
		$name = (string) ( $data['names'][ $row->user_id ] ?? '' );
		$name = '' !== $name ? $name : sprintf(
			/* translators: %d: user ID. */
			__( 'User #%d', 'rooster-lms' ),
			$row->user_id
		);
		$course  = (string) ( $data['courses'][ $row->course_id ]['title'] ?? '' );
		$quiz    = (string) ( $data['quizzes'][ $row->unit_id ]['title'] ?? '' );
		$texts   = $data['texts'][ $row->unit_id ] ?? array();
		$fields  = '';
		$pending = 0;
		foreach ( $data['essays'][ $row->attempt_id ] ?? array() as $essay ) {
			$id       = 'rooster-lms-g-' . $row->attempt_id . '-' . $essay['question_id'];
			$pending += $essay['pending'] ? 1 : 0;
			$fields  .= '<div class="rooster-lms-grading-queue__answer" data-question="' . esc_attr( (string) $essay['question_id'] ) . '" data-pending="' . ( $essay['pending'] ? '1' : '0' ) . '">'
				. '<div class="rooster-lms-grading-queue__question">' . ( $essay['question'] ?? ( $texts[ $essay['uuid'] ] ?? '' ) ) . '</div>'
				. '<div class="rooster-lms-grading-queue__essay">' . ( '' !== $essay['text'] ? nl2br( esc_html( $essay['text'] ) ) : esc_html__( 'No answer', 'rooster-lms' ) ) . '</div>'
				. '<p class="rooster-lms-grading-queue__points"><label for="' . esc_attr( $id . '-p' ) . '">' . esc_html(
					sprintf(
						/* translators: %s: the question's points. */
						__( 'Points (out of %s)', 'rooster-lms' ),
						number_format_i18n( $essay['max'], floor( $essay['max'] ) === $essay['max'] ? 0 : 2 )
					)
				) . '</label> '
				. '<input type="number" id="' . esc_attr( $id . '-p' ) . '" name="' . esc_attr( 'points[' . $essay['question_id'] . ']' ) . '" min="0" max="' . esc_attr( (string) $essay['max'] ) . '" step="0.01" required'
				. ( null !== $essay['points'] && ! $essay['pending'] ? ' value="' . esc_attr( (string) $essay['points'] ) . '"' : '' ) . '></p>'
				. '<p class="rooster-lms-grading-queue__feedback"><label for="' . esc_attr( $id . '-f' ) . '">' . esc_html__( 'Feedback (optional)', 'rooster-lms' ) . '</label>'
				. '<textarea id="' . esc_attr( $id . '-f' ) . '" name="' . esc_attr( 'feedback[' . $essay['question_id'] . ']' ) . '" rows="3" maxlength="' . esc_attr( (string) AttemptService::FEEDBACK_MAX ) . '">' . esc_textarea( $essay['feedback'] ) . '</textarea></p>'
				. '</div>';
		}
		$context = array(
			'attemptId' => $row->attempt_id,
			'busy'      => false,
			'error'     => '',
			'notice'    => '',
			'done'      => false,
			'status'    => null,
		);
		return '<li class="rooster-lms-grading-queue__row" data-attempt="' . esc_attr( (string) $row->attempt_id ) . '" data-user="' . esc_attr( (string) $row->user_id ) . '" data-course="' . esc_attr( (string) $row->course_id ) . '" '
			. wp_interactivity_data_wp_context( $context ) . ' data-wp-class--is-done="context.done" data-wp-bind--data-status="context.status">'
			. '<h3 class="rooster-lms-grading-queue__title">' . esc_html( $name ) . '</h3>'
			. '<p class="rooster-lms-grading-queue__meta">' . esc_html(
				sprintf(
					/* translators: 1: course title, 2: quiz title, 3: date submitted. */
					__( '%1$s · %2$s · submitted %3$s', 'rooster-lms' ),
					$course,
					$quiz,
					Format::date( $row->submitted_at )
				)
			) . ' <span class="rooster-lms-grading-queue__pending">' . esc_html(
				sprintf(
					/* translators: %s: number of answers waiting for a grade. */
					_n( '%s answer to grade', '%s answers to grade', max( $pending, $row->pending ), 'rooster-lms' ),
					Format::number( max( $pending, $row->pending ) )
				)
			) . '</span></p>'
			. '<form class="rooster-lms-grading-queue__form" method="post" action="" data-wp-on--submit="actions.saveGrades" data-wp-bind--hidden="context.done">'
			. $fields
			. '<p><button type="submit" class="rooster-lms-button wp-element-button" data-wp-bind--disabled="context.busy" data-wp-bind--aria-busy="context.busy">' . esc_html__( 'Save grades', 'rooster-lms' ) . '</button></p>'
			. '</form>'
			. '<p class="rooster-lms-message" role="status" aria-live="polite" data-wp-text="context.notice"></p>'
			. '<p class="rooster-lms-message" role="alert" data-wp-text="context.error"></p>'
			. '</li>';
	}

	private static function pager( string $after, ?string $next ): string {
		$links = array();
		if ( '' !== $after ) {
			$links[] = '<a href="' . esc_url( Request::url( array(), array( 'rl_after' ) ) ) . '">' . esc_html__( 'First page', 'rooster-lms' ) . '</a>';
		}
		if ( null !== $next ) {
			$links[] = '<a href="' . esc_url( Request::url( array( 'rl_after' => $next ) ) ) . '" rel="next">' . esc_html__( 'Next page', 'rooster-lms' ) . '</a>';
		}
		return array() === $links ? '' : '<nav class="rooster-lms-pager" aria-label="' . esc_attr__( 'Pages', 'rooster-lms' ) . '"><ul><li>' . implode( '</li><li>', $links ) . '</li></ul></nav>';
	}

	public static function messages(): array {
		return array_merge(
			Interactivity::messages(),
			array(
				'saved'   => __( 'Saved.', 'rooster-lms' ),
				'invalid' => __( 'Enter points for every answer, between 0 and the question\'s points.', 'rooster-lms' ),
			)
		);
	}
}
