<?php

namespace RoosterLMS\Import\LearnDash\Steps;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\GrantSource;
use RoosterLMS\Enrolment\ImportedGrant;
use RoosterLMS\Import\ArchiveRepository;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnDash\LdSite;
use RoosterLMS\Import\LearnDash\LdStep;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsSource;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\TimeRules;

defined( 'ABSPATH' ) || exit;

final class OrdersArchiveStep extends LdStep {

	public const ARCHIVE_TABLE = 'transactions';

	private const META = array( 'user_id', 'course_id', 'post_id', 'group_id', 'mc_gross', 'mc_currency', 'stripe_price', 'stripe_currency', 'pricing_info', 'ld_payment_processor', 'payment_status', 'product_status' );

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
		if ( 'none' === $this->option( $c, 'import_orders' ) ) {
			return array();
		}
		[ $kind, $id ] = '' === $after ? array( 't', 0 ) : array_map( 'strval', explode( ':', $after, 2 ) );
		$out           = array();
		if ( 't' === $kind ) {
			$rows = RawReader::posts( array( LdSite::TRANSACTION ), LmsSource::options( $c->options ) + array( 'include_trash' => false ), (int) $id, $limit, array( 'ID', 'post_parent', 'post_status', 'post_date_gmt' ) );
			$meta = RawReader::post_meta( array_keys( $rows ), self::META );
			foreach ( $rows as $pid => $row ) {
				$m                  = $meta[ $pid ] ?? array();
				$pricing            = is_array( $m['pricing_info'] ?? null ) ? $m['pricing_info'] : array();
				$amount             = LdSite::amount_minor( $m['mc_gross'] ?? ( $m['stripe_price'] ?? ( $pricing['price'] ?? '' ) ) );
				$out[ 't:' . $pid ] = array(
					'user'      => RawReader::int( $m['user_id'] ?? 0 ),
					'course'    => RawReader::int( $m['course_id'] ?? ( $m['post_id'] ?? 0 ) ),
					'group'     => RawReader::int( $m['group_id'] ?? 0 ),
					'parent'    => (int) $row['post_parent'],
					'amount'    => $amount,
					'currency'  => strtoupper( RawReader::str( $m['mc_currency'] ?? ( $m['stripe_currency'] ?? ( $pricing['currency'] ?? '' ) ) ) ),
					'processor' => sanitize_key( RawReader::str( $m['ld_payment_processor'] ?? '' ) ),
					'status'    => sanitize_key( RawReader::str( $m['product_status'] ?? ( $m['payment_status'] ?? $row['post_status'] ) ) ),
					'date'      => TimeRules::from_utc( (string) $row['post_date_gmt'] ),
				);
			}
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		unset( $entry );
		$map    = $this->site( $c )->course_map( $c->options );
		$course = (int) ( $map[ (int) $data['course'] ] ?? 0 );
		Services::archive()->put( $c->run->id, LdSite::SOURCE, self::ARCHIVE_TABLE, $key, (int) $data['user'], $course, ArchiveRepository::ORDER_HISTORY, array_diff_key( $data, array( 'user' => 0 ) ) );
		$archive = (int) Db::value( 'SELECT id FROM %i WHERE source_lms = %s AND source_table = %s AND source_key = %s', Db::table( 'import_archive' ), LdSite::SOURCE, self::ARCHIVE_TABLE, $key );
		if ( null === $data['amount'] ) {
			$this->finding( $c, 'order_amount_unknown', ImportObject::ORDER_HISTORY, $archive );
		}
		if ( $course > 0 && in_array( $data['status'], array( 'publish', 'completed', 'paid', 'active' ), true ) ) {
			$this->purchase( $c, (int) $data['user'], array( $course ), $data['date'] );
		}
		return new LmsWrite( ImportObject::ORDER_HISTORY, $archive );
	}

	private function purchase( ImportContext $c, int $user, array $courses, ?string $date ): int {
		if ( $user <= 0 || array() === $courses || array() === RawReader::existing_users( array( $user ) ) ) {
			return 0;
		}
		global $wpdb;
		$have = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT course_id, granted_at FROM %i WHERE user_id = %d AND org_id = 0 AND revoked_at IS NULL', Db::table( 'grants' ), $user )->add( SqlPart::and_in( 'course_id', $courses ) ) ) as $row ) {
			$have[ (int) $row['course_id'] ] = (string) $row['granted_at'];
		}
		$list = array();
		foreach ( $have as $course => $granted ) {
			$list[] = new ImportedGrant( $course, GrantSource::PURCHASE->value, null !== $date && $date < $granted ? $date : $granted );
		}
		if ( count( $have ) < count( $courses ) ) {
			$this->finding( $c, 'purchase_without_enrolment', ImportObject::USER, $user, array( 'count' => count( $courses ) - count( $have ) ) );
		}
		if ( array() === $list ) {
			return 0;
		}
		$first = 0;
		foreach ( Services::grants()->import_grants( 0, $user, $list, $c->actor ) as $result ) {
			$first = 0 === $first ? $result->grant_id : $first;
		}
		Services::grant_repo()->forget( $user );
		return $first;
	}

	protected function undo_phases( ImportContext $c ): array {
		return array(
			static function ( array $cur, float $deadline ) use ( $c ): ?array {
				do {
					if ( 0 === Services::archive()->delete_run_table( $c->run->id, LdSite::SOURCE, self::ARCHIVE_TABLE, 1000 ) ) {
						return null;
					}
				} while ( microtime( true ) < $deadline );
				return $cur + array( 'more' => 1 );
			},
			fn( array $cur, float $deadline ): ?array => $this->walk( $c, ImportObject::ORDER_HISTORY, 'order', $cur, $deadline, static fn( array $entries ): array => array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ), 1000 ),
		);
	}
}
