<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

final class PolicyChange {

	public function __construct( public readonly bool $changed, public readonly int $sealed_repinned, public readonly array $warnings ) {}

	public function to_array(): array {
		return array(
			'changed'         => $this->changed,
			'sealed_repinned' => $this->sealed_repinned,
			'warnings'        => array_values( $this->warnings ),
		);
	}
}
