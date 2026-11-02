<?php

namespace RoosterLMS\Enrolment;

defined( 'ABSPATH' ) || exit;

final class ProgrammeDelta {

	public function __construct(
		public readonly array $added,
		public readonly array $removed,
		public readonly bool $hidden_changed
	) {}

	public function changed(): bool {
		return array() !== $this->added || array() !== $this->removed || $this->hidden_changed;
	}
}
