<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\Context;
use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\LiveData;
use RoosterLMS\Blocks\LiveMarkup;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Domain\Services;
use RoosterLMS\Events\Event;
use RoosterLMS\Events\EventPosts;
use RoosterLMS\Events\EventQuery;
use RoosterLMS\Events\EventRepository;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\ProviderKey;
use RoosterLMS\Live\Session;
use RoosterLMS\Live\SessionState;

defined( 'ABSPATH' ) || exit;

final class LiveSession {

	public const CHIP_MODULE = 'rooster-lms-live-chip';

	public static function attributes( array $attributes ): array {
		$show       = (string) ( $attributes['show'] ?? 'session' );
		$experience = (string) ( $attributes['experience'] ?? 'auto' );
		return array(
			'sessionId'    => max( 0, (int) ( $attributes['sessionId'] ?? 0 ) ),
			'show'         => 'next' === $show ? 'next' : 'session',
			'scope'        => 'public' === ( $attributes['scope'] ?? '' ) ? 'public' : 'mine',
			'presentation' => 'chip' === ( $attributes['presentation'] ?? '' ) ? 'chip' : 'card',
			'coursePost'   => max( 0, (int) ( $attributes['coursePost'] ?? 0 ) ),
			'experience'   => in_array( $experience, array( 'auto', 'rooster', 'eroom' ), true ) ? $experience : 'auto',
		);
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$a       = self::attributes( $attributes );
		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			Interactivity::no_page_cache();
		}
		if ( 'next' === $a['show'] ) {
			return 'public' === $a['scope'] ? self::public_next( $a, $block ) : self::next( $a, $user_id, $block );
		}
		if ( $a['sessionId'] > 0 ) {
			$session = LiveData::session( $a['sessionId'] );
			if ( null === $session || SessionState::TRASHED === $session->state ) {
				return '';
			}
			$sessions = array( $session );
			$on_page  = false;
		} else {
			$sessions = self::of_page( $block );
			$on_page  = true;
		}
		$join  = array();
		$shown = array();
		foreach ( $sessions as $session ) {
			$join[ $session->id ] = LiveData::can_join( $session, $user_id );
			if ( $join[ $session->id ] || ( $on_page && ! $session->orgs_only ) || LiveData::can_edit( $session, $user_id ) ) {
				$shown[] = $session;
			}
		}
		if ( array() === $shown ) {
			return '';
		}
		$next   = LiveData::next_occurrences( $shown );
		$titles = LiveData::titles( $shown );
		$now    = LiveData::now();
		$html   = '';
		foreach ( $shown as $session ) {
			$html .= self::one( $session, $next[ $session->id ] ?? null, $titles[ $session->id ], $now, $join[ $session->id ], $a['experience'], array( 'heading' => $on_page ? 2 : 3 ) );
		}
		return '<div ' . Markup::wrapper( 'live-session', $block, array( 'data-count' => count( $shown ) ) ) . '>' . $html . '</div>';
	}

	private static function next( array $a, int $user_id, ?\WP_Block $block ): string {
		if ( $user_id <= 0 ) {
			return '';
		}
		$course_id = $a['coursePost'] > 0 ? Services::courses()->resolve_post( $a['coursePost'] ) : 0;
		$entry     = LiveData::next( $user_id, $course_id );
		if ( 'chip' === $a['presentation'] ) {
			return null === $entry ? '' : self::chip( $entry->occurrence, LiveData::links( array( $entry->session ) )[ $entry->session->id ] ?? '', LiveData::now(), $block );
		}
		if ( null === $entry ) {
			return '<div ' . Markup::wrapper( 'live-session', $block, array( 'data-show' => 'next' ) ) . '>' . Markup::notice( __( 'No live session is coming up.', 'rooster-lms' ) ) . '</div>';
		}
		$session = $entry->session;
		$title   = LiveData::titles( array( $session ) )[ $session->id ];
		$url     = LiveData::links( array( $session ) )[ $session->id ] ?? '';
		$html    = self::one(
			$session,
			$entry->occurrence,
			$title,
			LiveData::now(),
			true,
			$a['experience'],
			array(
				'eyebrow' => __( 'Next live session', 'rooster-lms' ),
				'url'     => $url,
			)
		);
		return '<div ' . Markup::wrapper( 'live-session', $block, array( 'data-show' => 'next' ) ) . '>' . $html . '</div>';
	}

	private static function public_next( array $a, ?\WP_Block $block ): string {
		$now    = LiveData::now();
		$events = EventRepository::find( new EventQuery( array(), array(), '', '', 0, '', 12, 1, 1 ), 0, $now, EventRepository::GUEST, false, 1, 0 );
		$event  = $events[0] ?? null;
		if ( ! $event instanceof Event ) {
			return '';
		}
		$post = EventPosts::of( array( $event ) )[ $event->id() ] ?? array();
		$url  = (string) ( $post['url'] ?? '' );
		$url  = '' !== $url ? $url : (string) ( $post['course_url'] ?? '' );
		if ( 'chip' === $a['presentation'] ) {
			return self::chip( $event->occurrence, $url, $now, $block );
		}
		$title = (string) ( $post['title'] ?? '' );
		$html  = self::one(
			$event->session,
			$event->occurrence,
			'' !== $title ? $title : LiveData::titles( array( $event->session ) )[ $event->session->id ],
			$now,
			false,
			$a['experience'],
			array(
				'eyebrow' => __( 'Next live class', 'rooster-lms' ),
				'url'     => $url,
			)
		);
		return '<div ' . Markup::wrapper( 'live-session', $block, array( 'data-show' => 'next' ) ) . '>' . $html . '</div>';
	}

	private static function chip( Occurrence $occurrence, string $url, \DateTimeImmutable $now, ?\WP_Block $block ): string {
		$start = strtotime( $occurrence->starts_at . ' UTC' );
		$end   = strtotime( $occurrence->ends_at . ' UTC' );
		$t     = $now->getTimestamp();
		if ( false === $start || false === $end || $t >= $end ) {
			return '';
		}
		/* translators: %s: the time until the class starts, whole days then hours, minutes and seconds ("2d 05:17:00"). */
		$next = __( 'Next live class in %s', 'rooster-lms' );
		$live = __( 'Live class now', 'rooster-lms' );
		/* translators: 1: whole days, 2: hours, minutes and seconds as hh:mm:ss. The countdown to the next live class ("2d 05:17:00"). */
		$format = __( '%1$sd %2$s', 'rooster-lms' );
		$words  = $t >= $start ? $live : sprintf( $next, self::left( $start - $t, $format ) );
		if ( function_exists( 'wp_enqueue_script_module' ) ) {
			wp_register_script_module( self::CHIP_MODULE, plugins_url( \RoosterLMS\UI\Assets::min( 'assets/ui/live-chip.js' ), ROOSTER_LMS_FILE ), array(), \RoosterLMS\UI\Assets::ver( 'live-chip.js' ) );
			wp_enqueue_script_module( self::CHIP_MODULE );
		}
		$tag   = '' !== $url ? 'a' : 'span';
		$attrs = ( '' !== $url ? ' href="' . esc_url( $url ) . '"' : '' )
			. ' data-rl-live-chip data-start="' . esc_attr( gmdate( 'Y-m-d\TH:i:s\Z', $start ) ) . '" data-end="' . esc_attr( gmdate( 'Y-m-d\TH:i:s\Z', $end ) ) . '"'
			. ' data-next="' . esc_attr( $next ) . '" data-live="' . esc_attr( $live ) . '" data-format="' . esc_attr( $format ) . '"'
			. ' data-state="' . ( $t >= $start ? 'running' : 'upcoming' ) . '"' . ( $t >= $start ? ' data-view="running"' : ' data-status="upcoming"' );
		$chip  = '<' . $tag . ' class="rooster-lms-live-chip"' . $attrs . '><span class="rooster-lms-live-chip__words" role="timer">' . esc_html( $words ) . '</span></' . $tag . '>';
		return '<div ' . Markup::wrapper( 'live-session', $block, array( 'class' => 'is-presentation-chip', 'data-show' => 'next' ) ) . '>' . $chip . '</div>';
	}

	public static function left( int $seconds, string $format ): string {
		$s = max( 0, $seconds );
		return sprintf( $format, (string) intdiv( $s, 86400 ), sprintf( '%02d:%02d:%02d', intdiv( $s % 86400, 3600 ), intdiv( $s % 3600, 60 ), $s % 60 ) );
	}

	private static function one( Session $session, ?Occurrence $occurrence, string $title, \DateTimeImmutable $now, bool $join, string $experience, array $args ): string {
		$state = LiveMarkup::state( $session, $occurrence, $now );
		$eroom = $join ? self::eroom( $session, $state, $experience ) : '';
		if ( '' !== $eroom ) {
			return '<div class="rooster-lms-live rooster-lms-live--eroom" data-session="' . esc_attr( (string) $session->id ) . '" data-state="' . esc_attr( $state ) . '"' . \RoosterLMS\UI\States::state_beside( $state ) . '>' . $eroom . '</div>';
		}
		return LiveMarkup::card( $session, $occurrence, $title, $now, $args + array( 'join' => $join ) );
	}

	public static function eroom( Session $session, string $state, string $experience ): string {
		if ( ProviderKey::EROOM !== $session->provider || $session->eroom_post_id <= 0 || 'rooster' === $experience || ! in_array( $state, array( 'open', 'running' ), true ) ) {
			return '';
		}
		$tag = 'stm-zoom-webinar' === get_post_type( $session->eroom_post_id ) ? 'stm_zoom_webinar' : 'stm_zoom_conference';
		if ( ! shortcode_exists( $tag ) ) {
			return '';
		}
		return (string) do_shortcode( '[' . $tag . ' post_id="' . (int) $session->eroom_post_id . '"]' );
	}

	private static function of_page( ?\WP_Block $block ): array {
		$item_id = Context::item_id( array(), $block );
		$item    = $item_id > 0 ? ( Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null ) : null;
		if ( null === $item ) {
			return array();
		}
		return LiveData::for_course( $item->course_id )[ $item->unit_id ] ?? array();
	}
}
