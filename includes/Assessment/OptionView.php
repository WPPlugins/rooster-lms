<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

final class OptionView {

	public function __construct( public readonly string $uuid, public readonly string $label, public readonly int $image = 0, public readonly string $feedback = '' ) {}
}
