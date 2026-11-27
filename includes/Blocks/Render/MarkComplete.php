<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\BlockRegistry;
use RoosterLMS\Blocks\Context;
use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Learner;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Content\Item;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\AccessReason;
use RoosterLMS\Learn\CompletionGuard;
use RoosterLMS\Learn\LessonButtons;
use RoosterLMS\Learn\LessonNav;
use RoosterLMS\Progress\ProgressStatus;
use RoosterLMS\Routing\Urls;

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
		$course_id = $item->course_id;
		$gate      = Services::gate();
		$open = $gate->can_open_item( $user_id, $item_id );
		if ( ! $open->allowed || AccessReason::PREVIEW === $open->reason ) {
			return '';
		}
		$buttons = LessonButtons::for_learner( $user_id, $course_id );
		$unit     = Services::unit_repo()->get_many( array( $item->unit_id ) )[ $item->unit_id ] ?? null;
		$quiz     = null !== $unit && UnitType::QUIZ === $unit->type;
		$decision = $quiz ? null : $gate->can_complete_item( $user_id, $item_id );
		$closed   = null !== $decision && ! $decision->allowed && \RoosterLMS\Enrolment\AccessGate::read_only_reason( $decision->reason );
		$can      = null !== $decision && $decision->allowed;
		Learner::outline( $course_id );
		$done        = $can && ProgressStatus::COMPLETED === ( Learner::item_statuses( $user_id, $course_id )[ $item_id ] ?? ProgressStatus::NOT_STARTED );
		$why         = $can && ! $done ? CompletionGuard::why( $user_id, $item_id ) : '';
		$completable = $can && ! $done && '' === $why;
		$steps       = $buttons['nav'] ? LessonNav::for_item( $user_id, $item, $buttons['next_completes'] && $completable, $done ) : null;
		$middle      = $buttons['complete'] && ( $can || $closed );
		$first       = null !== $steps && null !== $steps['next'] && $steps['next']['open'] && $buttons['next_completes'] && $completable;
		if ( ! $middle && null === $steps ) {
			return '';
		}
		$state       = $done ? 'done' : 'todo';
		$interactive = ( $middle && $can && '' === $why ) || $first;
		$wrapper     = array(
			'data-course' => $course_id,
			'data-item'   => $item_id,
			'data-state'  => $closed ? 'closed' : ( '' !== $why ? 'media' : $state ),
		);
		if ( null !== $steps ) {
			$wrapper['class'] = 'has-nav';
		}
		$context = '';
		if ( $interactive ) {
			Interactivity::no_page_cache();
			Interactivity::config();
			BlockRegistry::enqueue_view_module( 'mark-complete' );
			$snapshot = Learner::snapshot( $user_id, $course_id );
			if ( null !== $snapshot ) {
				Interactivity::progress_state( $snapshot );
			}
			$wrapper['data-wp-interactive']      = Interactivity::STORE;
			$wrapper['data-wp-bind--data-state'] = 'context.state';
			$wrapper['data-wp-bind--data-view']  = 'context.view';
			$context = ' ' . wp_interactivity_data_wp_context(
				array(
					'itemId'         => $item_id,
					'courseId'       => $course_id,
					'done'           => $done,
					'state'          => $state,
					'view'           => \RoosterLMS\UI\States::view( $state ),
					'busy'           => false,
					'error'          => '',
					'said'           => '',
					'courseDone'     => false,
					'certificateUrl' => '',
					'nextCompletes'  => $first,
					'nextNeeds'      => $first && ! empty( $steps['next']['needs'] ),
					'nextUrl'        => $first ? add_query_arg( LessonNav::SAID, 'done-' . $item_id, (string) $steps['next']['url'] ) : '',
					'messages'       => array_merge(
						Interactivity::messages(),
						array(
							'lessonDone' => \RoosterLMS\Blocks\Said::lesson_done( $item->unit_id ),
							'opening'    => __( 'Lesson completed. Opening the next one…', 'rooster-lms' ),
							'flag'       => __( 'Completed', 'rooster-lms' ),
						)
					),
				)
			);
		}
		$centre = $middle ? self::middle( $attributes['label'], $item_id, $closed, $why, $interactive, AccessReason::COURSE_ARCHIVED === $decision?->reason ) : '';
		$bar    = null === $steps
			? $centre
			: '<nav class="rooster-lms-lesson-nav" aria-label="' . esc_attr__( 'Lesson navigation', 'rooster-lms' ) . '">'
				. '<div class="rooster-lms-lesson-nav__side rooster-lms-lesson-nav__side--prev">' . self::step( false, $steps['previous'], $item, '', $interactive ) . '</div>'
				. '<div class="rooster-lms-lesson-nav__middle">' . $centre . '</div>'
				. '<div class="rooster-lms-lesson-nav__side rooster-lms-lesson-nav__side--next">' . self::step( true, $steps['next'], $item, $why, $interactive ) . '</div>'
				. '</nav>';
		return '<div ' . Markup::wrapper( 'mark-complete', $block, $wrapper ) . $context . '>' . $bar
			. ( $interactive ? self::messages() : '' )
			. '</div>';
	}

	private static function middle( string $label, int $item_id, bool $closed, string $why, bool $interactive, bool $archived = false ): string {
		if ( $closed ) {
			return Markup::notice( $archived ? __( 'This course is archived: it is read only now.', 'rooster-lms' ) : __( 'This run of the course has ended: it is read only now.', 'rooster-lms' ) );
		}
		$label = '' !== trim( $label ) ? $label : __( 'Mark as complete', 'rooster-lms' );
		if ( '' !== $why ) {
			$id = 'rl-media-guard-' . $item_id;
			return '<div class="rooster-lms-mark-complete__guard" data-rl-media-guard="' . esc_attr( (string) $item_id ) . '" data-state="media" data-view="media">'
				. '<button type="button" class="rooster-lms-button wp-element-button" disabled aria-describedby="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</button>'
				. '<p class="rooster-lms-message rooster-lms-mark-complete__why" id="' . esc_attr( $id ) . '" aria-live="polite">' . esc_html( $why ) . '</p></div>';
		}
		if ( ! $interactive ) {
			return '';
		}
		return '<button type="button" class="rooster-lms-button wp-element-button" data-wp-on--click="actions.complete"'
			. ' data-wp-bind--disabled="context.done" data-wp-bind--aria-busy="context.busy">'
			. '<span data-wp-bind--hidden="context.done">' . esc_html( $label ) . '</span>'
			. '<span data-wp-bind--hidden="!context.done">' . esc_html__( 'Completed', 'rooster-lms' ) . '</span>'
			. '</button>';
	}

	private static function messages(): string {
		return '<p class="rooster-lms-message rooster-lms-mark-complete__said" role="status" tabindex="-1" data-wp-text="context.said"></p>'
			. '<p class="rooster-lms-notice rooster-lms-notice--success rooster-lms-mark-complete__course" tabindex="-1" hidden data-wp-bind--hidden="!context.courseDone">'
			. esc_html__( 'You have completed this course.', 'rooster-lms' )
			. ' <a hidden data-wp-bind--hidden="!context.certificateUrl" data-wp-bind--href="context.certificateUrl">' . esc_html__( 'View your certificate', 'rooster-lms' ) . '</a></p>'
			. '<p class="rooster-lms-message" role="alert" data-wp-text="context.error"></p>';
	}

	private static function step( bool $next, ?array $to, Item $item, string $why, bool $interactive ): string {
		if ( null === $to ) {
			return '';
		}
		$side  = $next ? 'next' : 'prev';
		$label = $next ? __( 'Next', 'rooster-lms' ) : __( 'Previous', 'rooster-lms' );
		$title = (string) $to['title'];
		if ( 'course' === $to['kind'] && '' !== $to['course'] ) {
			/* translators: 1: course title, 2: lesson title. */
			$title = sprintf( __( '%1$s: %2$s', 'rooster-lms' ), $to['course'], $title );
		}
		$name  = $next
			/* translators: %s: title of the next lesson, or of the course. */
			? sprintf( __( 'Next: %s', 'rooster-lms' ), $title )
			/* translators: %s: title of the previous lesson. */
			: sprintf( __( 'Previous: %s', 'rooster-lms' ), $title );
		$text  = '<span class="rooster-lms-lesson-nav__text"><span class="rooster-lms-lesson-nav__label">' . esc_html( $label ) . '</span>'
			. '<span class="rooster-lms-lesson-nav__title">' . esc_html( $title ) . '</span></span>';
		$arrow = self::arrow( $next );
		$inner = $next ? $text . $arrow : $arrow . $text;
		$class = 'rooster-lms-lesson-nav__step rooster-lms-lesson-nav__step--' . $side;
		if ( $to['open'] && '' !== $to['url'] ) {
			$extra = $next && $interactive ? ' data-wp-on--click="actions.next" data-wp-bind--aria-busy="context.busy"' : '';
			return '<a class="' . esc_attr( $class ) . '" href="' . esc_url( (string) $to['url'] ) . '" rel="' . $side . '" aria-label="' . esc_attr( $name ) . '"' . $extra . '>' . $inner . '</a>';
		}
		$id     = 'rooster-lms-nav-why-' . $item->id . '-' . $side;
		$media  = $next && ! empty( $to['waits'] ) && '' !== $why;
		$reason = $media ? $why : (string) $to['reason'];
		$later  = $media && $to['item_id'] > 0 ? ' data-rl-media-next="' . esc_attr( (string) $item->id ) . '" data-href="' . esc_url( Urls::item_url( (int) $to['course_id'], (int) $to['item_id'] ) ) . '"' : '';
		return '<a class="' . esc_attr( $class ) . '" role="link" aria-disabled="true" tabindex="0" aria-label="' . esc_attr( $name ) . '" aria-describedby="' . esc_attr( $id ) . '"' . $later . '>' . $inner . '</a>'
			. '<p class="rooster-lms-lesson-nav__why" id="' . esc_attr( $id ) . '">' . esc_html( $reason ) . '</p>';
	}

	private static function arrow( bool $next ): string {
		$slug = $next ? 'move-right' : 'move-left';
		if ( function_exists( 'rooster_icon' ) && \RoosterLMS\UI\Theme::declares( 'C11' ) ) {
			$icon = (string) rooster_icon(
				$slug,
				array(
					'width'  => 20,
					'height' => 20,
				)
			);
			if ( '' !== $icon ) {
				return '<span class="rooster-lms-lesson-nav__arrow" aria-hidden="true">' . $icon . '</span>';
			}
		}
		$path = $next ? '<path d="M18 8l4 4-4 4"/><path d="M2 12h20"/>' : '<path d="M6 8l-4 4 4 4"/><path d="M2 12h20"/>';
		return '<span class="rooster-lms-lesson-nav__arrow" aria-hidden="true"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $path . '</svg></span>';
	}
}
