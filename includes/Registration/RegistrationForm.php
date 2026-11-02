<?php

namespace RoosterLMS\Registration;

defined( 'ABSPATH' ) || exit;

final class RegistrationForm {

	public const CONFIRM_EMAIL = 1;

	public const CONFIRM_NONE = 2;

	public const ACTIVE = 1;

	public const ARCHIVED = 2;

	public function __construct(
		public readonly int $id,
		public readonly string $name,
		public readonly array $fields,
		public readonly int $confirm,
		public readonly array $consents,
		public readonly string $redirect,
		public readonly bool $is_default,
		public readonly int $state
	) {}

	public static function from_row( array $r ): self {
		$fields   = json_decode( (string) ( $r['fields'] ?? '' ), true );
		$consents = json_decode( (string) ( $r['consents'] ?? '' ), true );
		return new self(
			(int) $r['id'],
			(string) $r['name'],
			FormService::normalize_fields( is_array( $fields ) ? $fields : array() ),
			self::CONFIRM_NONE === (int) $r['confirm'] ? self::CONFIRM_NONE : self::CONFIRM_EMAIL,
			FormService::normalize_consents( is_array( $consents ) ? $consents : array() ),
			(string) $r['redirect'],
			1 === (int) $r['is_default'],
			(int) $r['state']
		);
	}

	public function field( string $key ): ?array {
		foreach ( $this->fields as $field ) {
			if ( $field['key'] === $key && $field['shown'] ) {
				return $field;
			}
		}
		return null;
	}
}
