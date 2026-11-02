<?php

namespace RoosterLMS\Import;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Jobs\Run;

defined( 'ABSPATH' ) || exit;

final class ImportContext {

	public function __construct(
		public readonly Run $run,
		public readonly Actor $actor,
		public readonly array $options,
		public readonly Ledger $ledger,
		public readonly Findings $findings,
		public readonly bool $dry_run
	) {}
}
