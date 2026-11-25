<?php

namespace RoosterLMS\Live\Calendar;

use RoosterLMS\Admin\EditLanguage;
use RoosterLMS\Admin\LivePage;
use RoosterLMS\Blocks\LiveMarkup;
use RoosterLMS\Content\CourseVisibility;
use RoosterLMS\Content\EnrolPolicy;
use RoosterLMS\Domain\Services;
use RoosterLMS\Events\Cta;
use RoosterLMS\Events\Event;
use RoosterLMS\Events\EventOffers;
use RoosterLMS\Events\EventPosts;
use RoosterLMS\Live\JoinRoute;
use RoosterLMS\Live\Lesson\AttendancePage;
use RoosterLMS\Live\LiveSettings;
use RoosterLMS\Live\LiveState;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\ProviderKey;
use RoosterLMS\Live\Session;

defined( 'ABSPATH' ) || exit;

final class CalendarPayload {

	public const API = 1;

	public const KEYS = array( 'id', 'session', 'title', 'start', 'end', 'allDay', 'zone', 'city', 'provider', 'delivery', 'placement', 'recurring', 'cancelled', 'course', 'category', 'venue', 'url', 'edit', 'cta' );

	public const FORBIDDEN_KEYS = array( 'join_url', 'host_url', 'host', 'stream_url', 'stream', 'studio_url', 'password', 'passcode' );

	public const CTA_KINDS = array( 'join', 'lesson', 'rsvp', 'buy', 'enrol', 'notify', 'apply' );

	public static function build( CalendarQuery $query, string $lang, \DateTimeImmutable $now ): array {
		$result = $query->rows();
		return array(
			'api'       => self::API,
			'scope'     => $query->scope->scope,
			'range'     => array(
				'start' => $query->range->iso_start(),
				'end'   => $query->range->iso_end(),
			),
			'zone'      => LiveSettings::site_zone(),
			'truncated' => $result['truncated'],
			'events'    => self::events( $result['rows'], $query->scope, $lang, $now ),
		);
	}

	public static function events( array $rows, CalendarScope $scope, string $lang, \DateTimeImmutable $now ): array {
		if ( array() === $rows ) {
			return array();
		}
		$sessions = array();
		foreach ( $rows as $row ) {
			$sessions[ (int) $row['id'] ] ??= Session::from_row( $row );
		}
		$titles = Services::live_session_repo()->titles( array_values( $sessions ), $lang );
		$events = array();
		$extra  = array();
		foreach ( $rows as $row ) {
			$o_id            = (int) $row['o_id'];
			$events[ $o_id ] = self::as_event( $row, $sessions[ (int) $row['id'] ] );
			$extra[ $o_id ]  = array(
				'category' => CalendarColours::category_of( $row['cat'] ?? null ),
				'venue'    => isset( $row['v_id'] ) && (int) $row['v_id'] > 0 ? array(
					'id'   => (int) $row['v_id'],
					'name' => (string) $row['v_name'],
					'city' => (string) $row['v_city'],
				) : null,
			);
		}
		$posts = EventPosts::of( array_values( $events ), $lang );
		$ctas  = self::ctas( $events, $posts, $titles, $scope, $now );
		$out   = array();
		foreach ( $events as $o_id => $e ) {
			$s      = $e->session;
			$row    = $posts[ $o_id ] ?? array();
			$lesson = (string) ( $row['url'] ?? '' );
			$course = null;
			if ( $s->course_id > 0 ) {
				$course = array(
					'id'    => $s->course_id,
					'title' => (string) ( $row['course_title'] ?? '' ),
					'url'   => (string) ( $row['course_url'] ?? '' ),
				);
			}
			$edit = CalendarScope::ADMIN === $scope->scope ? EditLanguage::link( LivePage::edit_url( $s->id ) ) : '';
			switch ( $scope->scope ) {
				case CalendarScope::ADMIN:
					$url = $edit;
					break;
				case CalendarScope::ORG:
					$url = AttendancePage::url( $o_id );
					break;
				default:
					$url = '' !== $lesson ? $lesson : ( '' !== (string) ( $row['course_url'] ?? '' ) ? (string) $row['course_url'] : home_url( '/' ) );
			}
			$out[] = self::event(
				array(
					'id'        => $o_id,
					'session'   => $s->id,
					'title'     => (string) ( $titles[ $s->id ] ?? '' ),
					'start'     => gmdate( 'Y-m-d\TH:i:s\Z', $e->occurrence->start()->getTimestamp() ),
					'end'       => gmdate( 'Y-m-d\TH:i:s\Z', $e->occurrence->end()->getTimestamp() ),
					'allDay'    => false,
					'zone'      => $s->timezone,
					'city'      => LiveMarkup::city( $s->timezone ),
					'provider'  => $s->provider->slug(),
					'delivery'  => $s->delivery->slug(),
					'placement' => $s->placement->slug(),
					'recurring' => '' !== $s->rrule,
					'cancelled' => $e->cancelled(),
					'course'    => $course,
					'category'  => $extra[ $o_id ]['category'],
					'venue'     => $extra[ $o_id ]['venue'],
					'url'       => $url,
					'edit'      => $edit,
					'cta'       => $ctas[ $o_id ] ?? null,
				)
			);
		}
		return $out;
	}

	private static function as_event( array $row, Session $session ): Event {
		$o        = new Occurrence( (int) $row['o_id'], $session->id, (string) $row['o_starts_at'], (string) $row['o_ends_at'], (string) ( $row['o_provider_ref'] ?? '' ), (int) $row['o_state'] );
		$capacity = (int) ( $row['c_capacity'] ?? 0 );
		$venue    = null;
		if ( isset( $row['v_id'] ) && (int) $row['v_id'] > 0 ) {
			$venue = array(
				'id'      => (int) $row['v_id'],
				'name'    => (string) $row['v_name'],
				'address' => '',
				'city'    => (string) $row['v_city'],
				'country' => '',
				'map_url' => '',
			);
		}
		return new Event(
			$o,
			$session,
			$session->course_id,
			CourseVisibility::tryFrom( (int) ( $row['c_visibility'] ?? 0 ) ) ?? CourseVisibility::PUBLIC,
			EnrolPolicy::tryFrom( (int) ( $row['c_policy'] ?? 0 ) ) ?? EnrolPolicy::GRANTED,
			$capacity > 0 ? max( 0, $capacity - (int) ( $row['c_learners'] ?? 0 ) ) : null,
			$venue,
			! empty( $row['may_join'] ),
			''
		);
	}

	private static function ctas( array $events, array $posts, array $titles, CalendarScope $scope, \DateTimeImmutable $now ): array {
		$out  = array();
		$user = $scope->user_id;
		if ( CalendarScope::MINE === $scope->scope ) {
			foreach ( $events as $o_id => $e ) {
				$state = $e->occurrence->live_state( $e->session->join_before_min, $now );
				$page  = (string) ( $posts[ $o_id ]['url'] ?? '' );
				if ( in_array( $state, array( LiveState::OPEN, LiveState::RUNNING ), true ) && ProviderKey::IN_PERSON !== $e->session->provider && ! $e->cancelled() ) {
					$out[ $o_id ] = self::cta( 'join', JoinRoute::url( $e->session, $o_id ) );
				} elseif ( '' !== $page ) {
					$out[ $o_id ] = self::cta( 'lesson', $page );
				} else {
					$out[ $o_id ] = null;
				}
			}
			return $out;
		}
		if ( CalendarScope::PUBLIC !== $scope->scope ) {
			return $out;
		}
		$offers = new EventOffers( array_values( $events ) );
		foreach ( $events as $o_id => $e ) {
			$post   = $posts[ $o_id ] ?? array();
			$page   = (string) ( $post['url'] ?? '' );
			$choice = Cta::choose( $e, $post + array( 'title' => (string) ( $titles[ $e->session->id ] ?? '' ) ), $user, $offers, $now, 'link', $page );
			$kind   = (string) $choice['kind'];
			if ( ! in_array( $kind, self::CTA_KINDS, true ) ) {
				$out[ $o_id ] = null;
				continue;
			}
			$url = 'notify' === $kind ? $page : self::href( (string) $choice['html'] );
			if ( '' === $url ) {
				$url = (string) ( 'buy' === $kind || 'enrol' === $kind ? ( $post['course_url'] ?? '' ) : $page );
			}
			$out[ $o_id ] = '' !== $url ? self::cta( $kind, $url, (string) ( $choice['label'] ?? '' ) ) : null;
		}
		return $out;
	}

	public static function cta( string $kind, string $url, string $label = '' ): array {
		$labels = array(
			'join'   => __( 'Join', 'rooster-lms' ),
			'lesson' => __( 'Open the lesson', 'rooster-lms' ),
			'rsvp'   => __( 'Your RSVP', 'rooster-lms' ),
			'buy'    => __( 'Buy now', 'rooster-lms' ),
			'enrol'  => __( 'Enrol free', 'rooster-lms' ),
			'notify' => __( 'Notify me', 'rooster-lms' ),
		);
		return array(
			'kind'  => $kind,
			'label' => '' !== $label ? $label : (string) ( $labels[ $kind ] ?? $kind ),
			'url'   => $url,
		);
	}

	private static function href( string $html ): string {
		if ( 1 !== preg_match( '/href="([^"]+)"/', $html, $m ) ) {
			return '';
		}
		return html_entity_decode( $m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	public static function event( array $values ): array {
		$out = array();
		foreach ( self::shape() as $key => $default_value ) {
			$out[ $key ] = array_key_exists( $key, $values ) ? $values[ $key ] : $default_value;
		}
		return $out;
	}

	public static function shape(): array {
		return array(
			'id'        => 0,
			'session'   => 0,
			'title'     => '',
			'start'     => '',
			'end'       => '',
			'allDay'    => false,
			'zone'      => 'UTC',
			'city'      => '',
			'provider'  => 'link',
			'delivery'  => 'online',
			'placement' => 'standalone',
			'recurring' => false,
			'cancelled' => false,
			'course'    => null,
			'category'  => null,
			'venue'     => null,
			'url'       => '',
			'edit'      => '',
			'cta'       => null,
		);
	}

	public static function is_clean( string $json ): bool {
		foreach ( self::FORBIDDEN_KEYS as $key ) {
			if ( str_contains( $json, '"' . $key . '"' ) ) {
				return false;
			}
		}
		return true;
	}
}
