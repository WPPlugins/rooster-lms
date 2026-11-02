<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\Context;
use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\LiveData;
use RoosterLMS\Blocks\LiveMarkup;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Domain\Services;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\ProviderKey;
use RoosterLMS\Live\Session;
use RoosterLMS\Live\SessionState;

defined( 'ABSPATH' ) || exit;

final class LiveSession {

	public static function attributes( array $attributes ): array {
		$show       = (string) ( $attributes['show'] ?? 'session' );
		$experience = (string) ( $attributes['experience'] ?? 'auto' );
		return array(
			'sessionId'  => max( 0, (int) ( $attributes['sessionId'] ?? 0 ) ),
			'show'       => 'next' === $show ? 'next' : 'session',
			'coursePost' => max( 0, (int) ( $attributes['coursePost'] ?? 0 ) ),
			'experience' => in_array( $experience, array( 'auto', 'rooster', 'eroom' ), true ) ? $experience : 'auto',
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
			return self::next( $a, $user_id, $block );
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

	private static function one( Session $session, ?Occurrence $occurrence, string $title, \DateTimeImmutable $now, bool $join, string $experience, array $args ): string {
		$state = LiveMarkup::state( $session, $occurrence, $now );
		$eroom = $join ? self::eroom( $session, $state, $experience ) : '';
		if ( '' !== $eroom ) {
			return '<div class="rooster-lms-live rooster-lms-live--eroom" data-session="' . esc_attr( (string) $session->id ) . '" data-state="' . esc_attr( $state ) . '">' . $eroom . '</div>';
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
