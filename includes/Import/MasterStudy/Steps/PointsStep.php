<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Site;
use RoosterLMS\Import\StepCount;
use RoosterLMS\Points\PointsEvent;
use RoosterLMS\Points\PointsObject;
use RoosterLMS\Points\PointsService;

defined( 'ABSPATH' ) || exit;

final class PointsStep extends BaseStep {

	public const TABLE = 'stm_lms_user_points';

	public const OPTION = 'stm_lms_point_system_settings';

	private const SETTING_KEYS = array( 'points_enabled', 'points_label', 'points_rate' );

	public function key(): string {
		return 'points';
	}

	private function has_table(): bool {
		return $this->site->has( self::TABLE );
	}

	private static function rows( int $after, int $limit ): array {
		global $wpdb;
		return Db::rows( 'SELECT user_points_id, user_id, id, action_id, score, timestamp, course_id FROM %i WHERE user_points_id > %d ORDER BY user_points_id LIMIT %d', $wpdb->prefix . self::TABLE, $after, max( 1, $limit ) );
	}

	public static function wanted( bool $has_rows ): array {
		$option = get_option( self::OPTION, array() );
		$option = is_array( $option ) ? $option : array();
		$rules  = array();
		foreach ( PointsEvent::live() as $event ) {
			$key = $event->ms_key();
			if ( '' !== $key && isset( $option[ $key ] ) && is_numeric( $option[ $key ] ) ) {
				$rules[ $event->value ] = array(
					'points' => max( -PointsService::MAX_POINTS, min( PointsService::MAX_POINTS, (int) $option[ $key ] ) ),
					'state'  => 1,
				);
			}
		}
		$settings = array();
		if ( $has_rows || array() !== $option ) {
			$settings['points_enabled'] = true;
		}
		$label = Reader::str( $option['point_label'] ?? '' );
		if ( '' !== $label ) {
			$settings['points_label'] = $label;
		}
		$rate = Reader::int( $option['point_rate'] ?? 0 );
		if ( $rate > 0 ) {
			$settings['points_rate'] = $rate;
		}
		return array(
			'rules'    => $rules,
			'settings' => $settings,
		);
	}

	public function count( ImportContext $c ): StepCount {
		unset( $c );
		if ( ! $this->has_table() ) {
			return new StepCount( 0, array( 'rules' => count( self::wanted( false )['rules'] ) ) );
		}
		global $wpdb;
		$table = $wpdb->prefix . self::TABLE;
		$total = (int) Db::value( 'SELECT COUNT(*) FROM %i', $table );
		$out   = array(
			'rules'        => count( self::wanted( $total > 0 )['rules'] ),
			'users'        => (int) Db::value( 'SELECT COUNT(DISTINCT user_id) FROM %i', $table ),
			'user_missing' => (int) Db::value( 'SELECT COUNT(*) FROM %i p LEFT JOIN %i u ON u.ID = p.user_id WHERE u.ID IS NULL', $table, $wpdb->users ),
		);
		foreach ( Db::rows( 'SELECT action_id, COUNT(*) AS n FROM %i GROUP BY action_id', $table ) as $row ) {
			$event = PointsEvent::from_ms_key( (string) $row['action_id'] );
			$slot  = null === $event ? 'unknown_action' : 'event_' . $event->slug();
			$out[ $slot ] = ( $out[ $slot ] ?? 0 ) + (int) $row['n'];
		}
		return new StepCount( $total, $out );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		unset( $deadline );
		if ( $c->dry_run ) {
			return null;
		}
		$has = $this->has_table();
		if ( '' === $after ) {
			$this->setup( $c, $has && array() !== self::rows( 0, 1 ) );
		}
		if ( ! $has ) {
			return null;
		}
		$rows = self::rows( (int) $after, max( 1, $limit ) * 5 );
		if ( array() === $rows ) {
			return null;
		}
		$entries = $this->entries( 'points', array_column( $rows, 'user_points_id' ) );
		$users   = Reader::existing_users( array_column( $rows, 'user_id' ) );
		$objects = self::objects( $rows );
		$sum = Transaction::run(
			static function () use ( $c, $rows, $entries, $users, $objects ): array {
			$sum     = array();
				$new     = array();
				$touched = array();
				foreach ( $rows as $row ) {
					$key   = (string) (int) $row['user_points_id'];
					$user  = (int) $row['user_id'];
					$event = PointsEvent::from_ms_key( (string) $row['action_id'] );
					if ( null === $event ) {
						$sum['unknown_action'] = ( $sum['unknown_action'] ?? 0 ) + 1;
						continue;
					}
					if ( ! isset( $users[ $user ] ) ) {
						$sum['user_missing'] = ( $sum['user_missing'] ?? 0 ) + 1;
						continue;
					}
					list( $type, $object ) = self::object_of( $event, (int) $row['id'], $user, $objects, $users );
					$points                = (int) $row['score'];
					$at                    = Reader::utc( $row['timestamp'] ) ?? gmdate( 'Y-m-d H:i:s', 0 );
					$check                 = self::checksum( array( $user, $event->value, $type->value, $object, $points, $at ) );
					$entry                 = $entries[ $key ] ?? null;
					if ( null !== $entry && $entry->object_id > 0 ) {
						if ( $entry->checksum === $check ) {
							$sum['unchanged'] = ( $sum['unchanged'] ?? 0 ) + 1;
							continue;
						}
						Db::query( 'UPDATE %i SET user_id = %d, event = %d, object_type = %d, object_id = %d, points = %d, created_at = %s WHERE id = %d', Db::table( 'points_ledger' ), $user, $event->value, $type->value, $object, $points, $at, $entry->object_id );
						$c->ledger->put( 'points', $key, ImportObject::POINTS, $entry->object_id, $check, LedgerMode::COPIED, null, $c->run->id );
						$sum['updated']   = ( $sum['updated'] ?? 0 ) + 1;
						$touched[ $user ] = true;
						continue;
					}
					$id    = PointsService::record( $user, $event, $type, $object, $points, $at );
					$new[] = array(
						'source_type' => 'points',
						'source_key'  => $key,
						'object_type' => ImportObject::POINTS->value,
						'object_id'   => $id,
						'checksum'    => $check,
						'mode'        => LedgerMode::COPIED->value,
						'prev'        => null,
					);
					$sum['created']   = ( $sum['created'] ?? 0 ) + 1;
					$touched[ $user ] = true;
					if ( PointsObject::SOURCE === $type ) {
						$sum['object_unmapped'] = ( $sum['object_unmapped'] ?? 0 ) + 1;
					}
				}
				$c->ledger->insert_many( $new, $c->run->id );
				PointsService::recount( array_keys( $touched ) );
				return $sum;
			}
		);
		$this->totals( $c, (array) $sum );
		return (string) (int) end( $rows )['user_points_id'];
	}

	private static function objects( array $rows ): array {
		$units   = array();
		$courses = array();
		foreach ( $rows as $row ) {
			$event = PointsEvent::from_ms_key( (string) $row['action_id'] );
			if ( null === $event ) {
				continue;
			}
			if ( PointsObject::UNIT === $event->object() ) {
				$units[] = (int) $row['id'];
			} elseif ( PointsObject::COURSE === $event->object() ) {
				$courses[] = (int) $row['id'];
			}
		}
		return array(
			'units'   => array() === $units ? array() : Site::objects_of( ObjectType::UNIT, $units ),
			'courses' => array() === $courses ? array() : Site::objects_of( ObjectType::COURSE, $courses ),
		);
	}

	private static function object_of( PointsEvent $event, int $source, int $user, array $objects, array $users ): array {
		$kind = $event->object();
		return match ( $kind ) {
			PointsObject::USER   => PointsEvent::REGISTERED === $event ? array( PointsObject::USER, $user ) : ( isset( $users[ $source ] ) || false !== get_userdata( $source ) ? array( PointsObject::USER, $source ) : array( PointsObject::SOURCE, $source ) ),
			PointsObject::UNIT   => isset( $objects['units'][ $source ] ) ? array( PointsObject::UNIT, $objects['units'][ $source ] ) : array( PointsObject::SOURCE, $source ),
			PointsObject::COURSE => isset( $objects['courses'][ $source ] ) ? array( PointsObject::COURSE, $objects['courses'][ $source ] ) : array( PointsObject::SOURCE, $source ),
			default              => array( PointsObject::SOURCE, $source ),
		};
	}

	private function setup( ImportContext $c, bool $has_rows ): void {
		$wanted = self::wanted( $has_rows );
		if ( array() === $wanted['rules'] && array() === $wanted['settings'] ) {
			return;
		}
		$check = self::checksum( $wanted );
		$entry = $this->entry( 'points_setup', 'points' );
		if ( null !== $entry && $entry->checksum === $check ) {
			$this->totals( $c, array( 'setup_unchanged' => 1 ) );
			return;
		}
		$rules = array();
		foreach ( Db::rows( 'SELECT event, points, state FROM %i', Db::table( 'points_rules' ) ) as $row ) {
			$rules[ (int) $row['event'] ] = array(
				'points' => (int) $row['points'],
				'state'  => (int) $row['state'],
			);
		}
		$all      = Settings::all();
		$settings = array();
		foreach ( self::SETTING_KEYS as $key ) {
			$settings[ $key ] = $all[ $key ];
		}
		PointsService::store_rules( $wanted['rules'] );
		if ( array() !== $wanted['settings'] ) {
			Settings::update( $wanted['settings'] );
		}
		Services::points_repo()->forget();
		$c->ledger->put(
			'points_setup',
			'points',
			ImportObject::POINTS_SETUP,
			1,
			$check,
			LedgerMode::ADOPTED,
			array(
				'rules'    => $rules,
				'settings' => $settings,
			),
			$c->run->id
		);
		$this->totals(
			$c,
			array(
				'rules'    => count( $wanted['rules'] ),
				'settings' => count( $wanted['settings'] ),
			)
		);
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return self::phases(
			$cursor,
			array(
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::POINTS,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						global $wpdb;
						$ids = Reader::ids( array_map( static fn( $e ): int => $e->object_id, $entries ) );
						if ( array() !== $ids ) {
							Transaction::run(
								static function () use ( $ids, $wpdb ): void {
									$users = array_map( 'intval', Db::col( SqlPart::of( 'SELECT DISTINCT user_id FROM %i WHERE 1 = 1', Db::table( 'points_ledger' ) )->add( SqlPart::and_in( 'id', $ids ) ) ) );
									Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'points_ledger' ) )->add( SqlPart::and_in( 'id', $ids ) ) );
									PointsService::recount( $users );
								}
							);
						}
						return array_map( static fn( $e ): int => $e->object_id, $entries );
					},
					500
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::POINTS_SETUP,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						global $wpdb;
						foreach ( $entries as $entry ) {
							$prev = is_array( $entry->prev ) ? $entry->prev : array();
							Transaction::run(
								static function () use ( $prev, $wpdb ): void {
									Db::query( 'DELETE FROM %i', Db::table( 'points_rules' ) );
									PointsService::store_rules( is_array( $prev['rules'] ?? null ) ? $prev['rules'] : array() );
								}
							);
							if ( is_array( $prev['settings'] ?? null ) && array() !== $prev['settings'] ) {
								Settings::update( $prev['settings'] );
							}
						}
						Services::points_repo()->forget();
						return array_map( static fn( $e ): int => $e->object_id, $entries );
					}
				),
			)
		);
	}
}
