<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Providers;
use RoosterLMS\Orgs\AccessTemplate;
use RoosterLMS\Orgs\Branch;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\MemberStatus;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Reports\ScopedStats;

defined( 'ABSPATH' ) || exit;

final class Reads {

	public static function matrix_courses( AccessTemplate $template, int $after, int $limit ): array {
		global $wpdb;
		$limit = max( 1, $limit );
		if ( $template->is_master() ) {
			$sql = SqlPart::of(
				'SELECT id FROM %i WHERE state = %d AND id > %d ORDER BY id LIMIT %d',
				Db::table( 'courses' ),
				ObjectState::ACTIVE->value,
				max( 0, $after ),
				$limit + 1
			);
		} else {
			$sql = SqlPart::of(
				'SELECT c.course_id FROM %i c JOIN %i co ON co.id = c.course_id AND co.state = %d
				WHERE c.org_id = %d AND c.course_id > %d ORDER BY c.course_id LIMIT %d',
				Db::table( 'org_catalogue' ),
				Db::table( 'courses' ),
				ObjectState::ACTIVE->value,
				$template->org_id,
				max( 0, $after ),
				$limit + 1
			);
		}
		$ids = array_map( 'intval', Db::col( $sql ) );
		return array(
			'ids'  => array_slice( $ids, 0, $limit ),
			'more' => count( $ids ) > $limit,
		);
	}

	public static function rules_of_courses( int $template_id, array $course_ids ): array {
		$course_ids = self::ids( $course_ids );
		$out        = array_fill_keys( $course_ids, array() );
		if ( array() === $course_ids ) {
			return $out;
		}
		$rows = Db::rows(

				'SELECT job_role_id, course_id, item_id FROM %i WHERE template_id = %d AND course_id IN (' . implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) . ') ORDER BY course_id, job_role_id, item_id',
				array_merge( array( Db::table( 'access_rules' ), $template_id ), $course_ids )

		);
		foreach ( $rows as $row ) {
			$out[ (int) $row['course_id'] ][] = array(
				'job_role_id' => (int) $row['job_role_id'],
				'item_id'     => (int) $row['item_id'],
			);
		}
		return $out;
	}

	public static function items_of_courses( array $course_ids ): array {
		$course_ids = self::ids( $course_ids );
		$out        = array_fill_keys( $course_ids, array() );
		if ( array() === $course_ids ) {
			return $out;
		}
		$rows = Db::rows(

				'SELECT i.id, i.course_id, i.unit_id FROM %i i
				JOIN %i u ON u.id = i.unit_id AND u.state = %d
				LEFT JOIN %i s ON s.id = i.section_id
				WHERE i.course_id IN (' . implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) . ') AND i.state = %d
				ORDER BY i.course_id, i.section_id IS NOT NULL, s.position, s.id, i.position, i.id',
				array_merge(
					array( Db::table( 'items' ), Db::table( 'units' ), ObjectState::ACTIVE->value, Db::table( 'sections' ) ),
					$course_ids,
					array( ObjectState::ACTIVE->value )
				)

		);
		foreach ( $rows as $row ) {
			$out[ (int) $row['course_id'] ][] = array(
				'item_id' => (int) $row['id'],
				'unit_id' => (int) $row['unit_id'],
			);
		}
		return $out;
	}

	public static function titles( array $course_ids, array $unit_ids, string $lang ): array {
		$course_ids = self::ids( $course_ids );
		$unit_ids   = self::ids( $unit_ids );
		$found      = array(
			ObjectType::COURSE->value => array(),
			ObjectType::UNIT->value   => array(),
		);
		if ( array() !== $course_ids || array() !== $unit_ids ) {
			global $wpdb;
			$where = array();
			if ( array() !== $course_ids ) {
				$where[] = SqlPart::of( '( op.object_type = %d AND op.object_id IN (' . implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) . ') )', array_merge( array( ObjectType::COURSE->value ), $course_ids ) );
			}
			if ( array() !== $unit_ids ) {
				$where[] = SqlPart::of( '( op.object_type = %d AND op.object_id IN (' . implode( ',', array_fill( 0, count( $unit_ids ), '%d' ) ) . ') )', array_merge( array( ObjectType::UNIT->value ), $unit_ids ) );
			}
			$rows = Db::rows(
				SqlPart::of( "SELECT op.object_type, op.object_id, op.lang, op.post_id, p.post_title FROM %i op JOIN %i p ON p.ID = op.post_id AND p.post_status = 'publish' WHERE ", Db::table( 'object_posts' ), $wpdb->posts )->add( SqlPart::join( ' OR ', $where ) )->add( ' ORDER BY op.object_type, op.object_id, op.post_id' )
			);
			foreach ( $rows as $row ) {
				$type = (int) $row['object_type'];
				if ( isset( $found[ $type ] ) ) {
					$found[ $type ][ (int) $row['object_id'] ][ (string) $row['lang'] ] = (string) $row['post_title'];
				}
			}
		}
		$default = Language::normalize( Providers::current()->default_language() );
		$pick    = static function ( array $by_lang ) use ( $lang, $default ): ?string {
			if ( array() === $by_lang ) {
				return null;
			}
			$title = $by_lang[ $lang ] ?? $by_lang[ $default ] ?? reset( $by_lang );
			$title = wp_strip_all_tags( html_entity_decode( (string) $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			return '' !== trim( $title ) ? $title : __( '(no title)', 'rooster-lms' );
		};
		$out     = array(
			'courses' => array(),
			'units'   => array(),
		);
		foreach ( $course_ids as $id ) {
			/* translators: %d: course ID. */
			$out['courses'][ $id ] = $pick( $found[ ObjectType::COURSE->value ][ $id ] ?? array() ) ?? sprintf( __( 'Unavailable course #%d', 'rooster-lms' ), $id );
		}
		foreach ( $unit_ids as $id ) {
			/* translators: %d: lesson ID. */
			$out['units'][ $id ] = $pick( $found[ ObjectType::UNIT->value ][ $id ] ?? array() ) ?? sprintf( __( 'Unavailable lesson #%d', 'rooster-lms' ), $id );
		}
		return $out;
	}

	public static function course_stats( int $org_id, ?OrgScope $scope = null ): array {
		if ( null !== $scope && null !== $scope->unit_scope( $org_id, OrgScope::REPORT_MASK ) ) {
			return ScopedStats::per_course( $scope, $org_id );
		}
		$out = array();
		foreach ( Db::rows( 'SELECT course_id, assigned, not_started, in_progress, completed FROM %i WHERE org_id = %d ORDER BY course_id', Db::table( 'org_course_stats' ), $org_id ) as $row ) {
			$out[ (int) $row['course_id'] ] = array(
				'assigned'    => (int) $row['assigned'],
				'not_started' => (int) $row['not_started'],
				'in_progress' => (int) $row['in_progress'],
				'completed'   => (int) $row['completed'],
			);
		}
		return $out;
	}

	public static function member_mix( OrgScope $scope, int $org_id, string $today ): array {
		global $wpdb;
		$multi = $scope->multi_unit( $org_id );
		if ( $multi ) {
			$rows = Db::rows(
				SqlPart::of(
					'SELECT 1 AS rl_kind, roles, status, COALESCE(job_role_id, 0) AS rl_role, 0 AS rl_place,
						( active_until IS NOT NULL AND active_until < %s ) AS rl_expired, COUNT(*) AS n
					FROM %i WHERE org_id = %d AND left_at IS NULL',
					$today,
					Db::table( 'org_members' ),
					$org_id
				)->add( Branch::where( $scope, $org_id, '', OrgScope::REPORT_MASK ) )->add( '
					GROUP BY roles, status, rl_role, rl_expired
				UNION ALL SELECT 2 AS rl_kind, 0, 0, 0, t.rl_unit, 0, SUM(t.n) FROM ( ' )->add( Services::placement_repo()->people_by_unit_sql( $org_id, $scope->unit_scope( $org_id, OrgScope::REPORT_MASK ), MemberRole::LEARNER->value ) )->add( ' ) t GROUP BY t.rl_unit HAVING SUM(t.n) > 0' )
			);
		} else {
			$rows = Db::rows(
				SqlPart::of(
					'SELECT roles, status, COALESCE(job_role_id, 0) AS rl_role, COALESCE(location_id, 0) AS rl_place,
						( active_until IS NOT NULL AND active_until < %s ) AS rl_expired, COUNT(*) AS n
					FROM %i WHERE org_id = %d AND left_at IS NULL',
					$today,
					Db::table( 'org_members' ),
					$org_id
				)->add( $scope->unit_where( $org_id, 'location_id', OrgScope::REPORT_MASK ) )->add( '
					GROUP BY roles, status, rl_role, rl_place, rl_expired' )
			);
		}
		$members = array(
			'total'       => 0,
			'learners'    => 0,
			'managers'    => 0,
			'instructors' => 0,
			'reporters'   => 0,
		);
		$status  = array(
			'active'    => 0,
			'graduated' => 0,
			'inactive'  => 0,
			'expired'   => 0,
		);
		$roles   = array();
		$places  = array();
		foreach ( $rows as $row ) {
			$n = (int) $row['n'];
			if ( 2 === (int) ( $row['rl_kind'] ?? 0 ) ) {
				$places[ (int) $row['rl_place'] ] = $n;
				continue;
			}
			$bits  = (int) $row['roles'];
			$state = MemberStatus::tryFrom( (int) $row['status'] ) ?? MemberStatus::ACTIVE;

			$members['total']       += $n;
			$members['managers']    += ( $bits & MemberRole::MANAGER->value ) !== 0 ? $n : 0;
			$members['instructors'] += ( $bits & MemberRole::INSTRUCTOR->value ) !== 0 ? $n : 0;
			$members['reporters']   += ( $bits & MemberRole::REPORTER->value ) !== 0 ? $n : 0;
			if ( ( $bits & MemberRole::LEARNER->value ) === 0 ) {
				continue;
			}
			$members['learners'] += $n;
			$key                  = MemberStatus::ACTIVE === $state && 1 === (int) $row['rl_expired'] ? 'expired' : $state->slug();
			$status[ $key ]       = ( $status[ $key ] ?? 0 ) + $n;
			$role                 = (int) $row['rl_role'];
			$roles[ $role ]       = ( $roles[ $role ] ?? 0 ) + $n;
			if ( ! $multi ) {
				$place            = (int) $row['rl_place'];
				$places[ $place ] = ( $places[ $place ] ?? 0 ) + $n;
			}
		}
		ksort( $roles );
		ksort( $places );
		return array(
			'members'         => $members,
			'by_job_role'     => $roles,
			'by_location'     => $places,
			'by_staff_status' => $status,
		);
	}

	private static function ids( array $ids ): array {
		$out = array();
		foreach ( $ids as $id ) {
			if ( is_numeric( $id ) && (int) $id > 0 ) {
				$out[ (int) $id ] = (int) $id;
			}
		}
		ksort( $out );
		return array_values( $out );
	}
}
