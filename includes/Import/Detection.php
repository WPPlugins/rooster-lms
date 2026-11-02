<?php

namespace RoosterLMS\Import;

defined( 'ABSPATH' ) || exit;

final class Detection {

	public function __construct( public readonly bool $found, public readonly array $components, public readonly array $signals ) {}
}
