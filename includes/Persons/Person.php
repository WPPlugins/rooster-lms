<?php

namespace RoosterLMS\Persons;

use RoosterLMS\I18n\Collate;

defined( 'ABSPATH' ) || exit;

final class Person {

	public function __construct(
		public readonly int $id,
		public readonly string $slug,
		public readonly ?int $user_id,
		public readonly ?int $org_id,
		public readonly string $given_name,
		public readonly string $family_name,
		public readonly string $honorific,
		public readonly string $headline,
		public readonly string $name_key,
		public readonly ?int $photo_id,
		public readonly array $links,
		public readonly ?string $email,
		public readonly int $flags,
		public readonly PersonState $state,
		public readonly ?string $consent_at,
		public readonly int $created_by,
		public readonly string $created_at,
		public readonly string $updated_at,
		public readonly int $photo_focus = 50,
	) {}

	public static function from_row( array $row ): self {
		return new self(
			(int) $row['id'],
			(string) $row['slug'],
			self::id_or_null( $row['user_id'] ?? null ),
			self::id_or_null( $row['org_id'] ?? null ),
			(string) ( $row['given_name'] ?? '' ),
			(string) ( $row['family_name'] ?? '' ),
			(string) ( $row['honorific'] ?? '' ),
			(string) ( $row['headline'] ?? '' ),
			(string) ( $row['name_key'] ?? '' ),
			self::id_or_null( $row['photo_id'] ?? null ),
			SocialKind::normalize( $row['links'] ?? '' ),
			is_string( $row['email'] ?? null ) && '' !== $row['email'] ? $row['email'] : null,
			(int) ( $row['flags'] ?? PersonFlags::DEFAULT ),
			PersonState::tryFrom( (int) ( $row['state'] ?? 0 ) ) ?? PersonState::DRAFT,
			is_string( $row['consent_at'] ?? null ) ? $row['consent_at'] : null,
			(int) ( $row['created_by'] ?? 0 ),
			(string) ( $row['created_at'] ?? '' ),
			(string) ( $row['updated_at'] ?? '' ),
			max( 0, min( 100, (int) ( $row['photo_focus'] ?? 50 ) ) ),
		);
	}

	private static function id_or_null( $value ): ?int {
		return is_numeric( $value ) && (int) $value > 0 ? (int) $value : null;
	}

	public function has_page(): bool {
		return ( $this->flags & PersonFlags::HAS_PAGE ) !== 0;
	}

	public function noindex(): bool {
		return ( $this->flags & PersonFlags::NOINDEX ) !== 0;
	}

	public function is_published(): bool {
		return PersonState::PUBLISHED === $this->state;
	}

	public static function full_name( string $given, string $family, string $honorific = '' ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', $honorific . ' ' . $given . ' ' . $family ) );
	}

	public static function compare_names( array $a, array $b, bool $written, string $lang, ?bool $use_intl = null ): int {
		if ( $written ) {
			return Collate::compare( self::full_name( (string) $a['given_name'], (string) $a['family_name'] ), self::full_name( (string) $b['given_name'], (string) $b['family_name'] ), $lang, $use_intl );
		}
		$family = Collate::compare( (string) $a['family_name'], (string) $b['family_name'], $lang, $use_intl );
		return 0 !== $family ? $family : Collate::compare( (string) $a['given_name'], (string) $b['given_name'], $lang, $use_intl );
	}

	public function to_array( bool $with_private = false ): array {
		$out = array(
			'id'          => $this->id,
			'slug'        => $this->slug,
			'state'       => $this->state->slug(),
			'given_name'  => $this->given_name,
			'family_name' => $this->family_name,
			'honorific'   => $this->honorific,
			'headline'    => $this->headline,
			'org_id'      => $this->org_id,
			'user_id'     => $this->user_id,
			'photo_id'    => $this->photo_id,
			'photo_focus' => $this->photo_focus,
			'links'       => $this->links,
			'has_page'    => $this->has_page(),
			'noindex'     => $this->noindex(),
			'updated_at'  => $this->updated_at,
		);
		if ( $with_private ) {
			$out['email']      = $this->email;
			$out['consent_at'] = $this->consent_at;
		}
		return $out;
	}
}
