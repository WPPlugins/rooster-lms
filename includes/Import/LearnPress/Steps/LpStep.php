<?php

namespace RoosterLMS\Import\LearnPress\Steps;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnPress\Reader;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\Lms\Group;
use RoosterLMS\Import\Lms\LmsSource;
use RoosterLMS\Import\Lms\LmsStep;
use RoosterLMS\Import\Lms\ReadOnlyGuard;
use RoosterLMS\Import\Lms\TranslationGroups;

defined( 'ABSPATH' ) || exit;

abstract class LpStep extends LmsStep {

	protected function undo_plan(): array {
		return array( array( $this->source_type(), $this->object_type(), fn( ImportContext $c, array $entries ): array => $this->unwrite( $c, $entries ) ) );
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return ReadOnlyGuard::run(
			$this->source->signals()->table_prefixes,
			function () use ( $c, $cursor, $deadline ): ?array {
				$plan  = $this->undo_plan();
				$phase = (int) ( $cursor['phase'] ?? 0 );
				$after = (string) ( $cursor['after'] ?? '' );
				while ( isset( $plan[ $phase ] ) ) {
					list( $type, $object, $undo ) = $plan[ $phase ];
					$entries                      = self::rows_of( $c, $type, $object, $after, 200 );
					if ( array() === $entries ) {
						++$phase;
						$after = '';
						continue;
					}
					$done = array_flip( array_map( 'intval', (array) Transaction::run( static fn(): array => $undo( $c, $entries ) ) ) );
					foreach ( $entries as $entry ) {
						if ( isset( $done[ $entry->object_id ] ) ) {
							$c->ledger->forget_key( $c->run->id, $entry->source_type, $entry->source_key );
						}
					}
					$after = end( $entries )->source_key;
					if ( ! self::in_time( $deadline ) ) {
						return array(
							'phase' => $phase,
							'after' => $after,
						);
					}
				}
				Reader::forget();
				return null;
			}
		);
	}

	protected static function rows_of( ImportContext $c, string $type, ImportObject $object, string $after, int $limit ): array {
		$rows = Db::rows( 'SELECT * FROM %i WHERE source_lms = %s AND source_type = %s AND source_key > %s AND run_id = %d AND object_type = %d ORDER BY source_key LIMIT %d', Db::table( 'import_map' ), Reader::SOURCE, $type, $after, $c->run->id, $object->value, max( 1, $limit ) );
		return array_map( array( LedgerEntry::class, 'from_row' ), $rows );
	}

	protected function opts( ImportContext $c ): array {
		return LmsSource::options( $c->options );
	}

	protected function put( ImportContext $c, string $type, string $key, ImportObject $object, int $id, string $checksum = '', LedgerMode $mode = LedgerMode::COPIED, ?array $prev = null ): void {
		$c->ledger->put( $type, $key, $object, $id, $checksum, $mode, $prev, $c->run->id );
	}

	protected function entry( ImportContext $c, string $type, string $key ): ?LedgerEntry {
		return $c->ledger->get_many( $type, array( $key ) )[ $key ] ?? null;
	}

	protected static function page( array $groups, string $after, int $limit ): array {
		$out  = array();
		$from = self::after_id( $after );
		foreach ( $groups as $group ) {
			if ( $group->home > $from ) {
				$out[ $group->home ] = $group;
				if ( count( $out ) >= $limit ) {
					break;
				}
			}
		}
		return $out;
	}

	protected static function lang( Group $group, int $post ): string {
		$lang = $group->lang_of( $post );
		return '' !== $lang ? $lang : TranslationGroups::default_lang();
	}

	protected static function add( array &$sum, string $key, int $n = 1 ): void {
		$sum[ $key ] = ( $sum[ $key ] ?? 0 ) + $n;
	}
}
