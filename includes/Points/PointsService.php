<?php

namespace RoosterLMS\Points;

use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class PointsService {

	public const CAP = 'rooster_lms_manage_settings';

	public const MAX_POINTS = 100000;

	public function award( int $user_id, PointsEvent $event, PointsObject $type, int $object_id, ?int $points = null ): int {
		if ( $user_id <= 0 || ! Settings::get( 'points_enabled' ) ) {
			return 0;
		}
		$points ??= Services::points_repo()->points_for( $event );
		if ( 0 === $points ) {
			return 0;
		}
		return (int) Transaction::run(
			static function () use ( $user_id, $event, $type, $object_id, $points ): int {
			self::lock_total( $user_id );
				if ( 0 !== self::net( $user_id, $event, $type, $object_id ) ) {
					return 0;
				}
				return self::write( $user_id, $event, $type, $object_id, $points, Transaction::now() );
			}
		);
	}

	public function settle( int $user_id, PointsEvent $event, PointsObject $type, int $object_id, bool $should ): int {
		if ( $user_id <= 0 || ! Settings::get( 'points_enabled' ) ) {
			return 0;
		}
		$points = Services::points_repo()->points_for( $event );
		if ( 0 === $points ) {
			return 0;
		}
		return (int) Transaction::run(
			static function () use ( $user_id, $event, $type, $object_id, $points, $should ): int {
				self::lock_total( $user_id );
				$net    = self::net( $user_id, $event, $type, $object_id );
				$target = $should ? $points : 0;
				return $net === $target ? 0 : self::write( $user_id, $event, $type, $object_id, $target - $net, Transaction::now() );
			}
		);
	}

	private static function net( int $user_id, PointsEvent $event, PointsObject $type, int $object_id ): int {
		$rows = Db::delta_rows( 'SELECT points FROM %i WHERE user_id = %d AND event = %d AND object_type = %d AND object_id = %d FOR UPDATE', Db::table( 'points_ledger' ), $user_id, $event->value, $type->value, $object_id );
		return (int) array_sum( array_map( static fn( array $r ): int => (int) $r['points'], $rows ) );
	}

	public function adjust( int $user_id, int $points, Actor $actor ): int {
		if ( ! $actor->is_trusted() && ! user_can( $actor->user_id, self::CAP ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		if ( $user_id <= 0 || false === get_userdata( $user_id ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'user_id' ) );
		}
		if ( 0 === $points || abs( $points ) > self::MAX_POINTS ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'points' ) );
		}
		return (int) Transaction::run(
			static function () use ( $user_id, $points ): int {
				self::lock_total( $user_id );
				return self::write( $user_id, PointsEvent::ADJUSTMENT, PointsObject::NONE, 0, $points, Transaction::now() );
			}
		);
	}

	public function set_rules( array $rules, Actor $actor ): array {
		if ( ! $actor->is_trusted() && ! user_can( $actor->user_id, self::CAP ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$clean = array();
		foreach ( array_values( $rules ) as $i => $row ) {
			$event = is_array( $row ) ? PointsEvent::from_slug( (string) ( $row['event'] ?? '' ) ) : null;
			if ( null === $event || ! in_array( $event, PointsEvent::live(), true ) || ! isset( $row['points'] ) || ! is_numeric( $row['points'] ) || abs( (int) $row['points'] ) > self::MAX_POINTS ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason' => 'rules',
						'row'    => $i,
					)
				);
			}
			$clean[ $event->value ] = array(
				'points' => (int) $row['points'],
				'state'  => empty( $row['state'] ) && array_key_exists( 'state', $row ) ? 0 : 1,
			);
		}
		self::store_rules( $clean );
		Services::points_repo()->forget();
		return Services::points_repo()->rules();
	}

	public static function store_rules( array $rules ): void {
		if ( array() === $rules ) {
			return;
		}
		Transaction::run(
			static function () use ( $rules ): void {
			$now = Transaction::now();
				foreach ( $rules as $event => $rule ) {
					Db::query( 'INSERT INTO %i (event, points, state, updated_at) VALUES (%d, %d, %d, %s) ON DUPLICATE KEY UPDATE points = VALUES(points), state = VALUES(state), updated_at = VALUES(updated_at)', Db::table( 'points_rules' ), (int) $event, (int) $rule['points'], (int) $rule['state'], $now );
				}
			}
		);
	}

	public static function seed(): int {
		$now = gmdate( 'Y-m-d H:i:s' );
		$n   = 0;
		foreach ( PointsEvent::live() as $event ) {
			$n += Db::query( 'INSERT IGNORE INTO %i (event, points, state, updated_at) VALUES (%d, %d, 1, %s)', Db::table( 'points_rules' ), $event->value, $event->default_points(), $now );
		}
		return $n;
	}

	public static function record( int $user_id, PointsEvent $event, PointsObject $type, int $object_id, int $points, string $created_at ): int {
		Db::query( 'INSERT INTO %i (user_id, event, object_type, object_id, points, created_at) VALUES (%d, %d, %d, %d, %d, %s)', Db::table( 'points_ledger' ), $user_id, $event->value, $type->value, $object_id, $points, $created_at );
		return Db::insert_id();
	}

	public static function recount( array $user_ids ): int {
		$user_ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $user_ids ) {
			return 0;
		}
		Transaction::run(
			static function () use ( $user_ids ): void {
				global $wpdb;
				$now = Transaction::now();
				Db::delta( SqlPart::of( 'INSERT INTO %i (user_id, total, updated_at) SELECT user_id, SUM(points), %s FROM %i WHERE 1 = 1', Db::table( 'points_totals' ), $now, Db::table( 'points_ledger' ) )->add( SqlPart::and_in( 'user_id', $user_ids ) )->add( ' GROUP BY user_id ON DUPLICATE KEY UPDATE total = VALUES(total), updated_at = VALUES(updated_at)' ) );
				Db::query( SqlPart::of( 'DELETE t FROM %i t LEFT JOIN %i l ON l.user_id = t.user_id WHERE l.id IS NULL', Db::table( 'points_totals' ), Db::table( 'points_ledger' ) )->add( SqlPart::and_in( 't.user_id', $user_ids ) ) );
			}
		);
		return count( $user_ids );
	}

	private static function lock_total( int $user_id ): void {
		Db::delta( 'INSERT INTO %i (user_id, total, updated_at) VALUES (%d, 0, %s) ON DUPLICATE KEY UPDATE user_id = user_id', Db::table( 'points_totals' ), $user_id, Transaction::now() );
	}

	private static function write( int $user_id, PointsEvent $event, PointsObject $type, int $object_id, int $points, string $now ): int {
		$id = self::record( $user_id, $event, $type, $object_id, $points, $now );
		Db::delta( 'UPDATE %i SET total = total + %d, updated_at = %s WHERE user_id = %d', Db::table( 'points_totals' ), $points, $now, $user_id );
		return $id;
	}
}
