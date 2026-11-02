<?php

namespace RoosterLMS\Import\Amelia\Steps;

use RoosterLMS\Domain\Services;
use RoosterLMS\Import\Amelia\Config;
use RoosterLMS\Import\Amelia\Plan;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Step;

defined( 'ABSPATH' ) || exit;

abstract class AmeliaStep implements Step {

	protected function plan( ImportContext $c ): Plan {
		return Plan::build( Config::for_context( $c ) );
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		return null;
	}

	protected function totals( ImportContext $c, array $delta ): void {
		$delta = array_filter( $delta, static fn( $n ): bool => is_int( $n ) && 0 !== $n );
		if ( $c->dry_run || $c->run->id <= 0 || array() === $delta ) {
			return;
		}
		Services::runs()->add_totals( $c->run->id, array( $this->key() => $delta ) );
	}

	protected function finding( ImportContext $c, string $check, ImportObject $type, int $object_id, array $detail = array() ): void {
		if ( $c->dry_run || $c->run->id <= 0 ) {
			return;
		}
		$c->findings->add( $c->run->id, $check, $type, $object_id, $detail );
	}

	protected static function checksum( $data ): string {
		return sha1( (string) wp_json_encode( $data ) );
	}

	protected static function entry( ImportContext $c, string $type, string $key ): ?LedgerEntry {
		return $c->ledger->get_many( $type, array( $key ) )[ $key ] ?? null;
	}

	protected static function in_time( float $deadline ): bool {
		return microtime( true ) < $deadline;
	}

	protected static function page( array $keys, string $after, int $limit ): array {
		$start = 0;
		if ( '' !== $after ) {
			$at    = array_search( $after, $keys, true );
			$start = false === $at ? count( $keys ) : (int) $at + 1;
		}
		return array_slice( $keys, $start, max( 1, $limit ) );
	}

	protected function walk( ImportContext $c, ImportObject $type, array $cursor, float $deadline, callable $each, int $limit = 50 ): ?array {
		$after = (int) ( $cursor['after'] ?? -1 );
		do {
			$entries = $c->ledger->of_run( $c->run->id, $type, $after, $limit );
			if ( array() === $entries ) {
				return null;
			}
			if ( count( $entries ) >= $limit ) {
				$last = end( $entries )->object_id;
				$seen = array();
				foreach ( $entries as $entry ) {
					$seen[ $entry->source_type . '|' . $entry->source_key ] = true;
				}
				foreach ( $c->ledger->of_object( $c->run->id, $type, $last ) as $entry ) {
					if ( ! isset( $seen[ $entry->source_type . '|' . $entry->source_key ] ) ) {
						$entries[] = $entry;
					}
				}
			}
			$done = $each( $entries );
			if ( array() !== $done ) {
				$c->ledger->forget( $c->run->id, $type, $done );
			}
			$after = end( $entries )->object_id;
		} while ( self::in_time( $deadline ) );
		$cursor['after'] = $after;
		return $cursor;
	}

	protected static function phases( array $cursor, array $phases ): ?array {
		$phase = (int) ( $cursor['phase'] ?? 0 );
		unset( $cursor['phase'] );
		while ( isset( $phases[ $phase ] ) ) {
			$next = $phases[ $phase ]( $cursor );
			if ( null !== $next ) {
				$next['phase'] = $phase;
				return $next;
			}
			++$phase;
			$cursor = array();
			if ( isset( $phases[ $phase ] ) ) {
				return array( 'phase' => $phase );
			}
		}
		return null;
	}
}
