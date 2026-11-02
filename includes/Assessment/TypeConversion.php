<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

final class TypeConversion {

	public static function rule( QuestionKey $from, QuestionDisplay $fd, QuestionKey $to, QuestionDisplay $td ): array {
		$a = $from->type;
		$b = $to->type;
		if ( QuestionType::RATING === $a || QuestionType::RATING === $b ) {
			return self::kind( 'never', 'type_changed' );
		}
		if ( QuestionType::ESSAY === $a || QuestionType::ESSAY === $b ) {
			return self::kind( 'never', 'essay' );
		}
		if ( QuestionType::H5P === $a || QuestionType::H5P === $b ) {
			return self::kind( 'never', 'h5p' );
		}
		if ( $a !== $b && ( self::own_shape( $a ) || self::own_shape( $b ) ) ) {
			return self::kind( 'never', 'type_changed' );
		}
		if ( QuestionType::MARK === $a && $a === $b && self::words( $fd ) !== self::words( $td ) ) {
			return self::kind( 'never', 'options_differ' );
		}
		if ( ! $to->is_gradable() ) {
			return self::kind( 'never', 'no_key' );
		}
		if ( $a === $b ) {
			return self::covers( $fd, $td ) ? self::kind( 'same', '' ) : self::kind( 'per_response', 'option_removed' );
		}
		if ( QuestionType::SINGLE === $a && QuestionType::MULTIPLE === $b ) {
			return self::subset( $fd->uuids( 0 ), $td->uuids( 0 ) ) ? self::kind( 'always', '' ) : self::kind( 'per_response', 'option_removed' );
		}
		if ( QuestionType::MULTIPLE === $a && QuestionType::SINGLE === $b ) {
			return self::kind( 'per_response', 'several_options' );
		}
		if ( self::is_pair( $a, $b, QuestionType::TRUE_FALSE, QuestionType::SINGLE ) ) {
			return self::same_set( $fd->uuids( 0 ), $td->uuids( 0 ) ) ? self::kind( 'always', '' ) : self::kind( 'never', 'options_differ' );
		}
		if ( QuestionType::SHORT === $a && QuestionType::GAPS === $b ) {
			return 1 === count( $td->gaps ) ? self::kind( 'always', '' ) : self::kind( 'never', 'gap_count' );
		}
		if ( QuestionType::GAPS === $a && QuestionType::SHORT === $b ) {
			return 1 === count( $fd->gaps ) ? self::kind( 'always', '' ) : self::kind( 'never', 'gap_count' );
		}
		return self::kind( 'never', 'type_changed' );
	}

	public static function map( QuestionKey $from, QuestionDisplay $fd, QuestionKey $to, QuestionDisplay $td, array $response ): ?array {
		return self::decide( $from, $fd, $to, $td, $response )[0];
	}

	public static function reason( QuestionKey $from, QuestionDisplay $fd, QuestionKey $to, QuestionDisplay $td, array $response ): string {
		return self::decide( $from, $fd, $to, $td, $response )[1];
	}

	public static function reasons(): array {
		return array( 'essay', 'type_changed', 'options_differ', 'gap_count', 'several_options', 'option_removed', 'no_key', 'pending' );
	}

	private static function decide( QuestionKey $from, QuestionDisplay $fd, QuestionKey $to, QuestionDisplay $td, array $response ): array {
		$rule = self::rule( $from, $fd, $to, $td );
		if ( 'never' === $rule['kind'] ) {
			return array( null, $rule['reason'] );
		}
		if ( ! empty( $response['imported'] ) ) {
			return array( null, 'type_changed' );
		}
		$answered = array_intersect_key( $response, array_flip( array( 'o', 'm', 'g', 't' ) ) );

		$answered += array_intersect_key( $response, array_flip( array( 'p', 'k', 'z', 'w' ) ) );
		if ( array() === $answered ) {
			return array( array(), '' );
		}
		$a     = $from->type;
		$b     = $to->type;
		$left  = array_flip( $td->uuids( 0 ) );
		$right = array_flip( $td->uuids( 1 ) );
		$gaps  = array_flip( $td->gaps );
		if ( $a === $b ) {
			switch ( $a ) {
				case QuestionType::SINGLE:
				case QuestionType::TRUE_FALSE:
					return isset( $left[ (string) ( $response['o'] ?? '' ) ] ) ? array( $response, '' ) : array( null, 'option_removed' );
				case QuestionType::MULTIPLE:
				case QuestionType::ORDER:
					foreach ( (array) ( $response['o'] ?? array() ) as $uuid ) {
						if ( ! isset( $left[ (string) $uuid ] ) ) {
							return array( null, 'option_removed' );
						}
					}
					return array( $response, '' );
				case QuestionType::MATCH:
					foreach ( (array) ( $response['m'] ?? array() ) as $l => $r ) {
						if ( ! isset( $left[ (string) $l ] ) || ! isset( $right[ (string) $r ] ) ) {
							return array( null, 'option_removed' );
						}
					}
					return array( $response, '' );
				case QuestionType::GAPS:
					foreach ( array_keys( (array) ( $response['g'] ?? array() ) ) as $gap ) {
						if ( ! isset( $gaps[ (string) $gap ] ) ) {
							return array( null, 'option_removed' );
						}
					}
					return array( $response, '' );
				case QuestionType::HOTSPOT:
					foreach ( (array) ( $response['k'] ?? array() ) as $uuid ) {
						if ( ! isset( $left[ (string) $uuid ] ) ) {
							return array( null, 'option_removed' );
						}
					}
					return array( $response, '' );
				case QuestionType::LABEL:
					foreach ( (array) ( $response['z'] ?? array() ) as $l => $r ) {
						if ( ! isset( $left[ (string) $l ] ) || ! isset( $right[ (string) $r ] ) ) {
							return array( null, 'option_removed' );
						}
					}
					return array( $response, '' );
				default:
					return array( $response, '' );
			}
		}
		if ( QuestionType::SINGLE === $a && QuestionType::MULTIPLE === $b ) {
			$u = (string) ( $response['o'] ?? '' );
			return isset( $left[ $u ] ) ? array( array( 'o' => array( $u ) ), '' ) : array( null, 'option_removed' );
		}
		if ( QuestionType::MULTIPLE === $a && QuestionType::SINGLE === $b ) {
			$chosen = array_values( array_map( 'strval', (array) ( $response['o'] ?? array() ) ) );
			if ( count( $chosen ) > 1 ) {
				return array( null, 'several_options' );
			}
			if ( array() === $chosen ) {
				return array( array(), '' );
			}
			return isset( $left[ $chosen[0] ] ) ? array( array( 'o' => $chosen[0] ), '' ) : array( null, 'option_removed' );
		}
		if ( self::is_pair( $a, $b, QuestionType::TRUE_FALSE, QuestionType::SINGLE ) ) {
			return isset( $left[ (string) ( $response['o'] ?? '' ) ] ) ? array( array( 'o' => (string) $response['o'] ), '' ) : array( null, 'option_removed' );
		}
		if ( QuestionType::SHORT === $a && QuestionType::GAPS === $b ) {
			$text = is_string( $response['t'] ?? null ) ? $response['t'] : '';
			return array( '' === $text ? array() : array( 'g' => array( (string) $td->gaps[0] => $text ) ), '' );
		}
		if ( QuestionType::GAPS === $a && QuestionType::SHORT === $b ) {
			$given = is_array( $response['g'] ?? null ) ? $response['g'] : array();
			$text  = $given[ (string) ( $fd->gaps[0] ?? '' ) ] ?? '';
			return array( is_string( $text ) && '' !== $text ? array( 't' => $text ) : array(), '' );
		}
		return array( null, 'type_changed' );
	}

	private static function covers( QuestionDisplay $fd, QuestionDisplay $td ): bool {
		return self::subset( $fd->uuids( 0 ), $td->uuids( 0 ) ) && self::subset( $fd->uuids( 1 ), $td->uuids( 1 ) ) && self::subset( $fd->gaps, $td->gaps );
	}

	private static function own_shape( QuestionType $type ): bool {
		return QuestionType::HOTSPOT === $type || QuestionType::LABEL === $type || QuestionType::MARK === $type;
	}

	private static function words( QuestionDisplay $display ): array {
		$parts = MarkWords::clean_parts( $display->meta['words'] ?? null );
		$out   = array();
		foreach ( $parts as $i => $part ) {
			if ( 1 === $i % 2 ) {
				$out[] = $part;
			}
		}
		return $out;
	}

	private static function subset( array $a, array $b ): bool {
		return array() === array_diff( $a, $b );
	}

	private static function same_set( array $a, array $b ): bool {
		return self::subset( $a, $b ) && self::subset( $b, $a );
	}

	private static function is_pair( QuestionType $a, QuestionType $b, QuestionType $x, QuestionType $y ): bool {
		return ( $a === $x && $b === $y ) || ( $a === $y && $b === $x );
	}

	private static function kind( string $kind, string $reason ): array {
		return array(
			'kind'   => $kind,
			'reason' => $reason,
		);
	}
}
