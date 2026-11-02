<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Users;
use RoosterLMS\Import\Amelia\Tables;
use RoosterLMS\Jobs\RunStatus;

defined( 'ABSPATH' ) || exit;

final class DeletableAccounts {

	public const CHUNK = 1000;

	private const DISSOLVE_RUNS = 20;

	public static function allowed( Actor $actor ): bool {
		return $actor->is_trusted() || ( $actor->user_id > 0 && ! $actor->is_learner() && Users::can( $actor->user_id, 'delete_users' ) );
	}

	public static function rule_text(): string {
		return __( 'Only learner accounts that hold nothing outside this organisation are deleted.', 'rooster-lms' ) . ' '
			. __( 'An account is kept when it is an administrator or another protected account, is a member of another organisation, has a role in any organisation (or ever had one in this one), staffs a course, has a course assignment or a certificate from the site or another organisation (even an ended one), has a quiz attempt in a course this organisation never assigned to it, has a plan of its own, made a purchase or has a WooCommerce order or subscription, or when an add-on keeps it.', 'rooster-lms' );
	}

	public static function filter( int $org_id, array $user_ids ): array {
		$ids = CourseRepository::ids( $user_ids );
		if ( $org_id <= 0 || array() === $ids ) {
			return array();
		}
		sort( $ids );
		$out = array();
		foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
			$out = array_merge( $out, self::chunk( $org_id, $chunk ) );
		}
		return $out;
	}

	public static function count( int $org_id ): array {
		$candidates = self::candidates( $org_id, 0, self::CHUNK + 1 );
		$more       = count( $candidates ) > self::CHUNK;
		return array(
			'count' => count( self::filter( $org_id, array_slice( $candidates, 0, self::CHUNK ) ) ),
			'more'  => $more,
		);
	}

	public static function candidates( int $org_id, int $after_id, int $limit, bool $current = true ): array {
		if ( $org_id <= 0 ) {
			return array();
		}
		global $wpdb;
		$ended = array();
		foreach ( self::dissolve_windows( $org_id ) as $window ) {
			$ended[] = SqlPart::of( '( m.left_at >= %s AND m.left_at <= %s )', $window[0], $window[1] );
		}
		$when = $current ? array_merge( array( 'm.left_at IS NULL' ), $ended ) : $ended;
		if ( array() === $when ) {
			return array();
		}
		return array_map(
			'intval',
			Db::col( SqlPart::of( 'SELECT m.user_id FROM %i m WHERE m.org_id = %d AND m.roles = %d AND m.user_id > %d AND ( ', Db::table( 'org_members' ), $org_id, MemberRole::LEARNER->value, max( 0, $after_id ) )->add( SqlPart::join( ' OR ', $when ) )->add( SqlPart::of( ' ) ORDER BY m.user_id LIMIT %d', max( 1, $limit ) ) ) )
		);
	}

	public static function dissolve_windows( int $org_id ): array {
		$out = array();
		foreach ( Db::rows( 'SELECT started_at, finished_at FROM %i WHERE kind = %s AND status = %d AND options_json LIKE %s ORDER BY id DESC LIMIT %d', Db::table( 'runs' ), OrgDissolution::RUN_KIND, RunStatus::DONE->value, OrgDeletion::options_like( $org_id ), self::DISSOLVE_RUNS ) as $row ) {
			if ( null !== $row['started_at'] && null !== $row['finished_at'] ) {
				$out[] = array( (string) $row['started_at'], (string) $row['finished_at'] );
			}
		}
		return $out;
	}

	private static function chunk( int $org_id, array $ids ): array {
		global $wpdb;
		$rows = Db::col(

				'SELECT m.user_id FROM %i m JOIN %i wu ON wu.ID = m.user_id WHERE m.org_id = %d AND m.user_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND m.roles = %d'
				. ' AND NOT EXISTS ( SELECT 1 FROM %i o WHERE o.user_id = m.user_id AND o.left_at IS NULL AND o.org_id <> m.org_id )'
				. ' AND NOT EXISTS ( SELECT 1 FROM %i ra WHERE ra.user_id = m.user_id AND ( ra.open_slot = 1 OR ra.org_id = m.org_id ) )'
				. ' AND NOT EXISTS ( SELECT 1 FROM %i g WHERE g.user_id = m.user_id AND g.org_id <> m.org_id )'
				. ' AND NOT EXISTS ( SELECT 1 FROM %i ce WHERE ce.user_id = m.user_id AND ce.org_id <> m.org_id )'
				. ' AND NOT EXISTS ( SELECT 1 FROM %i a WHERE a.user_id = m.user_id AND NOT EXISTS ( SELECT 1 FROM %i ag WHERE ag.org_id = m.org_id AND ag.user_id = a.user_id AND ag.course_id = a.course_id ) )'
				. ' AND NOT EXISTS ( SELECT 1 FROM %i s WHERE s.user_id = m.user_id )'
				. ' AND NOT EXISTS ( SELECT 1 FROM %i pa WHERE pa.user_id = m.user_id AND pa.org_id = 0 AND pa.open_slot = 1 )'
				. ' AND NOT EXISTS ( SELECT 1 FROM %i cs WHERE cs.user_id = m.user_id )'
				. ' ORDER BY m.user_id',
				array_merge(
					array( Db::table( 'org_members' ), $wpdb->users, $org_id ),
					$ids,
					array(
						MemberRole::LEARNER->value,
						Db::table( 'org_members' ),
						Db::table( 'role_assignments' ),
						Db::table( 'grants' ),
						Db::table( 'certificates' ),
						Db::table( 'attempts' ),
						Db::table( 'grants' ),
						Db::table( 'sales' ),
						Db::table( 'plan_assignments' ),
						Db::table( 'course_staff' ),
					)
				)

		);
		$left = array_map( 'intval', $rows );
		if ( array() === $left ) {
			return array();
		}
		$left = array_values( array_diff( $left, self::customers( $left ) ) );
		if ( array() === $left ) {
			return array();
		}
		ProtectedAccounts::prime( $left );
		$left = array_values( array_filter( $left, static fn( int $id ): bool => ! ProtectedAccounts::is_protected( $id ) ) );
		if ( array() === $left ) {
			return array();
		}
		$vetoed = apply_filters( 'rooster_lms_org_delete_account_vetoes', array(), $org_id, $left );
		$vetoed = is_array( $vetoed ) ? array_map( 'intval', $vetoed ) : array();
		return array_values( array_diff( $left, $vetoed ) );
	}

	private static function customers( array $ids ): array {
		global $wpdb;
		$out = array();
		if ( Tables::exists( 'wc_orders' ) ) {
			$out = array_map( 'intval', Db::col( 'SELECT DISTINCT customer_id FROM %i WHERE customer_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Tables::table( 'wc_orders' ) ), $ids ) ) );
		}
		$strings = array_map( 'strval', $ids );
		$posts   = Db::col(

				"SELECT DISTINCT pm.meta_value FROM %i pm JOIN %i p ON p.ID = pm.post_id WHERE pm.meta_key = '_customer_user' AND pm.meta_value IN (" . implode( ',', array_fill( 0, count( $strings ), '%s' ) ) . ") AND p.post_type IN ('shop_order', 'shop_subscription')",
				array_merge( array( $wpdb->postmeta, $wpdb->posts ), $strings )

		);
		return array_values( array_unique( array_merge( $out, array_map( 'intval', $posts ) ) ) );
	}
}
