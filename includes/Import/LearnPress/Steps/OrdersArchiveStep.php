<?php

namespace RoosterLMS\Import\LearnPress\Steps;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ArchiveRepository;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnPress\Maps;
use RoosterLMS\Import\LearnPress\Reader;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\TimeRules;

defined( 'ABSPATH' ) || exit;

final class OrdersArchiveStep extends LpStep {

	private const META = array( '_order_total', '_order_subtotal', '_order_currency', '_payment_method', '_payment_method_title', '_checkout_email', '_woo_order_id' );

	public function key(): string {
		return 'orders_archive';
	}

	protected function source_type(): string {
		return 'order';
	}

	protected function object_type(): ImportObject {
		return ImportObject::ORDER_HISTORY;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		if ( 'none' === $this->opts( $c )['import_orders'] ) {
			return array();
		}
		$rows   = RawReader::posts( array( Reader::ORDER ), $this->opts( $c ), self::after_id( $after ), $limit, array( 'ID', 'post_status', 'post_parent', 'post_date_gmt' ) );
		$ids    = array_keys( $rows );
		$meta   = Reader::meta( $ids, self::META );
		$buyers = Reader::buyers( $ids );
		$lines  = Reader::order_lines( $ids );
		$out    = array();
		foreach ( $rows as $id => $row ) {
			$m          = $meta[ $id ] ?? array();
			$out[ $id ] = array(
				'status'   => (string) $row['post_status'],
				'parent'   => (int) $row['post_parent'],
				'date'     => (string) $row['post_date_gmt'],
				'buyers'   => $buyers[ $id ] ?? array(),
				'guest'    => '' !== RawReader::str( $m['_checkout_email'] ?? '' ) && array() === ( $buyers[ $id ] ?? array() ),
				'total'    => is_numeric( $m['_order_total'] ?? null ) ? (string) $m['_order_total'] : null,
				'subtotal' => is_numeric( $m['_order_subtotal'] ?? null ) ? (string) $m['_order_subtotal'] : null,
				'currency' => strtoupper( RawReader::str( $m['_order_currency'] ?? '' ) ),
				'method'   => sanitize_key( RawReader::str( $m['_payment_method'] ?? '' ) ),
				'woo'      => RawReader::int( $m['_woo_order_id'] ?? 0 ),
				'lines'    => $lines[ $id ] ?? array(),
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$posts   = array_map( static fn( array $l ): int => (int) $l['course'], (array) $data['lines'] );
		$courses = Maps::courses( $posts );
		$lines   = array();
		foreach ( (array) $data['lines'] as $line ) {
			$lines[] = array(
				'course_post' => (int) $line['course'],
				'course'      => $courses[ (int) $line['course'] ] ?? 0,
				'type'        => (string) $line['type'],
				'name'        => mb_substr( sanitize_text_field( (string) $line['name'] ), 0, 190 ),
				'total'       => $line['total'],
				'subtotal'    => $line['subtotal'],
				'qty'         => (int) $line['qty'],
			);
			if ( Reader::COURSE === $line['type'] && ( $courses[ (int) $line['course'] ] ?? 0 ) <= 0 ) {
				$this->finding( $c, 'order_course_missing', ImportObject::ORDER_HISTORY, (int) $key, array( 'post' => (int) $line['course'] ) );
			}
		}
		$buyers  = array_values( array_map( 'intval', (array) $data['buyers'] ) );
		$payload = array(
			'status'   => (string) $data['status'],
			'date'     => TimeRules::from_utc( $data['date'] ),
			'parent'   => (int) $data['parent'],
			'buyers'   => $buyers,
			'guest'    => (bool) $data['guest'],
			'total'    => $data['total'],
			'subtotal' => $data['subtotal'],
			'currency' => (string) $data['currency'],
			'method'   => (string) $data['method'],
			'woo'      => (int) $data['woo'],
			'lines'    => $lines,
		);
		$owner   = $buyers[0] ?? 0;
		$owner   = $owner > 0 && array() !== RawReader::existing_users( array( $owner ) ) ? $owner : 0;
		Services::archive()->put( $c->run->id, Reader::SOURCE, Reader::ORDER, (string) $key, $owner, (int) ( $lines[0]['course'] ?? 0 ), ArchiveRepository::ORDER_HISTORY, $payload );
		$id = (int) Db::value( 'SELECT id FROM %i WHERE source_lms = %s AND source_table = %s AND source_key = %s', Db::table( 'import_archive' ), Reader::SOURCE, Reader::ORDER, (string) $key );
		$sum = array();
		if ( count( $buyers ) > 1 ) {
			self::add( $sum, 'multi_buyer' );
		}
		if ( null === $data['total'] ) {
			self::add( $sum, 'total_unknown' );
		}
		if ( $data['woo'] > 0 ) {
			self::add( $sum, 'woo_backed' );
		}
		$this->totals( $c, $sum );
		return new LmsWrite( ImportObject::ORDER_HISTORY, $id );
	}

	protected function unwrite( ImportContext $c, array $entries ): array {
		foreach ( $entries as $entry ) {
			Services::archive()->delete_key( Reader::SOURCE, Reader::ORDER, $entry->source_key );
		}
		return array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries );
	}
}
