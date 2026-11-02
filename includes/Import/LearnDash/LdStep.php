<?php

namespace RoosterLMS\Import\LearnDash;

use RoosterLMS\Data\Transaction;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\Lms\Adopter;
use RoosterLMS\Import\Lms\LmsStep;
use RoosterLMS\Import\Lms\ReadOnlyGuard;

defined( 'ABSPATH' ) || exit;

abstract class LdStep extends LmsStep {

	protected function site( ImportContext $c ): LdSite {
		return LdSite::of( $c );
	}

	protected function atomic(): bool {
		return true;
	}

	protected static function tree_locks( bool $courses, bool $lessons ): void {
		if ( $courses ) {
			\RoosterLMS\Data\Lock::exclusive( \RoosterLMS\Categories\CategoryTaxonomy::COURSE->lock_name() );
		}
		if ( $lessons ) {
			\RoosterLMS\Data\Lock::exclusive( \RoosterLMS\Categories\CategoryTaxonomy::LESSON->lock_name() );
		}
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $this->atomic() ) {
			return parent::batch( $c, $after, $limit, $deadline );
		}
		return ReadOnlyGuard::run(
			$this->source->signals()->table_prefixes,
			function () use ( $c, $after, $limit, $deadline ): ?string {
				$items = $this->read( $c, $after, $limit );
				if ( array() === $items ) {
					return null;
				}
				$entries = $c->ledger->get_many( $this->source_type(), array_map( 'strval', array_keys( $items ) ) );
				$sum     = array();
				$last    = $after;
				foreach ( $items as $key => $data ) {
					$key = (string) $key;
					if ( $last !== $after && ! self::in_time( $deadline ) ) {
						break;
					}
					$entry    = $entries[ $key ] ?? null;
					$checksum = self::checksum( $data );
					if ( null !== $entry && $entry->checksum === $checksum && $this->alive( $c, $entry ) ) {
						$outcome = 'unchanged';
					} elseif ( $c->dry_run ) {
						$outcome = null === $entry ? 'created' : 'updated';
					} else {
						try {
							$write   = $this->write( $c, $key, $data, $entry );
							$outcome = null === $write ? 'skipped' : self::put( $c, $this->source_type(), $key, $write->type, $write->object_id, $checksum, $write->mode, $write->prev );
						} catch ( \RoosterLMS\Domain\DomainError $e ) {
							$outcome = 'failed';
							$this->finding(
								$c,
								'item_failed',
								$this->object_type(),
								self::numeric_key( $key ),
								array(
									'step' => $this->key(),
									'key'  => $key,
									'code' => 'domain:' . $e->error->value,
								)
							);
						} catch ( \RoosterLMS\Data\DbError $e ) {
							$outcome = 'failed';
							$this->finding(
								$c,
								'item_failed',
								$this->object_type(),
								self::numeric_key( $key ),
								array(
									'step' => $this->key(),
									'key'  => $key,
									'code' => 'db:' . $e->errno,
								)
							);
						}
					}
					$sum[ $outcome ] = ( $sum[ $outcome ] ?? 0 ) + 1;
					$last            = $key;
				}
				$this->totals( $c, $sum );
				if ( (string) array_key_last( $items ) !== $last ) {
					return $last;
				}
				return count( $items ) < $limit ? null : $last;
			}
		);
	}

	protected static function entry( ImportContext $c, string $type, string $key ): ?LedgerEntry {
		return $c->ledger->get_many( $type, array( $key ) )[ $key ] ?? null;
	}

	protected static function entries( ImportContext $c, string $type, array $keys ): array {
		$keys = array_values( array_unique( array_map( 'strval', $keys ) ) );
		$out  = array();
		foreach ( array_chunk( $keys, 500 ) as $chunk ) {
			$out += $c->ledger->get_many( $type, $chunk );
		}
		return $out;
	}

	protected static function put( ImportContext $c, string $type, string $key, ImportObject $kind, int $object_id, string $sum = '', LedgerMode $mode = LedgerMode::COPIED, ?array $prev = null ): string {
		return (string) Transaction::run( static fn(): string => $c->ledger->put( $type, $key, $kind, $object_id, $sum, $mode, $prev, $c->run->id ) );
	}

	protected function undo_phases( ImportContext $c ): array {
		return array(
			fn( array $cur, float $deadline ): ?array => $this->walk( $c, $this->object_type(), $this->source_type(), $cur, $deadline, fn( array $entries ): array => $this->unwrite( $c, $entries ) ),
		);
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return ReadOnlyGuard::run(
			$this->source->signals()->table_prefixes,
			function () use ( $c, $cursor, $deadline ): ?array {
				$phases = $this->undo_phases( $c );
				$phase  = (int) ( $cursor['phase'] ?? 0 );
				unset( $cursor['phase'] );
				while ( isset( $phases[ $phase ] ) ) {
					$next = $phases[ $phase ]( $cursor, $deadline );
					if ( null !== $next ) {
						$next['phase'] = $phase;
						return $next;
					}
					++$phase;
					$cursor = array();
					if ( ! self::in_time( $deadline ) && isset( $phases[ $phase ] ) ) {
						return array( 'phase' => $phase );
					}
				}
				return null;
			}
		);
	}

	protected function walk( ImportContext $c, ImportObject $type, ?string $source, array $cursor, float $deadline, callable $each, int $limit = 200 ): ?array {
		$after = (int) ( $cursor['after'] ?? 0 );
		do {
			$entries = $c->ledger->of_run( $c->run->id, $type, $after, $limit );
			if ( array() === $entries ) {
				return null;
			}
			$last = end( $entries )->object_id;
			if ( count( $entries ) >= $limit ) {
				$seen = array();
				foreach ( $entries as $e ) {
					$seen[ $e->source_type . "\0" . $e->source_key ] = true;
				}
				foreach ( $c->ledger->of_object( $c->run->id, $type, $last ) as $e ) {
					if ( ! isset( $seen[ $e->source_type . "\0" . $e->source_key ] ) ) {
						$entries[] = $e;
					}
				}
			}
			$mine = null === $source ? $entries : array_values( array_filter( $entries, static fn( LedgerEntry $e ): bool => $e->source_type === $source ) );
			if ( array() !== $mine ) {
				$done = array_flip( array_map( 'intval', (array) $each( $mine ) ) );
				foreach ( $mine as $e ) {
					if ( isset( $done[ $e->object_id ] ) ) {
						$c->ledger->forget_key( $c->run->id, $e->source_type, $e->source_key );
					}
				}
			}
			$after = $last;
		} while ( self::in_time( $deadline ) );
		return array( 'after' => $after );
	}

	protected function restore_phase( ImportContext $c, array $types ): callable {
		return fn( array $cur, float $deadline ): ?array => $this->walk(
			$c,
			ImportObject::POST,
			'post',
			$cur,
			$deadline,
			static function ( array $entries ) use ( $types ): array {
				$done = array();
				Transaction::run(
					static function () use ( $entries, $types, &$done ): void {
						foreach ( $entries as $e ) {
							$prev = is_array( $e->prev ) ? $e->prev : array();
							if ( LedgerMode::ADOPTED !== $e->mode || ! in_array( (string) ( $prev['new_type'] ?? '' ), $types, true ) ) {
								continue;
							}
							Adopter::restore_post( $e->object_id, $prev, (string) $prev['new_type'], (array) ( $prev['taxonomies'] ?? array() ) );
							$done[] = $e->object_id;
						}
					}
				);
				foreach ( $done as $post_id ) {
					clean_post_cache( $post_id );
				}
				\RoosterLMS\Domain\Services::course_repo()->forget( array(), $done );
				\RoosterLMS\Domain\Services::unit_repo()->forget( array(), $done );
				return $done;
			},
			200
		);
	}

	protected static function page_of( array $items, string $after, int $limit ): array {
		if ( '' !== $after ) {
			$keys = array_map( 'strval', array_keys( $items ) );
			$at   = array_search( $after, $keys, true );
			if ( false === $at ) {
				return array();
			}
			$items = array_slice( $items, (int) $at + 1, null, true );
		}
		return array_slice( $items, 0, max( 1, $limit ), true );
	}

	protected static function add( array &$sum, string $key, int $n = 1 ): void {
		if ( 0 !== $n ) {
			$sum[ $key ] = ( $sum[ $key ] ?? 0 ) + $n;
		}
	}
}
