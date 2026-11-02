<?php

namespace RoosterLMS\Orgs;

defined( 'ABSPATH' ) || exit;

final class RuleDiff {

	public readonly array $add;

	public readonly array $remove;

	public function __construct( array $add, array $remove ) {
		$adds    = self::unique( $add );
		$removes = self::unique( $remove );
		$both    = array_intersect_key( $adds, $removes );
		foreach ( array_keys( $both ) as $key ) {
			unset( $adds[ $key ], $removes[ $key ] );
		}
		ksort( $adds );
		ksort( $removes );
		$this->add    = array_values( $adds );
		$this->remove = array_values( $removes );
	}

	public function is_empty(): bool {
		return array() === $this->add && array() === $this->remove;
	}

	public function job_role_ids(): array {
		$ids = array();
		foreach ( array_merge( $this->add, $this->remove ) as $rule ) {
			$ids[ $rule->job_role_id ] = true;
		}
		$ids = array_keys( $ids );
		sort( $ids );
		return $ids;
	}

	private static function unique( array $rules ): array {
		$out = array();
		foreach ( $rules as $rule ) {
			if ( $rule instanceof AccessRule ) {
				$out[ $rule->key() ] = $rule;
			}
		}
		return $out;
	}
}
