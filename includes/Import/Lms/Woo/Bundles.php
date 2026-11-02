<?php

namespace RoosterLMS\Import\Lms\Woo;

use RoosterLMS\Commerce\OfferTarget;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;

defined( 'ABSPATH' ) || exit;

final class Bundles {

	public const ACTION = 'rooster_lms_lms_import_bundle';

	public const LEDGER = 'boffer';

	public static function announce( ImportContext $c, string $source, string $key, int $plan, array $courses, array $products, array $facts, int $run = 0 ): bool {
		if ( $c->dry_run || $plan <= 0 ) {
			return false;
		}
		$products = array_keys( WooStore::products( $products ) );
		$before   = self::offer_ids( $plan );
		do_action(
			'rooster_lms_lms_import_bundle',
			array(
				'source'      => $source,
				'run'         => $c->run->id,
				'key'         => $key,
				'plan'        => $plan,
				'courses'     => array_values( array_map( 'intval', $courses ) ),
				'products'    => $products,
				'status'      => (string) ( $facts['status'] ?? '' ),
				'cycle'       => (bool) ( $facts['cycle'] ?? false ),
				'price_minor' => isset( $facts['price_minor'] ) && null !== $facts['price_minor'] ? (int) $facts['price_minor'] : null,
				'currency'    => (string) ( $facts['currency'] ?? '' ),
			)
		);
		$after = self::offer_ids( $plan );
		foreach ( array_diff( $after, $before ) as $offer ) {
			$c->ledger->put( self::LEDGER, (string) $offer, ImportObject::OFFER, (int) $offer, '', LedgerMode::COPIED, array( 'plan' => $plan ), $run > 0 ? $run : $c->run->id );
		}
		return array() !== $after;
	}

	public static function source_fields( array $fields ): array {
		return array_intersect_key( $fields, array_flip( array( 'display_price_minor', 'currency' ) ) );
	}

	public static function needs_offer( int $plan ): bool {
		return $plan > 0 && has_action( self::ACTION ) && array() === self::offer_ids( $plan );
	}

	public static function offer_ids( int $plan ): array {
		return array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE target_type = %d AND target_id = %d ORDER BY state, id', Db::table( 'offers' ), OfferTarget::PLAN->value, $plan ) );
	}

	public static function undo_offers( ImportContext $c, array $plans ): void {
		$ids = array();
		foreach ( array_unique( array_map( 'intval', $plans ) ) as $plan ) {
			$ids = array_merge( $ids, self::offer_ids( $plan ) );
		}
		if ( array() === $ids ) {
			return;
		}
		$mine = array();
		foreach ( $c->ledger->get_many( self::LEDGER, array_map( 'strval', $ids ) ) as $key => $entry ) {
			if ( $entry->run_id === $c->run->id ) {
				$mine[] = (int) $key;
			}
		}
		self::delete_unsold( $c, $mine );
		foreach ( $mine as $id ) {
			$c->ledger->forget_key( $c->run->id, self::LEDGER, (string) $id );
		}
	}

	public static function delete_unsold( ImportContext $c, array $ids ): void {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( array() === $ids ) {
			return;
		}
		$sold = array_map( 'intval', Db::col( 'SELECT DISTINCT offer_id FROM %i WHERE offer_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'sales' ) ), $ids ) ) );
		foreach ( $sold as $id ) {
			$c->findings->add( $c->run->id, 'offer_kept_sold', ImportObject::OFFER, $id, array() );
		}
		$gone = array_values( array_diff( $ids, $sold ) );
		if ( array() !== $gone ) {
			Db::query( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $gone ), '%d' ) ) . ')', array_merge( array( Db::table( 'offers' ) ), $gone ) );
		}
		Services::offers()->forget();
	}
}
