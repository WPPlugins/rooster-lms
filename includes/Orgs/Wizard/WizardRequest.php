<?php

namespace RoosterLMS\Orgs\Wizard;

defined( 'ABSPATH' ) || exit;

final class WizardRequest {

	public const PATH_INHERIT = 'inherit';

	public const PATH_CATEGORIES = 'categories';

	public const PATH_NAMES = 'names';

	public const PATHS = array( self::PATH_INHERIT, self::PATH_CATEGORIES, self::PATH_NAMES );

	public const MAX_ITEMS = 200;

	public const NAME_MAX = 190;

	public function __construct(
		public readonly string $template,
		public readonly string $path,
		public readonly array $org_ids = array(),
		public readonly array $category_ids = array(),
		public readonly array $names = array(),
		public readonly bool $members = true,
		public readonly bool $subtree = true,
		public readonly bool $logos = true,
		public readonly array $manager_ids = array(),
		public readonly string $kind = ''
	) {}

	public static function from_array( array $in ): self {
		$path = is_string( $in['path'] ?? null ) && in_array( $in['path'], self::PATHS, true ) ? $in['path'] : '';
		return new self(
			is_string( $in['template'] ?? null ) && 1 === preg_match( '/^[a-z0-9_-]{1,64}$/', $in['template'] ) ? $in['template'] : '',
			$path,
			self::ids( $in['org_ids'] ?? array() ),
			self::ids( $in['category_ids'] ?? array() ),
			self::names( $in['names'] ?? array() ),
			self::flag( $in['members'] ?? true ),
			self::flag( $in['subtree'] ?? true ),
			self::flag( $in['logos'] ?? true ),
			self::ids( $in['manager_ids'] ?? array() ),
			\RoosterLMS\Orgs\OrgKind::clean( $in['kind'] ?? '' )
		);
	}

	public function to_array(): array {
		return array(
			'template'     => $this->template,
			'path'         => $this->path,
			'org_ids'      => $this->org_ids,
			'category_ids' => $this->category_ids,
			'names'        => $this->names,
			'members'      => $this->members,
			'subtree'      => $this->subtree,
			'logos'        => $this->logos,
			'manager_ids'  => $this->manager_ids,
			'kind'         => $this->kind,
		);
	}

	public function items(): array {
		return match ( $this->path ) {
			self::PATH_INHERIT    => $this->org_ids,
			self::PATH_CATEGORIES => $this->category_ids,
			self::PATH_NAMES      => $this->names,
			default               => array(),
		};
	}

	private static function ids( $value ): array {
		if ( is_string( $value ) ) {
			$value = explode( ',', $value );
		}
		$out = array();
		foreach ( is_array( $value ) ? $value : array() as $id ) {
			$id = is_scalar( $id ) ? (int) $id : 0;
			if ( $id > 0 && ! in_array( $id, $out, true ) ) {
				$out[] = $id;
			}
		}
		return array_slice( $out, 0, self::MAX_ITEMS );
	}

	private static function names( $value ): array {
		if ( is_string( $value ) ) {
			$value = preg_split( '/\R/u', $value );
		}
		$out  = array();
		$seen = array();
		foreach ( is_array( $value ) ? $value : array() as $name ) {
			$name = is_string( $name ) ? trim( (string) preg_replace( '/\s+/u', ' ', sanitize_text_field( $name ) ) ) : '';
			if ( '' === $name ) {
				continue;
			}
			$name = mb_substr( $name, 0, self::NAME_MAX );
			$key  = mb_strtolower( $name );
			if ( ! isset( $seen[ $key ] ) ) {
				$seen[ $key ] = true;
				$out[]        = $name;
			}
		}
		return array_slice( $out, 0, self::MAX_ITEMS );
	}

	private static function flag( $value ): bool {
		if ( is_string( $value ) ) {
			return ! in_array( strtolower( trim( $value ) ), array( '', '0', 'off', 'false', 'no' ), true );
		}
		return (bool) $value;
	}
}
