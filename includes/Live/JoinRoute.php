<?php

namespace RoosterLMS\Live;

use RoosterLMS\Blocks\Request as BlocksRequest;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Core\Clock;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class JoinRoute {

	public const VAR = 'rl_live_join';

	public const OCCURRENCE_VAR = 'rl_occurrence';

	public const NOTICE_VAR = 'rl_live_notice';

	public const NONCE = 'rooster_lms_live_join_';

	public const NOTICES = array( 'login', 'expired', 'not_found', 'forbidden', 'cancelled', 'not_open', 'ended', 'no_link' );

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
			$args[ self::OCCURRENCE_VAR ] = $occurrence_id;
		}
		$args['_wpnonce'] = wp_create_nonce( self::NONCE . $s->id );
		return add_query_arg( $args, home_url( '/' ) );
	}

	public static function context_url( Session $s ): string {
		if ( Placement::APPOINTMENT === $s->placement ) {
			$url = apply_filters( 'rooster_lms_live_session_context_url', home_url( '/' ), $s->id, $s );
			return is_string( $url ) && '' !== $url ? wp_validate_redirect( $url, home_url( '/' ) ) : home_url( '/' );
		}
		if ( $s->placement->in_course() ) {
			if ( $s->unit_id > 0 ) {
				$post = Services::posts()->for_objects( ObjectType::UNIT, array( $s->unit_id ) )[ $s->unit_id ] ?? 0;
				if ( $post > 0 ) {
					$link = Services::posts()->permalink( $post );
					if ( '' !== $link ) {
						return $link;
					}
				}
			}
			if ( $s->course_id > 0 ) {
				$post = Services::posts()->for_objects( ObjectType::COURSE, array( $s->course_id ) )[ $s->course_id ] ?? 0;
				if ( $post > 0 ) {
					$link = Services::posts()->permalink( $post );
					if ( '' !== $link ) {
						return $link;
					}
				}
			}
		}
		return home_url( '/' );
	}

	public static function prime_context( array $sessions ): void {
		$units   = array();
		$courses = array();
		foreach ( $sessions as $s ) {
			if ( $s instanceof Session && $s->placement->in_course() ) {
				if ( $s->unit_id > 0 ) {
					$units[] = $s->unit_id;
				}
				if ( $s->course_id > 0 ) {
					$courses[] = $s->course_id;
				}
			}
		}
		$posts = array();
		if ( array() !== $units ) {
			$units = array_values( array_unique( $units ) );
			$posts = array_values( Services::posts()->for_objects( ObjectType::UNIT, $units ) );
			Services::curriculum_repo()->placements_for_units( $units );
		}
		if ( array() !== $courses ) {
			$posts = array_merge( $posts, array_values( Services::posts()->for_objects( ObjectType::COURSE, array_values( array_unique( $courses ) ) ) ) );
		}
		$posts = array_values( array_filter( array_map( 'intval', $posts ) ) );
		if ( array() !== $posts ) {
			_prime_post_caches( $posts, false, false );
		}
	}

	public function serve(): void {
		$session_id = BlocksRequest::int( self::VAR );
		if ( $session_id <= 0 ) {
			return;
		}
		$occurrence = BlocksRequest::int( self::OCCURRENCE_VAR );
		$nonce      = BlocksRequest::key( '_wpnonce' );
		$referer    = (string) wp_get_referer();
		$target     = self::resolve( $session_id, $occurrence, get_current_user_id(), $nonce, $referer );
		nocache_headers();
		if ( $target['external'] ) {
			$host  = (string) wp_parse_url( $target['url'], PHP_URL_HOST );
			$allow = static function ( $hosts ) use ( $host ) {
				return array_merge( is_array( $hosts ) ? $hosts : array(), array( $host ) );
			};
			add_filter( 'allowed_redirect_hosts', $allow );
			wp_safe_redirect( \RoosterLMS\Admin\View::sign( $target['url'] ), 302, 'Rooster LMS' );
			remove_filter( 'allowed_redirect_hosts', $allow );
		} else {
			wp_safe_redirect( \RoosterLMS\Admin\View::sign( $target['url'] ), 302, 'Rooster LMS' );
		}
		exit;
	}

	public static function resolve( int $session_id, int $occurrence_id, int $user_id, string $nonce, string $referer = '', ?\DateTimeImmutable $now = null ): array {
		$now     = $now ?? new \DateTimeImmutable( '@' . Clock::timestamp() );
		$session = Services::live_session_repo()->get( $session_id );
		$back    = static function ( string $notice ) use ( $session, $referer ): array {
			$base = '' !== $referer && 'expired' !== $notice ? $referer : ( null === $session ? home_url( '/' ) : self::context_url( $session ) );
			return array(
				'url'      => add_query_arg( self::NOTICE_VAR, $notice, remove_query_arg( array( self::NOTICE_VAR ), $base ) ),
				'external' => false,
				'notice'   => $notice,
			);
		};
		if ( $user_id <= 0 ) {
			$return = add_query_arg( array( self::VAR => $session_id ) + ( $occurrence_id > 0 ? array( self::OCCURRENCE_VAR => $occurrence_id ) : array() ), home_url( '/' ) );
			return array(
				'url'      => \RoosterLMS\Account\AccountUrls::login_url( $return ),
				'external' => false,
				'notice'   => 'login',
			);
		}
		if ( null === $session || SessionState::TRASHED === $session->state ) {
			return $back( 'not_found' );
		}
		$visibility = Services::live_visibility();
		$editor     = $visibility->can_edit( $session, $user_id );
		if ( ! $editor && ! $visibility->can_join( $session, $user_id ) ) {
			return $back( SessionState::CANCELLED === $session->state && $visibility->can_see( $session, $user_id ) ? 'cancelled' : 'not_found' );
		}
		if ( SessionState::CANCELLED === $session->state ) {
			return $back( 'cancelled' );
		}
		if ( ! wp_verify_nonce( $nonce, self::NONCE . $session->id ) ) {
			return $back( 'expired' );
		}
		$repo = Services::live_session_repo();
		if ( $occurrence_id > 0 ) {
			$occurrence = $repo->occurrence( $occurrence_id );
			if ( null === $occurrence || $occurrence->session_id !== $session->id ) {
				return $back( 'not_found' );
			}
			if ( $occurrence->is_cancelled() ) {
				return $back( 'cancelled' );
			}
		} else {
			$occurrence = $repo->next_occurrences( array( $session->id ), $now )[ $session->id ] ?? null;
		}
		$state = null === $occurrence ? LiveState::ENDED : $occurrence->live_state( $session->join_before_min, $now );
		if ( ! $state->can_join() && ! $editor ) {
			return $back( LiveState::ENDED === $state ? 'ended' : 'not_open' );
		}
		$provider = Services::live_providers()->for_session( $session );
		$url      = self::target_url( null === $provider ? '' : $provider->join_url( $session, $user_id ) );
		if ( '' === $url ) {
			return $back( 'no_link' );
		}
		return array(
			'url'      => $url,
			'external' => true,
			'notice'   => '',
		);
	}

	public static function target_url( string $url ): string {
		$clean = Providers\LinkProvider::clean_url( $url );
		if ( '' !== $clean ) {
			return $clean;
		}
		$home = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$safe = esc_url_raw( $url, array( 'http', 'https' ) );
		return '' !== $host && $host === $home && $safe === $url ? $url : '';
	}
}
