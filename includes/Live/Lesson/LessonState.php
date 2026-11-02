<?php

namespace RoosterLMS\Live\Lesson;

use RoosterLMS\Domain\Services;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\Phase;
use RoosterLMS\Live\PhaseService;
use RoosterLMS\Live\RecordingKind;
use RoosterLMS\Live\Session;
use RoosterLMS\Materials\Material;
use RoosterLMS\Materials\MaterialRelease;
use RoosterLMS\Materials\MaterialService;

defined( 'ABSPATH' ) || exit;

final class LessonState {

	public const TTL = 10;

	public const KEY = 'rooster_lms_live_state_';

	public static function for_viewer( int $occurrence_id, int $user_id, string $token, string $lang, ?\DateTimeImmutable $now = null ): ?array {
		if ( $user_id <= 0 ) {
			return null;
		}
		$role = Tokens::check_view( $token, $user_id, $occurrence_id );
		if ( '' === $role ) {
			$role = self::role( $occurrence_id, $user_id );
			if ( '' === $role ) {
				return null;
			}
		}
		$shared = self::shared( $occurrence_id, $lang );
		if ( null === $shared ) {
			return null;
		}
		$now     = $now ?? PhaseService::now();
		$o       = Occurrence::from_row( $shared['occurrence'] );
		$s       = Session::from_row( $shared['session'] );
		$phase   = $o->is_cancelled() ? Phase::ENDED : Services::live_phases()->phase( $o, $s, $now );
		$trainer = Tokens::TRAINER === $role;
		$items   = array();
		foreach ( $shared['materials'] as $m ) {
			$release = MaterialRelease::tryFrom( (int) $m['release'] ) ?? MaterialRelease::AFTER;
			if ( ! $trainer && ! MaterialService::released( $release, $phase ) ) {
				continue;
			}
			$material = new Material( (int) $m['id'], (int) $m['unit_id'], (int) $m['attachment_id'], (string) $m['url'], (string) $m['title'], $release, 0, 0, '' );
			$items[]  = array(
				'id'      => $material->id,
				'title'   => (string) $m['label'],
				'url'     => Links::material( $material ),
				'file'    => $material->is_file(),
				'release' => $release->slug(),
			);
		}
		return array(
			'occurrence' => $o->id,
			'phase'      => $phase->slug(),
			'stored'     => $o->phase->slug(),
			'cancelled'  => $o->is_cancelled(),
			'recording'  => RecordingKind::NONE !== $o->recording_kind && ( $trainer || Phase::RECORDED === $phase ),
			'materials'  => $items,
			'trainer'    => $trainer,
			'now'        => $now->getTimestamp() * 1000,
			'poll'       => Phase::LIVE === $phase ? 30 : 60,
		);
	}

	public static function role( int $occurrence_id, int $user_id ): string {
		$o = Services::live_session_repo()->occurrence( $occurrence_id );
		$s = null === $o ? null : Services::live_session_repo()->get( $o->session_id );
		if ( null === $s ) {
			return '';
		}
		$visibility = Services::live_visibility();
		if ( $visibility->can_edit( $s, $user_id ) ) {
			return Tokens::TRAINER;
		}
		return $visibility->can_see( $s, $user_id ) ? Tokens::LEARNER : '';
	}

	public static function shared( int $occurrence_id, string $lang ): ?array {
		$cached = get_transient( self::KEY . $occurrence_id );
		if ( is_array( $cached ) && isset( $cached['langs'][ $lang ] ) && (int) ( $cached['until'] ?? 0 ) >= time() ) {
			return $cached['langs'][ $lang ];
		}
		$o = Services::live_session_repo()->occurrence( $occurrence_id );
		$s = null === $o ? null : Services::live_session_repo()->get( $o->session_id );
		if ( null === $o || null === $s ) {
			return null;
		}
		$row = $s->to_row();
		foreach ( array( 'join_url', 'host_url', 'stream_url', 'studio_url' ) as $secret ) {
			$row[ $secret ] = null;
		}
		$row['password'] = '';
		$materials       = $s->unit_id > 0 ? Services::materials()->for_unit( $s->unit_id ) : array();
		$titles          = Services::materials()->titles( $materials, $lang );
		$list            = array();
		foreach ( $materials as $m ) {
			$list[] = array(
				'id'            => $m->id,
				'unit_id'       => $m->unit_id,
				'attachment_id' => $m->attachment_id,
				'url'           => $m->url,
				'title'         => $m->title,
				'label'         => $titles[ $m->id ] ?? $m->title,
				'release'       => $m->release->value,
			);
		}
		$part                    = array(
			'occurrence' => array(
				'id'                => $o->id,
				'session_id'        => $o->session_id,
				'starts_at'         => $o->starts_at,
				'ends_at'           => $o->ends_at,
				'provider_ref'      => '',
				'state'             => $o->state,
				'phase'             => $o->phase->value,
				'phase_by'          => $o->phase_by,
				'recording_kind'    => $o->recording_kind->value,
				'recording_unit_id' => $o->recording_unit_id,
			),
			'session'    => $row,
			'materials'  => $list,
		);
		$store                   = is_array( $cached ) && (int) ( $cached['until'] ?? 0 ) >= time() ? $cached : array(
			'until' => time() + self::TTL,
			'langs' => array(),
		);
		$store['langs'][ $lang ] = $part;
		set_transient( self::KEY . $occurrence_id, $store, self::TTL );
		return $part;
	}

	public static function forget( array $occurrence_ids ): void {
		foreach ( array_unique( array_map( 'intval', $occurrence_ids ) ) as $id ) {
			if ( $id > 0 ) {
				delete_transient( self::KEY . $id );
			}
		}
	}

	public static function phase_changed( $occurrence_id ): void {
		self::forget( array( (int) $occurrence_id ) );
	}

	public static function materials_changed( $unit_id ): void {
		$unit_id = (int) $unit_id;
		$ids     = array();
		foreach ( Services::live_session_repo()->for_unit( $unit_id ) as $session ) {
			$ids[] = $session->id;
		}
		if ( array() === $ids ) {
			return;
		}
		$now  = PhaseService::now();
		$repo = Services::live_session_repo();
		$drop = array();
		foreach ( array_merge( array_values( $repo->next_occurrences( $ids, $now ) ), array_values( $repo->last_occurrences( $ids, $now ) ) ) as $o ) {
			$drop[] = $o->id;
		}
		self::forget( $drop );
	}
}
