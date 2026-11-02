<?php

namespace RoosterLMS\Live\MaterialQr;

use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\Notices;
use RoosterLMS\Admin\Request;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Live\Lesson\Links;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\Session;

defined( 'ABSPATH' ) || exit;

final class QrActions {

	public const TOGGLE = 'rooster_lms_material_qr';

	public const IMAGE = 'rooster_lms_qr_image';

	public function register(): void {
		add_action( 'admin_post_' . self::TOGGLE, array( $this, 'toggle' ) );
		add_action( 'admin_post_' . self::IMAGE, array( $this, 'image' ) );
	}

	public static function image_url( string $which, string $kind, int $id, string $format ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::IMAGE,
					'qr'     => $which,
					'kind'   => $kind,
					'id'     => $id,
					'format' => $format,
				),
				admin_url( 'admin-post.php' )
			),
			self::IMAGE
		);
	}

	public static function class_note( Session $s, Occurrence $o ): string {
		$until = $o->end()->getTimestamp() + \RoosterLMS\Attendance\AttendanceService::CHECKIN_WINDOW_MIN * 60;
		$zone  = null;
		try {
			$zone = new \DateTimeZone( '' !== $s->timezone ? $s->timezone : 'UTC' );
		} catch ( \Exception $e ) {
			unset( $e );
		}
		return sprintf(
			/* translators: %s: a time, e.g. "17:30". */
			__( 'Project this code; learners scan it to open today\'s material and to be marked present until %s.', 'rooster-lms' ),
			(string) wp_date( (string) get_option( 'time_format', 'H:i' ), $until, $zone )
		);
	}

	public static function class_target( int $occurrence_id, int $user_id ): ?array {
		$o = $occurrence_id > 0 ? Services::live_session_repo()->occurrence( $occurrence_id ) : null;
		$s = null === $o || $o->is_cancelled() ? null : Services::live_session_repo()->get( $o->session_id );
		if ( null === $s || null === $o || $user_id <= 0 || ! Services::live_visibility()->can_edit( $s, $user_id ) ) {
			return null;
		}
		return array( Links::checkin( $s, Services::attendance()->checkin_token( $o->id ) ), $s, $o );
	}

	public function toggle(): void {
		Request::check_referer( AdminPost::nonce_action( self::TOGGLE ) );
		$id   = Request::posted_id();
		$back = wp_validate_redirect( Request::posted_url( AdminPost::BACK_FIELD ), admin_url() );
		$kind = MaterialQrKind::from_slug( Request::posted_key( 'kind' ) );
		if ( get_current_user_id() <= 0 || null === $kind ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		try {
			$on = '1' === Request::posted_key( 'on' );
			( new MaterialQrService() )->set( $kind, $id, $on, AdminPost::actor() );
			$key = 'w2_saved';
		} catch ( DomainError $e ) {
			$key = AdminPost::error_key( $e );
		}
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( Notices::url( $back, $key ) ) );
		exit;
	}

	public function image(): void {
		Request::check_referer( self::IMAGE );
		$which  = Request::posted_key( 'qr' );
		$kind   = Request::posted_key( 'kind' );
		$id     = Request::posted_int( 'id' );
		$format = Request::posted_key( 'format' );

		$user = get_current_user_id();
		if ( ! in_array( $format, array( 'png', 'svg', 'show' ), true ) ) {
			$format = 'show';
		}
		$target = null;
		if ( 'c' === $which && 'occurrence' === $kind ) {
			$class = self::class_target( $id, $user );
			if ( null !== $class ) {
				$title  = Services::live_session_repo()->title( $class[1] );
				$target = array( $class[0], '' !== $title ? $title : __( 'Check-in code', 'rooster-lms' ), self::class_note( $class[1], $class[2] ), 'class-qr-' . $id );
			}
		} elseif ( 'm' === $which && null !== MaterialQrKind::from_slug( $kind ) ) {
			$k       = MaterialQrKind::from_slug( $kind );
			$service = new MaterialQrService();
			$row     = $service->get( $k, $id );
			if ( null !== $row && $row['active'] && $service->can_manage( $k, $id, $user ) ) {
				$target = array( MaterialQrService::url( $row['code'] ), __( 'Scan to open the material', 'rooster-lms' ), __( 'Scan this code with your phone or tablet to open the material. A scan during the session also marks you present.', 'rooster-lms' ), 'material-qr-' . $row['code'] );
			}
		}
		if ( null === $target ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		if ( 'show' === $format ) {
			QrImage::show( $target[0], $target[1], $target[2] );
		}
		QrImage::download( $target[0], $format, $target[3], $target[1] );
	}
}
