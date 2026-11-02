<?php

namespace RoosterLMS\Import\Lms\Woo;

use RoosterLMS\Commerce\OfferState;
use RoosterLMS\Commerce\OfferTarget;
use RoosterLMS\Commerce\SaleState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\GrantSource;
use RoosterLMS\Enrolment\ImportedGrant;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\Lms\LmsStep;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\ReadOnlyGuard;
use RoosterLMS\Plans\PlanCta;
use RoosterLMS\Plans\PlanKind;
use RoosterLMS\Plans\PlanPeriod;
use RoosterLMS\Plans\PlanStatus;

defined( 'ABSPATH' ) || exit;

abstract class SalesStep extends LmsStep {

	public const ORDER_LINE_ACTION = 'rooster_lms_lms_import_order_line';

	public const OFFERS = 'woffer';
	public const PLANS  = 'wplan';

	private array $memo = array();

	abstract protected function products( ImportContext $c ): array;

	public function key(): string {
		return 'sales';
	}

	protected function source_type(): string {
		return 'wline';
	}

	protected function object_type(): ImportObject {
		return ImportObject::SALE;
	}

	protected function lines( ImportContext $c, array $products, int $after, int $limit ): array {
		unset( $c );
		return WooStore::lines( array_keys( $products ), $after, $limit );
	}

	protected static function course_ids( array $posts ): array {
		$posts = RawReader::ids( $posts );
		if ( array() === $posts ) {
			return array();
		}
		$map = array();
		foreach ( Db::rows( 'SELECT post_id, object_id FROM %i WHERE object_type = %d AND post_id IN (' . implode( ',', array_fill( 0, count( $posts ), '%d' ) ) . ')', array_merge( array( Db::table( 'object_posts' ), ObjectType::COURSE->value ), $posts ) ) as $row ) {
			$map[ (int) $row['post_id'] ] = (int) $row['object_id'];
		}
		$out = array();
		foreach ( $posts as $post ) {
			if ( isset( $map[ $post ] ) ) {
				$out[] = $map[ $post ];
			}
		}
		return array_values( array_unique( $out ) );
	}

	protected function targets( ImportContext $c ): array {
		if ( isset( $this->memo[ $c->run->id ] ) ) {
			return $this->memo[ $c->run->id ];
		}
		$products = $this->products( $c );
		$real     = WooStore::products( array_keys( $products ) );
		$subs     = array() === $real ? array() : WooStore::subscription_products( array_keys( $real ) );
		$out      = array();
		foreach ( $products as $product => $p ) {
			$courses = self::course_ids( (array) ( $p['posts'] ?? array() ) );
			$groups  = RawReader::ids( (array) ( $p['groups'] ?? array() ) );
			$plan    = (int) ( $p['plan'] ?? 0 );
			$bundle  = (string) ( $p['bundle'] ?? '' );
			if ( isset( $subs[ $product ] ) ) {
				$kind = 'subscription';
				$plan = $plan > 0 ? $plan : (int) ( $p['subscription_plan'] ?? 0 );
			} elseif ( array() !== $groups ) {
				$kind = 'group';
			} elseif ( '' !== $bundle || $plan > 0 || count( $courses ) > 1 ) {
				$kind = 'bundle';
			} else {
				$kind = 'course';
			}
			$out[ (int) $product ] = array(
				'courses' => $courses,
				'groups'  => $groups,
				'plan'    => $plan,
				'bundle'  => $bundle,
				'kind'    => $kind,
				'real'    => isset( $real[ $product ] ),
			);
		}
		$this->memo = array( $c->run->id => $out );
		return $out;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		if ( 'none' === $this->option( $c, 'import_orders' ) || ! WooStore::available() ) {
			return array();
		}
		$products = $this->targets( $c );
		if ( array() === $products ) {
			return array();
		}
		$lines    = $this->lines( $c, $products, self::after_id( $after ), $limit );
		$refunded = WooStore::refunded( $lines );
		$out      = array();
		foreach ( $lines as $line ) {
			$target = $products[ (int) $line['product'] ] ?? null;
			if ( null !== $target ) {
				$out[ (string) $line['item'] ] = $line + array( 'refunded' => isset( $refunded[ (int) $line['item'] ] ) ) + $target;
			}
		}
		if ( count( $lines ) >= $limit && count( $out ) < count( $lines ) ) {
			$this->more = (string) end( $lines )['item'];
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$item = (int) $key;
		$user = (int) $data['user'];
		if ( ! empty( $data['refunded'] ) ) {
			$this->totals( $c, array( 'refunded' => 1 ) );
			return null;
		}
		if ( $user <= 0 || array() === RawReader::existing_users( array( $user ) ) ) {
			$this->finding( $c, 'woo_line_no_account', ImportObject::SALE, $item, array( 'order' => (int) $data['order'] ) );
			return null;
		}
		$courses = array_values( array_map( 'intval', (array) $data['courses'] ) );
		if ( array() === $courses ) {
			$this->finding( $c, 'woo_line_course_missing', ImportObject::SALE, $item, array( 'product' => (int) $data['product'] ) );
			return null;
		}
		$kind     = (string) $data['kind'];
		$product  = (int) $data['product'];
		$existing = Services::sales()->by_item( $item );
		if ( null !== $existing ) {
			$mine = null !== $entry && $entry->object_id === $existing->id;
			if ( $mine && 0 === $existing->offer_id && 'course' !== $kind && has_action( self::ORDER_LINE_ACTION ) ) {
				$plan  = $this->line_plan( $c, $data, $product, $courses );
				$offer = $plan > 0 ? $this->announce( $c, $item, $data, $kind, $product, $courses, $plan, 0, $entry->run_id ) : 0;
				if ( $offer > 0 ) {
					Db::query( 'UPDATE %i SET offer_id = %d, updated_at = %s WHERE id = %d AND offer_id = 0', Db::table( 'sales' ), $offer, Transaction::now(), $existing->id );
					$this->totals( $c, array( 'sales_offer_named' => 1 ) );
				}
				return new LmsWrite( ImportObject::SALE, $existing->id, $entry->mode, $entry->prev );
			}
			return new LmsWrite( ImportObject::SALE, $existing->id, $mine ? $entry->mode : LedgerMode::EXTERNAL, $mine ? $entry->prev : null );
		}
		$offer = 0;
		$plan  = 0;
		if ( 'course' === $kind ) {
			$offer = $data['real'] ? $this->course_offer( $c, $product, $courses[0] ) : 0;
		} else {
			$plan = $this->line_plan( $c, $data, $product, $courses );
		}
		$access = $this->access( $c, $user, $courses, $data['date'] ?? null, 'group' !== $kind );
		$offer  = $this->announce( $c, $item, $data, $kind, $product, $courses, $plan, $offer );
		$sale   = self::insert_sale( $item, (int) $data['order'], $user, $offer, (int) $data['qty'], $access['grants'], $access['live'] ? SaleState::GRANTED : SaleState::EXPIRED, $data['date'] ?? null );
		$this->totals( $c, array( 'sales_' . $kind => 1 ) + ( $access['live'] ? array() : array( 'sales_without_access' => 1 ) ) );
		return new LmsWrite(
			ImportObject::SALE,
			$sale,
			LedgerMode::COPIED,
			array(
				'purchase' => $access['added'],
				'plan'     => $plan,
				'product'  => $product,
			)
		);
	}

	private function line_plan( ImportContext $c, array $data, int $product, array $courses ): int {
		return (int) $data['plan'] > 0 && null !== Services::plan_repo()->get( (int) $data['plan'] ) ? (int) $data['plan'] : $this->product_plan( $c, $product, $courses );
	}

	private function announce( ImportContext $c, int $item, array $data, string $kind, int $product, array $courses, int $plan, int $offer, int $run = 0 ): int {
		$before = $plan > 0 ? Bundles::offer_ids( $plan ) : array();
		do_action(
			'rooster_lms_lms_import_order_line',
			array(
				'source'         => $this->source->id(),
				'run'            => $c->run->id,
				'order_item'     => $item,
				'order'          => (int) $data['order'],
				'product'        => $product,
				'variation'      => (int) $data['variation'],
				'user'           => (int) $data['user'],
				'qty'            => (int) $data['qty'],
				'total'          => $data['total'],
				'currency'       => (string) $data['currency'],
				'date'           => $data['date'],
				'kind'           => $kind,
				'courses'        => $courses,
				'groups'         => (array) $data['groups'],
				'plan'           => $plan,
				'bundle'         => (string) $data['bundle'],
				'product_is_woo' => (bool) $data['real'],
				'offer'          => $offer,
			)
		);
		if ( $plan <= 0 ) {
			return $offer;
		}
		$offers = Bundles::offer_ids( $plan );
		foreach ( array_diff( $offers, $before ) as $new ) {
			$c->ledger->put( self::OFFERS, (string) $new, ImportObject::OFFER, (int) $new, '', LedgerMode::COPIED, array( 'plan' => $plan ), $run > 0 ? $run : $c->run->id );
		}
		return $this->plan_offer( $product, $plan );
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		unset( $c );
		$prev = is_array( $entry->prev ) ? $entry->prev : array();
		$plan = (int) ( $prev['plan'] ?? 0 );
		if ( LedgerMode::COPIED !== $entry->mode || $plan <= 0 || ! has_action( self::ORDER_LINE_ACTION ) ) {
			return true;
		}
		$sale = Services::sales()->get( $entry->object_id );
		if ( null === $sale || 0 !== $sale->offer_id ) {
			return true;
		}
		return array() !== Bundles::offer_ids( $plan ) && 0 === $this->plan_offer( (int) ( $prev['product'] ?? 0 ), $plan );
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		if ( $c->dry_run || $c->run->id <= 0 ) {
			return null;
		}
		$more = $this->product_offers( $c, (int) ( $cursor['p'] ?? 0 ), $deadline );
		if ( null !== $more ) {
			return array( 'p' => $more );
		}
		$after = 0;
		do {
			$entries = $c->ledger->of_run( $c->run->id, ImportObject::PLAN, $after, 500 );
			$full    = count( $entries ) >= 500;
			foreach ( $entries as $e ) {
				if ( self::PLANS === $e->source_type && array() === Bundles::offer_ids( $e->object_id ) ) {
					$this->finding( $c, 'plan_needs_offer', ImportObject::PLAN, $e->object_id, array( 'product' => (int) $e->source_key ) );
				}
				$after = $e->object_id;
			}
		} while ( $full );
		return null;
	}

	private function product_offers( ImportContext $c, int $after, float $deadline ): ?int {
		if ( 'none' === $this->option( $c, 'import_orders' ) || ! WooStore::available() ) {
			return null;
		}
		$todo = array();
		foreach ( $this->targets( $c ) as $product => $t ) {
			if ( $product > $after && 'course' === $t['kind'] && $t['real'] && 1 === count( $t['courses'] ) ) {
				$todo[ (int) $product ] = (int) $t['courses'][0];
			}
		}
		ksort( $todo );
		$sold = array();
		foreach ( array_chunk( array_keys( $todo ), 500 ) as $chunk ) {
			foreach ( Services::offers()->for_products( $chunk, true ) as $product => $offers ) {
				if ( array() !== $offers ) {
					$sold[ (int) $product ] = true;
				}
			}
		}
		foreach ( $todo as $product => $course ) {
			if ( ! isset( $sold[ $product ] ) ) {
				Transaction::run( fn(): int => $this->course_offer( $c, $product, $course ) );
			}
			if ( ! self::in_time( $deadline ) ) {
				return $product;
			}
		}
		return null;
	}

	private function course_offer( ImportContext $c, int $product, int $course ): int {
		$offers = Services::offers()->for_products( array( $product ), true )[ $product ] ?? array();
		foreach ( $offers as $offer ) {
			if ( OfferTarget::COURSE === $offer->target_type && $offer->target_id === $course && 0 === $offer->variation_id ) {
				return $offer->id;
			}
		}
		if ( array() !== $offers ) {
			$this->finding( $c, 'woo_product_offer_conflict', ImportObject::OFFER, $product, array( 'course' => $course ) );
			return 0;
		}
		try {
			$offer = Services::offers()->save( $product, 0, OfferTarget::COURSE, $course, array(), $c->actor );
		} catch ( DomainError $e ) {
			$this->finding( $c, 'woo_offer_refused', ImportObject::OFFER, $product, array( 'code' => $e->error->value ) );
			return 0;
		}
		$c->ledger->put( self::OFFERS, (string) $offer->id, ImportObject::OFFER, $offer->id, '', LedgerMode::COPIED, array( 'course' => $course ), $c->run->id );
		$this->totals( $c, array( 'offers' => 1 ) );
		return $offer->id;
	}

	private function plan_offer( int $product, int $plan ): int {
		$found = 0;
		foreach ( Services::offers()->for_products( array( $product ), true )[ $product ] ?? array() as $offer ) {
			if ( OfferTarget::PLAN === $offer->target_type && $offer->target_id === $plan ) {
				if ( OfferState::ACTIVE === $offer->state ) {
					return $offer->id;
				}
				$found = 0 === $found ? $offer->id : $found;
			}
		}
		return $found;
	}

	private function product_plan( ImportContext $c, int $product, array $courses ): int {
		$entry = self::entry( $c, self::PLANS, (string) $product );
		if ( null !== $entry && null !== Services::plan_repo()->get( $entry->object_id ) ) {
			return $entry->object_id;
		}
		$title = trim( (string) ( WooStore::titles( array( $product ) )[ $product ] ?? '' ) );
		$plan  = Services::plans()->create(
			array(
				'kind'   => PlanKind::INDIVIDUAL,
				'status' => PlanStatus::HIDDEN,
				'period' => PlanPeriod::ONE_OFF,
				'cta'    => PlanCta::BUY,
			),
			'' !== $title ? $title : 'WooCommerce #' . $product,
			$c->actor
		);
		Services::plans()->set_courses( $plan->id, $courses, array(), $c->actor );
		$c->ledger->put( self::PLANS, (string) $product, ImportObject::PLAN, $plan->id, '', LedgerMode::COPIED, null, $c->run->id );
		$this->totals( $c, array( 'plans' => 1 ) );
		return $plan->id;
	}

	private function access( ImportContext $c, int $user, array $courses, ?string $date, bool $purchase ): array {
		$best = array();
		$rows = Db::rows( 'SELECT id, org_id, course_id, sources, granted_at, revoked_at FROM %i WHERE user_id = %d AND course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ') ORDER BY revoked_at IS NOT NULL, org_id <> 0, id', array_merge( array( Db::table( 'grants' ), $user ), $courses ) );
		foreach ( $rows as $row ) {
			$best[ (int) $row['course_id'] ] ??= $row;
		}
		$grants = array();
		$live   = false;
		$add    = array();
		foreach ( $courses as $course ) {
			$row = $best[ $course ] ?? null;
			if ( null === $row ) {
				continue;
			}
			$grants[] = (int) $row['id'];
			$on       = null === $row['revoked_at'];
			$live     = $live || $on;
			if ( $purchase && $on && 0 === (int) $row['org_id'] && 0 === ( (int) $row['sources'] & GrantSource::PURCHASE->value ) ) {
				$at    = (string) $row['granted_at'];
				$add[] = new ImportedGrant( $course, GrantSource::PURCHASE->value, null !== $date && $date < $at ? $date : $at );
			}
		}
		if ( count( $grants ) < count( $courses ) ) {
			$this->finding( $c, 'purchase_without_enrolment', ImportObject::USER, $user, array( 'count' => count( $courses ) - count( $grants ) ) );
		}
		$added = array();
		if ( array() !== $add ) {
			Services::grants()->import_grants( 0, $user, $add, $c->actor );
			Services::grant_repo()->forget( $user );
			$added = array_map( static fn( ImportedGrant $g ): int => $g->course_id, $add );
		}
		return array(
			'grants' => $grants,
			'live'   => $live,
			'added'  => $added,
		);
	}

	private static function insert_sale( int $item, int $order, int $user, int $offer, int $qty, array $grants, SaleState $state, ?string $date ): int {
		$now = Transaction::now();
		Db::query( 'INSERT INTO %i (order_item_id, order_id, user_id, offer_id, qty, grant_ids, assignment_id, state, flags, created_at, updated_at) VALUES (%d, %d, %d, %d, %d, %s, 0, %d, 0, %s, %s)', Db::table( 'sales' ), $item, $order, $user, $offer, max( 1, $qty ), (string) wp_json_encode( array_values( $grants ) ), $state->value, null !== $date && '' !== $date ? $date : $now, $now );
		return Db::insert_id();
	}

	protected static function entry( ImportContext $c, string $type, string $key ): ?LedgerEntry {
		return $c->ledger->get_many( $type, array( $key ) )[ $key ] ?? null;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return ReadOnlyGuard::run(
			$this->source->signals()->table_prefixes,
			function () use ( $c, $cursor, $deadline ): ?array {
				$phases = array(
					array( ImportObject::SALE, $this->source_type(), fn( array $e ): array => $this->undo_sales( $c, $e ) ),
					array( ImportObject::OFFER, self::OFFERS, static fn( array $e ): array => self::undo_offers( $c, $e ) ),
					array( ImportObject::PLAN, self::PLANS, fn( array $e ): array => $this->undo_plans( $c, $e ) ),
				);
				$phase  = (int) ( $cursor['phase'] ?? 0 );
				$after  = (int) ( $cursor['after'] ?? 0 );
				while ( isset( $phases[ $phase ] ) ) {
					[ $type, $source, $each ] = $phases[ $phase ];
					$entries                  = $c->ledger->of_run( $c->run->id, $type, $after, 200 );
					if ( array() === $entries ) {
						++$phase;
						$after = 0;
						continue;
					}
					$mine = array_values( array_filter( $entries, static fn( LedgerEntry $e ): bool => $e->source_type === $source ) );
					if ( array() !== $mine ) {
						$done = array_flip( array_map( 'intval', (array) Transaction::run( static fn() => $each( $mine ) ) ) );
						foreach ( $mine as $e ) {
							if ( isset( $done[ $e->object_id ] ) ) {
								$c->ledger->forget_key( $c->run->id, $e->source_type, $e->source_key );
							}
						}
					}
					$after = end( $entries )->object_id;
					if ( ! self::in_time( $deadline ) ) {
						return array(
							'phase' => $phase,
							'after' => $after,
						);
					}
				}
				return null;
			}
		);
	}

	private function undo_sales( ImportContext $c, array $entries ): array {
		$ids = array();
		foreach ( $entries as $e ) {
			if ( LedgerMode::COPIED !== $e->mode ) {
				continue;
			}
			$sale = Services::sales()->get( $e->object_id );
			if ( null !== $sale ) {
				foreach ( (array) ( $e->prev['purchase'] ?? array() ) as $course ) {
					$grant = Db::row( 'SELECT sources, revoked_at FROM %i WHERE org_id = 0 AND user_id = %d AND course_id = %d', Db::table( 'grants' ), $sale->user_id, (int) $course );
					if ( null !== $grant && null === $grant['revoked_at'] && 0 !== ( (int) $grant['sources'] & GrantSource::PURCHASE->value ) ) {
						Services::grants()->revoke( 0, $sale->user_id, (int) $course, GrantSource::PURCHASE, $c->actor );
					}
				}
				Services::grant_repo()->forget( $sale->user_id );
			}
			$ids[] = $e->object_id;
		}
		if ( array() !== $ids ) {
			Db::query( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'sales' ) ), $ids ) );
		}
		Services::gate()->forget();
		return array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries );
	}

	private static function undo_offers( ImportContext $c, array $entries ): array {
		Bundles::delete_unsold( $c, array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
		return array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries );
	}

	private function undo_plans( ImportContext $c, array $entries ): array {
		foreach ( $entries as $e ) {
			try {
				if ( null !== Services::plan_repo()->get( $e->object_id ) ) {
					Services::plans()->delete( $e->object_id, $c->actor );
				}
			} catch ( DomainError $ex ) {
				$this->finding( $c, 'plan_in_use', ImportObject::PLAN, $e->object_id, array( 'code' => $ex->error->value ) );
			}
		}
		return array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries );
	}
}
