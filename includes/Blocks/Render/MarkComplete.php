<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\BlockRegistry;
use RoosterLMS\Blocks\Context;
use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Learner;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Domain\Services;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class MarkComplete {

	public static function attributes( array $attributes ): array {
		return array(
			'lessonPost' => isset( $attributes['lessonPost'] ) ? max( 0, (int) $attributes['lessonPost'] ) : 0,
			'label'      => isset( $attributes['label'] ) && is_scalar( $attributes['label'] ) ? sanitize_text_field( (string) $attributes['label'] ) : '',
		);
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$attributes = self::attributes( $attributes );
		$user_id    = get_current_user_id();
		if ( $user_id <= 0 ) {
			return '';
		}
		$item_id = Context::item_id( $attributes, $block );
		$item    = $item_id > 0 ? ( Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null ) : null;
		if ( null === $item ) {
			return '';
		}
		$unit = Services::unit_repo()->get_many( array( $item->unit_id ) )[ $item->unit_id ] ?? null;
		if ( null !== $unit && UnitType::QUIZ === $unit->type ) {
			return '';
		}
		$decision = Services::gate()->can_complete_item( $user_id, $item_id );
		if ( ! $decision->allowed ) {
			return \RoosterLMS\Enrolment\AccessReason::OFFERING_CLOSED === $decision->reason
				? '<div ' . Markup::wrapper( 'mark-complete', $block, array( 'data-state' => 'closed' ) ) . '>' . Markup::notice( __( 'This run of the course has ended: it is read only now.', 'rooster-lms' ) ) . '</div>'
				: '';
		}
		$course_id = $item->course_id;
		Learner::outline( $course_id );
		$snapshot = Learner::snapshot( $user_id, $course_id );
		$done     = ProgressStatus::COMPLETED === ( Learner::item_statuses( $user_id, $course_id )[ $item_id ] ?? ProgressStatus::NOT_STARTED );
		$state    = $done ? 'done' : 'todo';
		Interactivity::no_page_cache();
		Interactivity::config();
		BlockRegistry::enqueue_view_module( 'mark-complete' );
		if ( null !== $snapshot ) {
			Interactivity::progress_state( $snapshot );
		}
		$context = array(
			'itemId'         => $item_id,
			'courseId'       => $course_id,
			'done'           => $done,
			'state'          => $state,
			'busy'           => false,
			'error'          => '',
			'said'           => '',
			'courseDone'     => false,
			'certificateUrl' => '',
			'messages'       => array_merge(
				Interactivity::messages(),
				array(
					'lessonDone' => \RoosterLMS\Blocks\Said::lesson_done( $item->unit_id ),
					'opening'    => __( 'Lesson completed. Opening the next lesson…', 'rooster-lms' ),
					'flag'       => __( 'Completed', 'rooster-lms' ),
				)
			),
		);
		$label   = '' !== trim( $attributes['label'] ) ? $attributes['label'] : __( 'Mark as complete', 'rooster-lms' );
		$wrapper = Markup::wrapper(
			'mark-complete',
			$block,
			array(
				'data-wp-interactive'      => Interactivity::STORE,
				'data-course'              => $course_id,
				'data-item'                => $item_id,
				'data-state'               => $state,
				'data-wp-bind--data-state' => 'context.state',
			)
		);
		return '<div ' . $wrapper . ' ' . wp_interactivity_data_wp_context( $context ) . '>'
			. '<button type="button" class="rooster-lms-button wp-element-button" data-wp-on--click="actions.complete"'
			. ' data-wp-bind--disabled="context.done" data-wp-bind--aria-busy="context.busy">'
			. '<span data-wp-bind--hidden="context.done">' . esc_html( $label ) . '</span>'
			. '<span data-wp-bind--hidden="!context.done">' . esc_html__( 'Completed', 'rooster-lms' ) . '</span>'
			. '</button>'
			. '<p class="rooster-lms-message rooster-lms-mark-complete__said" role="status" tabindex="-1" data-wp-text="context.said"></p>'
			. '<p class="rooster-lms-notice rooster-lms-notice--success rooster-lms-mark-complete__course" tabindex="-1" hidden data-wp-bind--hidden="!context.courseDone">'
			. esc_html__( 'You have completed this course.', 'rooster-lms' )
			. ' <a hidden data-wp-bind--hidden="!context.certificateUrl" data-wp-bind--href="context.certificateUrl">' . esc_html__( 'View your certificate', 'rooster-lms' ) . '</a></p>'
			. '<p class="rooster-lms-message" role="alert" data-wp-text="context.error"></p>'
			. '</div>';
	}
}
