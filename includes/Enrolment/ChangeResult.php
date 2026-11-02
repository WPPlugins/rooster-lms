<?php

namespace RoosterLMS\Enrolment;

defined( 'ABSPATH' ) || exit;

final class ChangeResult {

	public function __construct(
		public readonly bool $applied,
		public readonly bool $needs_confirmation,
		public readonly string $confirm,
		public readonly int $learners,
		public readonly int $grants_added,
		public readonly int $grants_removed,
		public readonly int $run_id = 0
	) {}

	public static function none(): self {
		return new self( true, false, '', 0, 0, 0 );
	}

	public function plus( ChangeResult $other ): self {
		return new self(
			$this->applied && $other->applied,
			$this->needs_confirmation || $other->needs_confirmation,
			'' !== $other->confirm ? $other->confirm : $this->confirm,
			$this->learners + $other->learners,
			$this->grants_added + $other->grants_added,
			$this->grants_removed + $other->grants_removed,
			$other->run_id > 0 ? $other->run_id : $this->run_id
		);
	}

	public function to_array(): array {
		return array(
			'applied'            => $this->applied,
			'needs_confirmation' => $this->needs_confirmation,
			'confirm'            => $this->confirm,
			'learners'           => $this->learners,
			'grants_added'       => $this->grants_added,
			'grants_removed'     => $this->grants_removed,
			'run_id'             => $this->run_id,
		);
	}
}
