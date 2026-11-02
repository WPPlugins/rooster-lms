<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Admin\Questions\QuestionStore;
use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Assessment\QuizSettings;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Feedback\FeedbackScope;

defined( 'ABSPATH' ) || exit;

final class StarterSurveys {

	public static function title( FeedbackScope $level, string $programme ): string {
		$base = match ( $level ) {
			FeedbackScope::CHAPTER => __( 'Chapter satisfaction survey', 'rooster-lms' ),
			FeedbackScope::COURSE_END => __( 'Course satisfaction survey', 'rooster-lms' ),
			FeedbackScope::MODULE_END => __( 'Module satisfaction survey', 'rooster-lms' ),
			FeedbackScope::CATEGORY_END => __( 'Programme satisfaction survey', 'rooster-lms' ),
		};
		/* translators: 1: kind of survey ("Course satisfaction survey"), 2: programme (course category) name. */
		return '' === $programme ? $base : sprintf( __( '%1$s: %2$s', 'rooster-lms' ), $base, $programme );
	}

	public static function questions( FeedbackScope $level ): array {
		$satisfied = array( __( 'Very dissatisfied', 'rooster-lms' ), __( 'Very satisfied', 'rooster-lms' ) );
		$agree     = array( __( 'Strongly disagree', 'rooster-lms' ), __( 'Strongly agree', 'rooster-lms' ) );
		return match ( $level ) {
			FeedbackScope::CHAPTER => array(
				self::rating( __( 'How useful was this chapter for you?', 'rooster-lms' ), array( __( 'Not useful', 'rooster-lms' ), __( 'Very useful', 'rooster-lms' ) ), true ),
				self::rating( __( 'How clear was the material?', 'rooster-lms' ), array( __( 'Not clear', 'rooster-lms' ), __( 'Very clear', 'rooster-lms' ) ) ),
				self::comment( __( 'What was unclear or missing?', 'rooster-lms' ) ),
			),
			FeedbackScope::COURSE_END => array(
				self::rating( __( 'Overall, how satisfied are you with this course?', 'rooster-lms' ), $satisfied, true ),
				self::rating( __( 'The content was useful for me.', 'rooster-lms' ), $agree ),
				self::rating( __( 'The trainers explained the subject well.', 'rooster-lms' ), $agree ),
				self::rating( __( 'The course was well organised.', 'rooster-lms' ), $agree ),
				self::comment( __( 'What could we improve in this course?', 'rooster-lms' ) ),
			),
			FeedbackScope::MODULE_END => array(
				self::rating( __( 'Overall, how satisfied are you with this module?', 'rooster-lms' ), $satisfied, true ),
				self::rating( __( 'The module met its learning goals.', 'rooster-lms' ), $agree ),
				self::rating( __( 'The courses of the module fitted together well.', 'rooster-lms' ), $agree ),
				self::comment( __( 'What should we change in this module?', 'rooster-lms' ) ),
			),
			FeedbackScope::CATEGORY_END => array(
				self::rating( __( 'Overall, how satisfied are you with the programme?', 'rooster-lms' ), $satisfied, true ),
				self::rating( __( 'How likely are you to recommend this programme to a friend or colleague?', 'rooster-lms' ), array( __( 'Not at all likely', 'rooster-lms' ), __( 'Extremely likely', 'rooster-lms' ) ), false, true ),
				self::rating( __( 'The programme prepared me for what I need to do.', 'rooster-lms' ), $agree ),
				self::comment( __( 'What was the most valuable part of the programme?', 'rooster-lms' ) ),
				self::comment( __( 'What should we change?', 'rooster-lms' ) ),
			),
		};
	}

	public static function create( FeedbackScope $level, string $programme, bool $publish, Actor $actor ): int {
		if ( ! $actor->is_trusted() && ! user_can( $actor->user_id, FeedbackFormsPage::survey_cap() ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the quiz post type's create_posts capability.
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$post = wp_insert_post(
			array(
				'post_type'   => PostTypes::QUIZ,
				'post_status' => $publish ? 'publish' : 'draft',
				'post_title'  => self::title( $level, $programme ),
				'post_author' => max( 0, $actor->user_id ),
			),
			true
		);
		if ( ! is_int( $post ) || $post <= 0 ) {
			DomainError::raise( ErrorCode::DB );
		}
		$unit = Services::courses()->ensure_unit_for_post( $post );
		Services::courses()->sync_post_state( $post );
		Services::quizzes()->update_settings( $unit, new QuizSettings( mode: QuizMode::SURVEY ), $actor );
		Services::reset();
		$store = QuestionStore::open( $unit );
		foreach ( self::questions( $level ) as $attrs ) {
			$store->add( $attrs, '', 0, $actor );
		}
		Services::reset();
		return $unit;
	}

	private static function rating( string $text, array $labels, bool $required = false, bool $nps = false ): array {
		return array(
			'qtype'     => 'rating',
			'points'    => 0,
			'text'      => $text,
			'required'  => $required,
			'scale'     => array(
				'min' => $nps ? 0 : 1,
				'max' => $nps ? 10 : 5,
			),
			'lowLabel'  => $labels[0],
			'highLabel' => $labels[1],
			'nps'       => $nps,
		);
	}

	private static function comment( string $text ): array {
		return array(
			'qtype'  => 'essay',
			'points' => 0,
			'text'   => $text,
		);
	}
}
