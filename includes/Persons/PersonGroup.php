<?php

namespace RoosterLMS\Persons;

defined( 'ABSPATH' ) || exit;

final class PersonGroup {

	public function __construct(
		public readonly int $id,
		public readonly string $slug,
		public readonly int $type_id,
		public readonly int $owner_type,
		public readonly int $owner_id,
		public readonly ?int $page_id,
		public readonly string $name,
		public readonly string $html,
		public readonly int $position,
		public readonly GroupState $state,
		public readonly string $created_at,
		public readonly string $updated_at,
	) {}

	public static function from_row( array $row ): self {
		$page = (int) ( $row['page_id'] ?? 0 );
		return new self(
			(int) $row['id'],
			(string) $row['slug'],
			(int) ( $row['type_id'] ?? 0 ),
			(int) ( $row['owner_type'] ?? 0 ),
			(int) ( $row['owner_id'] ?? 0 ),
			$page > 0 ? $page : null,
			(string) ( $row['name'] ?? '' ),
			(string) ( $row['html'] ?? '' ),
			(int) ( $row['position'] ?? 0 ),
			GroupState::tryFrom( (int) ( $row['state'] ?? 0 ) ) ?? GroupState::ACTIVE,
			(string) ( $row['created_at'] ?? '' ),
			(string) ( $row['updated_at'] ?? '' ),
		);
	}

	public function owner(): ?PersonTarget {
		return PersonTarget::SITE_OWNER === $this->owner_type ? null : PersonTarget::tryFrom( $this->owner_type );
	}

	public function owner_slug(): string {
		return $this->owner()?->slug() ?? 'site';
	}

	public function to_array(): array {
		return array(
			'id'         => $this->id,
			'slug'       => $this->slug,
			'type_id'    => $this->type_id,
			'owner_type' => $this->owner_slug(),
			'owner_id'   => $this->owner_id,
			'page_id'    => $this->page_id,
			'name'       => $this->name,
			'html'       => $this->html,
			'position'   => $this->position,
			'state'      => $this->state->slug(),
			'updated_at' => $this->updated_at,
		);
	}
}
