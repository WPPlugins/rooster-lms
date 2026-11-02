<?php

namespace RoosterLMS\Orgs;

defined( 'ABSPATH' ) || exit;

final class UnitType {

	public const MAX_ID = 65535;

	public const MAX_TYPES = 40;

	public function __construct(
		public readonly int $id,
		public readonly string $key,
		public readonly string $singular,
		public readonly string $plural,
		public readonly string $icon = '',
		public readonly int $flags = Level::ALL,
		public readonly array $children = array(),
		public readonly bool $top = false,
		public readonly bool $default_labels = false,
		public readonly string $manager_singular = '',
		public readonly string $manager_plural = ''
	) {}

	public function allows( int $flag ): bool {
		return ( $this->flags & $flag ) === $flag;
	}

	public function may_contain( int $type_id ): bool {
		return in_array( $type_id, $this->children, true );
	}

	public static function from_level( Level $level, int $max_depth ): self {
		return new self(
			$level->depth,
			'level_' . $level->depth,
			$level->label_singular,
			$level->label_plural,
			$level->icon,
			$level->flags,
			$level->depth < $max_depth ? array( $level->depth + 1 ) : array(),
			1 === $level->depth,
			$level->default_labels
		);
	}

	public static function from_array( $raw ): ?self {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$id = (int) ( $raw['id'] ?? 0 );
		if ( $id < 1 || $id > self::MAX_ID ) {
			return null;
		}
		$children = array();
		foreach ( (array) ( $raw['children'] ?? array() ) as $child ) {
			if ( is_numeric( $child ) && (int) $child >= 1 && (int) $child <= self::MAX_ID ) {
				$children[] = (int) $child;
			}
		}
		return new self(
			$id,
			is_string( $raw['key'] ?? null ) ? (string) $raw['key'] : 'type_' . $id,
			is_string( $raw['singular'] ?? null ) ? (string) $raw['singular'] : '',
			is_string( $raw['plural'] ?? null ) ? (string) $raw['plural'] : '',
			is_string( $raw['icon'] ?? null ) ? (string) $raw['icon'] : '',
			max( 0, min( Level::ALL, (int) ( $raw['flags'] ?? Level::ALL ) ) ),
			array_values( array_unique( $children ) ),
			! empty( $raw['top'] ),
			false,
			is_string( $raw['manager_singular'] ?? null ) ? (string) $raw['manager_singular'] : '',
			is_string( $raw['manager_plural'] ?? null ) ? (string) $raw['manager_plural'] : ''
		);
	}

	public function to_array(): array {
		$out = array(
			'id'       => $this->id,
			'key'      => $this->key,
			'singular' => $this->singular,
			'plural'   => $this->plural,
			'icon'     => $this->icon,
			'flags'    => $this->flags,
			'children' => array_values( $this->children ),
			'top'      => $this->top,
		);
		if ( '' !== $this->manager_singular ) {
			$out['manager_singular'] = $this->manager_singular;
			$out['manager_plural']   = '' !== $this->manager_plural ? $this->manager_plural : $this->manager_singular;
		}
		return $out;
	}

	public function has_manager_title(): bool {
		return '' !== $this->manager_singular;
	}
}
