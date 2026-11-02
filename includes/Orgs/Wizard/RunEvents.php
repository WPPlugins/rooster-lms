<?php

namespace RoosterLMS\Orgs\Wizard;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Fold;
use RoosterLMS\Ledger\Verb;
use RoosterLMS\Orgs\OrgStatus;

defined( 'ABSPATH' ) || exit;

final class RunEvents {

	public static function max_id(): int {
		return (int) Db::value( 'SELECT COALESCE(MAX(id), 0) FROM %i /* outside-tx */', Db::table( 'events' ) );
	}

	public static function collect( array $ranges, array $org_ids, int $mark, int $actor_id ): array {
		$org_ids = array_values( array_unique( array_filter( array_map( 'intval', $org_ids ) ) ) );
		if ( array() === $org_ids ) {
			return self::normalise( $ranges );
		}
		global $wpdb;
		$rows = Db::rows( SqlPart::of( 'SELECT id, org_id, actor_id FROM %i WHERE id > %d', Db::table( 'events' ), $mark )->add( SqlPart::and_in( 'org_id', $org_ids ) )->add( ' ORDER BY id /* outside-tx */' ) );
		$open = array();
		foreach ( $rows as $row ) {
			$org = (string) (int) $row['org_id'];
			$id  = (int) $row['id'];
			if ( in_array( (int) $row['actor_id'], array( $actor_id, 0 ), true ) ) {
				if ( isset( $open[ $org ] ) ) {
					$last                       = count( $ranges[ $org ] ) - 1;
					$ranges[ $org ][ $last ][1] = $id;
				} else {
					$ranges[ $org ][] = array( $id, $id );
					$open[ $org ]     = true;
				}
			} else {
				unset( $open[ $org ] );
			}
		}
		return self::normalise( $ranges );
	}

	public static function normalise( array ...$sets ): array {
		$all = array();
		foreach ( $sets as $set ) {
			foreach ( $set as $org => $list ) {
				foreach ( (array) $list as $range ) {
					if ( is_array( $range ) && isset( $range[0], $range[1] ) ) {
						$all[ (string) (int) $org ][] = array( (int) $range[0], (int) $range[1] );
					}
				}
			}
		}
		$out = array();
		foreach ( $all as $org => $list ) {
			usort( $list, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );
			$merged = array();
			foreach ( $list as $range ) {
				$last = count( $merged ) - 1;
				if ( $last >= 0 && $range[0] <= $merged[ $last ][1] + 1 ) {
					$merged[ $last ][1] = max( $merged[ $last ][1], $range[1] );
				} else {
					$merged[] = $range;
				}
			}
			$out[ $org ] = $merged;
		}
		return $out;
	}

	public static function foreign( array $org_ids, int $since, array $own ): array {
		$org_ids = array_values( array_unique( array_filter( array_map( 'intval', $org_ids ) ) ) );
		if ( array() === $org_ids ) {
			return array();
		}
		foreach ( $org_ids as $id ) {
			Services::org_repo()->forget( $id );
		}
		$found = Services::org_repo()->get_many( $org_ids );
		$out   = array();
		$live  = array();
		foreach ( $org_ids as $id ) {
			$org = $found[ $id ] ?? null;
			if ( null === $org || OrgStatus::DELETED === $org->status ) {
				$out[ $id ] = 'deleted';
			} else {
				$live[] = $id;
			}
		}
		if ( array() === $live ) {
			return $out;
		}
		global $wpdb;
		$own   = self::normalise( $own );
		$parts = array();
		foreach ( $live as $id ) {
			$part = SqlPart::of( '(org_id = %d', $id );
			foreach ( $own[ (string) $id ] ?? array() as $range ) {
				$part = $part->add( SqlPart::of( ' AND id NOT BETWEEN %d AND %d', $range[0], $range[1] ) );
			}
			$parts[] = $part->add( ')' );
		}
		$rows = Db::rows(
			SqlPart::of(
				'SELECT org_id, MAX(CASE WHEN verb = %d THEN 1 ELSE 0 END) AS joined FROM %i WHERE id > %d AND NOT ( verb = %d AND actor_id = 0 ) AND (',
				Verb::MEMBER_ADDED->value,
				Db::table( 'events' ),
				$since,
				Verb::CATALOGUE_ADDED->value
			)->add( SqlPart::join( ' OR ', $parts ) )->add( ') GROUP BY org_id /* outside-tx */' )
		);
		foreach ( $rows as $row ) {
			$out[ (int) $row['org_id'] ] = 1 === (int) $row['joined'] ? 'has_members_since' : 'changed';
		}
		return $out;
	}

	public static function created_since( int $mark, int $actor_id, string $name, array $taken ): int {
		$key  = Fold::fold( $name );
		$rows = Db::rows( 'SELECT e.org_id, o.name FROM %i e JOIN %i o ON o.id = e.org_id WHERE e.id > %d AND e.verb = %d AND e.actor_id = %d ORDER BY e.id /* outside-tx */', Db::table( 'events' ), Db::table( 'orgs' ), $mark, Verb::ORG_CREATED->value, $actor_id );
		foreach ( $rows as $row ) {
			if ( ! in_array( (int) $row['org_id'], $taken, true ) && Fold::fold( (string) $row['name'] ) === $key ) {
				return (int) $row['org_id'];
			}
		}
		return 0;
	}

	public static function members_since( int $mark, int $actor_id, array $org_ids ): array {
		$org_ids = array_values( array_unique( array_filter( array_map( 'intval', $org_ids ) ) ) );
		if ( array() === $org_ids ) {
			return array();
		}
		global $wpdb;
		$out  = array();
		$rows = Db::rows( SqlPart::of( 'SELECT org_id, user_id FROM %i WHERE id > %d AND actor_id = %d AND verb IN (%d, %d)', Db::table( 'events' ), $mark, $actor_id, Verb::MEMBER_ADDED->value, Verb::MEMBER_ROLES_CHANGED->value )->add( SqlPart::and_in( 'org_id', $org_ids ) )->add( ' /* outside-tx */' ) );
		foreach ( $rows as $row ) {
			$out[ (int) $row['org_id'] ][ (int) $row['user_id'] ] = true;
		}
		return $out;
	}
}
