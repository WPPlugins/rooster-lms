<?php

namespace RoosterLMS\Messages;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Jobs\Runs;
use RoosterLMS\Notify\NotificationStatus;

defined( 'ABSPATH' ) || exit;

final class ErasedQueue {

	public const MARK = 'rooster_lms_erased_queue_';

	private const MARK_TTL = DAY_IN_SECONDS;

	private static array $swept = array();

	public static function on_purging( $user_id, $why = '' ): void {
		unset( $why );
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || isset( self::$swept[ $user_id ] ) || false !== get_transient( self::MARK . $user_id ) ) {
			return;
		}
		self::$swept[ $user_id ] = true;
		set_transient( self::MARK . $user_id, 1, self::MARK_TTL );
		self::cancel( $user_id );
	}

	public static function on_purged( $user_id, $rows = array(), $why = '' ): void {
		unset( $rows, $why );
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return;
		}
		$here = isset( self::$swept[ $user_id ] );
		unset( self::$swept[ $user_id ] );
		delete_transient( self::MARK . $user_id );
		if ( ! $here ) {
			self::cancel( $user_id );
		}
	}

	public static function reset(): void {
		self::$swept = array();
	}

	public static function cancel( $user_id, $why = '' ): int {
		unset( $why );
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return 0;
		}
		$n = 0;
		if ( function_exists( 'as_get_scheduled_actions' ) && class_exists( '\ActionScheduler' ) ) {
			$hooks = array(
				EventDispatcher::SEND => 2,
				Sender::DEFERRED      => 3,
			);
			foreach ( $hooks as $hook => $ctx_at ) {
				foreach ( self::pending( $hook, '"learner":' . $user_id . ',' ) as $id => $args ) {
					$ctx = is_array( $args[ $ctx_at ] ?? null ) ? $args[ $ctx_at ] : array();
					if ( (int) ( $ctx['learner'] ?? 0 ) === $user_id ) {
						$n += self::cancel_one( $id );
					}
				}
			}
			foreach ( self::pending( Sender::DEFERRED, ',' . $user_id . ',{"learner":' ) as $id => $args ) {
				if ( (int) ( $args[2] ?? 0 ) === $user_id ) {
					$n += self::cancel_one( $id );
				}
			}
		}
		return $n + self::forget_in_digests( $user_id );
	}

	private static function forget_in_digests( int $user_id ): int {
		global $wpdb;
		$id    = (string) $user_id;
		$table = Db::table( 'notifications' );
		$rows  = Db::rows(
			'SELECT /* outside-tx */ id, payload FROM %i WHERE open_slot = 1 AND status = %d AND payload LIKE %s AND ( payload LIKE %s OR payload LIKE %s OR payload LIKE %s OR payload LIKE %s OR payload LIKE %s )',
			$table,
			NotificationStatus::PENDING->value,
			'%' . $wpdb->esc_like( '"learner_ids":' ) . '%',
			'%' . $wpdb->esc_like( '[' . $id . ',' ) . '%',
			'%' . $wpdb->esc_like( ',' . $id . ',' ) . '%',
			'%' . $wpdb->esc_like( ',' . $id . ']' ) . '%',
			'%' . $wpdb->esc_like( '[' . $id . ']' ) . '%',
			'%' . $wpdb->esc_like( '"' . $id . '"' ) . '%'
		);

		$n = 0;
		foreach ( $rows as $row ) {
			if ( null === self::without( (string) $row['payload'], $user_id ) ) {
				continue;
			}
			$n += (int) Transaction::run(
				static function () use ( $row, $user_id, $table ): bool {
					$json    = Db::value( 'SELECT payload FROM %i WHERE id = %d AND open_slot = 1 AND status = %d FOR UPDATE', $table, (int) $row['id'], NotificationStatus::PENDING->value );
					$payload = null === $json ? null : self::without( (string) $json, $user_id );
					if ( null === $payload ) {
						return false;
					}
					Db::query( 'UPDATE %i SET payload = %s WHERE id = %d', $table, (string) wp_json_encode( (object) $payload ), (int) $row['id'] );
					return true;
				}
			);
		}
		return $n;
	}

	private static function without( string $json, int $user_id ): ?array {
		$payload = json_decode( $json, true );
		if ( ! is_array( $payload ) || ! is_array( $payload['learner_ids'] ?? null ) ) {
			return null;
		}
		$ids  = array_map( 'intval', $payload['learner_ids'] );
		$kept = array_values( array_filter( $ids, static fn( int $learner ): bool => $learner !== $user_id ) );
		if ( count( $kept ) === count( $ids ) ) {
			return null;
		}
		$payload['learner_ids'] = $kept;
		return $payload;
	}

	private static function pending( string $hook, string $search ): array {
		$query = array(
			'hook'     => $hook,
			'group'    => Runs::GROUP,
			'status'   => \ActionScheduler_Store::STATUS_PENDING,
			'search'   => $search,
			'per_page' => -1,
		);
		$ids   = as_get_scheduled_actions( $query, 'ids' );
		$out   = array();
		$store = \ActionScheduler::store();
		foreach ( array_map( 'intval', (array) $ids ) as $id ) {
			$out[ $id ] = (array) $store->fetch_action( (string) $id )->get_args();
		}
		return $out;
	}

	private static function cancel_one( int $id ): int {
		try {
			\ActionScheduler::store()->cancel_action( (string) $id );
			return 1;
		} catch ( \Throwable $e ) {
			return 0;
		}
	}
}
