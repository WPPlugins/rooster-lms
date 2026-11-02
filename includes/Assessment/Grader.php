<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

final class Grader {

	public function grade( QuestionKey $key, float $points, array $response ): GradeResult {
		$points = max( 0.0, $points );
		if ( QuestionType::ESSAY === $key->type ) {
			return new GradeResult( AnswerVerdict::PENDING, null, $points );
		}
		if ( ! $key->type->is_gradable() ) {
			return new GradeResult( AnswerVerdict::RECORDED, null, $points );
		}
		$gaps    = array();
		$options = array();
		switch ( $key->type ) {
			case QuestionType::SINGLE:
			case QuestionType::TRUE_FALSE:
				$chosen = is_string( $response['o'] ?? null ) ? (string) $response['o'] : '';
				$right  = '' !== $chosen && in_array( $chosen, $key->correct, true );
				if ( '' !== $chosen ) {
					$options[ $chosen ] = $right;
				}
				$share = $right ? 1.0 : 0.0;
				break;
			case QuestionType::MULTIPLE:
				$chosen = self::uuids( $response['o'] ?? null );
				$right  = 0;
				$wrong  = 0;
				foreach ( $chosen as $uuid ) {
					$ok               = in_array( $uuid, $key->correct, true );
					$options[ $uuid ] = $ok;
					$ok ? ++$right : ++$wrong;
				}
				$share = self::choice_share( $right, $wrong, count( $key->correct ), $key->partial );
				break;
			case QuestionType::ORDER:
				$chosen = self::uuids( $response['o'] ?? null, false );
				$total  = count( $key->order );
				$right  = 0;
				foreach ( $key->order as $i => $uuid ) {
					$ok = ( $chosen[ $i ] ?? null ) === $uuid;
					if ( isset( $chosen[ $i ] ) ) {
						$options[ $chosen[ $i ] ] = $ok;
					}
					$right += $ok ? 1 : 0;
				}
				$exact = $total > 0 && $chosen === $key->order;
				$share = $key->partial ? ( $total > 0 ? $right / $total : 0.0 ) : ( $exact ? 1.0 : 0.0 );
				break;
			case QuestionType::MATCH:
			case QuestionType::LABEL:
				$field = QuestionType::LABEL === $key->type ? 'z' : 'm';
				$given = is_array( $response[ $field ] ?? null ) ? $response[ $field ] : array();
				$total = count( $key->pairs );
				$right = 0;
				foreach ( $key->pairs as $left => $target ) {
					$chosen = isset( $given[ $left ] ) && is_string( $given[ $left ] ) ? $given[ $left ] : '';
					$ok     = '' !== $chosen && $chosen === $target;
					if ( '' !== $chosen ) {
						$options[ (string) $left ] = $ok;
					}
					$right += $ok ? 1 : 0;
				}
				$share = $total > 0 ? ( $key->partial ? $right / $total : ( $right === $total ? 1.0 : 0.0 ) ) : 0.0;
				break;
			case QuestionType::GAPS:
				$given = is_array( $response['g'] ?? null ) ? $response['g'] : array();
				$total = count( $key->gaps );
				$right = 0;
				foreach ( $key->gaps as $gap ) {
					$text                 = isset( $given[ $gap['uuid'] ] ) && is_string( $given[ $gap['uuid'] ] ) ? $given[ $gap['uuid'] ] : '';
					$ok                   = self::accepts( $text, $gap['answers'], $gap['number'], $key->fold );
					$gaps[ $gap['uuid'] ] = $ok;
					$right               += $ok ? 1 : 0;
				}
				$share = $total > 0 ? ( $key->partial ? $right / $total : ( $right === $total ? 1.0 : 0.0 ) ) : 0.0;
				break;
			case QuestionType::H5P:
				$h      = is_array( $response['h'] ?? null ) ? $response['h'] : array();
				$server = \RoosterLMS\H5P\Engine::verified_share( $key->h5p, $h );
				$share  = $server ?? ( isset( $h['scaled'] ) && is_numeric( $h['scaled'] ) ? (float) $h['scaled'] : 0.0 );
				$share = $key->partial ? $share : ( $share >= 1.0 ? 1.0 : 0.0 );
				break;
			case QuestionType::HOTSPOT:
				$found = array();
				$wrong = 0;
				$hits  = array();
				foreach ( Zones::points( $response['p'] ?? null ) ?? array() as $p ) {
					$hits[] = Zones::hit( $key->zones ?? array(), $p['x'], $p['y'] );
				}
				foreach ( self::uuids( $response['k'] ?? null ) as $uuid ) {
					$hits[] = $uuid;
				}
				foreach ( $hits as $uuid ) {
					if ( '' !== $uuid && in_array( $uuid, $key->correct, true ) ) {
						$found[ $uuid ]   = true;
						$options[ $uuid ] = true;
						continue;
					}
					++$wrong;
					if ( '' !== $uuid ) {
						$options[ $uuid ] = false;
					}
				}
				$share = self::choice_share( count( $found ), $wrong, count( $key->correct ), $key->partial );
				break;
			case QuestionType::MARK:
				$words  = (array) ( $key->mark['words'] ?? array() );
				$chosen = MarkWords::indexes( $response['w'] ?? array(), (int) ( $key->mark['count'] ?? 0 ) ) ?? array();
				$right  = 0;
				$wrong  = 0;
				foreach ( $chosen as $i ) {
					$ok                     = in_array( $i, $words, true );
					$options[ (string) $i ] = $ok;
					$ok ? ++$right : ++$wrong;
				}
				$share = self::choice_share( $right, $wrong, count( $words ), $key->partial );
				break;
			default:
				$text  = is_string( $response['t'] ?? null ) ? (string) $response['t'] : '';
				$ok    = self::accepts( $text, $key->answers, $key->number, $key->fold );
				$share = $ok ? 1.0 : 0.0;
				break;
		}
		$share  = max( 0.0, min( 1.0, (float) $share ) );
		$earned = round( $points * $share, 2 );
		if ( $share >= 1.0 - 1e-9 ) {
			$verdict = AnswerVerdict::CORRECT;
			$earned  = round( $points, 2 );
		} elseif ( $share <= 1e-9 ) {
			$verdict = AnswerVerdict::WRONG;
			$earned  = 0.0;
		} else {
			$verdict = AnswerVerdict::PARTIAL;
		}
		return new GradeResult( $verdict, $earned, round( $points, 2 ), $gaps, $options );
	}

	private static function accepts( string $text, array $answers, ?array $number, FoldOptions $fold ): bool {
		if ( '' === trim( $text ) ) {
			return false;
		}
		if ( null !== $number && Normaliser::within( $text, (float) $number['value'], (float) $number['tolerance'] ) ) {
			return true;
		}
		return Normaliser::matches_any( $text, $answers, $fold );
	}

	private static function choice_share( int $right, int $wrong, int $total, bool $partial ): float {
		if ( $total <= 0 ) {
			return 0.0;
		}
		if ( $partial ) {
			return max( 0, $right - $wrong ) / $total;
		}
		return $right === $total && 0 === $wrong ? 1.0 : 0.0;
	}

	private static function uuids( $value, bool $unique = true ): array {
		$out = array();
		foreach ( is_array( $value ) ? $value : array() as $uuid ) {
			if ( is_string( $uuid ) && '' !== $uuid && ( ! $unique || ! in_array( $uuid, $out, true ) ) ) {
				$out[] = $uuid;
			}
		}
		return $out;
	}
}
