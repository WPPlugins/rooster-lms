<?php

namespace RoosterLMS\Import\ERoom\Steps;

use RoosterLMS\Commerce\OfferState;
use RoosterLMS\Commerce\OfferTarget;
use RoosterLMS\Commerce\SaleLine;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\GrantSource;
use RoosterLMS\Enrolment\ImportedGrant;
use RoosterLMS\Enrolment\ScopeKind;
use RoosterLMS\Import\Amelia\Steps\AmeliaStep;
use RoosterLMS\Import\ERoom\Inventory;
use RoosterLMS\Import\ERoom\Tags;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\StepCount;
use RoosterLMS\Live\Session;

defined( 'ABSPATH' ) || exit;

final class ProductsStep extends AmeliaStep {

	public function key(): string {
		return 'eroom_products';
	}

	private static function session_of( int $meeting ): ?Session {
		Tags::forget();
		$id = Tags::session_of( $meeting );
		return $id > 0 ? Services::live_session_repo()->get( $id ) : null;
	}

	private static function assess( ImportContext $c, array $p ): array {
		$out     = array(
			'state'  => 'not_imported',
			'course' => 0,
			'target' => null,
			'scope'  => array(),
		);
		$session = self::session_of( $p['meeting'] );
		if ( null === $session ) {
			return $out;
		}
		if ( $session->course_id <= 0 ) {
			$out['state'] = 'no_course';
			return $out;
		}
		$out['course'] = $session->course_id;
		$own           = self::entry( $c, 'course', 'own:' . $p['meeting'] );
		if ( null !== $own && $own->object_id === $session->course_id ) {
			$out['state']  = 'ok';
			$out['target'] = OfferTarget::COURSE;
			return $out;
		}
		$item = (int) Db::value( 'SELECT id FROM %i WHERE course_id = %d AND unit_id = %d AND state = 1 ORDER BY id LIMIT 1', Db::table( 'items' ), $session->course_id, $session->unit_id );
		if ( $item <= 0 || null === Services::offers()->handler( OfferTarget::LESSON, false ) ) {
			$out['state'] = 'needs_pro';
			return $out;
		}
		$out['state']  = 'ok';
		$out['target'] = OfferTarget::LESSON;
		$out['scope']  = array( $item );
		return $out;
	}

	public function count( ImportContext $c ): StepCount {
		$out     = array_fill_keys( array( 'ok', 'not_imported', 'no_course', 'needs_pro', 'course_offers', 'lesson_offers', 'buyers', 'guests' ), 0 );
		$details = array();
		foreach ( Inventory::products() as $p ) {
			$a = self::assess( $c, $p );
			++$out[ $a['state'] ];
			if ( OfferTarget::COURSE === $a['target'] ) {
				++$out['course_offers'];
			} elseif ( OfferTarget::LESSON === $a['target'] ) {
				++$out['lesson_offers'];
			}
			$out['buyers'] += count( $p['buyers'] );
			$out['guests'] += $p['guests'];
			$details[]      = array(
				'product' => $p['product'],
				'meeting' => $p['meeting'],
				'state'   => $a['state'],
				'course'  => $a['course'],
				'buyers'  => count( $p['buyers'] ),
				'guests'  => $p['guests'],
			);
		}
		return new StepCount( count( Inventory::products() ), $out, $details );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		$products = array_values( array_filter( Inventory::products(), static fn( array $p ): bool => $p['product'] > (int) $after ) );
		$page     = array_slice( $products, 0, max( 1, min( $limit, 10 ) ) );
		if ( array() === $page ) {
			return null;
		}
		$sum  = array();
		$last = null;
		foreach ( $page as $p ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$last = $p['product'];
			try {
				$outcome = $this->one( $c, $p );
			} catch ( DomainError $e ) {
				$this->finding( $c, 'product_refused', ImportObject::OFFER, $p['product'], array( 'code' => $e->error->value ) );
				$outcome = 'refused';
			}
			$sum[ $outcome ] = ( $sum[ $outcome ] ?? 0 ) + 1;
		}
		$this->totals( $c, $sum );
		return null === $last ? null : (string) $last;
	}

	private function one( ImportContext $c, array $p ): string {
		$a = self::assess( $c, $p );
		if ( 'ok' !== $a['state'] ) {
			$check = array(
				'not_imported' => 'product_meeting_not_imported',
				'no_course'    => 'product_without_course',
				'needs_pro'    => 'lesson_offer_needs_pro',
			)[ $a['state'] ];
			$this->finding( $c, $check, ImportObject::OFFER, $p['product'], array( 'meeting' => $p['meeting'] ) );
			return 'skipped';
		}
		if ( $p['guests'] > 0 ) {
			$this->finding( $c, 'guest_buyers', ImportObject::OFFER, $p['product'], array( 'count' => $p['guests'] ) );
		}
		$target = $a['target'];
		$key    = (string) $p['product'];
		$sum    = self::checksum( array( $target->value, $a['course'], $a['scope'], $p['buyers'] ) );
		$entry  = self::entry( $c, 'offer', $key );
		$offer  = null !== $entry ? Services::offers()->get( $entry->object_id ) : null;
		if ( null !== $offer && $entry->checksum === $sum ) {
			return 'unchanged';
		}
		if ( null === $offer ) {
			$before = null;
			foreach ( Services::offers()->for_product( $p['product'], 0, true ) as $o ) {
				if ( $o->target_type === $target && $o->target_id === $a['course'] ) {
					$before = $o;
				}
			}
			$offer = $before ?? Services::offers()->save( $p['product'], 0, $target, $a['course'], array( 'scope_ids' => $a['scope'] ), $c->actor );
			$mode  = null === $before ? LedgerMode::COPIED : LedgerMode::EXTERNAL;
		} else {
			$mode = $entry->mode;
		}
		if ( OfferState::ACTIVE !== $offer->state ) {
			$this->finding( $c, 'offer_paused', ImportObject::OFFER, $p['product'], array( 'offer' => $offer->id ) );
		}
		$granted = 0;
		foreach ( $p['buyers'] as $user_id ) {
			$granted += $this->buyer( $c, $p['product'], $user_id, $offer->id, OfferState::ACTIVE === $offer->state, $a ) ? 1 : 0;
		}
		$c->ledger->put( 'offer', $key, ImportObject::OFFER, $offer->id, $sum, $mode, null, $c->run->id );
		$this->totals( $c, array( 'buyers_granted' => $granted ) );
		return null === $entry ? 'created' : 'updated';
	}

	private function buyer( ImportContext $c, int $product, int $user_id, int $offer, bool $active, array $a ): bool {
		$key   = $product . ':' . $user_id;
		$entry = self::entry( $c, 'buyer', $key );
		if ( null !== $entry && null !== self::grant_row( $user_id, (int) $a['course'] ) ) {
			return false;
		}
		$before = self::grant_row( $user_id, (int) $a['course'] );
		$had    = null !== $before && null === $before['revoked_at'] && 0 !== ( (int) $before['sources'] & GrantSource::PURCHASE->value );
		$sale   = 0;
		$line   = null;
		$paid   = Inventory::order_lines( $product, $user_id );
		if ( array() === $paid && Inventory::has_order_lines( $product, $user_id ) ) {
			$this->finding( $c, 'buyer_not_paid', ImportObject::GRANT, $user_id, array( 'product' => $product ) );
			return false;
		}
		foreach ( $paid as $l ) {
			if ( null === Services::sales()->by_item( $l['item'] ) ) {
				$line = $l;
				break;
			}
		}
		if ( null !== $line && $active ) {
			$made = Services::sales()->record_paid( new SaleLine( $line['item'], $line['order'], $user_id, $offer, 1 ), $c->actor );
			$sale = $made->id;
			$c->ledger->put( 'sale', (string) $line['item'], ImportObject::SALE, $sale, '', LedgerMode::COPIED, null, $c->run->id );
		} else {
			$result = Services::grants()->import_grants( 0, $user_id, array( new ImportedGrant( (int) $a['course'], GrantSource::PURCHASE->value, Clock::now() ) ), $c->actor )[ (int) $a['course'] ] ?? null;
			if ( null !== $result && array() !== $a['scope'] && ! $had ) {
				Services::grant_scope()->widen( $result, ScopeKind::ITEM, $a['scope'], $c->actor );
			}
		}
		$grant = self::grant_row( $user_id, (int) $a['course'] );
		if ( null === $grant ) {
			$this->finding( $c, 'grant_not_written', ImportObject::GRANT, $user_id, array( 'product' => $product ) );
			return false;
		}
		Services::grant_repo()->forget( $user_id );
		Services::gate()->forget();
		$c->ledger->put(
			'buyer',
			$key,
			ImportObject::GRANT,
			(int) $grant['id'],
			'',
			LedgerMode::COPIED,
			array(
				'user_id'  => $user_id,
				'course'   => (int) $a['course'],
				'purchase' => ! $had,
				'sale'     => $sale,
			),
			$c->run->id
		);
		return true;
	}

	private static function grant_row( int $user_id, int $course_id ): ?array {
		return Db::row( 'SELECT id, sources, revoked_at FROM %i WHERE org_id = 0 AND user_id = %d AND course_id = %d', Db::table( 'grants' ), $user_id, $course_id );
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
					static function ( array $entries ) use ( $c ): array {
						foreach ( $entries as $entry ) {
							if ( ! empty( $entry->prev['purchase'] ) ) {
								Services::grants()->revoke( 0, (int) ( $entry->prev['user_id'] ?? 0 ), (int) ( $entry->prev['course'] ?? 0 ), GrantSource::PURCHASE, $c->actor );
							}
						}
						Services::grant_scope()->forget();
						Services::gate()->forget();
						return array_values( array_unique( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) ) );
					},
					200
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::OFFER,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						$ids = array();
						foreach ( $entries as $entry ) {
							if ( LedgerMode::COPIED === $entry->mode ) {
								$ids[] = $entry->object_id;
							}
						}
						if ( array() !== $ids ) {
							Db::query( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'offers' ) ), $ids ) );
							Services::offers()->forget();
						}
						return array_values( array_unique( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) ) );
					},
					200
				),
			)
		);
	}
}
