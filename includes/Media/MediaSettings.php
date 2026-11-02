<?php

namespace RoosterLMS\Media;

defined( 'ABSPATH' ) || exit;

final class MediaSettings {

	public const OPTION = 'rooster_lms_media_settings';

	public const HEARTBEAT_SEC = 15;

	public const AFTER_COMPLETE = array( 'category', 'next', 'stay' );

	private static ?array $memo = null;

	public static function defaults(): array {
		return array(
			'sources'        => MediaSource::slugs(),
			'strict'         => true,
			'block_manual'   => true,
			'after_complete' => self::AFTER_COMPLETE[0],
		);
	}

	public static function all(): array {
		if ( null === self::$memo ) {
			$stored     = get_option( self::OPTION, array() );
			self::$memo = self::sanitize( is_array( $stored ) ? $stored : array() );
		}
		return self::$memo;
	}

	public static function allows( MediaSource $source ): bool {
		return in_array( $source->slug(), self::all()['sources'], true );
	}

	public static function strict(): bool {
		return self::all()['strict'];
	}

	public static function block_manual(): bool {
		return self::all()['block_manual'];
	}

	public static function after_complete(): string {
		return self::all()['after_complete'];
	}

	public static function required_in_use(): bool {
		return true === \RoosterLMS\Core\Settings::get( 'media_required_in_use' );
	}

	public static function update( array $values ): void {
		$new = self::sanitize( array_merge( self::all(), $values ) );
		update_option( self::OPTION, $new, true );
		self::$memo = null;
	}

	public static function forget(): void {
		self::$memo = null;
	}

	public static function sanitize( array $values ): array {
		$out     = self::defaults();
		$sources = $values['sources'] ?? null;
		if ( is_array( $sources ) ) {
			$out['sources'] = array_values( array_intersect( MediaSource::slugs(), array_map( 'strval', array_filter( $sources, 'is_scalar' ) ) ) );
		}
		foreach ( array( 'strict', 'block_manual' ) as $key ) {
			if ( array_key_exists( $key, $values ) ) {
				$bool = filter_var( $values[ $key ], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
				if ( null !== $bool ) {
					$out[ $key ] = $bool;
				}
			}
		}
		$after = $values['after_complete'] ?? null;
		if ( is_string( $after ) && in_array( $after, self::AFTER_COMPLETE, true ) ) {
			$out['after_complete'] = $after;
		}
		return $out;
	}
}
