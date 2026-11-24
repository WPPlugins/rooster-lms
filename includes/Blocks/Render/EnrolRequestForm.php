<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Admin\Request as AdminRequest;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Enrolment\EnrolRequests;
use RoosterLMS\Enrolment\RequestStatus;
use RoosterLMS\I18n\Format;
use RoosterLMS\Learn\LessonNav;
use RoosterLMS\UI\Assets;

defined( 'ABSPATH' ) || exit;

final class EnrolRequestForm {

	public const REQUEST  = 'rooster_lms_enrol_request';
	public const WITHDRAW = 'rooster_lms_enrol_request_withdraw';

	private static int $n = 0;

	public static function register(): void {
		add_action( 'admin_post_' . self::REQUEST, array( self::class, 'handle_request' ) );
		add_action( 'admin_post_' . self::WITHDRAW, array( self::class, 'handle_withdraw' ) );
		add_action( 'admin_post_nopriv_' . self::REQUEST, array( self::class, 'guest' ) );
		add_action( 'admin_post_nopriv_' . self::WITHDRAW, array( self::class, 'guest' ) );
	}

	public static function request_html( int $user_id, int $course_id, string $label ): string {
		Assets::enqueue_part( Assets::UI_FORM );
		$id     = 'rooster-lms-enrol-note-' . $course_id . '-' . ( ++self::$n );
		$latest = EnrolRequests::latest( $user_id, $course_id );
		$before = '';
		if ( null !== $latest && RequestStatus::REJECTED->value === (int) $latest['status'] ) {
			$before = '<p class="rooster-lms-enrol-request__answer" data-status="rejected">' . esc_html__( 'Your last request to join could not be accepted. You may ask again.', 'rooster-lms' );
			if ( '' !== (string) $latest['decision_note'] ) {
				$before .= '<br /><strong>' . esc_html__( 'Note from staff:', 'rooster-lms' ) . '</strong> ' . esc_html( (string) $latest['decision_note'] );
			}
			$before .= '</p>';
		}
		return $before
			. '<p class="rooster-lms-enrol-request__about">' . esc_html__( 'This course takes learners on approval: your request goes to the course team, and you get their answer by e-mail.', 'rooster-lms' ) . '</p>'
			. '<form class="rooster-lms-enrol-request" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. self::fields( self::REQUEST, $course_id )
			. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="' . esc_attr( $id ) . '">' . esc_html__( 'A note for the course team (optional)', 'rooster-lms' ) . '</label>'
			. '<textarea class="rooster-lms-textarea" id="' . esc_attr( $id ) . '" name="note" rows="3" maxlength="' . esc_attr( (string) EnrolRequests::NOTE_MAX ) . '"></textarea></p>'
			. '<p><button type="submit" class="rooster-lms-button wp-element-button">' . esc_html( $label ) . '</button></p></form>';
	}

	public static function requested_html( int $user_id, int $course_id ): string {
		$latest = EnrolRequests::latest( $user_id, $course_id );
		$when   = null === $latest ? '' : Format::date( (string) $latest['requested_at'] );
		$text   = '' !== $when
			/* translators: %s: the date of the request. */
			? sprintf( __( 'You asked to join on %s. Your request is waiting for approval: you will get the answer by e-mail.', 'rooster-lms' ), $when )
			: __( 'Your request to join is waiting for approval: you will get the answer by e-mail.', 'rooster-lms' );
		return '<p class="rooster-lms-enrol-request__answer" data-status="pending">' . esc_html( $text ) . '</p>'
			. '<form class="rooster-lms-enrol-request" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. self::fields( self::WITHDRAW, $course_id )
			. '<p><button type="submit" class="rooster-lms-button rooster-lms-button--outline wp-element-button">' . esc_html__( 'Withdraw the request', 'rooster-lms' ) . '</button></p></form>';
	}

	private static function fields( string $action, int $course_id ): string {
		return '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" />'
			. '<input type="hidden" name="course" value="' . esc_attr( (string) $course_id ) . '" />'
			. '<input type="hidden" name="back" value="' . esc_attr( Request::url( array(), array( LessonNav::SAID ) ) ) . '" />'
			. wp_nonce_field( $action, '_wpnonce', false, false );
	}

	public static function handle_request(): void {
		list( $course, $back ) = self::read( self::REQUEST );
		$note                  = AdminRequest::posted_textarea( 'note', EnrolRequests::NOTE_MAX );
		$said                  = '';
		try {
			EnrolRequests::request( get_current_user_id(), $course, $note );
			$said = 'requested';
		} catch ( DomainError $e ) {
			unset( $e );
		}
		self::back( $back, $said );
	}

	public static function handle_withdraw(): void {
		list( $course, $back ) = self::read( self::WITHDRAW );
		self::back( $back, EnrolRequests::withdraw( get_current_user_id(), $course ) ? 'withdrawn' : '' );
	}

	public static function guest(): void {
		$back = wp_get_referer();
		wp_safe_redirect( \RoosterLMS\Account\AccountUrls::login_url( is_string( $back ) && '' !== $back ? $back : home_url( '/' ) ) );
		exit;
	}

	private static function read( string $action ): array {
		if ( get_current_user_id() <= 0 ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		AdminRequest::check_referer( $action );
		$course = AdminRequest::posted_int( 'course' );
		if ( $course <= 0 ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$back = wp_validate_redirect( AdminRequest::posted_url( 'back' ), '' );
		if ( '' === $back ) {
			$back = \RoosterLMS\Routing\Urls::course_url( $course );
		}
		return array( $course, '' !== $back ? $back : home_url( '/' ) );
	}

	private static function back( string $back, string $said ): void {
		wp_safe_redirect( '' === $said ? $back : add_query_arg( LessonNav::SAID, $said, $back ) );
		exit;
	}
}
