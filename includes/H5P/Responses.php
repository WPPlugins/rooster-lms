<?php

namespace RoosterLMS\H5P;

defined( 'ABSPATH' ) || exit;

final class Responses {

	public const SEPARATOR = '[,]';
	public const PAIR      = '[.]';

	public static function split( string $response ): array {
		return '' === $response ? array() : explode( self::SEPARATOR, $response );
	}

	public static function choice( string $response ): array {
		$out = array();
		foreach ( self::split( $response ) as $id ) {
			$id = trim( $id );
			if ( '' !== $id && ! in_array( $id, $out, true ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	public static function sequencing( string $response ): array {
		return self::choice( $response );
	}

	public static function fill_in( string $response ): array {
		return self::split( $response );
	}

	public static function true_false( string $response ): ?bool {
		$value = strtolower( trim( $response ) );
		if ( 'true' === $value ) {
			return true;
		}
		return 'false' === $value ? false : null;
	}

	public static function matching( string $response ): array {
		$out = array();
		foreach ( self::split( $response ) as $pair ) {
			$parts = explode( self::PAIR, $pair );
			if ( 2 !== count( $parts ) ) {
				continue;
			}
			$source = trim( $parts[0] );
			$target = trim( $parts[1] );
			if ( '' !== $source && '' !== $target ) {
				$out[ $source ] = $target;
			}
		}
		return $out;
	}

	public static function to_native( string $kind, string $response, array $map ): array {
		$options = self::list( $map['options'] ?? array() );
		switch ( $kind ) {
			case 'choice':
				$uuids = array();
				foreach ( self::choice( $response ) as $id ) {
					$uuid = self::by_id( $options, $id );
					if ( null !== $uuid && ! in_array( $uuid, $uuids, true ) ) {
						$uuids[] = $uuid;
					}
				}
				if ( array() === $uuids ) {
					return array();
				}
				return ! empty( $map['multi'] ) ? array( 'o' => $uuids ) : array( 'o' => $uuids[0] );
			case 'true-false':
				$answer = self::true_false( $response );
				$uuid   = null === $answer ? null : ( $options[ $answer ? 0 : 1 ] ?? null );
				return null === $uuid ? array() : array( 'o' => $uuid );
			case 'fill-in':
				$gaps = self::list( $map['gaps'] ?? array() );
				$out  = array();
				foreach ( self::fill_in( $response ) as $i => $text ) {
					if ( isset( $gaps[ $i ] ) && '' !== trim( $text ) ) {
						$out[ $gaps[ $i ] ] = $text;
					}
				}
				return array() === $out ? array() : array( 'g' => $out );
			case 'sequencing':
				$uuids = array();
				foreach ( self::sequencing( $response ) as $id ) {
					$uuid = self::by_id( $options, $id );
					if ( null !== $uuid && ! in_array( $uuid, $uuids, true ) ) {
						$uuids[] = $uuid;
					}
				}
				return array() === $uuids ? array() : array( 'o' => $uuids );
			case 'matching':
				$targets = self::list( $map['targets'] ?? array() );
				$out     = array();
				foreach ( self::matching( $response ) as $source => $target ) {
					if ( ! empty( $map['swap'] ) ) {
						list( $source, $target ) = array( $target, $source );
					}
					$left  = self::by_id( $options, (string) $source );
					$right = self::by_id( $targets, (string) $target );
					if ( null !== $left && null !== $right ) {
						$out[ $left ] = $right;
					}
				}
				return array() === $out ? array() : array( 'm' => $out );
		}
		return array();
	}

	private static function by_id( array $uuids, string $id ): ?string {
		if ( 1 !== preg_match( '/^\d{1,4}$/', $id ) ) {
			return null;
		}
		return $uuids[ (int) $id ] ?? null;
	}

	private static function list( $values ): array {
		$out = array();
		foreach ( is_array( $values ) ? $values : array() as $value ) {
			$out[] = is_scalar( $value ) ? (string) $value : '';
		}
		return $out;
	}
}
