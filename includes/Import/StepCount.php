<?php

namespace RoosterLMS\Import;

defined( 'ABSPATH' ) || exit;

final class StepCount {

	public function __construct( public readonly int $total, public readonly array $breakdown = array(), public readonly array $details = array() ) {}
}
