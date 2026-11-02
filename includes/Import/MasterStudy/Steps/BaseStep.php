<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\MasterStudy\GreekEntities;
use RoosterLMS\Import\MasterStudy\Site;
use RoosterLMS\Import\Step;

defined( 'ABSPATH' ) || exit;

abstract class BaseStep implements Step {

	public function __construct( protected readonly Site $site ) {}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		return null;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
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

	protected function entry( string $type, string $key ): ?LedgerEntry {
		return $this->site->ledger->get_many( $type, array( $key ) )[ $key ] ?? null;
	}

	protected function entries( string $type, array $keys ): array {
		return $this->site->ledger->get_many( $type, array_map( 'strval', $keys ) );
	}

	protected static function in_time( float $deadline ): bool {
		return microtime( true ) < $deadline;
	}

	protected function names( string $label, ?array $wpml ): array {
		$label   = trim( GreekEntities::decode( $label ) );
		$default = $this->site->default_lang();
		$names   = array();
		if ( null !== $wpml ) {
			$own           = Language::normalize( $wpml['lang'] );
			$names[ $own ] = $label;
			foreach ( $wpml['translations'] as $lang => $value ) {
				$lang  = Language::normalize( (string) $lang );
				$value = trim( GreekEntities::decode( (string) $value ) );
				if ( '' !== $lang && '' !== $value ) {
					$names[ $lang ] = $value;
				}
			}
		}
		$name = $names[ $default ] ?? $label;
		unset( $names[ $default ], $names[''] );
		ksort( $names );
		return array( '' !== $name ? $name : $label, $names );
	}

	protected function walk( ImportContext $c, ImportObject $type, array $cursor, float $deadline, callable $each, int $limit = 50 ): ?array {
		$after = (int) ( $cursor['after'] ?? 0 );
		do {
			$entries = $c->ledger->of_run( $c->run->id, $type, $after, $limit );
			if ( array() === $entries ) {
				return null;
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
