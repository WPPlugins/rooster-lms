<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\Context;
use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Learner;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\Said;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class ProgressBar {

	public static function attributes( array $attributes ): array {
		return array(
			'coursePost' => isset( $attributes['coursePost'] ) ? max( 0, (int) $attributes['coursePost'] ) : 0,
			'showLabel'  => ! isset( $attributes['showLabel'] ) || (bool) $attributes['showLabel'],
		);
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$attributes = self::attributes( $attributes );
		$user_id    = get_current_user_id();
		$course_id  = Context::course_id( $attributes, $block );
		if ( $course_id <= 0 || $user_id <= 0 || ! Services::gate()->can_view_course( $user_id, $course_id )->allowed ) {
			return '';
		}
		if ( ! Learner::is_enrolled( $user_id, $course_id ) ) {
			return '';
		}
		$snapshot = Learner::snapshot( $user_id, $course_id );
		if ( null === $snapshot ) {
			return '';
		}
		Interactivity::no_page_cache();
		$key   = Interactivity::progress_state( $snapshot );
		$p     = $snapshot->to_array();
		$state = 'state.progress.' . $key;
		$scope = Services::progress_repo()->scoped()->one( $user_id, $course_id );
		if ( null !== $scope && ! $scope->counts() ) {
			return '';
		}
		$shown = $p;
		$bind  = $state;
		$attrs = array(
			'data-wp-interactive'        => Interactivity::STORE,
			'data-course'                => $course_id,
			'data-status'                => $p['status'],
			'data-percent'               => $p['percent'],
			'data-wp-bind--data-status'  => $state . '.status',
			'data-wp-bind--data-percent' => $state . '.percent',
		);
		if ( null !== $scope ) {
			$shown = $scope->to_array();
			$bind  = $state . '.scope';
			wp_interactivity_state( Interactivity::STORE, array( 'progress' => array( $key => array( 'scope' => $shown ) ) ) );
			$attrs['data-scope-percent']               = $shown['percent'];
			$attrs['data-wp-bind--data-scope-percent'] = $bind . '.percent';
		}
		$html  = Said::arrival( $course_id ) . '<div ' . Markup::wrapper( 'progress-bar', $block, $attrs ) . '>';
		$html .= '<div class="rooster-lms-progress-wrap"><div class="rooster-lms-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100"'
			. ' aria-valuenow="' . esc_attr( (string) $shown['percent'] ) . '" data-wp-bind--aria-valuenow="' . esc_attr( $bind . '.percent' ) . '"'
			. ' aria-label="' . esc_attr( null === $scope ? __( 'Course progress', 'rooster-lms' ) : $shown['note'] ) . '">'
			. '<span class="rooster-lms-progress__fill" style="width:' . esc_attr( $shown['width'] ) . '" data-wp-style--width="' . esc_attr( $bind . '.width' ) . '"></span>'
			. '</div>';
		if ( $attributes['showLabel'] ) {
			$html .= '<span class="rooster-lms-progress__label" data-wp-text="' . esc_attr( $bind . '.percent_label' ) . '">' . esc_html( $shown['percent_label'] ) . '</span>';
		}
		$html .= '</div>';
		if ( null !== $scope ) {
			$html .= '<p class="rooster-lms-progress__note">' . esc_html( $shown['note'] ) . '</p>';
		}
		return $html . '</div>';
	}
}
