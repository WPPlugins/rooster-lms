<?php

namespace RoosterLMS\Import;

defined( 'ABSPATH' ) || exit;

interface Step {

	public function key(): string;

	public function count( ImportContext $c ): StepCount;

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string;

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array;

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array;
}
