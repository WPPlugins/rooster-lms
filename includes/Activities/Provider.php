<?php

namespace RoosterLMS\Activities;

use RoosterLMS\Content\Unit;
use RoosterLMS\Content\UnitType;

defined( 'ABSPATH' ) || exit;

interface Provider {

	public function unit_type(): UnitType;

	public function kind(): string;

	public function settings_schema(): array;

	public function settings( int $unit_id ): array;

	public function render( Unit $unit, int $user_id, string $lang ): string;

	public function picker( int $user_id ): array;
}
