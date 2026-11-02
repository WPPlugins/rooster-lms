<?php

namespace RoosterLMS\Import\Tutor\Steps;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\GrantSource;
use RoosterLMS\Enrolment\ImportedGrant;
use RoosterLMS\Import\ArchiveRepository;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Tutor\Reader;
use RoosterLMS\Import\Tutor\Schema;

defined( 'ABSPATH' ) || exit;

final class OrdersArchiveStep extends TutorStep {

	private const KEEP = array( 'id', 'parent_id', 'transaction_id', 'user_id', 'order_type', 'order_status', 'payment_status', 'subtotal_price', 'pre_tax_price', 'tax_type', 'tax_rate', 'tax_amount', 'total_price', 'net_payment', 'coupon_code', 'coupon_amount', 'discount_type', 'discount_amount', 'refund_amount', 'payment_method', 'currency', 'created_at_gmt', 'updated_at_gmt' );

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
		global $wpdb;
		if ( 'none' === $this->option( $c, 'import_orders' ) ) {
			return array();
		}
		$out = array();
		if ( '' === $after || str_starts_with( $after, 'e:' ) ) {
			$from = '' === $after ? 0 : (int) substr( $after, 2 );
			$out  = $this->edd( $from, $limit );
		}
		if ( count( $out ) < $limit && RawReader::has_table( Schema::T_ORDERS ) ) {
			$from  = str_starts_with( $after, 'o:' ) ? (int) substr( $after, 2 ) : 0;
			$rows  = RawReader::rows( Schema::T_ORDERS, 'id', $from, $limit - count( $out ) );
			$ids   = array_map( static fn( array $r ): int => (int) $r['id'], $rows );
			$items = array();
			if ( array() !== $ids && RawReader::has_table( Schema::T_ORDER_ITEM ) ) {
				foreach ( RawReader::rows_in( Schema::T_ORDER_ITEM, 'order_id', $ids, 'id' ) as $item ) {
					$items[ (int) $item['order_id'] ][] = array_intersect_key( $item, array_flip( array( 'id', 'item_id', 'regular_price', 'sale_price', 'discount_price', 'coupon_code' ) ) );
				}
			}
			foreach ( $rows as $row ) {
				$id                               = (int) $row['id'];
				$out[ sprintf( 'o:%012d', $id ) ] = array(
					'kind'    => 'tutor',
					'user'    => (int) ( $row['user_id'] ?? 0 ),
					'paid'    => 'paid' === (string) ( $row['payment_status'] ?? '' ) || 'completed' === (string) ( $row['order_status'] ?? '' ),
					'order'   => array_intersect_key( $row, array_flip( self::KEEP ) ),
					'courses' => array_values( array_filter( array_map( static fn( array $i ): int => (int) $i['item_id'], $items[ $id ] ?? array() ) ) ),
					'items'   => $items[ $id ] ?? array(),
				);
			}
		}
		unset( $wpdb );
		return $out;
	}

	private function edd( int $after, int $limit ): array {
		global $wpdb;
		$sells = array();
		foreach ( Db::rows( 'SELECT post_id, meta_value FROM %i WHERE meta_key = %s', $wpdb->postmeta, Schema::M_PRODUCT ) as $row ) {
			if ( RawReader::int( $row['meta_value'] ) > 0 ) {
				$sells[ RawReader::int( $row['meta_value'] ) ][] = (int) $row['post_id'];
			}
		}
		if ( array() === $sells ) {
			return array();
		}
		$rows = Db::rows( "SELECT ID, post_status, post_date_gmt FROM %i WHERE post_type = 'edd_payment' AND ID > %d ORDER BY ID LIMIT %d", $wpdb->posts, $after, max( 1, $limit ) );
		$ids  = array_map( static fn( array $r ): int => (int) $r['ID'], $rows );
		$meta = RawReader::post_meta( $ids, array( '_edd_payment_user_id', '_edd_payment_total', '_edd_payment_currency', '_edd_payment_meta', '_edd_payment_gateway', '_edd_payment_transaction_id' ) );
		$out  = array();
		foreach ( $rows as $row ) {
			$id        = (int) $row['ID'];
			$m         = $meta[ $id ] ?? array();
			$downloads = array();
			$pm        = is_array( $m['_edd_payment_meta'] ?? null ) ? $m['_edd_payment_meta'] : array();
			foreach ( (array) ( $pm['downloads'] ?? array() ) as $d ) {
				$downloads[] = is_array( $d ) ? RawReader::int( $d['id'] ?? 0 ) : RawReader::int( $d );
			}
			$courses = array();
			foreach ( $downloads as $download ) {
				$courses = array_merge( $courses, $sells[ $download ] ?? array() );
			}
			$out[ sprintf( 'e:%012d', $id ) ] = array(
				'kind'    => 'edd',
				'user'    => RawReader::int( $m['_edd_payment_user_id'] ?? 0 ),
				'paid'    => in_array( (string) $row['post_status'], array( 'publish', 'complete', 'completed' ), true ),
				'order'   => array(
					'id'             => $id,
					'status'         => (string) $row['post_status'],
					'total'          => RawReader::str( $m['_edd_payment_total'] ?? '' ),
					'currency'       => RawReader::str( $m['_edd_payment_currency'] ?? '' ),
					'gateway'        => RawReader::str( $m['_edd_payment_gateway'] ?? '' ),
					'transaction_id' => RawReader::str( $m['_edd_payment_transaction_id'] ?? '' ),
					'created_at_gmt' => (string) $row['post_date_gmt'],
				),
				'courses' => array_values( array_unique( $courses ) ),
				'items'   => array_map( static fn( int $d ): array => array( 'download' => $d ), $downloads ),
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		unset( $entry );
		if ( 'edd' === $data['kind'] && array() === $data['courses'] ) {
			return null;
		}
		$user    = (int) $data['user'];
		$map     = Reader::objects( ObjectType::COURSE, (array) $data['courses'] );
		$courses = array_values( array_unique( array_values( $map ) ) );
		$table   = 'edd' === $data['kind'] ? 'edd_payment' : Schema::T_ORDERS;
		Services::archive()->put(
			$c->run->id,
			Schema::SOURCE,
			$table,
			$key,
			max( 0, $user ),
			(int) ( $courses[0] ?? 0 ),
			ArchiveRepository::ORDER_HISTORY,
			array(
				'kind'    => $data['kind'],
				'order'   => $data['order'],
				'items'   => $data['items'],
				'courses' => $courses,
			)
		);
		$archive = (int) Db::value( 'SELECT id FROM %i WHERE source_lms = %s AND source_table = %s AND source_key = %s', Db::table( 'import_archive' ), Schema::SOURCE, $table, $key );
		if ( $data['paid'] && $user > 0 && array() !== $courses ) {
			$active = array_map( 'intval', Db::col( 'SELECT course_id FROM %i WHERE org_id = 0 AND user_id = %d AND revoked_at IS NULL AND course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ')', array_merge( array( Db::table( 'grants' ), $user ), $courses ) ) );
			$grants = array();
			foreach ( $active as $course ) {
				$at       = (string) ( $data['order']['created_at_gmt'] ?? '' );
				$grants[] = new ImportedGrant( $course, GrantSource::PURCHASE->value, '' !== $at && ! str_starts_with( $at, '0000' ) ? $at : (string) \RoosterLMS\Data\Transaction::now() );
			}
			if ( array() !== $grants ) {
				Services::grants()->import_grants( 0, $user, $grants, $c->actor );
			}
		}
		return new LmsWrite( ImportObject::ORDER_HISTORY, $archive );
	}

	protected function unwrite( ImportContext $c, array $entries ): array {
		unset( $c );
		self::delete_ids( 'import_archive', self::object_ids( $entries ) );
		return self::object_ids( $entries );
	}
}
