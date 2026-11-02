<?php

namespace RoosterLMS\Activities;

use RoosterLMS\Content\Unit;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class Completion {

	public static function content_controlled( Unit $unit ): bool {
		if ( UnitType::H5P === $unit->type ) {
			return CompletionRule::MANUAL !== Results::completion_rule( Services::unit_repo()->settings( $unit->id ) );
		}
		return $unit->type->completes_itself();
	}
}
