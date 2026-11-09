<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Assessment\AttemptStatus;
use RoosterLMS\Assessment\PolicyLevel;
use RoosterLMS\Assessment\PolicyValues;
use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Content\Course;
use RoosterLMS\Content\Placement;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class PlacementPolicyBox {

	public const FIELD = 'rooster_lms_policy';

	public static function render( Course $course, array $items, array $quiz, array $modes, array $titles, bool $editable ): void {
		$placed = array();
		foreach ( $items as $placement ) {
			if ( ! empty( $quiz[ $placement->item->unit_id ] ) ) {
				$placed[] = $placement;
			}
		}
		if ( array() === $placed ) {
			return;
		}
		$ids = array_map( static fn( Placement $p ): int => $p->item->id, $placed );
		Services::policy_repo()->placements( $ids );
		$sealed = self::sealed( $course->id );
		$tz     = wp_timezone();
		echo '<div class="rooster-lms-exam-rules">';
		echo '<h3>' . esc_html__( 'Exam rules', 'rooster-lms' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'Per quiz in this course: the exam window, when learners see results, timing and retakes. Each setting inherits the quiz\'s own unless you change it here; organisations may change it for their learners unless you lock it.', 'rooster-lms' ) . '</p>';
		\RoosterLMS\UI\Assets::enqueue_part( \RoosterLMS\UI\Assets::UI_ACCORDION );
		foreach ( $placed as $placement ) {
			$item  = $placement->item;
			$title = (string) ( $titles[ $item->unit_id ]['title'] ?? '' );
			$mode  = $modes[ $item->unit_id ] ?? QuizMode::GRADED;
			$own   = PolicyForm::own( $item->id, 0, 0 );
			$base  = PolicyForm::base( $item, 0, 0, PolicyLevel::PLACEMENT );
			$eff   = Services::policy_resolver()->for_scope( $item->id, 0, 0 );
			$held  = $sealed[ $item->id ] ?? null;
			printf(
				'<details class="rooster-lms-placement-policy rooster-lms-acc" data-item="%1$d"%2$s><summary><strong>%3$s</strong> <span class="rooster-lms-muted">%4$s</span></summary>',
				(int) $item->id,
				$own['values']->is_empty() && 0 === $own['locks'] ? '' : ' data-overridden="1"',
				esc_html( '' !== $title ? $title : __( 'Quiz', 'rooster-lms' ) ),
				esc_html( PolicyForm::window_text( $eff->window, $tz ) . ' · ' . $eff->disclosure->label() )
			);
			if ( null !== $held ) {
				printf(
					'<p class="rooster-lms-sealed-line" data-sealed="%1$d">%2$s</p>',
					(int) $held['count'],
					esc_html(
						sprintf(
							/* translators: 1: number of attempts, 2: date and time of the next release. */
							_n( 'Results not released yet: %1$s attempt, next release %2$s.', 'Results not released yet: %1$s attempts, next release %2$s.', $held['count'], 'rooster-lms' ),
							number_format_i18n( $held['count'] ),
							QuizScreens::when( $held['next'] )
						)
					)
				);
			}
			if ( ! $mode->scores() ) {
				echo '<p class="description">' . esc_html__( 'A survey quiz is never timed and its answers are never withheld.', 'rooster-lms' ) . '</p>';
			}
			echo wp_kses( PolicyForm::warnings_html( Services::policies()->warnings( $item->id, 0, 0 ) ), Kses::admin() );
			if ( $editable ) {
				echo wp_kses( PolicyForm::fields_html( self::FIELD . '[' . $item->id . ']', 'rooster-lms-policy-' . $item->id, PolicyForm::PLACEMENT_FIELDS, $own['values'], $base, $tz, $own['locks'], true, PolicyLevel::PLACEMENT ), Kses::admin() );
			} else {
				self::readonly( $eff, $tz );
			}
			$links = array(
				'<a href="' . esc_url( AdminModule::page_url( AdminModule::RELEASE_SLUG, array( 'item' => $item->id ) ) ) . '">' . esc_html__( 'Preview results', 'rooster-lms' ) . '</a>',
			);
			if ( null !== $held ) {
				$links[] = '<a href="' . esc_url( AdminModule::page_url( AdminModule::RELEASE_SLUG, array( 'item' => $item->id ) ) . '#rooster-lms-release-now' ) . '">' . esc_html__( 'Release now…', 'rooster-lms' ) . '</a>';
			}
			$links[] = '<a href="' . esc_url( AdminModule::page_url( AdminModule::TIMING_SLUG, array( 'item' => $item->id ) ) ) . '">' . esc_html__( 'Timing report', 'rooster-lms' ) . '</a>';
			echo wp_kses( '<p class="rooster-lms-placement-links">' . implode( ' | ', $links ) . '</p>', Kses::admin() );
			echo '</details>';
		}
		echo '</div>';
	}

	private static function readonly( $eff, \DateTimeZone $tz ): void {
		$labels = PolicyForm::field_labels();
		echo '<dl class="rooster-lms-settings-readonly">';
		foreach ( PolicyForm::PLACEMENT_FIELDS as $field ) {
			$value = 'max_attempts' === $field ? ( $eff->max_attempts ?? 0 ) : $eff->{$field};
			$level = $eff->sources[ $field ] ?? PolicyLevel::BUILT_IN;
			printf(
				'<dt>%1$s</dt><dd>%2$s %3$s</dd>',
				esc_html( $labels[ $field ] ?? $field ),
				esc_html( PolicyForm::value_text( $field, $value, $tz ) ),
				wp_kses( PolicyForm::source_badge( $level instanceof PolicyLevel ? $level : PolicyLevel::BUILT_IN, in_array( $field, $eff->locks, true ) ), Kses::admin() )
			);
			if ( 'allow_back' === $field && $eff->back_locked ) {
				echo wp_kses( '<dd>' . PolicyForm::adaptive_note() . '</dd>', Kses::admin() );
			}
		}
		$fields = PolicyValues::extra_fields();
		foreach ( PolicyValues::extras_at( PolicyLevel::PLACEMENT ) as $key ) {
			if ( $fields[ $key ]['hidden'] ) {
				continue;
			}
			$level = $eff->sources[ $key ] ?? PolicyLevel::BUILT_IN;
			printf(
				'<dt>%1$s</dt><dd>%2$s %3$s</dd>',
				esc_html( $fields[ $key ]['label'] ),
				esc_html( PolicyForm::extra_text( $fields[ $key ], $eff->extra( $key ) ) ),
				wp_kses( PolicyForm::source_badge( $level instanceof PolicyLevel ? $level : PolicyLevel::BUILT_IN, in_array( $key, $eff->locks, true ) ), Kses::admin() )
			);
		}
		echo '</dl>';
	}

	public static function sealed( int $course_id ): array {
		$out = array();
		foreach ( Db::rows( 'SELECT item_id, COUNT(*) AS n, MIN(release_at) AS next FROM %i WHERE course_id = %d AND status IN (%d, %d) AND release_at IS NOT NULL AND released_at IS NULL GROUP BY item_id', Db::table( 'attempts' ), $course_id, AttemptStatus::GRADED->value, AttemptStatus::NEEDS_REVIEW->value ) as $row ) {
			$out[ (int) $row['item_id'] ] = array(
				'count' => (int) $row['n'],
				'next'  => (string) $row['next'],
			);
		}
		return $out;
	}

	public static function save( Course $course ): string {
		$posted = Request::posted_array( self::FIELD );
		if ( array() === $posted ) {
			return '';
		}
		$items = array();
		foreach ( Services::curriculum_repo()->placements_of_course( $course->id ) as $placement ) {
			$items[ $placement->item->id ] = $placement->item;
		}
		$units = Services::unit_repo()->get_many( array_map( static fn( $i ): int => $i->unit_id, $items ) );
		$actor = Actor::admin( get_current_user_id() );
		$tz    = wp_timezone();
		$key   = '';
		foreach ( $posted as $item_id => $raw ) {
			$item_id = absint( $item_id );
			$item    = $items[ $item_id ] ?? null;
			if ( null === $item || ! is_array( $raw ) || empty( $raw['present'] ) || ! isset( $units[ $item->unit_id ] ) || \RoosterLMS\Content\UnitType::QUIZ !== $units[ $item->unit_id ]->type ) {
				continue;
			}
			try {
				$own               = PolicyForm::own( $item_id, 0, 0 );
				list( $v, $locks ) = PolicyForm::parse( $raw, PolicyForm::PLACEMENT_FIELDS, $tz, $own['values'], PolicyLevel::PLACEMENT );
				Services::policies()->set( $item_id, 0, 0, $v, $locks, $actor );
			} catch ( DomainError $e ) {
				$key = '' === $key ? AdminPost::error_key( $e, PolicyForm::REASONS ) : $key;
			} catch ( DbError $e ) {
				$key = '' === $key ? \RoosterLMS\Domain\ErrorCode::DB->value : $key;
			}
		}
		return $key;
	}
}
