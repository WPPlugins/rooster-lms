<?php

namespace RoosterLMS\Live\Lesson;

use RoosterLMS\Blocks\Request as BlocksRequest;
use RoosterLMS\Domain\Services;
use RoosterLMS\Live\JoinRoute;
use RoosterLMS\Live\Providers\LinkProvider;
use RoosterLMS\Live\RecordingKind;
use RoosterLMS\Live\SessionState;

defined( 'ABSPATH' ) || exit;

final class FrontRoutes {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'template_redirect', array( $this, 'serve' ), 0 );
	}

	public function serve(): void {
		$user  = get_current_user_id();
		$nonce = Links::token_arg( '_wpnonce' );
		if ( BlocksRequest::int( Links::MATERIAL ) > 0 ) {
			$this->answer( self::resolve_material( BlocksRequest::int( Links::MATERIAL ), $user, $nonce ) );
		} elseif ( BlocksRequest::int( Links::RECORDING ) > 0 ) {
			$this->answer( self::resolve_recording( BlocksRequest::int( Links::RECORDING ), $user, $nonce ) );
		} elseif ( BlocksRequest::int( Links::COURSE_FILE ) > 0 ) {
			$this->answer( self::resolve_course_file( BlocksRequest::int( Links::COURSE_FILE ), $user, $nonce ) );
		} elseif ( BlocksRequest::int( Links::SUBMISSION_FILE ) > 0 ) {
			$this->answer( self::resolve_submission_file( BlocksRequest::int( Links::SUBMISSION_FILE ), BlocksRequest::int( Links::SUBMISSION_FILE_ID ), $user, $nonce ) );
		} elseif ( BlocksRequest::int( Links::HOST ) > 0 ) {
			$this->answer( self::resolve_host( BlocksRequest::int( Links::HOST ), $user, $nonce, BlocksRequest::int( 'studio' ) > 0 ) );
		} elseif ( '' !== Links::token_arg( Links::GO ) ) {
			$this->answer( self::resolve_go( Links::token_arg( Links::GO ), $user ) );
		}
	}

	public static function resolve_material( int $material_id, int $user_id, string $nonce ): array {
		$out = self::none();
		if ( $user_id <= 0 ) {
			return self::login( $out );
		}
		$materials = Services::materials();
		$material  = $materials->get( $material_id );
		if ( null === $material || ! $materials->can_view( $material_id, $user_id ) ) {
			return $out;
		}
		if ( ! self::nonce_ok( $nonce, Links::NONCE_MATERIAL . $material_id ) ) {
			$out['status']   = 302;
			$out['redirect'] = Links::unit( $material->unit_id );
			return $out;
		}
		if ( ! $material->is_file() ) {
			$url = LinkProvider::clean_url( $material->url );
			$url = '' !== $url ? $url : esc_url_raw( $material->url, array( 'http', 'https' ) );
			if ( '' === $url ) {
				return $out;
			}
			$out['status']   = 302;
			$out['redirect'] = $url;
			$out['external'] = true;
			return $out;
		}
		$path = (string) get_attached_file( $material->attachment_id );
		if ( '' === $path || ! is_file( $path ) ) {
			return $out;
		}
		$type          = wp_check_filetype( $path );
		$out['status'] = 200;
		$out['file']   = $path;
		$out['mime']   = '' !== (string) $type['type'] ? (string) $type['type'] : (string) get_post_mime_type( $material->attachment_id );
		$out['name']   = wp_basename( $path );
		$out['inline'] = true;
		return $out;
	}

	public static function resolve_course_file( int $file_id, int $user_id, string $nonce ): array {
		$out     = self::none();
		$service = Services::course_files();
		$file    = $service->get( $file_id );
		if ( null === $file || ! $service->can_view( $file_id, $user_id ) ) {
			return $user_id <= 0 ? self::login( $out ) : $out;
		}
		if ( $user_id > 0 && ! self::nonce_ok( $nonce, Links::NONCE_COURSE_FILE . $file_id ) ) {
			$back            = \RoosterLMS\Routing\Urls::course_url( $file->course_id );
			$out['status']   = 302;
			$out['redirect'] = '' !== $back ? $back : home_url( '/' );
			return $out;
		}
		if ( ! $file->is_file() ) {
			$url = esc_url_raw( $file->url, array( 'http', 'https' ) );
			if ( '' === $url ) {
				return $out;
			}
			$out['status']   = 302;
			$out['redirect'] = $url;
			$out['external'] = true;
			return $out;
		}
		$path = (string) get_attached_file( $file->attachment_id );
		if ( '' === $path || ! is_file( $path ) ) {
			return $out;
		}
		$type          = wp_check_filetype( $path );
		$out['status'] = 200;
		$out['file']   = $path;
		$out['mime']   = '' !== (string) $type['type'] ? (string) $type['type'] : (string) get_post_mime_type( $file->attachment_id );
		$out['name']   = wp_basename( $path );
		$out['inline'] = true;
		return $out;
	}

	public static function resolve_submission_file( int $submission_id, int $attachment_id, int $user_id, string $nonce ): array {
		$out = self::none();
		if ( $user_id <= 0 ) {
			return self::login( $out );
		}
		$a = \RoosterLMS\Assessment\SubmissionFiles::resolve( $submission_id, $attachment_id, $user_id );
		if ( 200 !== $a['status'] ) {
			return $out;
		}
		if ( ! self::nonce_ok( $nonce, Links::NONCE_SUBMISSION_FILE . $submission_id . '_' . $attachment_id ) ) {
			$row             = Services::assignments()->get_row( $submission_id );
			$back            = (string) wp_get_referer();
			$back            = '' !== $back ? $back : Links::unit( (int) ( $row['unit_id'] ?? 0 ), (int) ( $row['course_id'] ?? 0 ) );
			$out['status']   = 302;
			$out['redirect'] = '' !== $back ? $back : home_url( '/' );
			return $out;
		}
		$out['status'] = 200;
		$out['file']   = $a['file'];
		$out['mime']   = $a['mime'];
		$out['name']   = $a['name'];
		$out['inline'] = false;
		return $out;
	}

	public static function resolve_recording( int $occurrence_id, int $user_id, string $nonce ): array {
		$out = self::none();
		if ( $user_id <= 0 ) {
			return self::login( $out );
		}
		$recording = Services::live_phases()->recording_for( $occurrence_id, $user_id );
		if ( null === $recording ) {
			return $out;
		}
		if ( ! self::nonce_ok( $nonce, Links::NONCE_RECORDING . $occurrence_id ) ) {
			$o               = Services::live_session_repo()->occurrence( $occurrence_id );
			$s               = null === $o ? null : Services::live_session_repo()->get( $o->session_id );
			$out['status']   = 302;
			$out['redirect'] = null === $s ? home_url( '/' ) : Links::session( $s );
			return $out;
		}
		if ( RecordingKind::FILE === $recording['kind'] ) {
			if ( '' === $recording['file'] || ! is_file( $recording['file'] ) ) {
				return $out;
			}
			$out['status'] = 200;
			$out['file']   = $recording['file'];
			$out['mime']   = '' !== $recording['mime'] ? $recording['mime'] : 'application/octet-stream';
			$out['name']   = wp_basename( $recording['file'] );
			$out['inline'] = true;
			return $out;
		}
		if ( RecordingKind::LINK === $recording['kind'] && '' !== $recording['url'] ) {
			$out['status']   = 302;
			$out['redirect'] = $recording['url'];
			$out['external'] = true;
			return $out;
		}
		if ( RecordingKind::UNIT === $recording['kind'] ) {
			$url = Links::unit( $recording['unit_id'] );
			if ( '' !== $url ) {
				$out['status']   = 302;
				$out['redirect'] = $url;
			}
		}
		return $out;
	}

	public static function resolve_host( int $session_id, int $user_id, string $nonce, bool $studio ): array {
		$out = self::none();
		if ( $user_id <= 0 ) {
			return self::login( $out );
		}
		$session = Services::live_session_repo()->get( $session_id );
		if ( null === $session || SessionState::ACTIVE !== $session->state || ! Services::live_visibility()->can_edit( $session, $user_id ) ) {
			return $out;
		}
		$back = Links::session( $session );
		if ( ! self::nonce_ok( $nonce, Links::NONCE_HOST . $session_id ) ) {
			$out['status']   = 302;
			$out['redirect'] = $back;
			return $out;
		}
		$url           = $studio ? \RoosterLMS\Live\Crypto::open( $session->studio_url_sealed ) : Services::live_sessions()->host_url( $session, $user_id );
		$url           = JoinRoute::target_url( $url );
		$out['status'] = 302;
		if ( '' === $url ) {
			$out['redirect'] = add_query_arg( JoinRoute::NOTICE_VAR, 'no_link', $back );
			return $out;
		}
		$out['redirect'] = $url;
		$out['external'] = true;
		return $out;
	}

	public static function resolve_go( string $token, int $user_id ): array {
		$out    = self::none();
		$parsed = Tokens::check_join( $token );
		if ( null === $parsed ) {
			return $out;
		}
		if ( $user_id <= 0 ) {
			$out['status']   = 302;
			$out['redirect'] = \RoosterLMS\Account\AccountUrls::login_url( add_query_arg( Links::GO, $token, home_url( '/' ) ) );
			return $out;
		}
		$session = Services::live_session_repo()->get( $parsed['session'] );
		if ( null === $session || SessionState::TRASHED === $session->state ) {
			return $out;
		}
		$out['status'] = 302;
		if ( $parsed['user'] !== $user_id ) {
			$out['redirect'] = add_query_arg( JoinRoute::NOTICE_VAR, 'forbidden', Links::session( $session ) );
			return $out;
		}
		$out['redirect'] = JoinRoute::url( $session );
		return $out;
	}

	private function answer( array $a ): void {
		nocache_headers();
		if ( '' !== $a['redirect'] ) {
			if ( $a['external'] ) {
				$host  = (string) wp_parse_url( $a['redirect'], PHP_URL_HOST );
				$allow = static function ( $hosts ) use ( $host ) {
					return array_merge( is_array( $hosts ) ? $hosts : array(), array( $host ) );
				};
				add_filter( 'allowed_redirect_hosts', $allow );
				wp_safe_redirect( \RoosterLMS\Admin\View::sign( $a['redirect'] ), 302, 'Rooster LMS' );
				remove_filter( 'allowed_redirect_hosts', $allow );
			} else {
				wp_safe_redirect( \RoosterLMS\Admin\View::sign( $a['redirect'] ), 302, 'Rooster LMS' );
			}
			exit;
		}
		if ( 200 === $a['status'] && '' !== $a['file'] ) {
			$range = isset( $_SERVER['HTTP_RANGE'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_RANGE'] ) ) : '';
			$head  = isset( $_SERVER['REQUEST_METHOD'] ) && 'HEAD' === strtoupper( sanitize_key( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) );
			$plan  = RangeStreamer::plan( (int) filesize( $a['file'] ), $range, $a['mime'], $a['name'], $a['inline'] );
			RangeStreamer::send( $a['file'], $plan, $head );
			exit;
		}
		wp_die( esc_html__( 'This file is not available.', 'rooster-lms' ), '', array( 'response' => 404 ) );
	}

	private static function nonce_ok( string $nonce, string $action ): bool {
		if ( ! wp_verify_nonce( $nonce, $action ) ) {
			return false;
		}
		return true;
	}

	private static function none(): array {
		return array(
			'status'   => 404,
			'redirect' => '',
			'external' => false,
			'file'     => '',
			'mime'     => '',
			'name'     => '',
			'inline'   => false,
		);
	}

	private static function login( array $out ): array {
		$back            = (string) wp_get_referer();
		$out['status']   = 302;
		$out['redirect'] = \RoosterLMS\Account\AccountUrls::login_url( '' !== $back ? $back : home_url( '/' ) );
		return $out;
	}
}
