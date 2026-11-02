<?php

namespace RoosterLMS\Live\Lesson;

use RoosterLMS\Content\Course;
use RoosterLMS\Content\CourseSettings;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\Delivery;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Live\Crypto;
use RoosterLMS\Live\Placement;
use RoosterLMS\Live\Schedule;
use RoosterLMS\Live\SessionState;

defined( 'ABSPATH' ) || exit;

final class Editions {

	public static function next( int $course_id, string $title, int $shift_days, Actor $actor ): array {
		$course = Services::course_repo()->get( $course_id );
		$post   = null === $course ? null : get_post( $course->home_post_id );
		if ( null === $course || ! $post instanceof \WP_Post ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( ! $actor->is_trusted() && ( $actor->is_learner() || ! Services::live_visibility()->can_edit_course( $course_id, $actor->user_id ) || ! Users::can( $actor->user_id, 'edit_rooster_courses' ) ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$new_post = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => PostTypes::COURSE,
					'post_status'  => 'draft',
					'post_title'   => '' !== trim( $title ) ? sanitize_text_field( $title ) : $post->post_title,
					'post_content' => $post->post_content,
					'post_excerpt' => $post->post_excerpt,
					'post_author'  => $actor->user_id > 0 ? $actor->user_id : (int) $post->post_author,
					'menu_order'   => $post->menu_order,
				)
			),
			true
		);
		if ( is_wp_error( $new_post ) || (int) $new_post <= 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'course' ) );
		}
		$new_post = (int) $new_post;
		foreach ( get_object_taxonomies( PostTypes::COURSE ) as $taxonomy ) {
			$terms = wp_get_object_terms( $post->ID, $taxonomy, array( 'fields' => 'ids' ) );
			if ( is_array( $terms ) && array() !== $terms ) {
				wp_set_object_terms( $new_post, array_map( 'intval', $terms ), $taxonomy );
			}
		}
		$thumb = (int) get_post_thumbnail_id( $post->ID );
		if ( $thumb > 0 ) {
			set_post_thumbnail( $new_post, $thumb );
		}
		$new_id = Services::courses()->ensure_course_for_post( $new_post );
		if ( $new_id <= 0 ) {
			wp_delete_post( $new_post, true );
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'course' ) );
		}
		$made = array();
		try {
			$live = self::fill( $course, $new_id, $shift_days, $actor, $made );
		} catch ( \Throwable $e ) {
			self::discard( $new_post, $made );
			throw $e;
		}
		do_action( 'rooster_lms_course_edition_created', $new_id, $course_id, $actor->user_id );
		return array(
			'course_id' => $new_id,
			'post_id'   => $new_post,
			'edit_url'  => (string) get_edit_post_link( $new_post, 'raw' ),
			'live'      => $live,
		);
	}

	private static function fill( Course $course, int $new_id, int $shift_days, Actor $actor, array &$made ): int {
		$course_id = $course->id;
		$system    = Actor::system();
		Services::courses()->update_settings( $new_id, new CourseSettings( $course->visibility, $course->enrol_policy, $course->completion_rule, $course->completion_percent, $course->sequential, $course->certificate_tpl_id ), $system );
		if ( Delivery::SELF_PACED !== $course->delivery || $course->venue_id > 0 || $course->capacity > 0 ) {
			Services::delivery()->set( $new_id, $course->delivery, $course->venue_id, $course->capacity, $system );
		}
		Services::course_links()->set_edition_of( $new_id, $course_id, $system );
		$staff = array();
		foreach ( Services::course_staff()->for_course( $course_id ) as $user_id => $role ) {
			$staff[] = array( (int) $user_id, $role );
		}
		if ( array() !== $staff ) {
			Services::course_staff()->replace( $new_id, $staff, $system );
		}
		$live = self::curriculum( $course_id, $new_id, $shift_days, $actor, $made );
		if ( $course->attendance_required ) {
			AttendanceRules::set_course( $new_id, true, $system );
		}
		return $live;
	}

	private static function curriculum( int $from, int $to, int $shift_days, Actor $actor, array &$made ): int {
		$outline  = Services::curriculum_repo()->outline( $from );
		$system   = Actor::system();
		$sections = array();
		foreach ( $outline->sections as $section ) {
			$sections[ $section->id ] = Services::curriculum()->add_section( $to, $section->title, $system )->id;
		}
		$units = Services::unit_repo()->get_many( array_map( static fn( $item ): int => $item->unit_id, $outline->items ) );
		$live  = 0;
		foreach ( $outline->items as $item ) {
			$unit    = $units[ $item->unit_id ] ?? null;
			$section = null === $item->section_id ? null : ( $sections[ $item->section_id ] ?? null );
			if ( null !== $unit && UnitType::LIVE === $unit->type ) {
				if ( self::copy_live( $item->unit_id, $from, $to, (int) $section, $shift_days, $actor, $made ) ) {
					++$live;
				}
				continue;
			}
			$map = Services::curriculum()->add_units( $to, array( $item->unit_id ), $section, $system );
			$new = (int) ( $map[ $item->unit_id ] ?? 0 );
			if ( $new > 0 ) {
				Services::curriculum()->set_item_flags( $new, $item->is_required, $item->is_preview, $system );
				Services::curriculum()->set_item_rules( $new, $item->rules, $system );
			}
		}
		return $live;
	}

	private static function copy_live( int $unit_id, int $from, int $to, int $section, int $shift_days, Actor $actor, array &$made ): bool {
		$source = null;
		foreach ( Services::live_session_repo()->for_unit( $unit_id ) as $session ) {
			if ( Placement::LESSON === $session->placement && SessionState::TRASHED !== $session->state && $session->course_id === $from ) {
				$source = $session;
			}
		}
		if ( null === $source ) {
			return false;
		}
		$starts = '';
		if ( $shift_days > 0 && null !== $source->starts_local ) {
			$tz     = Schedule::is_zone( $source->timezone ) ? $source->timezone : 'UTC';
			$starts = ( new \DateTimeImmutable( $source->starts_local, new \DateTimeZone( $tz ) ) )->modify( '+' . $shift_days . ' days' )->format( 'Y-m-d H:i:s' );
		}
		$input = array(
			'placement'       => Placement::LESSON->slug(),
			'course_id'       => $to,
			'section_id'      => $section,
			'title'           => Services::live_session_repo()->title( $source ),
			'provider'        => NextLesson::copy_provider( $source ),
			'timezone'        => $source->timezone,
			'starts_local'    => $starts,
			'duration_min'    => $source->duration_min,
			'rrule'           => '' === $starts ? '' : $source->rrule,
			'join_before_min' => $source->join_before_min,
			'password'        => $source->password,
			'venue_id'        => $source->venue_id,
			'delivery'        => $source->delivery->slug(),
			'capacity'        => $source->capacity,
			'stream_url'      => Crypto::open( $source->stream_url_sealed ),
			'studio_url'      => Crypto::open( $source->studio_url_sealed ),
			'certificate_tpl'     => null === $source->certificate_tpl_id ? '' : (string) $source->certificate_tpl_id,
			'certificate_rule'    => $source->certificate_rule->slug(),
			'certificate_min_pct' => $source->certificate_min_pct,
			'provider_input'  => NextLesson::copy_input( $source, 'edition' ),
		);
		try {
			$made[] = Services::live_sessions()->create( $input, $actor )->id;
		} catch ( DomainError $e ) {
			if ( 'rrule' !== ( $e->data['field'] ?? '' ) ) {
				throw $e;
			}
			$input['rrule'] = '';
			$made[]         = Services::live_sessions()->create( $input, $actor )->id;
		}
		return true;
	}

	private static function discard( int $post_id, array $sessions ): void {
		foreach ( $sessions as $session_id ) {
			$session = Services::live_session_repo()->get( $session_id );
			if ( null === $session ) {
				continue;
			}
			$lesson = $session->unit_id > 0 ? (int) ( Services::posts()->for_objects( ObjectType::UNIT, array( $session->unit_id ) )[ $session->unit_id ] ?? 0 ) : 0;
			try {
				Services::live_sessions()->trash( $session_id, Actor::system() );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
			if ( $lesson > 0 ) {
				wp_delete_post( $lesson, true );
			}
		}
		wp_delete_post( $post_id, true );
	}
}
