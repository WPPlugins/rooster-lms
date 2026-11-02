<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Content\PostTypes;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class Practice {

	public const RATE_LIMIT = 120;

	public const RATE_SUBJECT = 'practice';

	public static function shows_in( ?\WP_Post $post ): bool {
		return ! ( $post instanceof \WP_Post && PostTypes::QUIZ === $post->post_type );
	}

	public static function from_attributes( array $attrs ): ?QuestionBlock {
		$markup = serialize_block(
			array(
				'blockName'    => QuestionParser::BLOCK,
				'attrs'        => $attrs,
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);
		$survey = 'rating' === (string) ( $attrs['qtype'] ?? '' );
		return Services::question_parser()->parse( $markup, $survey )['blocks'][0] ?? null;
	}

	public static function in_post( int $post_id, string $uuid ): ?QuestionBlock {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || ! self::shows_in( $post ) || ! ( is_post_publicly_viewable( $post ) || current_user_can( 'read_post', (int) $post->ID ) ) ) {
			return null;
		}
		$uuid = QuestionParser::uuid( $uuid );
		if ( '' === $uuid ) {
			return null;
		}
		foreach ( Services::question_parser()->parse( (string) $post->post_content )['blocks'] as $block ) {
			if ( $block->uuid === $uuid ) {
				return $block;
			}
		}
		return null;
	}

	public static function checkable( QuestionBlock $block ): bool {
		return ! in_array( $block->type, array( QuestionType::ESSAY, QuestionType::RATING, QuestionType::H5P ), true ) && $block->key->is_gradable();
	}

	public static function view( QuestionBlock $block ): QuestionView {
		$d       = $block->display();
		$type    = $d->type;
		$seed    = wp_generate_password( 16, false );
		$options = array();
		$targets = array();
		foreach ( $d->options as $option ) {
			$view = new OptionView( (string) $option['uuid'], wp_kses_post( (string) $option['label'] ), (int) ( $option['image'] ?? 0 ) );
			if ( 1 === (int) $option['side'] ) {
				$targets[] = $view;
			} else {
				$options[] = $view;
			}
		}
		if ( QuestionType::ORDER === $type || QuestionType::HOTSPOT === $type ) {
			$options = Seeded::shuffle( $options, $seed . '|' . $block->uuid );
		}
		if ( QuestionType::MATCH === $type || QuestionType::LABEL === $type ) {
			$targets = Seeded::shuffle( $targets, $seed . '|t|' . $block->uuid );
		}
		$meta = QuizRepository::view_meta( $d, $block->key );
		unset( $meta['stimulus'], $meta['required'] );
		return new QuestionView( 0, $block->uuid, $type, $block->points, wp_kses_post( $d->text ), $options, $targets, count( QuestionParser::markers( $d->text ) ), QuestionType::GAPS === $type ? array_values( $d->gaps ) : array(), $meta );
	}

	public static function check( QuestionBlock $block, $answer ): array {
		if ( ! self::checkable( $block ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'not_checkable' ) );
		}
		$display = $block->display();
		$sides   = array( array(), array() );
		foreach ( $display->options as $option ) {
			$sides[ 1 === (int) $option['side'] ? 1 : 0 ][ (string) $option['uuid'] ] = true;
		}
		$response = ResponseValidator::response( $block->key, $answer, $sides[0], $sides[1] );
		$graded   = Services::grader()->grade( $block->key, $block->points, $response );
		$label    = QuizTry::verdict_label( $graded->verdict );
		$review   = Services::review()->question(
			self::view( $block ),
			array(
				'response'      => $response,
				'explanation'   => $display->explanation,
				'verdict_label' => $label,
			),
			$graded,
			ReviewMode::FULL,
			$block->key
		);
		return array(
			'html'     => '<div class="rooster-lms-review rooster-lms-quiz__try-review" data-status="practice">'
				. '<h3 class="rooster-lms-quiz__try-heading" tabindex="-1">' . esc_html__( 'Your answer', 'rooster-lms' ) . '</h3>'
				. $review . '<p class="rooster-lms-quiz__try-note">' . esc_html__( 'Nothing was saved.', 'rooster-lms' ) . '</p>'
				. '<p class="rooster-lms-quiz__actions"><button type="button" class="rooster-lms-button wp-element-button" data-rl-try-again>' . esc_html__( 'Try again', 'rooster-lms' ) . '</button></p></div>',
			'verdicts' => array(
				$block->uuid => array(
					'verdict' => $graded->verdict->slug(),
					'label'   => $label,
				),
			),
		);
	}

	public static function rate_limit(): int {
		return max( 1, (int) apply_filters( 'rooster_lms_practice_rate_limit', self::RATE_LIMIT ) );
	}
}
