<?php

namespace RoosterLMS\Import\Lms;

use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\Step;
use RoosterLMS\Import\StepCount;

defined( 'ABSPATH' ) || exit;

final class SnapshotStep implements Step {

	public function __construct( private readonly LmsSource $source ) {}

	public function key(): string {
		return 'snapshot';
	}

	public function count( ImportContext $c ): StepCount {
		unset( $c );
		return new StepCount( 1 );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		unset( $after, $limit, $deadline );
		if ( ! $c->dry_run && $c->run->id > 0 && null === Snapshot::stored( $this->source ) ) {
			Snapshot::store( $this->source, $c->run->id, Snapshot::take( $this->source ) );
		}
		return null;
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		return null;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		Snapshot::forget( $this->source, $c->run->id );
		return null;
	}
}
