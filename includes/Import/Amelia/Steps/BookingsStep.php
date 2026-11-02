<?php

namespace RoosterLMS\Import\Amelia\Steps;

use RoosterLMS\Commerce\OfferState;
use RoosterLMS\Commerce\OfferTarget;
use RoosterLMS\Commerce\SaleState;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\GrantScope;
use RoosterLMS\Enrolment\GrantSource;
use RoosterLMS\Enrolment\ImportedGrant;
use RoosterLMS\Enrolment\ScopeKind;
use RoosterLMS\Import\Amelia\Bookings;
use RoosterLMS\Import\Amelia\EventMap;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\StepCount;

defined( 'ABSPATH' ) || exit;

final class BookingsStep extends AmeliaStep {

	public function key(): string {
		return 'amelia_bookings';
	}

	public function count( ImportContext $c ): StepCount {
		$plan = $this->plan( $c );
		$set  = Bookings::of( $plan );
		$out  = $set->counts() + array(
			'scope_item'    => 0,
			'scope_section' => 0,
			'scope_whole'   => 0,
			'sales_rows'    => 0,
		);
		foreach ( $set->rows as $row ) {
			if ( '' !== $row['reason'] ) {
				continue;
			}
			$scope = (string) ( $plan->targets[ (int) $row['event'] ]['scope'] ?? 'whole' );
			++$out[ 'scope_' . $scope ];
			if ( 'whole' === $scope && 'ok' === $row['order_link'] ) {
				++$out['sales_rows'];
			}
		}
		$details = array();
		foreach ( $set->rows as $row ) {
			if ( in_array( $row['reason'], array( 'no_customer', 'no_event' ), true ) ) {
				$details[] = array(
					'code'    => 'orphan_' . $row['reason'],
					'booking' => (int) $row['id'],
				);
			} elseif ( '' === $row['reason'] && 'deleted' === $row['order_link'] ) {
				$details[] = array(
					'code'    => 'orphan_order_deleted',
					'booking' => (int) $row['id'],
					'payment' => (int) ( $row['payment']['id'] ?? 0 ),
				);
			}
		}
		foreach ( $set->orphan_items as $item => $event ) {
			$details[] = array(
				'code'  => 'orphan_order_item',
				'item'  => (int) $item,
				'event' => (int) $event,
			);
		}
		return new StepCount( count( $set->rows ), $out, $details );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		$set = Bookings::of( $this->plan( $c ) );
		$ids = array_values( array_filter( array_keys( $set->rows ), static fn( int $id ): bool => $id > (int) $after ) );
		sort( $ids );
		$page = array_slice( $ids, 0, max( 1, min( $limit, 100 ) ) );
		if ( array() === $page ) {
			if ( '' !== $after || array() === $ids ) {
				$this->orphan_items( $c, $set );
			}
			return null;
		}
		$sum  = array();
		$last = null;
		foreach ( $page as $id ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$last            = $id;
			$outcome         = $this->one( $c, $set->rows[ $id ] );
			$sum[ $outcome ] = ( $sum[ $outcome ] ?? 0 ) + 1;
		}
		$this->totals( $c, $sum );
		return null === $last ? null : (string) $last;
	}

	private function orphan_items( ImportContext $c, Bookings $set ): void {
		foreach ( $set->orphan_items as $item => $event ) {
			$this->finding( $c, 'orphan_order_item', ImportObject::SALE, (int) $item, array( 'event' => (int) $event ) );
		}
	}

	private function one( ImportContext $c, array $row ): string {
		$key   = (string) $row['id'];
		$entry = self::entry( $c, 'booking', $key );
		if ( '' !== $row['reason'] ) {
			if ( null !== $entry ) {
				$this->finding( $c, 'booking_no_longer_approved', ImportObject::GRANT, (int) $row['id'], array( 'status' => (string) $row['status'] ) );
				return 'changed_since_import';
			}
			if ( in_array( $row['reason'], array( 'no_customer', 'no_event' ), true ) ) {
				$this->finding( $c, 'orphan_' . $row['reason'], ImportObject::GRANT, (int) $row['id'] );
			}
			return (string) $row['reason'];
		}
		$customer = self::entry( $c, 'customer', (string) $row['customer'] );
		if ( null === $customer || ! get_userdata( $customer->object_id ) instanceof \WP_User ) {
			$this->finding( $c, 'customer_not_imported', ImportObject::GRANT, (int) $row['id'], array( 'customer' => (int) $row['customer'] ) );
			return 'customer_not_imported';
		}
		$event = EventMap::get( (int) $row['event'] );
		if ( null === $event || null === Services::course_repo()->get( (int) $event['course_id'] ) ) {
			$this->finding( $c, 'event_not_imported', ImportObject::GRANT, (int) $row['id'], array( 'event' => (int) $row['event'] ) );
			return 'event_not_imported';
		}
		$user_id = $customer->object_id;
		$course  = (int) $event['course_id'];
		$scope   = (string) $event['scope'];
		$ids     = 'section' === $scope ? array_filter( array( (int) $event['section_id'] ) ) : ( 'item' === $scope ? array_map( 'intval', (array) $event['item_ids'] ) : array() );
		if ( 'whole' !== $scope && array() === $ids ) {
			$this->finding( $c, 'booking_without_lesson', ImportObject::GRANT, (int) $row['id'], array( 'event' => (int) $row['event'] ) );
			return 'booking_without_lesson';
		}
		$link = 'whole' === $scope && 'ok' === $row['order_link'] ? (int) $row['order_item_id'] : 0;
		$sum  = self::checksum( array( $row['status'], $user_id, $course, $scope, $ids, $link, $row['order_id'] ) );
		if ( null !== $entry && $entry->checksum === $sum && self::grant_exists( $entry->object_id ) ) {
			return 'unchanged';
		}
		$granted_at = self::utc( (string) $row['created'] ) ?? self::utc( (string) ( $row['payment']['paid_at'] ?? '' ) ) ?? Clock::now();
		$sale_id    = 0;
		$grant_id   = (int) Transaction::run(
			function () use ( $c, $user_id, $course, $scope, $ids, $granted_at, $link, $row, $key, $sum, $entry, &$sale_id ): int {
				$result = Services::grants()->import_grants( 0, $user_id, array( new ImportedGrant( $course, GrantSource::PURCHASE->value, $granted_at ) ), $c->actor )[ $course ] ?? null;
				if ( null === $result || $result->grant_id <= 0 ) {
					return 0;
				}
				$before = self::scope_rows( $result->grant_id );
				if ( 'whole' === $scope ) {
					Services::grant_scope()->clear( $result->grant_id, $c->actor );
					$after = array();
				} else {
					Services::grant_scope()->widen( $result, 'section' === $scope ? ScopeKind::SECTION : ScopeKind::ITEM, $ids, $c->actor );
					$after = self::scope_rows( $result->grant_id );
				}
				$undo = self::merge_undo(
					is_array( $entry?->prev['undo'] ?? null ) ? $entry->prev['undo'] : null,
					array(
						'purchase' => 0 !== ( $result->added & GrantSource::PURCHASE->value ),
						'added'    => array_values( array_diff( $after, $before ) ),
						'cleared'  => array_values( array_diff( $before, $after ) ),
					)
				);
				if ( $link > 0 ) {
					$sale_id = $this->sale( $c, $row, $user_id, $course, $result->grant_id );
				}
				$facts = array(
					'event_id'      => (int) $row['event'],
					'user_id'       => $user_id,
					'order_id'      => 'ok' === $row['order_link'] ? (int) $row['order_id'] : 0,
					'order_item_id' => 'ok' === $row['order_link'] ? (int) $row['order_item_id'] : 0,
					'paid_at'       => (string) ( self::utc( (string) ( $row['payment']['paid_at'] ?? '' ) ) ?? '' ),
					'undo'          => $undo,
				);
				$c->ledger->put( 'booking', $key, ImportObject::GRANT, $result->grant_id, $sum, LedgerMode::COPIED, $facts, $c->run->id );
				if ( null !== $entry ) {
					$c->ledger->refresh_prev( 'booking', $key, $facts, $entry->run_id );
				}
				return $result->grant_id;
			}
		);
		if ( $grant_id <= 0 ) {
			$this->finding( $c, 'grant_not_written', ImportObject::GRANT, (int) $row['id'] );
			return 'skipped';
		}
		Services::grant_repo()->forget( $user_id );
		Services::gate()->forget();
		$booking  = array(
			'id'          => (int) $row['id'],
			'customer_id' => (int) $row['customer'],
			'user_id'     => $user_id,
			'event_id'    => (int) $row['event'],
			'status'      => (string) $row['status'],
			'price'       => (float) $row['price'],
			'persons'     => (int) $row['persons'],
			'period_ids'  => array_map( 'intval', (array) $row['periods'] ),
			'created'     => (string) $row['created'],
			'sale_id'     => $sale_id,
			'order_link'  => (string) $row['order_link'],
			'payment'     => null === $row['payment'] ? null : array(
				'id'            => (int) $row['payment']['id'],
				'amount'        => (float) $row['payment']['amount'],
				'status'        => (string) $row['payment']['status'],
				'gateway'       => (string) $row['payment']['gateway'],
				'paid_at'       => (string) $row['payment']['paid_at'],
				'order_id'      => (int) $row['order_id'],
				'order_item_id' => (int) $row['order_item_id'],
				'order_status'  => (string) $row['order_status'],
			),
		);
		$item     = 'ok' === $row['order_link'] ? (int) $row['order_item_id'] : 0;
		$event_id = (int) $row['event'];
		$event    = array( 'id' => $event_id ) + $event;
		do_action( 'rooster_lms_amelia_booking_imported', $booking, $grant_id, $item, $event );
		return null === $entry ? 'granted' : 'updated';
	}

	private function sale( ImportContext $c, array $row, int $user_id, int $course, int $grant_id ): int {
		$item = (int) $row['order_item_id'];
		if ( null !== Db::value( 'SELECT id FROM %i WHERE order_item_id = %d FOR UPDATE', Db::table( 'sales' ), $item ) ) {
			return 0;
		}
		$offers = array_values( array_filter( Services::offers()->for_target( OfferTarget::COURSE, $course ), static fn( $o ): bool => OfferState::ACTIVE === $o->state ) );
		$offer  = 1 === count( $offers ) ? (int) $offers[0]->id : 0;
		$at     = self::utc( (string) ( $row['payment']['paid_at'] ?? '' ) ) ?? Transaction::now();
		Db::query( 'INSERT INTO %i (order_item_id, order_id, user_id, offer_id, qty, grant_ids, assignment_id, state, flags, created_at, updated_at) VALUES (%d, %d, %d, %d, 1, %s, 0, %d, 0, %s, %s)', Db::table( 'sales' ), $item, (int) $row['order_id'], $user_id, $offer, (string) wp_json_encode( array( $grant_id ) ), SaleState::GRANTED->value, $at, Transaction::now() );
		$id = Db::insert_id();
		$c->ledger->put( 'sale', (string) $item, ImportObject::SALE, $id, '', LedgerMode::COPIED, null, $c->run->id );
		return $id;
	}

	private static function scope_rows( int $grant_id ): array {
		if ( ! GrantScope::in_use() ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT kind, scope_id FROM %i WHERE grant_id = %d ORDER BY kind, scope_id FOR UPDATE', Db::table( 'grant_scope' ), $grant_id ) as $r ) {
			$out[] = (int) $r['kind'] . ':' . (int) $r['scope_id'];
		}
		return $out;
	}

	private static function merge_undo( ?array $old, array $write ): array {
		if ( null === $old ) {
			return $write;
		}
		$old_added   = array_map( 'strval', (array) ( $old['added'] ?? array() ) );
		$old_cleared = array_map( 'strval', (array) ( $old['cleared'] ?? array() ) );
		return array(
			'purchase' => ! empty( $old['purchase'] ) || $write['purchase'],
			'added'    => array_values( array_unique( array_merge( $old_added, $write['added'] ) ) ),
			'cleared'  => array_values( array_unique( array_merge( $old_cleared, array_diff( $write['cleared'], $old_added ) ) ) ),
		);
	}

	private static function undo_grants( ImportContext $c, array $entries ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$grants = array();
		foreach ( Db::rows( 'SELECT id, user_id, course_id, sources, revoked_at FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'grants' ) ), $ids ) ) as $g ) {
			$grants[ (int) $g['id'] ] = $g;
		}
		$courses = array_values( array_unique( array_map( static fn( array $g ): int => (int) $g['course_id'], $grants ) ) );
		$own     = array();
		if ( array() !== $courses ) {
			$own = array_flip( array_map( 'intval', Db::col( 'SELECT object_id FROM %i WHERE run_id = %d AND object_type = %d AND source_lms = %s AND object_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ')', array_merge( array( Db::table( 'import_map' ), $c->run->id, ImportObject::COURSE->value, $c->ledger->source() ), $courses ) ) ) );
		}
		usort( $entries, static fn( LedgerEntry $a, LedgerEntry $b ): int => (int) $b->source_key <=> (int) $a->source_key );
		$gone    = array();
		$revoke  = array();
		$changes = array();
		foreach ( $entries as $entry ) {
			$grant = $grants[ $entry->object_id ] ?? null;
			if ( null === $grant || isset( $own[ (int) $grant['course_id'] ] ) ) {
				$gone[] = $entry->object_id;
				continue;
			}
			$undo = $entry->prev['undo'] ?? null;
			if ( ! is_array( $undo ) ) {
				continue;
			}
			if ( ! empty( $undo['purchase'] ) ) {
				$revoke[ $entry->object_id ] = $grant;
				continue;
			}
			foreach ( (array) ( $undo['cleared'] ?? array() ) as $row ) {
				$changes[] = array( true, $entry->object_id, (string) $row );
			}
			foreach ( (array) ( $undo['added'] ?? array() ) as $row ) {
				$changes[] = array( false, $entry->object_id, (string) $row );
			}
		}
		Transaction::run(
			static function () use ( $gone, $revoke, $changes, $grants ): void {
				if ( array() !== $gone ) {
					$gone = array_values( array_unique( $gone ) );
					Db::query( 'DELETE FROM %i WHERE grant_id IN (' . implode( ',', array_fill( 0, count( $gone ), '%d' ) ) . ')', array_merge( array( Db::table( 'grant_scope' ) ), $gone ) );
				}
				foreach ( $changes as $change ) {
					list( $restore, $grant_id, $row ) = $change;
					$parts                            = array_map( 'intval', explode( ':', $row ) );
					$kind                             = ScopeKind::tryFrom( $parts[0] );
					$scope_id                         = $parts[1] ?? 0;
					if ( isset( $revoke[ $grant_id ] ) || null === $kind || $scope_id <= 0 ) {
						continue;
					}
					if ( ! $restore ) {
						Db::query( 'DELETE FROM %i WHERE grant_id = %d AND kind = %d AND scope_id = %d', Db::table( 'grant_scope' ), $grant_id, $kind->value, $scope_id );
					} elseif ( null === $grants[ $grant_id ]['revoked_at'] && 0 !== ( (int) $grants[ $grant_id ]['sources'] & GrantSource::PURCHASE->value ) ) {
						Db::query( 'INSERT IGNORE INTO %i (grant_id, kind, scope_id) VALUES (%d, %d, %d)', Db::table( 'grant_scope' ), $grant_id, $kind->value, $scope_id );
					}
				}
			}
		);
		foreach ( $revoke as $grant ) {
			Services::grants()->revoke( 0, (int) $grant['user_id'], (int) $grant['course_id'], GrantSource::PURCHASE, $c->actor );
		}
		Services::grant_scope()->forget();
		Services::gate()->forget();
		return $ids;
	}

	private static function grant_exists( int $grant_id ): bool {
		return null !== Db::value( 'SELECT id FROM %i WHERE id = %d', Db::table( 'grants' ), $grant_id );
	}

	private static function utc( string $value ): ?string {
		return 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value ) && '0000-00-00 00:00:00' !== $value ? $value : null;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return self::phases(
			$cursor,
			array(
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::SALE,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						$ids = array_values( array_unique( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) ) );
					Db::query( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'sales' ) ), $ids ) );
						return $ids;
					},
					200
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::GRANT,
					$cur,
					$deadline,
					static fn( array $entries ): array => self::undo_grants( $c, $entries ),
					500
				),
			)
		);
	}
}
