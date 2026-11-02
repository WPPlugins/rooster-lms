<?php

namespace RoosterLMS\Orgs;

defined( 'ABSPATH' ) || exit;

final class Org {

	public function __construct(
		public readonly int $id,
		public readonly int $parent_id,
		public readonly string $slug,
		public readonly string $name,
		public readonly OrgStatus $status,
		public readonly string $created_at,
		public readonly string $updated_at,
		public readonly ?string $archived_at,
		public readonly ?int $seat_limit = null,
		public readonly string $timezone = '',
		public readonly string $lang = '',
		public readonly ?int $access_tpl_id = null,
		public readonly ?int $logo_id = null,
		public readonly string $brand_color = '',
		public readonly OrgSettings $settings = new OrgSettings(),
		public readonly string $external_id = ''
	) {}

	public static function from_row( array $row ): self {
		return new self(
			(int) $row['id'],
			(int) $row['parent_id'],
			(string) $row['slug'],
			(string) $row['name'],
			OrgStatus::tryFrom( (int) $row['status'] ) ?? OrgStatus::SUSPENDED,
			(string) $row['created_at'],
			(string) $row['updated_at'],
			null === $row['archived_at'] ? null : (string) $row['archived_at'],
			isset( $row['seat_limit'] ) ? (int) $row['seat_limit'] : null,
			(string) ( $row['timezone'] ?? '' ),
			(string) ( $row['lang'] ?? '' ),
			isset( $row['access_tpl_id'] ) && (int) $row['access_tpl_id'] > 0 ? (int) $row['access_tpl_id'] : null,
			isset( $row['logo_id'] ) && (int) $row['logo_id'] > 0 ? (int) $row['logo_id'] : null,
			(string) ( $row['brand_color'] ?? '' ),
			OrgSettings::from_json( isset( $row['settings'] ) ? (string) $row['settings'] : null ),
			(string) ( $row['external_id'] ?? '' )
		);
	}

	public function is_active(): bool {
		return OrgStatus::ACTIVE === $this->status;
	}
}
