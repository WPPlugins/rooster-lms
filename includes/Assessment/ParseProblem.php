<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

final class ParseProblem {

	public const CODES = array( 'missing_uuid', 'duplicate_uuid', 'bad_uuid', 'bad_type', 'no_correct', 'gap_count', 'survey_only', 'bad_scale', 'no_content', 'no_image', 'bad_zone', 'no_zones', 'no_words' );

	public function __construct( public readonly string $code, public readonly int $index ) {}

	public function message(): string {
		return match ( $this->code ) {
			'missing_uuid' => __( 'The question or one of its options has no ID. Edit the question in the block editor to repair it.', 'rooster-lms' ),
			'duplicate_uuid' => __( 'The question or one of its options has the same ID as another one. Edit the question in the block editor to repair it.', 'rooster-lms' ),
			'bad_uuid' => __( 'The question or one of its options has an ID that is not valid.', 'rooster-lms' ),
			'bad_type' => __( 'The question type is not known, or the question has the wrong number of options for its type.', 'rooster-lms' ),
			'no_correct' => __( 'The question has no correct answer.', 'rooster-lms' ),
			'gap_count' => __( 'The gaps in the text do not match the gap answers.', 'rooster-lms' ),
			'survey_only' => __( 'Rating questions can only be used in surveys and feedback forms.', 'rooster-lms' ),
			'bad_scale' => __( 'The rating scale must run from a lower to a higher number between 1 and 10.', 'rooster-lms' ),
			'no_content' => __( 'The interactive (H5P) question has no content, or its content is gone.', 'rooster-lms' ),
			'no_image' => __( 'The question needs an image to draw its areas on.', 'rooster-lms' ),
			'bad_zone' => __( 'An area of the image has no shape, or a shape outside the image.', 'rooster-lms' ),
			'no_zones' => __( 'The question has no areas on its image.', 'rooster-lms' ),
			'no_words' => __( 'The passage has no words, or is too long.', 'rooster-lms' ),
			default => __( 'The question cannot be used.', 'rooster-lms' ),
		};
	}
}
