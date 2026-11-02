<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class ResponseValidator {

	public function responses( array $answers, array $pinned ): array {
		$by_uuid = array();
		foreach ( $pinned as $question_id => $answer ) {
			$by_uuid[ $answer['uuid'] ] = $question_id;
		}
		$out = array();
		foreach ( $answers as $uuid => $value ) {
			$uuid = strtolower( (string) $uuid );
			if ( ! isset( $by_uuid[ $uuid ] ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'unknown_uuid' ) );
			}
		}
		$options = $this->options( $pinned );
		foreach ( $answers as $uuid => $value ) {
			$question_id         = $by_uuid[ strtolower( (string) $uuid ) ];
			$key                 = $pinned[ $question_id ]['key'];
			$out[ $question_id ] = self::response( $key, $value, $options[ $question_id ][0] ?? array(), $options[ $question_id ][1] ?? array() );
		}
		return $out;
	}

	public function options( array $pinned ): array {
		if ( array() === $pinned ) {
			return array();
		}
		$options  = array();
		$legacy   = array();
		$displays = Services::snapshots()->home( array_map( static fn( array $a ): int => (int) $a['version_id'], $pinned ) );
		foreach ( $pinned as $question_id => $answer ) {
			$display = $displays[ (int) $answer['version_id'] ] ?? null;
			if ( null === $display ) {
				$legacy[] = (int) $question_id;
				continue;
			}
			foreach ( $display->options as $option ) {
				$options[ (int) $question_id ][ (int) $option['side'] ][ (string) $option['uuid'] ] = true;
			}
		}
		if ( array() !== $legacy ) {
			foreach ( Db::rows( 'SELECT question_id, uuid, side FROM %i WHERE question_id IN (' . implode( ',', array_fill( 0, count( $legacy ), '%d' ) ) . ') ORDER BY question_id, id LOCK IN SHARE MODE', array_merge( array( Db::table( 'question_options' ) ), $legacy ) ) as $row ) {
				$options[ (int) $row['question_id'] ][ (int) $row['side'] ][ (string) $row['uuid'] ] = true;
			}
		}
		return $options;
	}

	public static function response( QuestionKey $key, $value, array $left, array $right ): array {
		$type = $key->type;
		if ( null === $value || array() === $value || '' === $value ) {
			return array();
		}
		switch ( $type ) {
			case QuestionType::SINGLE:
			case QuestionType::TRUE_FALSE:
				$o = is_array( $value ) ? ( $value['o'] ?? null ) : $value;
				if ( null === $o || '' === $o ) {
					return array();
				}
				if ( ! is_string( $o ) || ! isset( $left[ strtolower( $o ) ] ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'unknown_uuid' ) );
				}
				return array( 'o' => strtolower( $o ) );
			case QuestionType::MULTIPLE:
			case QuestionType::ORDER:
				$list = is_array( $value ) && array_key_exists( 'o', $value ) ? $value['o'] : $value;
				$out  = array();
				foreach ( is_array( $list ) ? $list : array( $list ) as $o ) {
					if ( ! is_string( $o ) || ! isset( $left[ strtolower( $o ) ] ) ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'unknown_uuid' ) );
					}
					$out[] = strtolower( $o );
				}
				return array() === $out ? array() : array( 'o' => $out );
			case QuestionType::MATCH:
				$map = is_array( $value ) && array_key_exists( 'm', $value ) ? $value['m'] : $value;
				$out = array();
				foreach ( is_array( $map ) ? $map : array() as $l => $r ) {
					if ( ! isset( $left[ strtolower( (string) $l ) ] ) || ! is_string( $r ) || ( '' !== $r && ! isset( $right[ strtolower( $r ) ] ) ) ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'unknown_uuid' ) );
					}
					if ( '' !== $r ) {
						$out[ strtolower( (string) $l ) ] = strtolower( $r );
					}
				}
				return array() === $out ? array() : array( 'm' => $out );
			case QuestionType::GAPS:
				$map  = is_array( $value ) && array_key_exists( 'g', $value ) ? $value['g'] : $value;
				$gaps = array();
				foreach ( $key->gaps as $gap ) {
					$gaps[ $gap['uuid'] ] = true;
				}
				$out = array();
				foreach ( is_array( $map ) ? $map : array() as $gap => $text ) {
					if ( ! isset( $gaps[ strtolower( (string) $gap ) ] ) ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'unknown_uuid' ) );
					}
					$out[ strtolower( (string) $gap ) ] = self::text( $text, AttemptService::TEXT_MAX );
				}
				return array() === $out ? array() : array( 'g' => $out );
			case QuestionType::RATING:
				$r     = is_array( $value ) ? ( $value['r'] ?? null ) : $value;
				$scale = QuestionKey::scale( $key->scale );
				if ( null === $r || '' === $r ) {
					return array();
				}
				if ( ! ( is_int( $r ) || ( is_string( $r ) && 1 === preg_match( '/^\d{1,2}$/', $r ) ) || ( is_float( $r ) && floor( $r ) === $r ) ) || (int) $r < $scale['min'] || (int) $r > $scale['max'] ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'rating' ) );
				}
				return array( 'r' => (int) $r );
			case QuestionType::H5P:
				$h     = is_array( $value ) && array_key_exists( 'h', $value ) ? $value['h'] : $value;
				$state = is_array( $h ) && is_string( $h['state'] ?? null ) ? $h['state'] : '';
				$h     = \RoosterLMS\H5P\Engine::clean_question_answer( $h );
				$h     = array() === $h ? $h : \RoosterLMS\H5P\Engine::verify_question_answer( $key->h5p, $h );
				if ( array() === $h ) {
					return array();
				}
				$keep = '' !== $state && mb_strlen( $state ) <= 20000 && null !== json_decode( $state, true );
				return $keep ? array(
					'h'  => $h,
					'hs' => $state,
				) : array( 'h' => $h );
			case QuestionType::HOTSPOT:
				$bare   = ! is_array( $value ) || ( ! array_key_exists( 'p', $value ) && ! array_key_exists( 'k', $value ) );
				$points = Zones::points( $bare ? $value : ( $value['p'] ?? array() ) );
				if ( null === $points ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'point' ) );
				}
				$areas  = array();
				$picked = $bare ? array() : ( $value['k'] ?? array() );
				foreach ( is_array( $picked ) ? $picked : array( $picked ) as $uuid ) {
					if ( null === $uuid || '' === $uuid ) {
						continue;
					}
					if ( ! is_string( $uuid ) || ! isset( $left[ strtolower( $uuid ) ] ) ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'unknown_uuid' ) );
					}
					$areas[ strtolower( $uuid ) ] = true;
				}
				$areas = array_keys( $areas );
				sort( $areas, SORT_STRING );
				if ( count( $points ) + count( $areas ) > Zones::MAX_CLICKS ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'point' ) );
				}
				return ( array() !== $points ? array( 'p' => $points ) : array() ) + ( array() !== $areas ? array( 'k' => array_map( 'strval', $areas ) ) : array() );
			case QuestionType::LABEL:
				$map = is_array( $value ) && array_key_exists( 'z', $value ) ? $value['z'] : $value;
				$out = array();
				foreach ( is_array( $map ) ? $map : array() as $l => $r ) {
					if ( ! isset( $left[ strtolower( (string) $l ) ] ) || ! is_string( $r ) || ( '' !== $r && ! isset( $right[ strtolower( $r ) ] ) ) ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'unknown_uuid' ) );
					}
					if ( '' !== $r ) {
						$out[ strtolower( (string) $l ) ] = strtolower( $r );
					}
				}
				return array() === $out ? array() : array( 'z' => $out );
			case QuestionType::MARK:
				$w     = is_array( $value ) && array_key_exists( 'w', $value ) ? $value['w'] : $value;
				$words = MarkWords::indexes( $w, (int) ( $key->mark['count'] ?? 0 ) );
				if ( null === $words ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'word' ) );
				}
				return array() === $words ? array() : array( 'w' => $words );
			default:
				$t = is_array( $value ) ? ( $value['t'] ?? '' ) : $value;
				$t = self::text( $t, QuestionType::ESSAY === $type ? AttemptService::ESSAY_MAX : AttemptService::TEXT_MAX );
				return '' === $t ? array() : array( 't' => $t );
		}
	}

	public static function text( $value, int $max ): string {
		if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'text' ) );
		}
		$value = (string) $value;
		if ( ! mb_check_encoding( $value, 'UTF-8' ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'utf8' ) );
		}
		if ( mb_strlen( $value ) > $max ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'too_long' ) );
		}
		return $value;
	}
}
