<?php

namespace RoosterLMS\Import\Tutor\Steps;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\Lms\LmsStep;
use RoosterLMS\Import\Lms\ReadOnlyGuard;
use RoosterLMS\Import\Tutor\Schema;

defined( 'ABSPATH' ) || exit;

abstract class TutorStep extends LmsStep {

	protected const UNDO_PAGE = 200;

	protected function undo_plan(): array {
		return array(
			array(
				$this->source_type(),
				function ( ImportContext $c, array $entries ): void {
					$this->unwrite( $c, $entries );
				},
			),
		);
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return ReadOnlyGuard::run(
			$this->source->signals()->table_prefixes,
			function () use ( $c, $cursor, $deadline ): ?array {
				$plan  = $this->undo_plan();
				$phase = (int) ( $cursor['phase'] ?? 0 );
				while ( isset( $plan[ $phase ] ) ) {
					$type     = (string) $plan[ $phase ][0];
					$callback = $plan[ $phase ][1];
					$entries  = self::run_rows( $c, $type, static::UNDO_PAGE, (string) ( $plan[ $phase ][2] ?? '' ) );
					if ( array() === $entries ) {
						++$phase;
						continue;
					}
					Transaction::run(
						static function () use ( $c, $callback, $entries, $type ): void {
							$callback( $c, $entries );
							foreach ( $entries as $entry ) {
								$c->ledger->forget_key( $c->run->id, (string) $type, $entry->source_key );
							}
						}
					);
					if ( ! self::in_time( $deadline ) ) {
						return array( 'phase' => $phase );
					}
				}
				return null;
			}
		);
	}

	protected static function run_rows( ImportContext $c, string $type, int $limit, string $like = '' ): array {
		global $wpdb;
		$sql  = SqlPart::of( 'SELECT * FROM %i WHERE run_id = %d AND source_lms = %s AND source_type = %s', Db::table( 'import_map' ), $c->run->id, Schema::SOURCE, substr( $type, 0, 24 ) );
		$sql = $sql->add( '' === $like ? SqlPart::of( '' ) : SqlPart::of( ' AND prev_json LIKE %s', '%' . $wpdb->esc_like( $like ) . '%' ) );
		$rows = Db::rows( $sql->add( SqlPart::of( ' ORDER BY source_key LIMIT %d', max( 1, $limit ) ) ) );
		return array_map( array( LedgerEntry::class, 'from_row' ), $rows );
	}

	protected function put( ImportContext $c, string $type, string $key, ImportObject $kind, int $object_id, string $sum = '', LedgerMode $mode = LedgerMode::COPIED, ?array $prev = null ): void {
		$c->ledger->put( $type, $key, $kind, $object_id, $sum, $mode, $prev, $c->run->id );
	}

	protected function restore_phase( string $new_type ): array {
		return array(
			'post',
			static function ( ImportContext $c, array $entries ) use ( $new_type ): void {
				unset( $c );
				foreach ( $entries as $entry ) {
					if ( is_array( $entry->prev ) ) {
						\RoosterLMS\Import\Lms\Adopter::restore_post( (int) $entry->source_key, $entry->prev, $new_type, (array) ( $entry->prev['taxonomies'] ?? array() ) );
					}
				}
				\RoosterLMS\Domain\Services::course_repo()->forget();
				\RoosterLMS\Domain\Services::unit_repo()->forget();
			},
			'"new_type":"' . $new_type . '"',
		);
	}

	protected function adopt_terms( ImportContext $c, array $term_ids, string $from, string $to ): void {
		foreach ( \RoosterLMS\Import\Lms\Adopter::adopt_terms( $term_ids, $from, $to, \RoosterLMS\Import\Lms\Adopter::has_icl() ) as $term_id => $prev ) {
			$prev['to'] = $to;
			$c->ledger->put( 'term', (string) $term_id, ImportObject::TERM, (int) $term_id, 'adopted', LedgerMode::ADOPTED, $prev, $c->run->id );
		}
	}

	protected function restore_terms_phase( string $to ): array {
		return array(
			'term',
			static function ( ImportContext $c, array $entries ) use ( $to ): void {
				unset( $c );
				foreach ( $entries as $entry ) {
					if ( is_array( $entry->prev ) ) {
						\RoosterLMS\Import\Lms\Adopter::restore_term( (int) $entry->source_key, $entry->prev, $to );
					}
				}
			},
			'"to":"' . $to . '"',
		);
	}

	protected static function object_ids( array $entries ): array {
		return array_values( array_unique( array_filter( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) ) ) );
	}

	protected static function delete_ids( string $table, array $ids ): void {
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( array() === $ids ) {
			return;
		}
		Db::query( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( $table ) ), $ids ) );
	}

	protected static function utc_or_local( $gmt, $local ): ?string {
		return \RoosterLMS\Import\Lms\TimeRules::from_utc( $gmt ) ?? \RoosterLMS\Import\Lms\TimeRules::from_local( $local );
	}

	protected static function line( $value, int $max = 190 ): string {
		return mb_substr( trim( sanitize_text_field( is_scalar( $value ) ? (string) $value : '' ) ), 0, $max );
	}
}
