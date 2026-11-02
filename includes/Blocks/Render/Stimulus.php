<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Assessment\Practice;
use RoosterLMS\Assessment\QuestionParser;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\QuizMarkup;

defined( 'ABSPATH' ) || exit;

final class Stimulus {

	public static function render( array $attributes = array(), string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		if ( ! Practice::shows_in( get_post() ) ) {
			return '';
		}
		$html = QuizMarkup::stimulus(
			array(
				'id'    => QuestionParser::uuid( $attributes['uuid'] ?? '' ),
				'text'  => (string) ( $attributes['text'] ?? '' ),
				'media' => (int) ( $attributes['media'] ?? 0 ),
			)
		);
		if ( '' === $html ) {
			return '';
		}
		Question::styles();
		return '<div ' . Markup::wrapper( 'stimulus', $block, array( 'class' => 'rooster-lms-quiz rooster-lms-practice' ) ) . '>' . $html . '</div>';
	}
}
