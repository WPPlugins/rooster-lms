<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

final class AssessmentWindow {

	public const MAX_DAYS = 3650;

	public function __construct(
		public readonly WindowKind $kind = WindowKind::NONE,
		public readonly ?string $opens_at = null,
		public readonly ?string $closes_at = null,
		public readonly ?WindowAnchor $anchor = null,
		public readonly ?int $open_days = null,
		public readonly ?int $close_days = null
	) {}

	public function resolve( ?string $anchor_at ): array {
		if ( WindowKind::DATES === $this->kind ) {
			return array(
				'opens'  => $this->opens_at,
				'closes' => $this->closes_at,
			);
		}
		if ( WindowKind::RELATIVE !== $this->kind || null === $anchor_at || '' === $anchor_at ) {
			return array(
				'opens'  => null,
				'closes' => null,
			);
		}
		$base = strtotime( $anchor_at . ' UTC' );
		if ( false === $base ) {
			return array(
				'opens'  => null,
				'closes' => null,
			);
		}
		return array(
			'opens'  => gmdate( 'Y-m-d H:i:s', $base + (int) $this->open_days * DAY_IN_SECONDS ),
			'closes' => null === $this->close_days ? null : gmdate( 'Y-m-d H:i:s', $base + $this->close_days * DAY_IN_SECONDS ),
		);
	}

	public function is_valid(): bool {
		return '' === $this->problem();
	}

	public function problem(): string {
		if ( WindowKind::DATES === $this->kind ) {
			if ( null === $this->opens_at && null === $this->closes_at ) {
				return 'bad_value';
			}
			if ( null !== $this->opens_at && null !== $this->closes_at && $this->closes_at <= $this->opens_at ) {
				return 'window_order';
			}
			return '';
		}
		if ( WindowKind::RELATIVE === $this->kind ) {
			if ( null === $this->anchor || null === $this->close_days || $this->close_days < 1 || $this->close_days > self::MAX_DAYS ) {
				return 'bad_value';
			}
			$open = (int) $this->open_days;
			if ( $open < 0 || $open > self::MAX_DAYS ) {
				return 'bad_value';
			}
			return $open >= $this->close_days ? 'window_order' : '';
		}
		return '';
	}

	public static function from_array( array $a ): self {
		$kind = self::enum_of( $a['kind'] ?? null, WindowKind::class );
		if ( ! $kind instanceof WindowKind || WindowKind::NONE === $kind ) {
			return new self();
		}
		if ( WindowKind::DATES === $kind ) {
			return new self( $kind, self::utc( $a['opens_at'] ?? null ), self::utc( $a['closes_at'] ?? null ) );
		}
		$anchor = self::enum_of( $a['anchor'] ?? null, WindowAnchor::class );
		return new self(
			$kind,
			null,
			null,
			$anchor instanceof WindowAnchor ? $anchor : null,
			isset( $a['open_days'] ) && is_numeric( $a['open_days'] ) ? (int) $a['open_days'] : 0,
			isset( $a['close_days'] ) && is_numeric( $a['close_days'] ) ? (int) $a['close_days'] : null
		);
	}

	public function to_array(): array {
		return array(
			'kind'       => $this->kind->slug(),
			'opens_at'   => $this->opens_at,
			'closes_at'  => $this->closes_at,
			'anchor'     => $this->anchor?->slug(),
			'open_days'  => WindowKind::RELATIVE === $this->kind ? (int) $this->open_days : null,
			'close_days' => WindowKind::RELATIVE === $this->kind ? $this->close_days : null,
		);
	}

	public function equals( AssessmentWindow $other ): bool {
		return $this->to_array() === $other->to_array();
	}

	private static function enum_of( $value, string $enum_class ) {
		if ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) {
			return $enum_class::tryFrom( (int) $value );
		}
		return is_string( $value ) ? $enum_class::from_slug( strtolower( trim( $value ) ) ) : null;
	}

	private static function utc( $value ): ?string {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return null;
		}
		$time = strtotime( str_contains( $value, 'T' ) || str_contains( $value, '+' ) || str_ends_with( $value, 'Z' ) ? $value : $value . ' UTC' );
		return false === $time ? null : gmdate( 'Y-m-d H:i:s', $time );
	}
}
