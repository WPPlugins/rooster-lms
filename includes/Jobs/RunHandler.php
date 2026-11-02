<?php

namespace RoosterLMS\Jobs;

defined( 'ABSPATH' ) || exit;

interface RunHandler {

	public function kind(): string;

	public function batch( Run $run, array $cursor, float $deadline ): ?array;

	public function finish( Run $run, RunStatus $status ): void;
}
