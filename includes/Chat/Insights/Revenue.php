<?php

namespace RoosterLMS\Chat\Insights;

use RoosterLMS\Commerce\OfferTarget;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;

defined( 'ABSPATH' ) || exit;

final class Revenue extends Report {

	public static function name(): string {
		return 'revenue';
	}

	public static function label(): string {
		return __( 'Course revenue', 'rooster-lms' );
	}

	public static function description(): string {
		return 'Course revenue through WooCommerce for a period, per course or per offer (group_by): sales, seats sold, revenue net of tax, refunds, and the same figures for the period before; offers that never sold. Answers "which courses earn the most", "which offers never sold", "revenue per course this month against last month". Needs WooCommerce; without it the answer says so.';
	}

	public static function properties(): array {
		return array_merge(
			array(
				'group_by' => array(
					'type'        => 'string',
					'enum'        => array( 'course', 'offer' ),
					'description' => 'Per course (default) or per offer (product line).',
				),
			),
			self::course_properties()
		);
	}

	public static function available(): bool {
		return class_exists( 'WooCommerce' ) && function_exists( 'get_woocommerce_currency' );
	}

	public function run( array $input ): array {
		if ( ! self::available() ) {
			return array(
				'available' => false,
				'error'     => 'WooCommerce is not active on this site, so no course is sold at checkout and there is no revenue to report.',
			);
		}
		$period  = $this->period( $input );
		$courses = $this->course_ids( $input );
		if ( null === $courses ) {
			return $this->not_found( 'course' );
		}
		$limit    = $this->limit( $input );
		$group    = 'offer' === (string) ( $input['group_by'] ?? 'course' ) ? 'offer' : 'course';
		$previous = $this->previous_period( $period );
		$rows     = $this->grouped( $group, $period, $courses, $limit );
		$before   = null === $previous ? array() : $this->grouped( $group, $previous + array( 'all' => false ), $courses, self::LIMIT_MAX );
		$by_key   = array();
		foreach ( $before as $r ) {
			$by_key[ $r['key'] ] = $r;
		}
		$titles = $this->course_titles( array_map( static fn( array $r ): int => (int) $r['course_id'], $rows ) );
		$out    = array();
		foreach ( $rows as $r ) {
			$prev = $by_key[ $r['key'] ] ?? null;
			$row  = array(
				'course_id' => (int) $r['course_id'],
				'course'    => $titles[ (int) $r['course_id'] ] ?? ( 0 === (int) $r['course_id'] ? ( 4 === (int) $r['target_type'] ? 'A plan' : 'An admission fee' ) : '' ),
				'sales'     => (int) $r['sales'],
				'seats'     => (int) $r['seats'],
				'revenue'   => round( (float) $r['revenue'], 2 ),
				'refunds'   => (int) $r['refunds'],
			);
			if ( 'offer' === $group ) {
				$row = array(
					'offer_id' => (int) $r['key'],
					'product'  => get_the_title( (int) $r['product_id'] ),
					'target'   => strtolower( ( OfferTarget::tryFrom( (int) $r['target_type'] ) ?? OfferTarget::COURSE )->name ),
				) + $row;
			}
			if ( null !== $previous ) {
				$row['previous_revenue'] = null === $prev ? 0.0 : round( (float) $prev['revenue'], 2 );
				$row['previous_sales']   = null === $prev ? 0 : (int) $prev['sales'];
				$row['change_pct']       = null === $prev || (float) $prev['revenue'] <= 0 ? null : round( 100 * ( (float) $r['revenue'] - (float) $prev['revenue'] ) / (float) $prev['revenue'], 1 );
			}
			$out[] = $row;
		}
		$never = array();
		if ( 'offer' === $group || array() === $rows ) {
			$unsold = Db::rows( 'SELECT o.id, o.product_id, o.target_type, o.target_id FROM %i o WHERE o.state = 1 AND NOT EXISTS (SELECT 1 FROM %i s WHERE s.offer_id = o.id) ORDER BY o.id LIMIT %d', Db::table( 'offers' ), Db::table( 'sales' ), $limit );
			$ut     = $this->course_titles( array_map( static fn( array $r ): int => (int) ( in_array( (int) $r['target_type'], array( 1, 2, 3 ), true ) ? $r['target_id'] : 0 ), $unsold ) );
			foreach ( $unsold as $u ) {
				$never[] = array(
					'offer_id' => (int) $u['id'],
					'product'  => get_the_title( (int) $u['product_id'] ),
					'course'   => $ut[ (int) $u['target_id'] ] ?? '',
				);
			}
		}
		return $this->head( $period ) + array(
			'currency'          => get_woocommerce_currency(),
			'group_by'          => $group,
			'totals'            => self::totals( $period ),
			'previous_period'   => null === $previous ? null : $previous['label'],
			'previous_totals'   => null === $previous ? null : self::totals( $previous + array( 'all' => false ) ),
			'rows'              => $out,
			'offers_never_sold' => $never,
			'note'              => 'revenue = the order lines\' totals net of tax at the time of payment, in the shop\'s currency; refunds = lines refunded in the period (their revenue is not subtracted).',
		);
	}

	public static function totals( array $period ): array {
		global $wpdb;
		$row = Db::row(
			SqlPart::of( 'SELECT COUNT(*) AS sales, COALESCE(SUM(s.qty), 0) AS seats, COALESCE(SUM(CAST(m.meta_value AS DECIMAL(14,2))), 0) AS revenue FROM %i s LEFT JOIN %i m ON m.order_item_id = s.order_item_id AND m.meta_key = %s WHERE s.state IN (1, 4)', Db::table( 'sales' ), $wpdb->prefix . 'woocommerce_order_itemmeta', '_line_total' )
				->add( self::between( 's.created_at', $period ) )
		);
		$ref = (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM %i s WHERE s.state = 2', Db::table( 'sales' ) )->add( self::between( 's.updated_at', $period ) ) );
		return array(
			'sales'   => (int) ( $row['sales'] ?? 0 ),
			'seats'   => (int) ( $row['seats'] ?? 0 ),
			'revenue' => round( (float) ( $row['revenue'] ?? 0 ), 2 ),
			'refunds' => $ref,
		);
	}

	private function grouped( string $group, array $period, array $courses, int $limit ): array {
		global $wpdb;
		$key   = 'offer' === $group ? 's.offer_id' : 'CASE WHEN o.target_type IN (1, 2, 3) THEN o.target_id ELSE 0 END';
		$where = SqlPart::of( ' WHERE s.state IN (1, 2, 4)' )->add( self::between( 's.created_at', $period ) );
		if ( array() !== $courses ) {
			$where = $where->add( ' AND o.target_type IN (1, 2, 3)' )->add( SqlPart::and_in( 'o.target_id', $courses ) );
		}
		$rows = Db::rows(
			SqlPart::of(
				'SELECT ' . $key . ' AS k, MIN(o.target_type) AS target_type, MIN(o.product_id) AS product_id, MIN(CASE WHEN o.target_type IN (1, 2, 3) THEN o.target_id ELSE 0 END) AS course_id, SUM(s.state <> 2) AS sales, COALESCE(SUM(CASE WHEN s.state <> 2 THEN s.qty END), 0) AS seats, COALESCE(SUM(CASE WHEN s.state <> 2 THEN CAST(m.meta_value AS DECIMAL(14,2)) END), 0) AS revenue, SUM(s.state = 2) AS refunds '
				. 'FROM %i s JOIN %i o ON o.id = s.offer_id LEFT JOIN %i m ON m.order_item_id = s.order_item_id AND m.meta_key = %s',
				Db::table( 'sales' ),
				Db::table( 'offers' ),
				$wpdb->prefix . 'woocommerce_order_itemmeta',
				'_line_total'
			)->add( $where )->add( ' GROUP BY k ORDER BY revenue DESC, sales DESC LIMIT %d', $limit )
		);
		$out  = array();
		foreach ( $rows as $r ) {
			$out[] = array(
				'key'         => (string) $r['k'],
				'course_id'   => (int) $r['course_id'],
				'target_type' => (int) $r['target_type'],
				'product_id'  => (int) $r['product_id'],
				'sales'       => (int) $r['sales'],
				'seats'       => (int) $r['seats'],
				'revenue'     => (float) $r['revenue'],
				'refunds'     => (int) $r['refunds'],
			);
		}
		return $out;
	}
}
