<?php

namespace RoosterLMS\Import\Amelia;

use RoosterLMS\Data\Db;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\Ledger;
use RoosterLMS\Import\LedgerMode;

defined( 'ABSPATH' ) || exit;

final class BookingFacts {

	public static function page( int $after_booking = 0, int $limit = 200 ): array {
		$rows = Db::rows(

				'SELECT /* outside-tx */ source_key, object_id, run_id, prev_json FROM %i WHERE source_lms = %s AND source_type = %s AND CAST(source_key AS UNSIGNED) > %d ORDER BY CAST(source_key AS UNSIGNED) LIMIT %d',
				Db::table( 'import_map' ),
				AmeliaSource::ID,
				'booking',
				max( 0, $after_booking ),
				max( 1, min( 500, $limit ) )

		);
		$out  = array();
		foreach ( $rows as $row ) {
			$facts = json_decode( (string) ( $row['prev_json'] ?? '' ), true );
			if ( ! is_array( $facts ) || ! isset( $facts['event_id'] ) ) {
				continue;
			}
			$out[] = array(
				'booking_id'    => (int) $row['source_key'],
				'grant_id'      => (int) $row['object_id'],
				'run_id'        => (int) $row['run_id'],
				'event_id'      => (int) $facts['event_id'],
				'user_id'       => (int) ( $facts['user_id'] ?? 0 ),
				'order_id'      => (int) ( $facts['order_id'] ?? 0 ),
				'order_item_id' => (int) ( $facts['order_item_id'] ?? 0 ),
				'paid_at'       => (string) ( $facts['paid_at'] ?? '' ),
			);
		}
		return $out;
	}

	public static function adopt_sale( int $booking_id, int $order_item_id, int $sale_id ): bool {
		if ( $booking_id <= 0 || $order_item_id <= 0 || $sale_id <= 0 ) {
			return false;
		}
		$ledger = new Ledger( AmeliaSource::ID );
		$entry  = $ledger->get_many( 'booking', array( (string) $booking_id ) )[ (string) $booking_id ] ?? null;
		if ( null === $entry ) {
			return false;
		}
		$ledger->put( 'sale', (string) $order_item_id, ImportObject::SALE, $sale_id, '', LedgerMode::COPIED, null, $entry->run_id );
		return true;
	}
}
