<?php

namespace RoosterLMS\Live;

use RoosterLMS\Blocks\Request as BlocksRequest;
use RoosterLMS\Core\Clock;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;

defined( 'ABSPATH' ) || exit;

final class IcsRoute {

	public const VAR = 'rl_live_ics';

	public const NONCE = 'rooster_lms_live_ics_';

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'template_redirect', array( $this, 'serve' ), 0 );
	}

	public static function url( Session $s, int $occurrence_id = 0 ): string {
		$args = array( self::VAR => $s->id );
		if ( $occurrence_id > 0 ) {
			$args[ JoinRoute::OCCURRENCE_VAR ] = $occurrence_id;
		}
		$args['_wpnonce'] = wp_create_nonce( self::NONCE . $s->id );
		return add_query_arg( $args, home_url( '/' ) );
	}

	public function serve(): void {
		$session_id = BlocksRequest::int( self::VAR );
		if ( $session_id <= 0 ) {
			return;
		}
		$answer = self::resolve( $session_id, BlocksRequest::int( JoinRoute::OCCURRENCE_VAR ), get_current_user_id(), BlocksRequest::key( '_wpnonce' ) );
		nocache_headers();
		if ( '' !== $answer['redirect'] ) {
			wp_safe_redirect( \RoosterLMS\Admin\View::sign( $answer['redirect'] ), 302, 'Rooster LMS' );
			exit;
		}
		if ( 200 !== $answer['status'] ) {
			wp_die( esc_html__( 'Live session not found.', 'rooster-lms' ), '', array( 'response' => (int) $answer['status'] ) );
		}
		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $answer['filename'] . '"' );
		header( 'Cache-Control: no-store, private, max-age=0' );
		header( 'X-Content-Type-Options: nosniff' );
		\RoosterLMS\Core\Output::body( $answer['text'] );
		exit;
	}

	public static function resolve( int $session_id, int $occurrence_id, int $user_id, string $nonce ): array {
		$out = array(
			'status'   => 404,
			'redirect' => '',
			'text'     => '',
			'filename' => '',
		);
		if ( $user_id <= 0 ) {
			$out['redirect'] = \RoosterLMS\Account\AccountUrls::login_url( add_query_arg( array( self::VAR => $session_id ), home_url( '/' ) ) );
			$out['status']   = 302;
			return $out;
		}
		$session = Services::live_session_repo()->get( $session_id );
		if ( null === $session || SessionState::TRASHED === $session->state || ! Services::live_visibility()->can_see( $session, $user_id ) ) {
			return $out;
		}
		if ( ! wp_verify_nonce( $nonce, self::NONCE . $session->id ) ) {
			$out['redirect'] = JoinRoute::context_url( $session );
			$out['status']   = 302;
			return $out;
		}
		$text = self::calendar( $session, $occurrence_id, Switcher::current() );
		if ( null === $text ) {
			return $out;
		}
		$out['status']   = 200;
		$out['text']     = $text;
		$out['filename'] = Ics::filename( $session );
		return $out;
	}

	public static function calendar( Session $session, int $occurrence_id, string $lang ): ?string {
		$repo = Services::live_session_repo();
		if ( $occurrence_id > 0 ) {
			$one = $repo->occurrence( $occurrence_id );
			if ( null === $one || $one->session_id !== $session->id ) {
				return null;
			}
			$list = array( $one );
		} else {
			$now  = new \DateTimeImmutable( '@' . Clock::timestamp() );
			$list = $repo->occurrences( $session->id, $now, $now->modify( '+20 years' ) );
		}
		return Ics::calendar( $session, $list, $repo->title( $session, $lang ), JoinRoute::context_url( $session ), '', Clock::timestamp() );
	}
}
