<?php

namespace RoosterLMS\Account;

use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Enrolment\EnrolmentStatus;

defined( 'ABSPATH' ) || exit;

final class AnnouncementRepository {

	public const DAYS = 90;

	public static function get( int $id ): ?Announcement {
		if ( $id <= 0 ) {
			return null;
		}
		$row = Db::row( 'SELECT * FROM %i WHERE id = %d', Db::table( 'announcements' ), $id );
		return null === $row ? null : Announcement::from_row( $row );
	}

	public static function for_learner( int $user_id, int $limit = 20 ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		$since = gmdate( 'Y-m-d H:i:s', Clock::timestamp() - self::DAYS * DAY_IN_SECONDS );
		$scope = self::learner_scope( $user_id );
		$rows  = Db::rows(
			'SELECT a.* FROM %i a WHERE a.status = %d AND a.audience = %d AND a.published_at >= %s AND ' . $scope[0] . ' ORDER BY a.published_at DESC, a.id DESC LIMIT %d',
			array_merge( array( Db::table( 'announcements' ), Announcement::PUBLISHED, AnnouncementAudience::SCOPE->value, $since ), $scope[1], array( max( 1, min( 50, $limit ) ) ) )
		);
		return array_map( array( Announcement::class, 'from_row' ), $rows );
	}

	public static function count_new_for_learner( int $user_id, string $since ): int {
		if ( $user_id <= 0 ) {
			return 0;
		}
		$scope = self::learner_scope( $user_id );
		return (int) Db::value(
			'SELECT COUNT(*) FROM %i a WHERE a.status = %d AND a.audience = %d AND a.published_at > %s AND ' . $scope[0],
			array_merge( array( Db::table( 'announcements' ), Announcement::PUBLISHED, AnnouncementAudience::SCOPE->value, $since ), $scope[1] )
		);
	}

	private static function learner_scope( int $user_id ): array {
		return array(
			'( ( a.scope_type = %d AND a.scope_id IN ( SELECT e.course_id FROM %i e WHERE e.user_id = %d AND e.status = %d ) )
				OR ( a.scope_type = %d AND a.scope_id IN ( SELECT m.org_id FROM %i m WHERE m.user_id = %d AND m.left_at IS NULL )
					AND ( a.course_id = 0 OR EXISTS ( SELECT 1 FROM %i g WHERE g.org_id = a.scope_id AND g.user_id = %d AND g.course_id = a.course_id AND g.revoked_at IS NULL ) ) ) )',
			array( Announcement::SCOPE_COURSE, Db::table( 'enrolments' ), $user_id, EnrolmentStatus::ACTIVE->value, Announcement::SCOPE_ORG, Db::table( 'org_members' ), $user_id, Db::table( 'grants' ), $user_id ),
		);
	}

	public static function by_author( int $author_id, int $limit = 50, int $offset = 0 ): array {
		$rows = Db::rows( 'SELECT * FROM %i WHERE author_id = %d AND audience = %d ORDER BY published_at DESC, id DESC LIMIT %d OFFSET %d', Db::table( 'announcements' ), $author_id, AnnouncementAudience::SCOPE->value, max( 1, min( 100, $limit ) ), max( 0, $offset ) );
		return array_map( array( Announcement::class, 'from_row' ), $rows );
	}

	public static function count_by_author( int $author_id ): int {
		return (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE author_id = %d AND audience = %d', Db::table( 'announcements' ), $author_id, AnnouncementAudience::SCOPE->value );
	}

	public static function published( array $ids ): array {
		$ids = array_values( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) );
		if ( array() === $ids ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT * FROM %i WHERE status = %d AND id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY published_at, id /* outside-tx */', array_merge( array( Db::table( 'announcements' ), Announcement::PUBLISHED ), $ids ) ) as $row ) {
			$out[ (int) $row['id'] ] = Announcement::from_row( $row );
		}
		return $out;
	}
}
