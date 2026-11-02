<?php

namespace RoosterLMS\Import\ERoom;

use RoosterLMS\Domain\Services;
use RoosterLMS\Live\Providers\FieldSchema;
use RoosterLMS\Live\Providers\LinkProvider;
use RoosterLMS\Live\Providers\ProviderAccount;
use RoosterLMS\Live\ProviderKey;

defined( 'ABSPATH' ) || exit;

final class Mapper {

	public const ZOOM  = 'zoom';
	public const MEET  = 'meet';
	public const TEAMS = 'teams';
	public const LINK  = 'link';

	public static function plan( Meeting $m, int $user_id, string $adopted = '' ): ?array {
		$input = array(
			'title'         => '' !== $m->title ? mb_substr( $m->title, 0, 190 ) : __( 'Live session', 'rooster-lms' ),
			'timezone'      => $m->timezone,
			'starts_local'  => $m->starts_local ?? '',
			'duration_min'  => $m->duration_min,
			'rrule'         => $m->is_scheduled() ? $m->rrule : '',
			'eroom_post_id' => $m->post_id,
		);
		if ( 'gm' === $m->service || 'mst' === $m->service ) {
			$slug = 'gm' === $m->service ? ProviderKey::MEET->slug() : ProviderKey::TEAMS->slug();
			$id   = 'gm' === $m->service ? $m->meet_id : $m->teams_id;
			$link = LinkProvider::clean_url( 'gm' === $m->service ? $m->meet_link : $m->teams_link );
			if ( '' === $link ) {
				return null;
			}
			if ( '' !== $id && ( $adopted === $slug || self::adopts( $slug, $user_id ) ) ) {
				$input['provider']       = $slug;
				$input['provider_input'] = array(
					$slug => array(
						'existing' => array(
							'id'       => $id,
							'join_url' => $link,
						),
					),
				);
				return array(
					'mode'  => $slug,
					'note'  => '',
					'input' => $input,
				);
			}
			$input['provider']       = ProviderKey::LINK->slug();
			$input['provider_input'] = array( 'join_url' => $link );
			return array(
				'mode'  => self::LINK,
				'note'  => $slug . '_link_only',
				'input' => $input,
			);
		}
		$join              = LinkProvider::clean_url( $m->join_url );
		$input['password'] = mb_substr( $m->password, 0, 64 );
		if ( $m->is_webinar() && ! self::kind_field() ) {
			if ( '' === $join ) {
				return null;
			}
			$input['provider']       = ProviderKey::LINK->slug();
			$input['provider_input'] = array( 'join_url' => $join );
			return array(
				'mode'  => self::LINK,
				'note'  => 'webinar_link_only',
				'input' => $input,
			);
		}
		if ( '' === $m->meeting_id ) {
			if ( '' === $join ) {
				return null;
			}
			$input['provider']       = ProviderKey::LINK->slug();
			$input['provider_input'] = array( 'join_url' => $join );
			return array(
				'mode'  => self::LINK,
				'note'  => 'zoom_link_only',
				'input' => $input,
			);
		}
		$existing = array(
			'id'          => $m->meeting_id,
			'join_url'    => $join,
			'start_url'   => $m->start_url,
			'occurrences' => $m->occurrences,
		);
		$flag     = static fn( string $key ): string => empty( $m->options[ $key ] ) ? '' : '1';
		$zoom     = array(
			'existing'               => $existing,
			'waiting_room'           => $flag( 'waiting_room' ),
			'join_before_host'       => $flag( 'join_before_host' ),
			'mute_upon_entry'        => $flag( 'mute_upon_entry' ),
			'host_video'             => $flag( 'host_video' ),
			'participant_video'      => $flag( 'participant_video' ),
			'meeting_authentication' => $flag( 'enforce_login' ),
			'agenda'                 => mb_substr( $m->agenda, 0, 2000 ),
		);
		if ( self::valid_host( $m->host ) ) {
			$zoom['host'] = $m->host;
		}
		if ( $m->is_webinar() ) {
			$zoom['existing']['kind'] = 'webinar';
			$zoom['kind']             = 'webinar';
		}
		$input['provider']       = ProviderKey::ZOOM->slug();
		$input['provider_input'] = array( 'zoom' => $zoom );
		return array(
			'mode'  => self::ZOOM,
			'note'  => '',
			'input' => $input,
		);
	}

	public static function adopts( string $slug, int $user_id ): bool {
		$provider = Services::live_providers()->get( $slug );
		if ( ! $provider instanceof ProviderAccount ) {
			return false;
		}
		try {
			return array() !== $provider->accounts( max( 0, $user_id ) );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	public static function kind_field(): bool {
		$provider = Services::live_providers()->get( ProviderKey::ZOOM->slug() );
		if ( null === $provider ) {
			return false;
		}
		foreach ( FieldSchema::for_provider( $provider, null ) as $field ) {
			if ( 'kind' === ( $field['key'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	private static function valid_host( string $host ): bool {
		return '' !== $host && ( is_email( $host ) || 1 === preg_match( '/^[A-Za-z0-9_-]{6,64}$/', $host ) );
	}
}
