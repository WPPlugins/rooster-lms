<?php

namespace RoosterLMS\Live;

use RoosterLMS\Blocks\Context;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Core\Clock;
use RoosterLMS\Domain\Services;
use RoosterLMS\Routing\RouteContext;

defined( 'ABSPATH' ) || exit;

final class MeetingLinks {

	public const SITE_DEFAULT = 0;

	public const SHOW = 1;

	public const HIDE_ENDED = 2;

	public const HIDE = 3;

	public const MAX = 3;

	private const NEEDLES = array( 'zoom', 'meet.google.', 'teams.microsoft.', 'teams.live.', 'msteams:', 'webex.', 'meet.jit.si' );

	private static bool $registered = false;

	private static array $hides = array();

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_filter( 'the_content', array( self::class, 'shortcodes' ), 10, 1 );
		add_filter( 'the_content', array( self::class, 'links' ), 30, 1 );
	}

	public static function reset(): void {
		self::$hides = array();
	}

	public static function shortcodes( $content ) {
		if ( ! is_string( $content ) || ! str_contains( $content, '[stm_zoom' ) || ! self::hides_post( get_post() ) ) {
			return $content;
		}
		$out = preg_replace( '/' . get_shortcode_regex( ERoom\Bridge::SHORTCODES ) . '/', self::notice(), $content );
		return is_string( $out ) ? $out : $content;
	}

	public static function links( $content ) {
		if ( ! is_string( $content ) || ! self::names_a_service( $content ) || ! self::hides_post( get_post() ) ) {
			return $content;
		}
		return self::strip( $content );
	}

	public static function hides_post( $post ): bool {
		if ( ! $post instanceof \WP_Post ) {
			return false;
		}
		$courses = self::courses_of( $post );
		if ( array() === $courses ) {
			return false;
		}
		foreach ( $courses as $course_id ) {
			if ( ! self::hides( $course_id ) ) {
				return false;
			}
		}
		return true;
	}

	public static function hides( int $course_id ): bool {
		if ( ! isset( self::$hides[ $course_id ] ) ) {
			$course = Services::course_repo()->get( $course_id );
			$rule   = null === $course ? self::SITE_DEFAULT : $course->meeting_links;
			$ended  = static fn(): bool => Services::live_session_repo()->course_ended( $course_id, new \DateTimeImmutable( '@' . Clock::timestamp() ) );

			self::$hides[ $course_id ] = match ( $rule ) {
				self::SHOW => false,
				self::HIDE => true,
				self::HIDE_ENDED => $ended(),
				default => LiveSettings::hide_ended_links() && $ended(),
			};
		}
		return self::$hides[ $course_id ];
	}

	public static function strip( string $html ): string {
		$notice = self::notice();
		$out    = preg_replace_callback(
			'#<(a|iframe)\b([^>]*)>.*?</\1\s*>#is',
			static function ( array $m ) use ( $notice ): string {
				return preg_match( '#\b(?:href|src)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))#i', $m[2], $u )
					&& self::is_meeting_url( html_entity_decode( $u[1] . ( $u[2] ?? '' ) . ( $u[3] ?? '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) )
					? $notice
					: $m[0];
			},
			$html
		);
		$html   = is_string( $out ) ? $out : $html;
		$parts  = preg_split( '#(<[^>]*>)#', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $parts ) ) {
			return $html;
		}
		$raw = '';
		foreach ( $parts as $i => $part ) {
			if ( 1 === $i % 2 ) {
				if ( preg_match( '#^<(/?)(script|style|textarea)\b#i', $part, $tag ) ) {
					$raw = '' === $tag[1] ? strtolower( $tag[2] ) : '';
				}
				continue;
			}
			if ( '' !== $raw || '' === $part ) {
				continue;
			}
			$text        = preg_replace_callback(
				'#\b(?:https?|zoommtg|zoomus|msteams)://[^\s<>"\']+#i',
				static function ( array $m ) use ( $notice ): string {
					$url   = $m[0];
					$trail = '';
					while ( '' !== $url && str_contains( '.,;:!?)', substr( $url, -1 ) ) ) {
						$trail = substr( $url, -1 ) . $trail;
						$url   = substr( $url, 0, -1 );
					}
					return self::is_meeting_url( html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ? $notice . $trail : $m[0];
				},
				$part
			);
			$parts[ $i ] = is_string( $text ) ? $text : $part;
		}
		return implode( '', $parts );
	}

	public static function is_meeting_url( string $url ): bool {
		$url = trim( $url );
		if ( 1 === preg_match( '#^(?:zoommtg|zoomus|msteams):#i', $url ) ) {
			return true;
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! in_array( strtolower( $parts['scheme'] ?? 'https' ), array( 'http', 'https' ), true ) ) {
			return false;
		}
		$host = strtolower( rtrim( (string) $parts['host'], '.' ) );
		$path = (string) ( $parts['path'] ?? '' );
		$in   = static fn( string $domain ): bool => $host === $domain || str_ends_with( $host, '.' . $domain );
		if ( $in( 'zoom.us' ) || $in( 'zoom.com' ) || $in( 'zoomgov.com' ) ) {
			return 1 === preg_match( '#^/(?:j|w|s|my|wc|meeting|webinar)(?:/|$)#i', $path );
		}
		if ( 'meet.google.com' === $host || 'meet.jit.si' === $host ) {
			return '' !== trim( $path, '/' );
		}
		if ( $in( 'teams.microsoft.com' ) || $in( 'teams.live.com' ) ) {
			return 1 === preg_match( '#^/(?:l/meetup-join|l/meeting|meet|dl/launcher)(?:/|$)#i', $path );
		}
		if ( $in( 'webex.com' ) ) {
			return 1 === preg_match( '#^/(?:meet|join|wbxmjs/joinservice)(?:/|$)|/j\.php$#i', $path );
		}
		return false;
	}

	public static function notice(): string {
		return '<span class="rooster-lms-meeting-ended">' . esc_html__( 'The meeting link is no longer available.', 'rooster-lms' ) . '</span>';
	}

	private static function names_a_service( string $content ): bool {
		$lower = strtolower( $content );
		foreach ( self::NEEDLES as $needle ) {
			if ( str_contains( $lower, $needle ) ) {
				return true;
			}
		}
		return false;
	}

	private static function courses_of( \WP_Post $post ): array {
		if ( PostTypes::COURSE === $post->post_type ) {
			$course_id = Services::courses()->resolve_post( (int) $post->ID );
			return $course_id > 0 ? array( $course_id ) : array();
		}
		if ( ! Context::is_unit_post( $post ) ) {
			return array();
		}
		$unit_id = Services::courses()->resolve_unit_post( (int) $post->ID );
		if ( $unit_id <= 0 ) {
			return array();
		}
		if ( RouteContext::course_id() > 0 && RouteContext::unit_id() === $unit_id ) {
			return array( RouteContext::course_id() );
		}
		$placements = Services::curriculum_repo()->placements_for_units( array( $unit_id ) )[ $unit_id ] ?? array();
		return array_values( array_unique( array_map( static fn( $item ): int => (int) $item->course_id, $placements ) ) );
	}
}
