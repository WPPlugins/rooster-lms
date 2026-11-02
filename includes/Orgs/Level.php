<?php

namespace RoosterLMS\Orgs;

defined( 'ABSPATH' ) || exit;

final class Level {

	public const ALLOWS_MEMBERS = 1;

	public const ALLOWS_CATALOGUE = 2;

	public const ALLOWS_MANAGERS = 4;

	public const ALLOWS_WALLET = 8;

	public const ALL = 15;

	public const MAX_LABEL = 60;

	public const DEFAULT_WORDS = array(
		0 => array( 'Organisation', 'Organisations' ),
		1 => array( 'Location', 'Locations' ),
	);

	public const DEFAULT_FLAGS = array(
		0 => self::ALL,
		1 => self::ALLOWS_MEMBERS | self::ALLOWS_MANAGERS | self::ALLOWS_WALLET,
	);

	public function __construct(
		public readonly int $depth,
		public readonly string $label_singular,
		public readonly string $label_plural,
		public readonly string $icon = '',
		public readonly int $flags = self::ALL,
		public readonly bool $default_labels = false
	) {}

	public function allows( int $flag ): bool {
		return $flag > 0 && ( $this->flags & $flag ) === $flag;
	}

	public function to_array(): array {
		$out = array(
			'depth'    => $this->depth,
			'singular' => $this->label_singular,
			'plural'   => $this->label_plural,
			'icon'     => $this->icon,
			'flags'    => $this->flags,
		);
		if ( $this->default_labels ) {
			$out['default_labels'] = true;
		}
		return $out;
	}

	public function with_default_labels(): self {
		$words = self::DEFAULT_WORDS[ $this->depth ] ?? null;
		return null === $words || $this->default_labels ? $this : new self( $this->depth, $words[0], $words[1], $this->icon, $this->flags, true );
	}

	public static function defaults(): array {
		$out = array();
		foreach ( self::DEFAULT_WORDS as $depth => $words ) {
			$out[] = new self( $depth, $words[0], $words[1], '', self::DEFAULT_FLAGS[ $depth ], true );
		}
		return $out;
	}

	public static function are_defaults( array $levels ): bool {
		return array_map( static fn( Level $l ): array => $l->to_array(), array_values( $levels ) ) === array_map( static fn( Level $l ): array => $l->to_array(), self::defaults() );
	}

	public static function parse_list( $raw ): ?array {
		if ( ! is_array( $raw ) || array() === $raw || count( $raw ) > OrgUnitService::MAX_DEPTH + 1 ) {
			return null;
		}
		$by_depth = array();
		foreach ( $raw as $item ) {
			$level = $item instanceof self ? $item->to_array() : $item;
			if ( ! is_array( $level ) || ! isset( $level['depth'] ) || ! is_numeric( $level['depth'] ) ) {
				return null;
			}
			$depth    = (int) $level['depth'];
			$plugin   = isset( self::DEFAULT_WORDS[ $depth ] ) && true === filter_var( $level['default_labels'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
			$words    = $plugin ? self::DEFAULT_WORDS[ $depth ] : null;
			$singular = null !== $words ? $words[0] : self::clean_label( $level['singular'] ?? ( $level['label_singular'] ?? '' ) );
			$plural   = null !== $words ? $words[1] : self::clean_label( $level['plural'] ?? ( $level['label_plural'] ?? '' ) );
			if ( $depth < 0 || isset( $by_depth[ $depth ] ) || null === $singular || null === $plural ) {
				return null;
			}
			$flags              = isset( $level['flags'] ) && is_numeric( $level['flags'] ) ? ( (int) $level['flags'] ) & self::ALL : self::ALL;
			$icon               = is_string( $level['icon'] ?? null ) ? substr( (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( $level['icon'] ) ), 0, 64 ) : '';
			$by_depth[ $depth ] = new self( $depth, $singular, $plural, $icon, 0 === $depth ? self::ALL : $flags, $plugin );
		}
		ksort( $by_depth );
		if ( array_keys( $by_depth ) !== range( 0, count( $by_depth ) - 1 ) ) {
			return null;
		}
		return array_values( $by_depth );
	}

	public static function clean_label( $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$clean = trim( sanitize_text_field( $value ) );
		return '' === $clean || mb_strlen( $clean ) > self::MAX_LABEL ? null : $clean;
	}
}
