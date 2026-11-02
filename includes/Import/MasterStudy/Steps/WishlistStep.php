<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\StepCount;

defined( 'ABSPATH' ) || exit;

final class WishlistStep extends BaseStep {

	public const TYPE = 'wishlist';

	public const META = 'stm_lms_wishlist';

	public const OBJECT_BASE = 1000000000;

	public function key(): string {
		return 'wishlist';
	}

	public static function rows( int $after, int $limit ): array {
		global $wpdb;
		return Db::rows( 'SELECT m.umeta_id, m.user_id, m.meta_value FROM %i m JOIN %i u ON u.ID = m.user_id WHERE m.meta_key = %s AND m.umeta_id > %d ORDER BY m.umeta_id LIMIT %d', $wpdb->usermeta, $wpdb->users, self::META, $after, max( 1, $limit ) );
	}

	public static function posts_of( string $raw ): array {
		$value = maybe_unserialize( $raw );
		if ( is_string( $value ) ) {
			$value = explode( ',', $value );
		}
		return Reader::ids( is_array( $value ) ? array_map( static fn( $v ): int => Reader::int( $v ), $value ) : array() );
	}

	public function count( ImportContext $c ): StepCount {
		unset( $c );
		$users = 0;
		$items = 0;
		$after = 0;
		do {
			$rows = self::rows( $after, 500 );
			if ( array() === $rows ) {
				break;
			}
			$after = (int) end( $rows )['umeta_id'];
			foreach ( $rows as $row ) {
				$n      = count( self::posts_of( (string) $row['meta_value'] ) );
				$users += $n > 0 ? 1 : 0;
				$items += $n;
			}
		} while ( true );
		return new StepCount(
			$items,
			array(
				'users'   => $users,
				'courses' => $items,
			)
		);
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		$rows = self::rows( (int) $after, $limit );
		if ( array() === $rows ) {
			return null;
		}
		$all = array();
		foreach ( $rows as $row ) {
			$all = array_merge( $all, self::posts_of( (string) $row['meta_value'] ) );
		}
		$courses = $this->site->course_ids( array_values( array_unique( $all ) ), false );
		$sum     = array();
		$last    = null;
		foreach ( $rows as $row ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$last = (int) $row['umeta_id'];
			$user = (int) $row['user_id'];
			$seen = array();
			foreach ( self::posts_of( (string) $row['meta_value'] ) as $post ) {
				$course = $courses[ $post ] ?? 0;
				if ( $course <= 0 ) {
					$sum['skipped_no_course'] = ( $sum['skipped_no_course'] ?? 0 ) + 1;
					continue;
				}
				if ( isset( $seen[ $course ] ) ) {
					$sum['same_course'] = ( $sum['same_course'] ?? 0 ) + 1;
					continue;
				}
				$seen[ $course ] = true;
				$slot            = $this->one( $c, $user, $course );
				$sum[ $slot ]    = ( $sum[ $slot ] ?? 0 ) + 1;
			}
		}
		$this->totals( $c, $sum );
		return null === $last ? null : (string) $last;
	}

	private function one( ImportContext $c, int $user, int $course ): string {
		$key = $user . ':' . $course;
		$own = $this->entry( self::TYPE, $key );
		return (string) Transaction::run(
			static function () use ( $c, $user, $course, $key, $own ): string {
			$table = Db::table( 'wishlists' );
				$found = null !== Db::value( 'SELECT 1 FROM %i WHERE user_id = %d AND course_id = %d FOR UPDATE', $table, $user, $course );
				if ( $found ) {
					return null === $own ? 'existing' : 'unchanged';
				}
				Db::query( 'INSERT INTO %i (user_id, course_id, created_at) VALUES (%d, %d, %s)', $table, $user, $course, Transaction::now() );
				$c->ledger->put( self::TYPE, $key, ImportObject::WISHLIST, $user * self::OBJECT_BASE + $course, self::checksum( $key ), LedgerMode::COPIED, null, $c->run->id );
				return 'created';
			}
		);
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return $this->walk(
			$c,
			ImportObject::WISHLIST,
			$cursor,
			$deadline,
			static function ( array $entries ): array {
			$done = array();
				foreach ( $entries as $entry ) {
					$pair = array_map( 'intval', explode( ':', $entry->source_key ) );
					if ( 2 === count( $pair ) ) {
						Db::query( 'DELETE FROM %i WHERE user_id = %d AND course_id = %d', Db::table( 'wishlists' ), $pair[0], $pair[1] );
					}
					$done[] = $entry->object_id;
				}
				return $done;
			}
		);
	}
}
