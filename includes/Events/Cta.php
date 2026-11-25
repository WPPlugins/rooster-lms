<?php

namespace RoosterLMS\Events;

use RoosterLMS\Content\EnrolPolicy;
use RoosterLMS\Invitations\RsvpRoute;
use RoosterLMS\Invitations\Tokens as RsvpTokens;
use RoosterLMS\Live\JoinRoute;
use RoosterLMS\Live\LiveState;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class Cta {

	public static function choose( Event $e, array $post, int $user_id, EventOffers $offers, \DateTimeImmutable $now, string $style, string $back, bool $row = false, bool $short = false, string $label = '', bool $queue = true ): array {
		$page  = (string) ( $post['url'] ?? '' );
		$title = $row ? (string) ( $post['title'] ?? '' ) : '';
		$state = $e->occurrence->live_state( $e->session->join_before_min, $now );
		if ( $user_id > 0 && $e->may_join ) {
			if ( in_array( $state, array( LiveState::OPEN, LiveState::RUNNING ), true ) && \RoosterLMS\Live\ProviderKey::IN_PERSON !== $e->session->provider ) {
				return self::out( 'join', self::link( __( 'Join', 'rooster-lms' ), JoinRoute::url( $e->session, $e->id() ), 'primary', $style, $title ) );
			}
			if ( '' !== $page ) {
				return self::out( 'lesson', self::link( __( 'Open the lesson', 'rooster-lms' ), $page, 'secondary', $style, $title ) );
			}
		}
		$rsvp = $user_id > 0 ? self::rsvp_url( $e->rsvp ) : '';
		if ( '' !== $rsvp ) {
			return self::out( 'rsvp', self::link( __( 'Your RSVP', 'rooster-lms' ), $rsvp, 'primary', $style, $title ) );
		}
		$apply = $offers->apply( $e );
		if ( null !== $apply ) {
			return array(
				'kind'  => 'apply',
				'html'  => self::link( $apply['label'], $apply['url'], 'primary', $style, $title ),
				'label' => $apply['label'],
			);
		}
		$buy   = $e->open ? $offers->button( $e, $user_id ) : '';
		$words = ! $queue ? '' : ( $short ? __( 'Waiting list', 'rooster-lms' ) : __( 'Join the waiting list', 'rooster-lms' ) );
		$wait  = $row && 0 === $e->places_left ? $words : '';
		if ( '' !== $buy && $row ) {
			$href = self::href( $buy );
			if ( '' !== $href ) {
				return self::out( 'buy', self::link( '' !== $label ? $label : __( 'Book a place', 'rooster-lms' ), $href, 'primary', $style, $title ) );
			}
			$wait = $words;
		} elseif ( '' !== $buy ) {
			return self::out( 'buy', wp_kses_post( $buy ) );
		}
		if ( $e->open && EnrolPolicy::OPEN === $e->enrol_policy && '' !== (string) ( $post['course_url'] ?? '' ) && 0 !== $e->places_left ) {
			return self::out( 'enrol', self::link( '' !== $label ? $label : __( 'Enrol free', 'rooster-lms' ), (string) $post['course_url'], 'primary', $style, $title ) );
		}
		return self::out( 'notify', Notify::form( $e, (string) ( $post['title'] ?? '' ), $user_id, $back, $style, $wait ) );
	}

	private static function href( string $html ): string {
		$tags = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( 'a' ) ) {
			$href = trim( (string) $tags->get_attribute( 'href' ) );
			if ( '' !== $href ) {
				return $href;
			}
		}
		return '';
	}

	public static function rsvp_url( string $row ): string {
		$parts = explode( ':', $row );
		if ( 3 !== count( $parts ) || (int) $parts[0] <= 0 || '' === $parts[1] ) {
			return '';
		}
		$token = RsvpTokens::for_invitee( (int) $parts[0], $parts[1] );
		return '' !== $token && hash_equals( $parts[2], RsvpTokens::hash( $token ) ) ? RsvpRoute::url( $token ) : '';
	}

	private static function link( string $label, string $url, string $variant, string $style, string $context = '' ): string {
		if ( 'link' === $style ) {
			$more = '' !== $context ? '<span class="screen-reader-text">, ' . esc_html( $context ) . '</span>' : '';
			return '<a class="rooster-lms-events__cta-link" href="' . esc_url( $url ) . '" rel="nofollow">' . esc_html( $label ) . $more . '</a>';
		}
		$attrs = array(
			'href' => $url,
			'rel'  => 'nofollow',
			'size' => 'sm',
		);
		if ( '' !== $context ) {
			$attrs['aria-label'] = $label . ', ' . $context;
		}
		return Ui::button( $label, $variant, $attrs );
	}

	private static function out( string $kind, string $html ): array {
		return array(
			'kind' => $kind,
			'html' => $html,
		);
	}
}
