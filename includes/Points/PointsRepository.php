<?php

namespace RoosterLMS\Points;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;

defined( 'ABSPATH' ) || exit;

final class PointsRepository {

	private ?array $rules = null;

	public function rules(): array {
		if ( null === $this->rules ) {
			$stored = array();
			foreach ( Db::rows( 'SELECT event, points, state FROM %i', Db::table( 'points_rules' ) ) as $row ) {
				$stored[ (int) $row['event'] ] = array(
					'points' => (int) $row['points'],
					'state'  => (int) $row['state'],
				);
			}
			$this->rules = array();
			foreach ( PointsEvent::cases() as $event ) {
				$this->rules[ $event->value ] = $stored[ $event->value ] ?? array(
					'points' => $event->default_points(),
					'state'  => 1,
				);
			}
		}
		return $this->rules;
	}

	public function points_for( PointsEvent $event ): int {
		$rule = $this->rules()[ $event->value ];
		return 1 === $rule['state'] ? $rule['points'] : 0;
	}

	public function forget(): void {
		$this->rules = null;
	}

	public function total( int $user_id ): int {
		return (int) Db::value( 'SELECT total FROM %i WHERE user_id = %d', Db::table( 'points_totals' ), $user_id );
	}

	public function rank( int $user_id ): int {
		$total = $this->total( $user_id );
		if ( $total <= 0 ) {
			return 0;
		}
		return 1 + (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE total > %d', Db::table( 'points_totals' ), $total );
	}

	public function history( int $user_id, int $before, int $limit ): array {
		global $wpdb;
		$sql  = $before > 0
			? SqlPart::of( 'SELECT id, event, object_type, object_id, points, created_at FROM %i WHERE user_id = %d AND id < %d ORDER BY id DESC LIMIT %d', Db::table( 'points_ledger' ), $user_id, $before, max( 1, min( 100, $limit ) ) )
			: SqlPart::of( 'SELECT id, event, object_type, object_id, points, created_at FROM %i WHERE user_id = %d ORDER BY id DESC LIMIT %d', Db::table( 'points_ledger' ), $user_id, max( 1, min( 100, $limit ) ) );
		$out  = array();
		foreach ( Db::rows( $sql ) as $row ) {
			$out[] = array(
				'id'          => (int) $row['id'],
				'event'       => (int) $row['event'],
				'object_type' => (int) $row['object_type'],
				'object_id'   => (int) $row['object_id'],
				'points'      => (int) $row['points'],
				'created_at'  => (string) $row['created_at'],
			);
		}
		return $out;
	}

	public function history_count( int $user_id ): int {
		return (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', Db::table( 'points_ledger' ), $user_id );
	}

	public function has_award( int $user_id, PointsEvent $event, PointsObject $type, int $object_id ): bool {
		return null !== Db::value( 'SELECT id FROM %i WHERE user_id = %d AND event = %d AND object_type = %d AND object_id = %d LIMIT 1', Db::table( 'points_ledger' ), $user_id, $event->value, $type->value, $object_id );
	}

	public function top( int $limit, ?array $org_ids = null ): array {
		global $wpdb;
		$limit = max( 1, min( 100, $limit ) );
		if ( null === $org_ids ) {
			$sql = SqlPart::of( 'SELECT user_id, total FROM %i WHERE total > 0 ORDER BY total DESC, user_id ASC LIMIT %d', Db::table( 'points_totals' ), $limit );
		} else {
			$org_ids = array_values( array_unique( array_filter( array_map( 'intval', $org_ids ), static fn( int $id ): bool => $id > 0 ) ) );
			if ( array() === $org_ids ) {
				return array();
			}
			$sql = SqlPart::of(
				'SELECT t.user_id, t.total FROM %i t WHERE t.total > 0 AND EXISTS ( SELECT 1 FROM %i m WHERE m.user_id = t.user_id AND m.left_at IS NULL AND m.org_id IN (' . implode( ',', array_fill( 0, count( $org_ids ), '%d' ) ) . ') ) ORDER BY t.total DESC, t.user_id ASC LIMIT %d',
				array_merge( array( Db::table( 'points_totals' ), Db::table( 'org_members' ) ), $org_ids, array( $limit ) )
			);
		}
		$out = array();
		foreach ( Db::rows( $sql ) as $row ) {
			$out[] = array(
				'user_id' => (int) $row['user_id'],
				'total'   => (int) $row['total'],
			);
		}
		return $out;
	}
}
