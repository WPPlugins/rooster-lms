<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\BlockRegistry;
use RoosterLMS\Blocks\Context;
use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Learner;
use RoosterLMS\Blocks\Locks;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\PathMarkup;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Blocks\Said;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\AccessReason;
use RoosterLMS\Enrolment\StaffAccess;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Learn\LessonNav;
use RoosterLMS\Progress\ProgressStatus;
use RoosterLMS\Routing\Urls;

defined( 'ABSPATH' ) || exit;

final class EnrolButton {

	public static function attributes( array $attributes ): array {
		$out = array( 'coursePost' => isset( $attributes['coursePost'] ) ? max( 0, (int) $attributes['coursePost'] ) : 0 );
		foreach ( array( 'enrolLabel', 'startLabel', 'continueLabel' ) as $key ) {
			$out[ $key ] = isset( $attributes[ $key ] ) && is_scalar( $attributes[ $key ] ) ? sanitize_text_field( (string) $attributes[ $key ] ) : '';
		}
		return $out;
	}

	public static function state( int $user_id, int $course_id ): string {
		if ( $course_id <= 0 || ! Services::gate()->can_view_course( $user_id, $course_id )->allowed ) {
			return '';
		}
		if ( $user_id <= 0 ) {
			return 'guest';
		}
		if ( Learner::is_enrolled( $user_id, $course_id ) ) {
			if ( Services::gate()->launch_locked( $user_id, $course_id ) ) {
				return 'opens';
			}
			$snapshot = Learner::snapshot( $user_id, $course_id );
			if ( null !== $snapshot && ProgressStatus::COMPLETED === $snapshot->status ) {
				return 'completed';
			}
			if ( Services::gate()->offering_closed( $user_id, $course_id ) ) {
				return 'closed';
			}
			if ( true === Services::course_repo()->get( $course_id )?->is_archived() ) {
				return 'archived';
			}
			if ( array() !== Services::gate()->missing_prerequisites( $user_id, $course_id ) && null === Services::gate()->staff_access( $user_id, $course_id ) ) {
				return 'prerequisite';
			}
			if ( null === $snapshot || ( ProgressStatus::NOT_STARTED === $snapshot->status && 0 === $snapshot->percent ) ) {
				return 'start';
			}
			return 'continue';
		}
		$course = Services::course_repo()->get( $course_id );
		if ( null !== $course && $course->is_active() && null !== Services::gate()->staff_access( $user_id, $course_id ) ) {
			return 'start';
		}
		if ( null !== $course && $course->is_archived() ) {
			return 'retired';
		}
		if ( null !== $course && $course->is_active() && \RoosterLMS\Content\EnrolPolicy::APPROVAL === $course->enrol_policy ) {
			$why = \RoosterLMS\Enrolment\EnrolRequests::can_request( $user_id, $course_id );
			if ( \RoosterLMS\Enrolment\EnrolRequests::PENDING === $why ) {
				return 'requested';
			}
			if ( \RoosterLMS\Enrolment\EnrolRequests::OK === $why ) {
				return 'request';
			}
		}
		$enrol = Services::gate()->can_enrol( $user_id, $course_id );
		if ( $enrol->allowed ) {
			return 'enrol';
		}
		return AccessReason::LOCKED_PREREQUISITE === $enrol->reason ? 'prerequisite' : 'unavailable';
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$attributes = self::attributes( $attributes );
		$user_id    = get_current_user_id();
		$course_id  = Context::course_id( $attributes, $block );
		$state      = self::state( $user_id, $course_id );
		if ( '' === $state ) {
			return '';
		}
		if ( $user_id > 0 ) {
			Interactivity::no_page_cache();
		}
		$first     = Learner::outline( $course_id )->first();
		$first_url = null === $first ? '' : Urls::item_url( $course_id, $first->id );
		$context   = array(
			'courseId' => $course_id,
			'busy'     => false,
			'error'    => '',
			'startUrl' => add_query_arg( LessonNav::SAID, 'enrolled', '' !== $first_url ? $first_url : Request::url() ),
			'messages' => Interactivity::messages(),
		);
		$wrapper   = Markup::wrapper(
			'enrol-button',
			$block,
			array(
				'data-wp-interactive' => Interactivity::STORE,
				'data-course'         => $course_id,
				'data-state'          => $state,
			)
		);
		switch ( $state ) {
			case 'guest':
				$body = '<a class="rooster-lms-button wp-element-button" href="' . esc_url( \RoosterLMS\Account\AccountUrls::login_url( Request::url() ) ) . '">'
					. esc_html( self::label( $attributes['enrolLabel'], __( 'Log in to enrol', 'rooster-lms' ) ) ) . '</a>'
					. PathMarkup::guest( $course_id );
				break;
			case 'enrol':
				Interactivity::config();
				BlockRegistry::enqueue_view_module( 'enrol-button' );
				$body = '<button type="button" class="rooster-lms-button wp-element-button" data-wp-on--click="actions.enrol"'
					. ' data-wp-bind--aria-busy="context.busy" data-wp-bind--disabled="context.busy">'
					. esc_html( self::label( $attributes['enrolLabel'], __( 'Enrol now', 'rooster-lms' ) ) ) . '</button>'
					. '<p class="rooster-lms-message" aria-live="polite" data-wp-text="context.error"></p>';
				break;
			case 'start':
				$body = self::link( $first_url, self::label( $attributes['startLabel'], __( 'Start course', 'rooster-lms' ) ) );
				break;
			case 'continue':
				$url  = Urls::first_item_url( $course_id, $user_id );
				$body = self::link( '' !== $url ? $url : $first_url, self::label( $attributes['continueLabel'], __( 'Continue course', 'rooster-lms' ) ) );
				break;
			case 'completed':
				$body = '<p class="rooster-lms-done">' . esc_html__( 'You have completed this course.', 'rooster-lms' ) . '</p>'
					. self::link( $first_url, __( 'Review course', 'rooster-lms' ) );
				break;
			case 'prerequisite':
				$body = self::prerequisite( $user_id, $course_id, $attributes );
				break;
			case 'opens':
				$body = '<p class="rooster-lms-opens" data-reason="' . esc_attr( AccessReason::NOT_LAUNCHED->value ) . '">' . esc_html__( 'You are enrolled.', 'rooster-lms' ) . ' ' . esc_html( Locks::launch_reason( $course_id ) ) . '</p>';
				break;
			case 'closed':
				$body = '<p class="rooster-lms-ended" data-reason="' . esc_attr( AccessReason::OFFERING_CLOSED->value ) . '">' . esc_html__( 'This run of the course has ended: you can still read it, but nothing more can be completed or submitted.', 'rooster-lms' ) . '</p>'
					. self::link( $first_url, __( 'Review course', 'rooster-lms' ) );
				break;
			case 'archived':
				$body = '<p class="rooster-lms-ended" data-reason="' . esc_attr( AccessReason::COURSE_ARCHIVED->value ) . '">' . esc_html__( 'This course is archived: you can still read it, but nothing more can be completed or submitted.', 'rooster-lms' ) . '</p>'
					. self::link( $first_url, __( 'Review course', 'rooster-lms' ) );
				break;
			case 'retired':
				$body = '<p class="rooster-lms-unavailable" data-reason="' . esc_attr( AccessReason::COURSE_ARCHIVED->value ) . '">' . esc_html__( 'This course is archived: it takes no new learners.', 'rooster-lms' ) . '</p>';
				break;
			case 'request':
				$body = EnrolRequestForm::request_html( $user_id, $course_id, __( 'Ask to join', 'rooster-lms' ) );
				break;
			case 'requested':
				$body = EnrolRequestForm::requested_html( $user_id, $course_id );
				break;
			default:
				$body = '<p class="rooster-lms-unavailable">' . esc_html__( 'Ask your organisation for access.', 'rooster-lms' ) . '</p>';
		}
		$body = (string) apply_filters( 'rooster_lms_enrol_button_html', $body, $state, $course_id, $user_id );
		if ( 'guest' !== $state ) {
			$body = StaffAccess::notice( $user_id, $course_id ) . $body;
		}
		if ( ( 'start' === $state || 'continue' === $state ) && null !== Services::gate()->staff_access( $user_id, $course_id ) ) {
			$course = Services::course_repo()->get( $course_id );
			$body  .= null !== $course && $course->prereq_count > 0 ? PathMarkup::staff( $course_id, Switcher::current() ) : '';
		}
		return Said::arrival( $course_id ) . '<div ' . $wrapper . ' ' . wp_interactivity_data_wp_context( $context ) . '>' . $body . '</div>';
	}

	private static function prerequisite( int $user_id, int $course_id, array $attributes ): string {
		$lang = Switcher::current();
		if ( PathMarkup::is_staff( $user_id, $course_id ) ) {
			$note = PathMarkup::staff( $course_id, $lang );
			if ( '' !== $note ) {
				return $note;
			}
		}
		$path = Services::prerequisite_paths()->for_course( $user_id, $course_id, $lang );
		if ( ! PathMarkup::has_full( $path ) ) {
			$text = Locks::prerequisites_html( $user_id, $course_id, $lang );
			return '<p class="rooster-lms-prerequisite"><span class="rooster-lms-lock" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html__( 'Locked:', 'rooster-lms' ) . ' </span>'
				. ( '' !== $text ? $text : esc_html__( 'Complete the required courses first.', 'rooster-lms' ) ) . '</p>';
		}
		$label = Learner::is_enrolled( $user_id, $course_id )
			? self::label( (string) $attributes['startLabel'], __( 'Start course', 'rooster-lms' ) )
			: self::label( (string) $attributes['enrolLabel'], __( 'Enrol now', 'rooster-lms' ) );
		if ( PathMarkup::rendered( $course_id ) ) {
			$id = PathMarkup::note_id( $course_id );
			return self::disabled( $label, $id ) . '<p class="rooster-lms-prerequisite" id="' . esc_attr( $id ) . '"><span class="rooster-lms-lock" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html__( 'Locked:', 'rooster-lms' ) . ' </span>'
				. PathMarkup::sentence( $path ) . ' <a class="rooster-lms-why__link" href="#' . esc_attr( 'rooster-lms-path-' . $course_id ) . '">' . esc_html__( 'How to unlock this course', 'rooster-lms' ) . '</a></p>';
		}
		return self::disabled( $label, 'rooster-lms-path-' . $course_id . '-summary' ) . PathMarkup::full( $path, $lang );
	}

	private static function disabled( string $label, string $describedby ): string {
		return '<button type="button" class="rooster-lms-button wp-element-button is-disabled" aria-disabled="true" aria-describedby="' . esc_attr( $describedby ) . '">' . esc_html( $label ) . '</button>';
	}

	private static function link( string $url, string $label ): string {
		if ( '' === $url ) {
			return '<span class="rooster-lms-button wp-element-button is-disabled">' . esc_html( $label ) . '</span>';
		}
		return '<a class="rooster-lms-button wp-element-button" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
	}

	private static function label( string $custom, string $fallback ): string {
		return '' !== trim( $custom ) ? $custom : $fallback;
	}
}
