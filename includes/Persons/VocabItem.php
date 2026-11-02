<?php

namespace RoosterLMS\Persons;

defined( 'ABSPATH' ) || exit;

final class VocabItem {

	public function __construct(
		public readonly Vocabulary $vocabulary,
		public readonly int $id,
		public readonly string $slug,
		public readonly string $name,
		public readonly int $position,
		public readonly VocabState $state,
	) {}

	public static function from_row( Vocabulary $vocabulary, array $row ): self {
		return new self(
			$vocabulary,
			(int) $row['id'],
			(string) $row['slug'],
			(string) ( $row['name'] ?? '' ),
			(int) ( $row['position'] ?? 0 ),
			VocabState::tryFrom( (int) ( $row['state'] ?? 0 ) ) ?? VocabState::ACTIVE,
		);
	}

	public function to_array(): array {
		return array(
			'id'       => $this->id,
			'slug'     => $this->slug,
			'name'     => $this->name,
			'position' => $this->position,
			'state'    => $this->state->slug(),
		);
	}
}
