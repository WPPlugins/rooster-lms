<?php

namespace RoosterLMS\Import\Lms;

use RoosterLMS\Data\DbError;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\Step;
use RoosterLMS\Import\StepCount;

defined( 'ABSPATH' ) || exit;

abstract class LmsStep implements Step {

	protected const COUNT_PAGE = 500;

	protected ?string $more = null;

	public function __construct( protected readonly LmsSource $source ) {}

	abstract protected function source_type(): string;

	abstract protected function object_type(): ImportObject;

	abstract protected function read( ImportContext $c, string $after, int $limit ): array;

	abstract protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite;

	protected function unwrite( ImportContext $c, array $entries ): array {
		unset( $c );
		return array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries );
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		unset( $c, $entry );
		return true;
	}

	public function count( ImportContext $c ): StepCount {
		return ReadOnlyGuard::run(
			$this->source->signals()->table_prefixes,
			function () use ( $c ): StepCount {
				$after = '';
				$total = 0;
				$sum   = array(
					'create'    => 0,
					'update'    => 0,
					'unchanged' => 0,
				);
				do {
					$from       = $after;
					$this->more = null;
					$items      = $this->read( $c, $after, static::COUNT_PAGE );
					$more       = $this->more;
					$entries    = array() === $items ? array() : $c->ledger->get_many( $this->source_type(), array_map( 'strval', array_keys( $items ) ) );
					foreach ( $items as $key => $data ) {
						++$total;
						$entry = $entries[ (string) $key ] ?? null;
						if ( null === $entry ) {
							++$sum['create'];
						} elseif ( $entry->checksum === self::checksum( $data ) ) {
							++$sum['unchanged'];
						} else {
							++$sum['update'];
						}
						$after = (string) $key;
					}
					$more  = null !== $more && $more !== $from ? $more : null;
					$after = $more ?? $after;
				} while ( count( $items ) >= static::COUNT_PAGE || null !== $more );
				return new StepCount( $total, $sum );
			}
		);
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		return ReadOnlyGuard::run(
			$this->source->signals()->table_prefixes,
			function () use ( $c, $after, $limit, $deadline ): ?string {
				$this->more = null;
				$items      = $this->read( $c, $after, $limit );
				$more       = null !== $this->more && $this->more !== $after ? $this->more : null;
				if ( array() === $items ) {
					return $more;
				}
				$entries = $c->ledger->get_many( $this->source_type(), array_map( 'strval', array_keys( $items ) ) );
				$sum     = array();
				$last    = $after;
				foreach ( $items as $key => $data ) {
					$key = (string) $key;
					if ( $last !== $after && ! self::in_time( $deadline ) ) {
						break;
					}
					$outcome         = $this->one( $c, $key, $data, $entries[ $key ] ?? null );
					$sum[ $outcome ] = ( $sum[ $outcome ] ?? 0 ) + 1;
					$last            = $key;
				}
				$this->totals( $c, $sum );
				if ( $last !== (string) array_key_last( $items ) ) {
					return $last;
				}
				if ( null !== $more ) {
					return $more;
				}
				return count( $items ) < $limit ? null : $last;
			}
		);
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		return null;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return ReadOnlyGuard::run(
			$this->source->signals()->table_prefixes,
			function () use ( $c, $cursor, $deadline ): ?array {
				$after = (int) ( $cursor['after'] ?? 0 );
				do {
					$entries = $c->ledger->of_run( $c->run->id, $this->object_type(), $after, 100 );
					if ( array() === $entries ) {
						return null;
					}
					$mine = array_values( array_filter( $entries, fn( LedgerEntry $e ): bool => $e->source_type === $this->source_type() ) );
					if ( array() !== $mine ) {
						$done = Transaction::run( fn(): array => $this->unwrite( $c, $mine ) );
						$this->forget( $c, $mine, $done );
					}
					$after = end( $entries )->object_id;
				} while ( self::in_time( $deadline ) );
				return array( 'after' => $after );
			}
		);
	}

	private function one( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): string {
		$checksum = self::checksum( $data );
		if ( null !== $entry && $entry->checksum === $checksum && $this->alive( $c, $entry ) ) {
			return 'unchanged';
		}
		if ( $c->dry_run ) {
			return null === $entry ? 'created' : 'updated';
		}
		try {
			return (string) Transaction::run(
				function () use ( $c, $key, $data, $entry, $checksum ): string {
					$write = $this->write( $c, $key, $data, $entry );
					if ( null === $write ) {
						return 'skipped';
					}
					return $c->ledger->put( $this->source_type(), $key, $write->type, $write->object_id, $checksum, $write->mode, $write->prev, $c->run->id );
				}
			);
		} catch ( DomainError $e ) {
			$this->failed( $c, $key, 'domain:' . $e->error->value );
		} catch ( DbError $e ) {
			$this->failed( $c, $key, 'db:' . $e->errno );
		} catch ( \UnexpectedValueException $e ) {
			$this->failed( $c, $key, 'data' );
		}
		return 'failed';
	}

	private function failed( ImportContext $c, string $key, string $code ): void {
		$this->finding(
			$c,
			'item_failed',
			$this->object_type(),
			self::numeric_key( $key ),
			array(
				'step' => $this->key(),
				'key'  => $key,
				'code' => $code,
			)
		);
	}

	private function forget( ImportContext $c, array $entries, array $done ): void {
		$done = array_flip( array_map( 'intval', $done ) );
		foreach ( $entries as $entry ) {
			if ( isset( $done[ $entry->object_id ] ) ) {
				$c->ledger->forget_key( $c->run->id, $entry->source_type, $entry->source_key );
			}
		}
	}

	protected function adopt_posts( ImportContext $c, array $post_ids, string $new_type, array $taxonomies = array() ): void {
		foreach ( Adopter::adopt_posts( $post_ids, $new_type, $taxonomies, Adopter::has_icl() ) as $post_id => $prev ) {
			$prev['new_type']   = $new_type;
			$prev['taxonomies'] = array_values( $taxonomies );
			$c->ledger->put( 'post', (string) $post_id, ImportObject::POST, (int) $post_id, 'adopted', LedgerMode::ADOPTED, $prev, $c->run->id );
		}
	}

	protected function restore_posts( ImportContext $c, array $post_ids ): void {
		$keys = array_map( 'strval', RawReader::ids( $post_ids ) );
		foreach ( $c->ledger->get_many( 'post', $keys ) as $key => $entry ) {
			if ( $entry->run_id !== $c->run->id || null === $entry->prev ) {
				continue;
			}
			Adopter::restore_post( (int) $key, $entry->prev, (string) ( $entry->prev['new_type'] ?? '' ), (array) ( $entry->prev['taxonomies'] ?? array() ) );
			$c->ledger->forget_key( $c->run->id, 'post', (string) $key );
		}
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

	protected function sanitised( ImportContext $c, int $post, array $report ): void {
		$counts = array(
			'tags'       => (int) ( $report['kses_removed'] ?? 0 ),
			'attributes' => (int) ( $report['kses_attributes'] ?? 0 ),
			'iframes'    => (int) ( $report['iframe_dropped'] ?? 0 ),
		);
		if ( array_sum( $counts ) > 0 ) {
			$this->finding( $c, 'content_sanitised', ImportObject::POST, $post, $counts );
		}
	}

	protected function option( ImportContext $c, string $key ) {
		return LmsSource::options( $c->options )[ $key ] ?? null;
	}

	public static function checksum( $data ): string {
		return sha1( (string) wp_json_encode( $data ) );
	}

	protected static function in_time( float $deadline ): bool {
		return microtime( true ) < $deadline;
	}

	protected static function numeric_key( string $key ): int {
		return 1 === preg_match( '/(\d+)$/', $key, $m ) ? (int) $m[1] : 0;
	}

	protected static function after_id( string $after ): int {
		return max( 0, (int) $after );
	}
}
