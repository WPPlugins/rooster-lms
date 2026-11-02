<?php

namespace RoosterLMS\Enrolment;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class GrantRepository {

	private array $active = array();

	public function active_for_org_users( OrgScope $scope, int $org_id, array $user_ids ): array {
		$scope->require_manage( $org_id );
		$user_ids = CourseRepository::ids( $user_ids );
		$out      = array_fill_keys( $user_ids, array() );
		if ( array() === $user_ids ) {
			return $out;
		}
		$rows = Db::rows(

				'SELECT * FROM %i WHERE org_id = %d AND user_id IN (' . implode( ',', array_fill( 0, count( $user_ids ), '%d' ) ) . ') AND revoked_at IS NULL ORDER BY user_id, course_id',
				array_merge( array( Db::table( 'grants' ), $org_id ), $user_ids )

		);
		foreach ( $rows as $row ) {
			$grant                    = Grant::from_row( $row );
			$out[ $grant->user_id ][] = $grant;
		}
		return $out;
	}

	public function page_for_org( OrgScope $scope, int $org_id, GrantListQuery $q ): array {
		$scope->require_manage( $org_id );
		global $wpdb;
		$per_page = max( 1, min( 100, $q->per_page ) );
		$page     = max( 1, $q->page );
		$where    = SqlPart::of( 'FROM %i WHERE org_id = %d AND revoked_at IS NULL', Db::table( 'grants' ), $org_id );
		if ( $q->user_id > 0 ) {
			$where = $where->add( SqlPart::of( ' AND user_id = %d', $q->user_id ) );
		}
		if ( $q->course_id > 0 ) {
			$where = $where->add( SqlPart::of( ' AND course_id = %d', $q->course_id ) );
		}
		$rows  = Db::rows( SqlPart::of( 'SELECT * ' )->add( $where )->add( SqlPart::of( ' ORDER BY user_id, course_id LIMIT %d OFFSET %d', $per_page, ( $page - 1 ) * $per_page ) ) );
		$total = ( 1 === $page && count( $rows ) < $per_page ) ? count( $rows ) : (int) Db::value( SqlPart::of( 'SELECT COUNT(*) ' )->add( $where ) );
		return array(
			'rows'  => array_map( array( Grant::class, 'from_row' ), $rows ),
			'total' => $total,
		);
	}

	public function active_for( int $user_id, int $course_id ): array {
		$key = $user_id . ':' . $course_id;
		if ( ! isset( $this->active[ $key ] ) ) {
			$rows                 = Db::rows( 'SELECT * FROM %i WHERE user_id = %d AND course_id = %d AND revoked_at IS NULL ORDER BY org_id', Db::table( 'grants' ), $user_id, $course_id );
			$this->active[ $key ] = array_map( array( Grant::class, 'from_row' ), $rows );
		}
		return $this->active[ $key ];
	}

	public function has_active_for_user( int $user_id ): bool {
		return null !== Db::value( 'SELECT id FROM %i WHERE user_id = %d AND revoked_at IS NULL LIMIT 1', Db::table( 'grants' ), $user_id );
	}

	public function forget( int $user_id ): void {
		foreach ( array_keys( $this->active ) as $key ) {
			if ( str_starts_with( $key, $user_id . ':' ) ) {
				unset( $this->active[ $key ] );
			}
		}
	}
}
