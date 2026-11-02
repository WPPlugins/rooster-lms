<?php

namespace RoosterLMS\Content;

defined( 'ABSPATH' ) || exit;

final class UnitLookup {

	public const WRONG_TYPE = 'wrong_type';

	public const NO_LANGUAGE = 'no_language';

	public const NOT_FOUND = 'not_found';

	public const TRASHED = 'trashed';

	public function __construct( public readonly int $unit_id, public readonly string $reason = '' ) {}

	public function found(): bool {
		return $this->unit_id > 0;
	}
}
