<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;

defined( 'ABSPATH' ) || exit;

final class ProgrammeGate {

	private array $memo = array();

	public function hidden_items( int $user_id, int $course_id ): array {
		return $this->hidden_items_many( $user_id, array( $course_id ) )[ $course_id ] ?? array();
	}

	public function hidden_items_many( int $user_id, array $course_ids, array $steer = array() ): array {
		$course_ids = CourseRepository::ids( $course_ids );
		$out        = array_fill_keys( $course_ids, array() );
		if ( $user_id <= 0 || array() === $course_ids ) {
			return $out;
		}
		$miss = array();
		foreach ( $course_ids as $id ) {
			if ( isset( $this->memo[ $user_id . ':' . $id ] ) && ( ! isset( $steer[ $id ] ) || count( Services::member_repo()->memberships_of( $user_id ) ) < 2 ) ) {
				$out[ $id ] = $this->memo[ $user_id . ':' . $id ];
			} else {
				$miss[] = $id;
			}
		}
		if ( array() === $miss ) {
			return $out;
		}
		foreach ( $this->compute( $user_id, $miss, $steer ) as $id => $hidden ) {
			$this->memo[ $user_id . ':' . $id ] = $hidden;
			$out[ $id ]                         = $hidden;
		}
		return $out;
	}

	public function forget( ?int $user_id = null ): void {
		if ( null === $user_id ) {
			$this->memo = array();
			return;
		}
		foreach ( array_keys( $this->memo ) as $key ) {
			if ( str_starts_with( $key, $user_id . ':' ) ) {
				unset( $this->memo[ $key ] );
			}
		}
	}

	private function compute( int $user_id, array $course_ids, array $steer = array() ): array {
		$out         = array_fill_keys( $course_ids, array() );
		$memberships = Services::member_repo()->memberships_of( $user_id );
		if ( count( $memberships ) < 2 ) {
			return $this->compute_for( $memberships[0] ?? null, $user_id, $course_ids, $out );
		}
		$unknown = array_values( array_diff( $course_ids, array_keys( $steer ) ) );
		$orgs    = array() === $unknown ? array() : Services::steering()->orgs_for( $user_id, $unknown );
		$by_org  = array();
		foreach ( $course_ids as $id ) {
			$by_org[ (int) ( $steer[ $id ] ?? $orgs[ $id ] ?? 0 ) ][] = $id;
		}
		foreach ( $by_org as $org_id => $ids ) {
			if ( $org_id <= 0 ) {
				continue;
			}
			$out = $this->compute_for( Services::member_repo()->membership_in( $org_id, $user_id ), $user_id, $ids, $out );
		}
		return $out;
	}

	private function compute_for( ?Membership $membership, int $user_id, array $course_ids, array $out ): array {
		if ( null === $membership || ! $membership->has( MemberRole::LEARNER ) || $membership->job_role_id <= 0 ) {
			return $out;
		}
		$org = Services::org_repo()->get( $membership->org_id );
		if ( null === $org || null === $org->access_tpl_id ) {
			return $out;
		}
		$rules = array();
		$rows  = Db::rows(

				'SELECT course_id, item_id FROM %i WHERE template_id = %d AND job_role_id = %d AND course_id IN (' . implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) . ')',
				array_merge( array( Db::table( 'access_rules' ), $org->access_tpl_id, $membership->job_role_id ), $course_ids )

		);
		foreach ( $rows as $row ) {
			$rules[ (int) $row['course_id'] ][] = (int) $row['item_id'];
		}
		$gated = array();
		foreach ( $rules as $course_id => $items ) {
			if ( ! in_array( 0, $items, true ) ) {
				$gated[] = (int) $course_id;
			}
		}
		if ( array() === $gated ) {
			return $out;
		}
		$items = Db::rows(

				'SELECT id, course_id FROM %i WHERE course_id IN (' . implode( ',', array_fill( 0, count( $gated ), '%d' ) ) . ') AND state = 1 ORDER BY course_id, id',
				array_merge( array( Db::table( 'items' ) ), $gated )

		);
		$staff = array();
		foreach ( $items as $row ) {
			$course_id = (int) $row['course_id'];
			$item_id   = (int) $row['id'];
			if ( in_array( $item_id, $rules[ $course_id ], true ) ) {
				continue;
			}
			if ( ! isset( $staff[ $course_id ] ) ) {
				$course              = Services::course_repo()->get( $course_id );
				$staff[ $course_id ] = null !== $course && Users::can( $user_id, 'edit_post', $course->home_post_id );
			}
			if ( ! $staff[ $course_id ] ) {
				$out[ $course_id ][] = $item_id;
			}
		}
		return $out;
	}
}
