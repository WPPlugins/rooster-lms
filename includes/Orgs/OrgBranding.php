<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class OrgBranding {

	public const FIELDS = array( 'display_name', 'sender_name', 'email_footer', 'logo_id' );

	public function __construct(
		public readonly int $org_id,
		public readonly string $name,
		public readonly ?int $logo_id,
		public readonly string $color,
		public readonly string $footer,
		public readonly string $sender_name,
		public readonly string $lang = ''
	) {}

	public static function of( Org $org, string $lang = '', int $user_id = 0 ): self {
		$texts   = self::texts( $org, $lang );
		$own     = static fn( string $field, string $fallback ): string => '' !== ( $texts[ $field ] ?? '' ) ? $texts[ $field ] : $fallback;
		$display = $own( 'display_name', $org->settings->display_name );
		$logo    = (int) $own( 'logo_id', '0' );
		if ( ApparentRoot::unit_in( $org->id ) > 0 && ApparentRoot::passes_through( $user_id, $org->id ) ) {
			$name  = ApparentRoot::name( '' === $lang || self::default_language() === Language::normalize( $lang ) ? '' : $lang );
			$brand = ApparentRoot::branding( $org );
			return new self( $org->id, $name, $brand['logo_id'], $brand['color'], '', $name, Language::normalize( $lang ) );
		}
		return new self(
			$org->id,
			'' !== $display ? $display : $own( 'name', $org->name ),
			$logo > 0 && wp_attachment_is_image( $logo ) ? $logo : $org->logo_id,
			$org->brand_color,
			$own( 'email_footer', $org->settings->email_footer ),
			$own( 'sender_name', $org->settings->sender_name ),
			Language::normalize( $lang )
		);
	}

	public static function texts( Org $org, string $lang ): array {
		$lang = Language::normalize( $lang );
		if ( '' === $lang || self::default_language() === $lang ) {
			return array();
		}
		$texts    = Services::strings()->get_fields( TextObject::ORG, $org->id, array( 'logo_id' ), $lang );
		$defaults = array( 'name' => $org->name ) + self::default_texts( $org );
		foreach ( Services::strings()->translate_fields( TextObject::ORG, $org->id, $defaults, $lang ) as $field => $text ) {
			if ( '' !== $text && $text !== $defaults[ $field ] ) {
				$texts[ $field ] = $text;
			}
		}
		return $texts;
	}

	public static function default_texts( Org $org ): array {
		return array(
			'display_name' => $org->settings->display_name,
			'sender_name'  => $org->settings->sender_name,
			'email_footer' => $org->settings->email_footer,
		);
	}

	public static function org_name( Org $org, string $lang ): string {
		$shown = ApparentRoot::org_label( $org->id, self::default_language() === Language::normalize( $lang ) ? '' : $lang );
		if ( null !== $shown ) {
			return $shown;
		}
		$name = self::texts( $org, $lang )['name'] ?? '';
		return '' !== $name ? $name : $org->name;
	}

	public static function signatures( Org $org, string $lang ): array {
		$out = array();
		foreach ( OrgSignatures::SLOTS as $slot ) {
			$one = self::signature( $org, $slot, $lang );
			if ( null !== $one ) {
				$out[] = $one;
			}
		}
		return $out;
	}

	public static function signature( Org $org, int $slot, string $lang ): ?array {
		$row = OrgSignatures::stored( $org->id )[ $slot ] ?? null;
		if ( null === $row || $row['image'] <= 0 || ! wp_attachment_is_image( $row['image'] ) ) {
			return null;
		}
		return array( 'image' => $row['image'] ) + self::signature_texts( $org, $slot, $lang );
	}

	public static function signature_texts( Org $org, int $slot, string $lang ): array {
		$stored = OrgSignatures::stored( $org->id );
		$row    = $stored[ $slot ] ?? array(
			'name' => '',
			'role' => '',
		);
		$lang   = Language::normalize( $lang );
		if ( '' === $lang || self::default_language() === $lang ) {
			return array(
				'name' => $row['name'],
				'role' => $row['role'],
			);
		}
		$defaults = array();
		foreach ( $stored as $each => $values ) {
			$defaults[ OrgSignatures::field( $each, 'name' ) ] = $values['name'];
			$defaults[ OrgSignatures::field( $each, 'role' ) ] = $values['role'];
		}
		$texts = Services::strings()->translate_fields( TextObject::ORG, $org->id, $defaults, $lang );
		return array(
			'name' => '' !== $row['name'] ? $texts[ OrgSignatures::field( $slot, 'name' ) ] : '',
			'role' => '' !== $row['role'] ? $texts[ OrgSignatures::field( $slot, 'role' ) ] : '',
		);
	}

	public static function default_language(): string {
		return Language::normalize( Providers::current()->default_language() );
	}
}
