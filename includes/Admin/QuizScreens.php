<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Admin\Tables\QuizzesTable;
use RoosterLMS\Assessment\QuestionType;
use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Assessment\VersionChange;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\Unit;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Names;
use RoosterLMS\UI\Admin\Tabs;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class QuizScreens {

	public const CAP = 'edit_rooster_quizzes';

	public const CHOOSER_LIMIT = 200;

	public static function requested(): ?Unit {
		$unit_id = Request::int( 'quiz' );
		if ( $unit_id <= 0 ) {
			return null;
		}
		return self::require_quiz( $unit_id );
	}

	public static function require_quiz( int $unit_id ): Unit {
		$unit = Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null;
		if ( null === $unit || UnitType::QUIZ !== $unit->type ) {
			wp_die( esc_html__( 'That quiz does not exist.', 'rooster-lms' ), '', array( 'response' => 404 ) );
		}
		if ( (int) $unit->home_post_id <= 0 || ! current_user_can( 'edit_post', (int) $unit->home_post_id ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage this quiz.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		return $unit;
	}

	public static function title( Unit $unit ): string {
		$post_id = self::post_in_language( $unit );
		$title   = $post_id > 0 ? wp_strip_all_tags( Services::posts()->title( $post_id ) ) : '';
		/* translators: %d: quiz ID. */
		return '' !== trim( $title ) ? $title : sprintf( __( 'Quiz #%d', 'rooster-lms' ), $unit->id );
	}

	public static function post_in_language( Unit $unit ): int {
		if ( Names::display_language() === Names::default_language() ) {
			return (int) $unit->home_post_id;
		}
		$post_id = Services::posts()->for_objects( ObjectType::UNIT, array( $unit->id ), Names::display_language() )[ $unit->id ] ?? 0;
		return $post_id > 0 ? $post_id : (int) $unit->home_post_id;
	}

	public static function question_texts( int $unit_id, int $length = 80 ): array {
		$pinned = array();
		foreach ( Services::quiz_repo()->questions( $unit_id, false ) as $q ) {
			if ( $q['version_id'] > 0 ) {
				$pinned[ $q['id'] ] = $q['version_id'];
			}
		}
		$out = array();
		foreach ( array() === $pinned ? array() : Services::quiz_repo()->displays( $unit_id, $pinned, Names::display_language() ) as $question_id => $display ) {
			$out[ (int) $question_id ] = self::excerpt( $display->text, $length );
		}
		return $out;
	}

	public static function excerpt( string $html, int $length = 80 ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		return mb_strlen( $text ) > $length ? rtrim( mb_substr( $text, 0, max( 1, $length - 1 ) ) ) . '…' : $text;
	}

	public static function strip_html( Unit $unit, string $page, array $extra = array() ): string {
		$tabs = array();
		foreach ( array(
			'attempts'          => array( AdminModule::ATTEMPTS_SLUG, __( 'Attempts', 'rooster-lms' ) ),
			'question_versions' => array( AdminModule::VERSIONS_SLUG, __( 'Question versions', 'rooster-lms' ) ),
			'regrade'           => array( AdminModule::REGRADE_SLUG, __( 'Regrade', 'rooster-lms' ) ),
			'reevaluate'        => array( AdminModule::REEVALUATE_SLUG, __( 'Re-evaluate', 'rooster-lms' ) ),
			'quiz_answers'      => array( AdminModule::ANSWERS_SLUG, __( 'Answers', 'rooster-lms' ) ),
		) as $key => $tab ) {
			$tabs[ $key ] = array(
				'label' => $tab[1],
				'url'   => AdminModule::page_url( $tab[0], array( 'quiz' => $unit->id ) ),
				'pin'   => false,
			);
		}
		$tabs += $extra;
		return Tabs::strip_html(
			$page,
			$tabs,
			$page,
			array(
				'arg'   => 'page',
				'pin'   => false,
				'label' => __( 'Quiz screens', 'rooster-lms' ),
			)
		);
	}

	public static function edit_action( Unit $unit ): string {
		$post = self::post_in_language( $unit );
		$edit = get_edit_post_link( current_user_can( 'edit_post', $post ) ? $post : (int) $unit->home_post_id, 'raw' );
		if ( ! is_string( $edit ) || '' === $edit ) {
			return '';
		}
		return Ui::button(
			__( 'Edit the quiz', 'rooster-lms' ),
			'outline',
			array(
				'href' => $edit,
				'size' => 'sm',
			)
		);
	}

	public static function chooser( string $slug ): string {
		$screen = (int) array_search( $slug, QuizzesTable::SCREENS, true );
		return DataTable::render( new QuizzesTable( $screen > 0 ? $screen : 1 ) );
	}

	public static function names( array $user_ids ): array {
		$user_ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() !== $user_ids ) {
			cache_users( $user_ids );
		}
		$out = array();
		foreach ( $user_ids as $id ) {
			$user = get_userdata( $id );
			/* translators: %d: user ID. */
			$out[ $id ] = $user instanceof \WP_User ? (string) $user->display_name : sprintf( __( 'Deleted user #%d', 'rooster-lms' ), $id );
		}
		return $out;
	}

	public static function score( ?float $pct ): string {
		if ( null === $pct ) {
			return '—';
		}
		/* translators: %s: a number, e.g. 33. Keep the double percent sign: it prints one percent sign. */
		return sprintf( __( '%s%%', 'rooster-lms' ), number_format_i18n( $pct, abs( $pct - round( $pct ) ) < 0.005 ? 0 : 2 ) );
	}

	public static function pass_mark( QuizMode $mode, ?int $pass_percent ): string {
		if ( ! $mode->decides_result() ) {
			return '—';
		}
		return null === $pass_percent ? __( 'Any submitted attempt passes', 'rooster-lms' ) : Format::percent( $pass_percent );
	}

	public static function reason( string $code, ?QuestionType $from = null, ?QuestionType $to = null ): string {
		return match ( $code ) {
			'essay' => __( 'essays are graded by hand', 'rooster-lms' ),
			'type_changed' => self::type_change( $from, $to ),
			'options_differ' => __( 'the options are not the same two options', 'rooster-lms' ),
			'gap_count' => __( 'only a question with one gap converts to or from a short answer', 'rooster-lms' ),
			'several_options' => __( 'the learner chose several options', 'rooster-lms' ),
			'option_removed' => __( 'the option the learner chose was removed', 'rooster-lms' ),
			'no_key' => __( 'the current version has no correct answer to grade with', 'rooster-lms' ),
			'pending' => __( 'the answer is still waiting to be graded', 'rooster-lms' ),
			default =>__( 'the answer cannot be mapped to the current version', 'rooster-lms' ),
		};
	}

	private static function type_change( ?QuestionType $from, ?QuestionType $to ): string {
		if ( null !== $from && null !== $to ) {
			/* translators: 1: type before (e.g. Ordering), 2: type after (e.g. Matching). */
			return sprintf( __( 'the type changed from %1$s to %2$s', 'rooster-lms' ), $from->label(), $to->label() );
		}
		if ( null !== $to ) {
			/* translators: %s: current question type. */
			return sprintf( __( 'the type changed to %s', 'rooster-lms' ), $to->label() );
		}
		return __( 'the question type changed', 'rooster-lms' );
	}

	public static function changes( array $slugs ): string {
		$labels = array();
		foreach ( VersionChange::cases() as $case ) {
			if ( in_array( $case->slug(), $slugs, true ) ) {
				$labels[] = $case->label();
			}
		}
		return array() === $labels ? __( 'First version', 'rooster-lms' ) : implode( ', ', $labels );
	}

	public static function when( ?string $utc ): string {
		$text = Format::datetime( $utc );
		return '' === $text ? '—' : $text;
	}
}
