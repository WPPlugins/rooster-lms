<?php

namespace RoosterLMS\Live\Lesson;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Live\Crypto;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\Placement;
use RoosterLMS\Live\ProviderKey;
use RoosterLMS\Live\Providers\ERoomProvider;
use RoosterLMS\Live\Providers\ZoomProvider;
use RoosterLMS\Live\Schedule;
use RoosterLMS\Live\Session;
use RoosterLMS\Live\SessionState;
use RoosterLMS\Materials\MaterialRelease;

defined( 'ABSPATH' ) || exit;

final class NextLesson {

	public static function suggest( Session $s, ?Occurrence $o = null ): string {
		$tz   = Schedule::is_zone( $s->timezone ) ? $s->timezone : 'UTC';
		$base = null !== $o ? Schedule::local_of_utc( $o->start(), $tz ) : (string) ( $s->starts_local ?? '' );
		if ( '' === $base ) {
			$base = Schedule::local_of_utc( \RoosterLMS\Live\PhaseService::now(), $tz );
		}
		if ( '' !== $s->rrule && null !== $o ) {
			$after = Schedule::occurrences( (string) $s->starts_local, $tz, $s->duration_min, $s->rrule, $o->end(), $o->end()->modify( '+2 years' ), 1 );
			if ( isset( $after[0]['start'] ) ) {
				return Schedule::local_of_utc( $after[0]['start'], $tz );
			}
		}
		$local = new \DateTimeImmutable( substr( $base, 0, 19 ), new \DateTimeZone( $tz ) );
		$next  = $local->modify( '+1 month' );
		if ( (int) $next->format( 'j' ) !== (int) $local->format( 'j' ) ) {
			$next = $local->modify( 'last day of next month' );
		}
		return $next->format( 'Y-m-d H:i:s' );
	}

	public static function add( int $unit_id, string $starts_local, bool $copy_materials, Actor $actor, string $title = '' ): array {
		$source = null;
		foreach ( Services::live_session_repo()->for_unit( $unit_id ) as $session ) {
			if ( Placement::LESSON === $session->placement && SessionState::TRASHED !== $session->state ) {
				$source = $session;
			}
		}
		if ( null === $source || $source->course_id <= 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'unit' ) );
		}
		if ( ! $actor->is_trusted() && ( $actor->is_learner() || ! Services::live_visibility()->can_edit_course( $source->course_id, $actor->user_id ) ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$starts_local = '' !== trim( $starts_local ) ? trim( str_replace( 'T', ' ', $starts_local ) ) : self::suggest( $source );
		$section      = 0;
		foreach ( Services::curriculum_repo()->placements_for_units( array( $unit_id ) )[ $unit_id ] ?? array() as $item ) {
			if ( $item->course_id === $source->course_id ) {
				$section = (int) $item->section_id;
			}
		}
		$post_id  = (int) ( Services::posts()->for_objects( ObjectType::UNIT, array( $unit_id ) )[ $unit_id ] ?? 0 );
		$name     = '' !== trim( $title ) ? trim( $title ) : ( $post_id > 0 ? (string) get_post_field( 'post_title', $post_id, 'raw' ) : Services::live_session_repo()->title( $source ) );
		$input    = array(
			'placement'       => Placement::LESSON->slug(),
			'course_id'       => $source->course_id,
			'section_id'      => $section,
			'title'           => $name,
			'provider'        => self::copy_provider( $source ),
			'timezone'        => $source->timezone,
			'starts_local'    => $starts_local,
			'duration_min'    => $source->duration_min,
			'rrule'           => '',
			'join_before_min' => $source->join_before_min,
			'password'        => $source->password,
			'org_ids'         => $source->orgs_only ? Services::live_session_repo()->org_ids( $source->id ) : array(),
			'venue_id'        => $source->venue_id,
			'delivery'        => $source->delivery->slug(),
			'capacity'        => $source->capacity,
			'stream_url'      => Crypto::open( $source->stream_url_sealed ),
			'studio_url'      => Crypto::open( $source->studio_url_sealed ),
			'certificate_tpl'     => null === $source->certificate_tpl_id ? '' : (string) $source->certificate_tpl_id,
			'certificate_rule'    => $source->certificate_rule->slug(),
			'certificate_min_pct' => $source->certificate_min_pct,
			'provider_input'  => self::copy_input( $source, 'next_lesson' ),
		);
		$created  = Services::live_sessions()->create( $input, $actor );
		$new      = $created->unit_id;
		$new_post = (int) ( Services::posts()->for_objects( ObjectType::UNIT, array( $new ) )[ $new ] ?? 0 );
		if ( $post_id > 0 && $new_post > 0 ) {
			$source_post = get_post( $post_id );
			if ( $source_post instanceof \WP_Post && ( '' !== $source_post->post_content || '' !== $source_post->post_excerpt ) ) {
				wp_update_post(
					wp_slash(
						array(
							'ID'           => $new_post,
							'post_content' => $source_post->post_content,
							'post_excerpt' => $source_post->post_excerpt,
						)
					)
				);
			}
		}
		if ( $copy_materials ) {
			foreach ( Services::materials()->for_unit( $unit_id ) as $m ) {
				if ( MaterialRelease::BEFORE === $m->release ) {
					Services::materials()->add( $new, $m->attachment_id, $m->is_file() ? '' : $m->url, $m->title, MaterialRelease::BEFORE, Actor::system() );
				}
			}
		}
		do_action( 'rooster_lms_live_lesson_copied', $unit_id, $new, $source->id, $created->id, $actor->user_id );
		return array(
			'session' => $created,
			'unit_id' => $new,
			'url'     => Links::unit( $new, $created->course_id ),
		);
	}

	public static function copy_provider( Session $s ): string {
		$eroom = ProviderKey::EROOM === $s->provider ? Services::live_providers()->get( ProviderKey::EROOM->slug() ) : null;
		if ( ProviderKey::EROOM === $s->provider && ( null === $eroom || ! $eroom->available() ) ) {
			$zoom = Services::live_providers()->get( ProviderKey::ZOOM->slug() );
			if ( null !== $zoom && $zoom->available() ) {
				return ProviderKey::ZOOM->slug();
			}
		}
		return $s->provider->slug();
	}

	public static function copy_input( Session $s, string $purpose ): array {
		$input = self::provider_input( $s );
		$input = apply_filters( 'rooster_lms_live_copy_provider_input', $input, $s, $purpose );
		return is_array( $input ) ? $input : array();
	}

	private static function provider_input( Session $s ): array {
		if ( ProviderKey::EROOM === $s->provider && ProviderKey::ZOOM->slug() === self::copy_provider( $s ) ) {
			$zoom = array_intersect_key( $s->options, ZoomProvider::OPTIONS );
			if ( array_key_exists( 'enforce_login', $s->options ) ) {
				$zoom['meeting_authentication'] = (bool) $s->options['enforce_login'];
			}
			return array( 'zoom' => $zoom );
		}
		switch ( $s->provider ) {
			case ProviderKey::LINK:
				return array(
					'join_url' => $s->join_url,
					'host_url' => Crypto::open( $s->host_url_sealed ),
				);
			case ProviderKey::ZOOM:
				$zoom = array_intersect_key( $s->options, ZoomProvider::OPTIONS );
				if ( is_string( $s->option( 'zoom_host' ) ) && '' !== $s->option( 'zoom_host' ) ) {
					$zoom['host'] = (string) $s->option( 'zoom_host' );
				}
				return array( 'zoom' => $zoom );
			case ProviderKey::EROOM:
				return array( 'eroom' => array_intersect_key( $s->options, ERoomProvider::OPTIONS ) );
			default:
				return array();
		}
	}
}
