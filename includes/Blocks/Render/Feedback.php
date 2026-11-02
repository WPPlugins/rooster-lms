<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\BlockRegistry;
use RoosterLMS\Blocks\Context;
use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Learner;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\QuizMarkup;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Domain\Services;
use RoosterLMS\Feedback\FeedbackPrivacy;
use RoosterLMS\Feedback\FeedbackPrompt;
use RoosterLMS\Feedback\FeedbackReport;
use RoosterLMS\Feedback\FeedbackRepository;
use RoosterLMS\Feedback\FeedbackScope;
use RoosterLMS\Feedback\FeedbackService;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Routing\RouteContext;
use RoosterLMS\Routing\Urls;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class Feedback {

	public static function attributes( array $attributes ): array {
		$display = isset( $attributes['display'] ) && 'notice' === $attributes['display'] ? 'notice' : 'forms';
		return array(
			'coursePost' => isset( $attributes['coursePost'] ) ? max( 0, (int) $attributes['coursePost'] ) : 0,
			'section'    => isset( $attributes['section'] ) ? max( -1, (int) $attributes['section'] ) : -1,
			'display'    => $display,
		);
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$attributes = self::attributes( $attributes );
		$user_id    = get_current_user_id();
		if ( $user_id <= 0 || ! FeedbackRepository::any() ) {
			return '';
		}
		$course_id = Context::course_id( $attributes, $block );
		if ( $course_id <= 0 ) {
			return '';
		}
		$prompts = Learner::is_enrolled( $user_id, $course_id ) && Learner::may_have_feedback( $user_id, $course_id ) ? Services::feedback()->prompts( $user_id, $course_id ) : array();
		if ( array() === $prompts ) {
			return self::may_preview( $course_id ) ? self::preview( $block, $course_id, $attributes ) : '';
		}
		Interactivity::no_page_cache();
		return 'notice' === $attributes['display']
			? self::notice( $block, $user_id, $course_id, $prompts, $attributes['section'] )
			: self::forms( $block, $user_id, $course_id, $prompts, $attributes['section'] );
	}

	private static function notice( ?\WP_Block $block, int $user_id, int $course_id, array $prompts, int $section ): string {
		unset( $user_id );
		$wanted = $section;
		if ( $wanted < 0 ) {
			$item_id = RouteContext::course_id() === $course_id ? RouteContext::item_id() : 0;
			$item    = $item_id > 0 ? ( Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null ) : null;
			$wanted  = null === $item || null === $item->section_id ? -1 : $item->section_id;
		}
		$open       = array();
		$categories = array();
		foreach ( $prompts as $prompt ) {
			if ( null !== $prompt->response_id ) {
				continue;
			}
			if ( $prompt->category_id > 0 ) {
				$categories[ $prompt->category_id ] = true;
			} elseif ( $prompt->section_id === $wanted || 0 === $prompt->section_id ) {
				$open[ $prompt->section_id ] = true;
			}
		}
		if ( array() === $open && array() === $categories ) {
			return '';
		}
		$url   = Urls::course_url( $course_id, Switcher::current() );
		$lines = '';
		if ( array() !== $open ) {
			$point  = isset( $open[ $wanted ] ) && $wanted > 0 ? $wanted : 0;
			$text   = $point > 0
				? __( 'You have finished this chapter. Tell us what you thought of it.', 'rooster-lms' )
				: __( 'You have completed the course. Tell us what you thought of it.', 'rooster-lms' );
			$link   = '<a href="' . esc_url( $url . '#rooster-lms-feedback-' . $point ) . '">' . esc_html( 0 === $point ? __( 'Rate this course', 'rooster-lms' ) : __( 'Rate this chapter', 'rooster-lms' ) ) . '</a>';
			$lines .= '<p class="rooster-lms-notice rooster-lms-feedback__notice" data-section="' . esc_attr( (string) $point ) . '">' . esc_html( $text ) . ' ' . $link . '</p>';
		}
		$names = self::category_names( array_keys( $categories ) );
		foreach ( array_keys( $categories ) as $category ) {
			$name = $names[ $category ] ?? '';
			$text = sprintf(
				/* translators: %s: course category (a module or programme). */
				__( 'You have completed %s. Tell us what you thought of it.', 'rooster-lms' ),
				$name
			);
			$link = '<a href="' . esc_url( $url . '#rooster-lms-feedback-c' . $category ) . '">' . esc_html(
				sprintf(
					/* translators: %s: course category (a module or programme). */
					__( 'Rate %s', 'rooster-lms' ),
					$name
				)
			) . '</a>';
			$lines .= '<p class="rooster-lms-notice rooster-lms-feedback__notice" data-section="' . esc_attr( 'c' . $category ) . '">' . esc_html( $text ) . ' ' . $link . '</p>';
		}
		return '<div ' . Markup::wrapper(
			'feedback',
			$block,
			array(
				'data-course'  => $course_id,
				'data-display' => 'notice',
			)
		) . '>' . $lines . '</div>';
	}

	private static function forms( ?\WP_Block $block, int $user_id, int $course_id, array $prompts, int $section ): string {
		$lang   = Switcher::current();
		$titles = array();
		foreach ( Learner::outline( $course_id )->sections as $s ) {
			$titles[ $s->id ] = $s->title;
		}
		$points     = array();
		$categories = array();
		foreach ( $prompts as $prompt ) {
			if ( $section >= 0 && ( $prompt->section_id !== $section || $prompt->category_id > 0 ) ) {
				continue;
			}
			$points[ $prompt->point() ][] = $prompt;
			if ( $prompt->category_id > 0 ) {
				$categories[] = $prompt->category_id;
			}
		}
		if ( array() === $points ) {
			return '';
		}
		$names = self::category_names( $categories );
		$html  = '';
		$order = array();
		foreach ( $points as $point => $list ) {
			$point = (string) $point;
			if ( str_starts_with( $point, 'c' ) ) {
				/* translators: %s: course category (a module or programme) whose courses the learner completed. */
				$title = sprintf( __( 'Your feedback on %s', 'rooster-lms' ), $names[ (int) substr( $point, 1 ) ] ?? '' );
			} elseif ( '0' === $point ) {
				$title = __( 'Your feedback on the course', 'rooster-lms' );
			} else {
				/* translators: %s: chapter (section) title. */
				$title = sprintf( __( 'Your feedback on the chapter: %s', 'rooster-lms' ), $titles[ (int) $point ] ?? '' );
			}
			$body    = '';
			$privacy = array();
			foreach ( $list as $prompt ) {
				$privacy[ $prompt->form->privacy->value ] = true;
				$body                                    .= self::form( $user_id, $course_id, $prompt, $lang, $order );
			}
			$html .= '<section class="rooster-lms-feedback__point" id="' . esc_attr( 'rooster-lms-feedback-' . $point ) . '" data-section="' . esc_attr( (string) $point ) . '">'
				. '<h2 class="rooster-lms-feedback__title">' . esc_html( $title ) . '</h2>'
				. self::privacy_text( $privacy ) . $body . '</section>';
		}
		Interactivity::quiz_config();
		BlockRegistry::enqueue_view_module( 'feedback' );
		$context = array(
			'courseId' => $course_id,
			'busy'     => false,
			'error'    => '',
			'notice'   => '',
			'order'    => (object) $order,
			'messages' => array_merge(
				Interactivity::messages(),
				array(
					'sending'  => __( 'Sending…', 'rooster-lms' ),
					'required' => __( 'Please answer the questions marked as required.', 'rooster-lms' ),
					'empty'    => __( 'Please answer at least one question.', 'rooster-lms' ),
				)
			),
		);
		$wrapper = Markup::wrapper(
			'feedback',
			$block,
			array(
				'data-wp-interactive' => Interactivity::QUIZ_STORE,
				'data-course'         => $course_id,
				'data-display'        => 'forms',
			)
		);
		return '<div ' . $wrapper . ' ' . wp_interactivity_data_wp_context( $context ) . '>' . $html
			. '<p class="rooster-lms-message rooster-lms-notice rooster-lms-notice--success" role="status" aria-live="polite" data-wp-text="context.notice"></p>'
			. '<p class="rooster-lms-message" role="alert" data-wp-text="context.error"></p></div>';
	}

	private static function form( int $user_id, int $course_id, FeedbackPrompt $prompt, string $lang, array &$order ): string {
		$response = null === $prompt->response_id ? null : Services::feedback()->response_of( $user_id, $course_id, $prompt->form->id, $prompt->section_id, $prompt->category_id );
		$attrs    = ' data-form="' . esc_attr( (string) $prompt->form->id ) . '" data-section="' . esc_attr( (string) $prompt->section_id ) . '"'
			. ( $prompt->category_id > 0 ? ' data-category="' . esc_attr( (string) $prompt->category_id ) . '"' : '' );
		if ( null !== $response && ! $prompt->form->editable ) {
			return '<p class="rooster-lms-feedback__done"' . $attrs . '>' . esc_html(
				sprintf(
					/* translators: %s: date the feedback was sent. */
					__( 'Thank you: you sent your feedback on %s.', 'rooster-lms' ),
					Format::date( $response['updated_at'] )
				)
			) . '</p>';
		}
		$view = Services::feedback()->view( $prompt->form->id, $lang );
		if ( array() === $view->questions ) {
			return '';
		}
		$markup = QuizMarkup::form(
			$view,
			QuizMarkup::gap_uuids( $view, array() ),
			false,
			array(
				'values' => null === $response ? array() : $response['values'],
				'points' => false,
				'prefix' => 'f' . $prompt->form->id . '-' . $prompt->point(),
			)
		);
		$order += $markup['order'];
		$label  = null === $response ? __( 'Send feedback', 'rooster-lms' ) : __( 'Update feedback', 'rooster-lms' );
		return '<form class="rooster-lms-feedback__form" method="post" action="" novalidate' . $attrs . ' data-wp-on--submit="actions.sendFeedback">'
			. $markup['html']
			. '<p class="rooster-lms-feedback__actions"><button type="submit" class="rooster-lms-button wp-element-button" data-wp-bind--disabled="context.busy" data-wp-bind--aria-busy="context.busy">' . esc_html( $label ) . '</button></p>'
			. '</form>';
	}

	private static function may_preview( int $course_id ): bool {
		$post_id = Services::posts()->for_objects( ObjectType::COURSE, array( $course_id ), Switcher::current() )[ $course_id ] ?? 0;
		if ( $post_id <= 0 || ! current_user_can( 'edit_post', $post_id ) ) {
			return false;
		}
		if ( wp_is_json_request() || \RoosterLMS\Persons\Render\Presentation::is_editor_preview() ) {
			return true;
		}
		if ( RouteContext::course_id() > 0 ) {
			return RouteContext::course_id() !== $course_id;
		}
		$queried = get_queried_object();
		return ! ( $queried instanceof \WP_Post && Services::courses()->resolve_post( (int) $queried->ID ) === $course_id );
	}

	private static function preview( ?\WP_Block $block, int $course_id, array $attributes ): string {
		$forms = Services::feedback_repo()->forms_for( 0, $course_id );
		if ( array() === $forms ) {
			return '';
		}
		Interactivity::no_page_cache();
		$note = Ui::notice( __( 'Preview: learners see this when the course asks for their feedback.', 'rooster-lms' ), 'info', array( 'attrs' => array( 'data-feedback-preview' => '1' ) ) );
		if ( 'notice' === $attributes['display'] ) {
			$url = Urls::course_url( $course_id, Switcher::current() );
			return '<div ' . Markup::wrapper(
				'feedback',
				$block,
				array(
					'data-course'  => $course_id,
					'data-display' => 'notice',
					'data-preview' => '1',
				)
			) . '>' . $note . '<p class="rooster-lms-notice rooster-lms-feedback__notice" data-section="0">' . esc_html__( 'You have completed the course. Tell us what you thought of it.', 'rooster-lms' )
				. ' <a href="' . esc_url( $url . '#rooster-lms-feedback-0' ) . '">' . esc_html__( 'Rate this course', 'rooster-lms' ) . '</a></p></div>';
		}
		$sections = Learner::outline( $course_id )->sections;
		$first    = array() === $sections ? null : $sections[0];
		$points   = array();
		$category = array();
		foreach ( FeedbackService::category_points( $course_id, $forms ) as list( $category_id, $form ) ) {
			$category[ $form->id ] = $category[ $form->id ] ?? (int) $category_id;
		}
		foreach ( $forms as $form ) {
			if ( $form->covers( FeedbackScope::COURSE_END ) ) {
				$points['0'][] = $form;
			} elseif ( null !== $first && $form->covers( FeedbackScope::CHAPTER ) ) {
				$points[ (string) $first->id ][] = $form;
			} elseif ( isset( $category[ $form->id ] ) ) {
				$points[ 'c' . $category[ $form->id ] ][] = $form;
			}
		}
		$names = self::category_names( array_values( $category ) );
		$lang  = Switcher::current();
		$order = array();
		$html  = '';
		foreach ( $points as $point => $list ) {
			$point = (string) $point;
			if ( str_starts_with( $point, 'c' ) ) {
				/* translators: %s: course category (a module or programme) whose courses the learner completed. */
				$title = sprintf( __( 'Your feedback on %s', 'rooster-lms' ), $names[ (int) substr( $point, 1 ) ] ?? '' );
			} elseif ( '0' === $point ) {
				$title = __( 'Your feedback on the course', 'rooster-lms' );
			} else {
				/* translators: %s: chapter (section) title. */
				$title = sprintf( __( 'Your feedback on the chapter: %s', 'rooster-lms' ), null !== $first ? $first->title : '' );
			}
			$body    = '';
			$privacy = array();
			foreach ( $list as $form ) {
				$view = Services::feedback()->view( $form->id, $lang );
				if ( array() === $view->questions ) {
					continue;
				}
				$privacy[ $form->privacy->value ] = true;

				$markup = QuizMarkup::form(
					$view,
					QuizMarkup::gap_uuids( $view, array() ),
					false,
					array(
						'values' => array(),
						'points' => false,
						'prefix' => 'p' . $form->id . '-' . $point,
					)
				);
				$order += $markup['order'];
				$body  .= '<div class="rooster-lms-feedback__form" data-form="' . esc_attr( (string) $form->id ) . '">' . $markup['html']
					. '<p class="rooster-lms-feedback__actions"><button type="button" class="rooster-lms-button wp-element-button" disabled>' . esc_html__( 'Send feedback', 'rooster-lms' ) . '</button></p></div>';
			}
			if ( '' !== $body ) {
				$html .= '<section class="rooster-lms-feedback__point" data-section="' . esc_attr( $point ) . '"><h2 class="rooster-lms-feedback__title">' . esc_html( $title ) . '</h2>'
					. self::privacy_text( $privacy ) . $body . '</section>';
			}
		}
		if ( '' === $html ) {
			return '';
		}
		Interactivity::quiz_config();
		BlockRegistry::enqueue_view_module( 'feedback' );
		$context = array(
			'courseId' => 0,
			'busy'     => false,
			'error'    => '',
			'notice'   => '',
			'order'    => (object) $order,
			'messages' => Interactivity::messages(),
		);
		return '<div ' . Markup::wrapper(
			'feedback',
			$block,
			array(
				'data-wp-interactive' => Interactivity::QUIZ_STORE,
				'data-course'         => $course_id,
				'data-display'        => 'forms',
				'data-preview'        => '1',
			)
		) . ' ' . wp_interactivity_data_wp_context( $context ) . '>' . $note . $html . '</div>';
	}

	private static function category_names( array $ids ): array {
		$out = array();
		if ( array() === $ids ) {
			return $out;
		}
		foreach ( Services::category_resolver()->nodes( array_values( array_unique( $ids ) ), Switcher::current() ) as $id => $node ) {
			$out[ (int) $id ] = (string) $node->name;
		}
		return $out;
	}

	private static function privacy_text( array $privacy ): string {
		$lines = array();
		if ( isset( $privacy[ FeedbackPrivacy::CONFIDENTIAL->value ] ) ) {
			$min     = FeedbackReport::min_group();
			$lines[] = sprintf(
				/* translators: %s: the smallest group whose combined answers managers see. */
				_n( 'Your manager sees only combined results of at least %s person.', 'Your manager sees only combined results of at least %s people.', $min, 'rooster-lms' ),
				Format::number( $min )
			);
		}
		if ( isset( $privacy[ FeedbackPrivacy::ATTRIBUTED->value ] ) ) {
			$lines[] = __( 'Your organisation’s managers see your answers with your name.', 'rooster-lms' );
		}
		return '<p class="rooster-lms-feedback__privacy">' . esc_html( implode( ' ', $lines ) ) . ' ' . esc_html__( 'Feedback is optional.', 'rooster-lms' ) . '</p>';
	}
}
