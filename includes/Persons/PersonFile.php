<?php

namespace RoosterLMS\Persons;

defined( 'ABSPATH' ) || exit;

final class PersonFile {

	public function __construct(
		public readonly int $id,
		public readonly int $person_id,
		public readonly ?int $attachment_id,
		public readonly string $url,
		public readonly string $title,
		public readonly int $position,
	) {}

	public static function from_row( array $row ): self {
		$attachment = (int) ( $row['attachment_id'] ?? 0 );
		return new self(
			(int) $row['id'],
			(int) $row['person_id'],
			$attachment > 0 ? $attachment : null,
			(string) ( $row['url'] ?? '' ),
			(string) ( $row['title'] ?? '' ),
			(int) ( $row['position'] ?? 0 ),
		);
	}

	public function to_array(): array {
		return array(
			'id'            => $this->id,
			'attachment_id' => $this->attachment_id,
			'url'           => $this->url,
			'title'         => $this->title,
			'position'      => $this->position,
		);
	}
}
