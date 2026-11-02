<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class Requirement {

	public const TIMER_MARGIN = 5;

	public static function answered( $response ): bool {
		if ( is_array( $response ) ) {
			foreach ( $response as $key => $value ) {
				if ( 'raw' === $key || 'imported' === $key ) {
					continue;
				}
				if ( self::answered( $value ) ) {
					return true;
				}
			}
			return false;
		}
		if ( is_string( $response ) ) {
			return '' !== trim( $response );
		}
		return is_int( $response ) || is_float( $response ) || true === $response;
	}

	public static function missing( array $pinned, array $responses, bool $require_all ): array {
		$out = array();
		uasort( $pinned, static fn( array $a, array $b ): int => (int) ( $a['position'] ?? 0 ) <=> (int) ( $b['position'] ?? 0 ) );
		foreach ( $pinned as $question_id => $answer ) {
			if ( ! $require_all && empty( $answer['required'] ) ) {
				continue;
			}
			if ( ! self::answered( $responses[ $question_id ] ?? null ) ) {
				$out[] = (int) $question_id;
			}
		}
		return $out;
	}

	public static function enforce( Attempt $attempt, array $pinned, array $responses, bool $require_all ): void {
		$missing = self::missing( $pinned, $responses, $require_all );
		if ( array() === $missing ) {
			return;
		}
		$numbers = self::numbers( $attempt, $pinned );
		$uuids   = array();
		$shown   = array();
		foreach ( $missing as $question_id ) {
			$uuids[] = (string) ( $pinned[ $question_id ]['uuid'] ?? '' );
			$shown[] = $numbers[ $question_id ] ?? 0;
		}
		sort( $shown );
		DomainError::raise(
			ErrorCode::INVALID,
			array(
				'reason'         => 'required',
				'questions'      => array_values( array_filter( $shown ) ),
				'question_uuids' => $uuids,
			)
		);
	}

	public static function at_deadline( Attempt $attempt, string $now ): bool {
		if ( null === $attempt->deadline_at ) {
			return false;
		}
		return (int) strtotime( $now . ' UTC' ) >= (int) strtotime( $attempt->deadline_at . ' UTC' ) - self::TIMER_MARGIN;
	}

	public static function numbers( Attempt $attempt, array $pinned ): array {
		uasort( $pinned, static fn( array $a, array $b ): int => (int) ( $a['position'] ?? 0 ) <=> (int) ( $b['position'] ?? 0 ) );
		$map = array();
		foreach ( $pinned as $question_id => $answer ) {
			$map[ (int) $question_id ] = (int) $answer['version_id'];
		}
		$out  = array();
		$view = Services::quiz_repo()->view( $attempt->unit_id, $attempt->lang, $attempt->token, array_keys( $map ), $map );
		foreach ( array_values( $view->questions ) as $i => $q ) {
			$out[ $q->id ] = $i + 1;
		}
		return $out;
	}

	public static function message( array $numbers ): string {
		$numbers = array_values( array_filter( array_map( 'intval', $numbers ) ) );
		if ( array() === $numbers ) {
			return __( 'Answer every required question before you submit.', 'rooster-lms' );
		}
		return sprintf(
			/* translators: %s: question numbers, e.g. "2, 5". */
			_n( 'Answer the required question %s before you submit.', 'Answer the required questions %s before you submit.', count( $numbers ), 'rooster-lms' ),
			implode( ', ', array_map( static fn( int $n ): string => number_format_i18n( $n ), $numbers ) )
		);
	}
}
