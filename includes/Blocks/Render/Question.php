<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Assessment\Practice;
use RoosterLMS\Assessment\QuestionType;
use RoosterLMS\Assessment\QuizView;
use RoosterLMS\Blocks\BlockRegistry;
use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\QuestionBank;
use RoosterLMS\Blocks\QuizMarkup;

defined( 'ABSPATH' ) || exit;

final class Question {

	public static function render( array $attributes = array(), string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$post = get_post();
		if ( ! Practice::shows_in( $post ) ) {
			return '';
		}
		$kicker = '';
		$ref    = Practice::quiz_ref( $attributes );
		if ( null !== $ref ) {
			$quiz = Practice::from_quiz( $ref['post'], $ref['question'] );
			if ( null === $quiz || ! Practice::checkable( $quiz['question'] ) ) {
				return '';
			}
			$question = $quiz['question'];
			$kicker   = ! empty( $attributes['kicker'] ) ? Practice::kicker( $quiz ) : '';
		} else {
			$question = Practice::from_attributes( $attributes );
			if ( null === $question ) {
				return '';
			}
		}
		$view      = Practice::view( $question );
		$one       = new QuizView( 0, array( $view ), $view->points, 'practice' );
		$post_id   = $post instanceof \WP_Post ? (int) $post->ID : 0;
		$checkable = Practice::checkable( $question ) && $post_id > 0;
		$shown     = $checkable ? Practice::presentation( $attributes, $question ) : Practice::REVIEW;
		if ( Practice::BANK === $shown ) {
			return QuestionBank::bank( $view, $question, Practice::bank_words( $attributes, $question ), $attributes, $kicker, $post_id, $block );
		}
		$form = QuizMarkup::form(
			$one,
			QuizMarkup::gap_uuids( $one, array() ),
			! $checkable,
			array(
				'points' => false,
				'prefix' => 'practice-' . $view->uuid,
				'legend' => '' !== $kicker ? $kicker : __( 'Practice question', 'rooster-lms' ),
			)
		);
		if ( Practice::TRIES === $shown ) {
			return QuestionBank::tries( $view, $form['html'], $attributes, $post_id, $block );
		}
		self::styles();
		$wrapper = array(
			'class'         => 'rooster-lms-quiz rooster-lms-practice',
			'data-question' => $view->uuid,
			'data-state'    => $checkable ? 'practice' : 'read-only',
		);
		if ( ! $checkable ) {
			return '<div ' . Markup::wrapper( 'question', $block, $wrapper ) . '>' . $form['html']
				. '<p class="rooster-lms-quiz__try-note">' . esc_html( self::note( $question->type ) ) . '</p></div>';
		}
		Interactivity::quiz_config( true );
		BlockRegistry::enqueue_view_module( 'quiz' );
		$context = array(
			'state'    => 'practice',
			'busy'     => false,
			'error'    => '',
			'notice'   => '',
			'postId'   => $post_id,
			'question' => $view->uuid,
			'order'    => (object) $form['order'],
			'messages' => array_merge(
				Interactivity::messages(),
				array( 'checking' => __( 'Checking your answer…', 'rooster-lms' ) )
			),
		);

		$wrapper['data-wp-interactive'] = Interactivity::QUIZ_STORE;
		return '<div ' . Markup::wrapper( 'question', $block, $wrapper ) . ' ' . wp_interactivity_data_wp_context( $context ) . '>'
			. '<form class="rooster-lms-quiz__form" method="post" action="" novalidate data-wp-on--submit="actions.submit">'
			. $form['html']
			. '<p class="rooster-lms-quiz__actions"><button type="submit" class="rooster-lms-button wp-element-button" data-wp-bind--disabled="context.busy" data-wp-bind--aria-busy="context.busy">' . esc_html__( 'Check', 'rooster-lms' ) . '</button></p>'
			. '<p class="rooster-lms-message rooster-lms-quiz__notice" role="status" aria-live="polite" data-wp-text="context.notice"></p>'
			. '<p class="rooster-lms-message" role="alert" data-wp-text="context.error"></p>'
			. '</form>'
			. '<div class="rooster-lms-quiz__try-result" data-rl-try-result aria-live="polite" hidden></div></div>';
	}

	private static function note( QuestionType $type ): string {
		return match ( $type ) {
			QuestionType::ESSAY => __( 'A written answer is read by a person, so there is nothing to check here.', 'rooster-lms' ),
			QuestionType::RATING => __( 'A rating has no right answer, so there is nothing to check here.', 'rooster-lms' ),
			QuestionType::H5P => __( 'This interactive content checks your answer itself. Nothing is saved.', 'rooster-lms' ),
			default => __( 'This question cannot be checked here.', 'rooster-lms' ),
		};
	}

	public static function styles(): void {
		$type = \WP_Block_Type_Registry::get_instance()->get_registered( 'rooster-lms/quiz' );
		foreach ( $type instanceof \WP_Block_Type ? (array) $type->style_handles : array() as $handle ) {
			if ( is_string( $handle ) && wp_style_is( $handle, 'registered' ) ) {
				wp_enqueue_style( $handle );
			}
		}
	}
}
