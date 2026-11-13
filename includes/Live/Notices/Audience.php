<?php

namespace RoosterLMS\Live\Notices;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\Live\Placement;
use RoosterLMS\Live\Session;

defined( 'ABSPATH' ) || exit;

final class Audience {

	public static function holders( Session $s, int $after, int $limit ): array {
		if ( Placement::APPOINTMENT === $s->placement ) {
			return self::attendees( $s, $after, $limit );
		}
		if ( $s->course_id <= 0 || ! $s->placement->in_course() ) {
			return array();
		}
		$out        = array();
		$visibility = Services::live_visibility();
		$cursor     = $after;
		$found      = 0;
		while ( $found < $limit ) {
			$ids = array_map( 'intval', Db::col( 'SELECT user_id FROM %i WHERE course_id = %d AND status = %d AND user_id > %d ORDER BY user_id LIMIT %d /* outside-tx */', Db::table( 'enrolments' ), $s->course_id, EnrolmentStatus::ACTIVE->value, $cursor, 200 ) );
			if ( array() === $ids ) {
				break;
			}
			foreach ( $ids as $user_id ) {
				$cursor = $user_id;
				if ( $visibility->can_edit( $s, $user_id ) || ! $visibility->can_see( $s, $user_id ) ) {
					continue;
				}
				$out[] = $user_id;
				++$found;
				if ( $found >= $limit ) {
					break;
				}
			}
			if ( count( $ids ) < 200 ) {
				break;
			}
		}
		return $out;
	}

	private static function attendees( Session $s, int $after, int $limit ): array {
		$visibility = Services::live_visibility();
		$out        = array();
		foreach ( $visibility->attendees( $s ) as $user_id ) {
			if ( $user_id <= $after || $visibility->can_edit( $s, $user_id ) || ! $visibility->can_see( $s, $user_id ) ) {
				continue;
			}
			$out[] = $user_id;
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}
}
