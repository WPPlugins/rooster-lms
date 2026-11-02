<?php

namespace RoosterLMS\Feedback;

use RoosterLMS\Admin\Questions\QuestionStore;
use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Assessment\QuizSettings;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Switcher;

defined( 'ABSPATH' ) || exit;

final class SelfAssessmentForm {

	public const PHASE_BEFORE = 1;

	public const PHASE_AFTER = 2;

	public const PHASES = array(
		'before' => self::PHASE_BEFORE,
		'after'  => self::PHASE_AFTER,
	);

	public const PREDICTED = 'predicted';

	public const KEYS = array(
		'predicted'  => array( self::PHASE_BEFORE, 'a83395ba-49d7-4112-bf81-bcf1cc856ac9' ),
		'difficulty' => array( self::PHASE_BEFORE, 'b3614706-999e-4e80-ac6a-3f4e29498ef0' ),
		'clarity'    => array( self::PHASE_AFTER, '3ce39c4f-9439-4a92-a31f-883edd4832a8' ),
		'fairness'   => array( self::PHASE_AFTER, 'fa290c12-e3ed-4c5a-b4f3-38f9b013340c' ),
		'effort'     => array( self::PHASE_AFTER, '47c8dfab-1778-4255-8275-846068d3baa5' ),
	);

	private const LOCK = 'rooster_lms_self_assessment_form';

	public static function slug_of( int $phase ): string {
		$slug = array_search( $phase, self::PHASES, true );
		return false === $slug ? '' : (string) $slug;
	}

	public static function key_of( string $uuid ): string {
		foreach ( self::KEYS as $key => $prompt ) {
			if ( strtolower( $uuid ) === $prompt[1] ) {
				return $key;
			}
		}
		return '';
	}

	public static function title(): string {
		return __( 'Self-assessment', 'rooster-lms' );
	}

	public static function questions(): array {
		return array(
			self::rating( 'predicted', __( 'Before the results: how much of the quiz did you think you answered right?', 'rooster-lms' ), __( 'None of it', 'rooster-lms' ), __( 'All of it', 'rooster-lms' ), 10, true ),
			self::rating( 'difficulty', __( 'How hard was this quiz for you?', 'rooster-lms' ), __( 'Very easy', 'rooster-lms' ), __( 'Very hard', 'rooster-lms' ) ),
			self::rating( 'clarity', __( 'How clear were the questions?', 'rooster-lms' ), __( 'Not clear', 'rooster-lms' ), __( 'Very clear', 'rooster-lms' ) ),
			self::rating( 'fairness', __( 'How fair was the quiz?', 'rooster-lms' ), __( 'Not fair', 'rooster-lms' ), __( 'Very fair', 'rooster-lms' ) ),
			self::rating( 'effort', __( 'How much effort did you put in?', 'rooster-lms' ), __( 'Very little', 'rooster-lms' ), __( 'A great deal', 'rooster-lms' ) ),
		);
	}

	public static function ensure(): FeedbackForm {
		$form = Services::feedback_repo()->quiz_end_form();
		if ( null !== $form ) {
			return $form;
		}
		Db::value( 'SELECT GET_LOCK( %s, 10 )', self::LOCK );
		try {
			Services::feedback_repo()->forget();
			$form = Services::feedback_repo()->quiz_end_form() ?? self::create();
		} finally {
			Db::value( 'SELECT RELEASE_LOCK( %s )', self::LOCK );
		}
		return $form;
	}

	private static function create(): FeedbackForm {
		$actor = Actor::system();
		$post  = Switcher::with(
			Names::default_language(),
			static function (): int {
				$blocks = array();
				foreach ( self::questions() as $attrs ) {
					$blocks[] = QuestionStore::block( QuestionStore::clean( $attrs, true ) );
				}
				$kses = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
				if ( $kses ) {
					kses_remove_filters();
				}
				try {
					$id = wp_insert_post(
						array(
							'post_type'    => PostTypes::QUIZ,
							'post_status'  => 'publish',
							'post_title'   => self::title(),
							'post_author'  => 0,
							'post_content' => wp_slash( serialize_blocks( $blocks ) ),
						),
						true
					);
				} finally {
					if ( $kses ) {
						kses_init_filters();
					}
				}
				return is_int( $id ) ? $id : 0;
			}
		);
		if ( ! is_int( $post ) || $post <= 0 ) {
			DomainError::raise( ErrorCode::DB );
		}
		$unit = Services::courses()->ensure_unit_for_post( $post );
		Services::courses()->sync_post_state( $post );
		Services::quizzes()->update_settings( $unit, new QuizSettings( mode: QuizMode::SURVEY ), $actor );
		Services::quiz_sync()->sync_post( $post, $actor );
		Services::unit_repo()->forget( array( $unit ) );
		Services::quiz_repo()->forget( $unit );
		$now = Clock::now();
		Db::query(
			'INSERT INTO %i (unit_id, org_id, course_id, category_id, scope, privacy, editable, position, state, created_by, created_at, updated_at) VALUES (%d, 0, 0, 0, %d, %d, 0, 0, %d, 0, %s, %s)',
			Db::table( 'feedback_forms' ),
			$unit,
			FeedbackScope::QUIZ_END,
			FeedbackPrivacy::CONFIDENTIAL->value,
			FeedbackForm::ACTIVE,
			$now,
			$now
		);
		$id = Db::insert_id();
		Services::feedback_repo()->forget();
		return new FeedbackForm( $id, $unit, 0, 0, FeedbackScope::QUIZ_END, FeedbackPrivacy::CONFIDENTIAL, false, 0, FeedbackForm::ACTIVE );
	}

	private static function rating( string $key, string $text, string $low, string $high, int $max = 5, bool $is_self = false ): array {
		return array(
			'uuid'      => self::KEYS[ $key ][1],
			'qtype'     => 'rating',
			'points'    => 0,
			'text'      => $text,
			'required'  => false,
			'scale'     => array(
				'min' => 1,
				'max' => $max,
			),
			'lowLabel'  => $low,
			'highLabel' => $high,
			'self'      => $is_self,
		);
	}
}
