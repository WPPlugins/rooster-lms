<?php

namespace RoosterLMS\Import\Lms;

use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\Step;
use RoosterLMS\Import\StepCount;

defined( 'ABSPATH' ) || exit;

final class StubStep implements Step {

	public function __construct( private readonly string $key ) {}

	public function key(): string {
		return $this->key;
	}

	public function count( ImportContext $c ): StepCount {
		unset( $c );
		return new StepCount( 0 );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		return null;
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		return null;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return null;
	}

	public static function for_keys( array $keys ): array {
		return array_map( static fn( string $k ): self => new self( $k ), array_values( array_intersect( LmsSource::SKELETON, $keys ) ) );
	}
}
