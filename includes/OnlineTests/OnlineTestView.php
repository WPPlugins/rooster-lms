<?php

namespace RoosterLMS\OnlineTests;

use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\QuizMarkup;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Domain\Services;
use RoosterLMS\Learn\Front;
use RoosterLMS\Routing\RouteContext;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class OnlineTestView {

	public const NAME = 'online-test';

	public const SHORTCODE = 'rooster_lms_online_test';

	public static function attributes( array $attributes ): array {
		return array( 'quizPost' => isset( $attributes['quizPost'] ) ? max( 0, (int) $attributes['quizPost'] ) : 0 );
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$a    = self::attributes( $attributes );
		$unit = self::unit( $a['quizPost'], $block );
		if ( $unit <= 0 ) {
			return '';
		}
		return self::view( $unit, $block, true );
	}

	public static function intercept( array $attributes, ?\WP_Block $block ): ?string {
		$tests  = Services::online_tests();
		$course = $tests->course_id();
		if ( $course <= 0 ) {
			return null;
		}
		$given = $attributes['coursePost'] > 0 ? Services::courses()->resolve_post( $attributes['coursePost'] ) : 0;
		if ( $attributes['coursePost'] > 0 && $given !== $course ) {
			return null;
		}
		$route = RouteContext::course_id();
		if ( 0 === $given && $route > 0 && $route !== $course ) {
			return null;
		}
		$unit = self::unit( $attributes['quizPost'], $block );
		if ( $unit <= 0 || ! $tests->is_online( $unit ) ) {
			return null;
		}
		$user = get_current_user_id();
		if ( $user > 0 && $tests->enrolled( $user ) && ( $given === $course || $route === $course ) ) {
			return null;
		}
		return self::view( $unit, $block, false );
	}

	public static function view( int $unit_id, ?\WP_Block $block, bool $own ): string {
		$tests = Services::online_tests();
		$item  = $tests->item_for_unit( $unit_id );
		$user  = get_current_user_id();
		$name  = $own ? self::NAME : 'quiz';
		if ( null === $item ) {
			if ( $tests->can_manage( $unit_id, $user ) ) {
				return '<div ' . Markup::wrapper( $name, $block, array( 'data-state' => 'off' ) ) . '>' . Ui::notice( __( 'This quiz is not available as an online test. Switch on "Available as an online test" in the quiz block or the quiz editor.', 'rooster-lms' ), 'warning' ) . '</div>';
			}
			return '';
		}
		$settings  = Services::quizzes()->settings( $unit_id );
		$questions = count( Services::quiz_repo()->questions( $unit_id ) );
		$title     = self::title( $unit_id );
		$head      = '' === $title ? '' : '<h2 class="rooster-lms-online-test__title">' . esc_html( $title ) . '</h2>';
		if ( $user <= 0 ) {
			return '<div ' . Markup::wrapper( $name, $block, array( 'data-state' => 'guest' ) ) . '>' . $head . QuizMarkup::intro( $settings, $questions )
				. Markup::login_prompt( __( 'Online tests are for registered users. Log in to take this test.', 'rooster-lms' ) ) . '</div>';
		}
		Interactivity::no_page_cache();
		if ( $tests->enrolled( $user ) ) {
			$attrs = array(
				'quizPost'   => (int) self::home_post( $unit_id ),
				'coursePost' => (int) ( Services::course_repo()->get( $item->course_id )?->home_post_id ?? 0 ),
			);
			$quiz  = \RoosterLMS\Blocks\BlockRegistry::is_registered( 'quiz' )
				? render_block(
					array(
						'blockName'    => 'rooster-lms/quiz',
						'attrs'        => $attrs,
						'innerHTML'    => '',
						'innerContent' => array(),
						'innerBlocks'  => array(),
					)
				)
				: \RoosterLMS\Blocks\Render\Quiz::render( $attrs );
			return $own ? '<div ' . Markup::wrapper( $name, $block, array( 'data-state' => 'quiz' ) ) . '>' . $head . $quiz . '</div>' : $quiz;
		}
		if ( 0 === $questions ) {
			return '<div ' . Markup::wrapper( $name, $block, array( 'data-state' => 'unavailable' ) ) . '>' . $head . Markup::notice( __( 'This quiz has no questions yet.', 'rooster-lms' ) ) . '</div>';
		}
		Front::enqueue( self::NAME );
		$config = Front::config(
			array(
				'unit' => $unit_id,
				'i18n' => array(
					'starting' => __( 'Starting…', 'rooster-lms' ),
					'failed'   => __( 'The test could not start. Please try again.', 'rooster-lms' ),
				),
			)
		);
		return '<div ' . Markup::wrapper(
			$name,
			$block,
			array(
				'data-state'       => 'join',
				'data-rl-online'   => (string) wp_json_encode( $config ),
				'data-online-item' => $item->id,
				'data-online-quiz' => $unit_id,
				'class'            => $own ? '' : 'rooster-lms-online-test',
			)
		) . '>' . $head . QuizMarkup::intro( $settings, $questions )
			. '<p class="rooster-lms-quiz__actions">' . Ui::button( __( 'Start test', 'rooster-lms' ), 'primary', array( 'data-rl-online-start' => '1' ) ) . '</p>'
			. '<p class="rooster-lms-message" role="alert" aria-live="assertive" data-rl-online-msg></p></div>';
	}

	public static function unit( int $quiz_post, ?\WP_Block $block ): int {
		if ( $quiz_post > 0 ) {
			return Services::courses()->resolve_unit_post( $quiz_post );
		}
		if ( RouteContext::unit_id() > 0 ) {
			return RouteContext::unit_id();
		}
		$post_id = null !== $block && isset( $block->context['postId'] ) ? absint( $block->context['postId'] ) : (int) get_the_ID();
		return $post_id > 0 && PostTypes::QUIZ === get_post_type( $post_id ) ? Services::courses()->resolve_unit_post( $post_id ) : 0;
	}

	private static function home_post( int $unit_id ): int {
		return (int) ( Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ]?->home_post_id ?? 0 );
	}

	private static function title( int $unit_id ): string {
		$post = (int) ( Services::posts()->for_objects( \RoosterLMS\Content\ObjectType::UNIT, array( $unit_id ) )[ $unit_id ] ?? 0 );
		return $post > 0 ? wp_strip_all_tags( Services::posts()->title( $post ) ) : '';
	}
}
