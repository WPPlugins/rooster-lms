<?php

namespace RoosterLMS\H5P;

use RoosterLMS\Activities\ActivityResult;
use RoosterLMS\Activities\Origin;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;

defined( 'ABSPATH' ) || exit;

final class Facts {

	public const KEPT = array( 'attempted', 'answered', 'completed', 'passed', 'failed' );

	public const MAX_BATCH = 50;

	private const RESPONSE_MAX = 4000;
	private const PATTERNS_MAX = 20;
	private const CHOICES_MAX  = 50;

	public static function normalise( $raw ): array {
		if ( ! is_array( $raw ) ) {
			self::invalid( 'fact' );
		}
		$id = strtolower( trim( (string) ( $raw['id'] ?? '' ) ) );
		if ( 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id ) ) {
			self::invalid( 'id' );
		}
		$verb = strtolower( trim( (string) ( $raw['verb'] ?? '' ) ) );
		if ( ! in_array( $verb, self::KEPT, true ) ) {
			self::invalid( 'verb' );
		}
		$content_id = (int) ( $raw['content_id'] ?? 0 );
		if ( $content_id <= 0 ) {
			self::invalid( 'content_id' );
		}
		$sub = strtolower( trim( is_scalar( $raw['sub_content_id'] ?? null ) ? (string) $raw['sub_content_id'] : '' ) );
		$sub = '0' === $sub ? '' : $sub;
		if ( '' !== $sub && 1 !== preg_match( '/^[a-z0-9-]{1,64}$/', $sub ) ) {
			self::invalid( 'sub_content_id' );
		}
		$score = is_array( $raw['score'] ?? null ) ? $raw['score'] : array();
		$rawv  = isset( $score['raw'] ) && is_numeric( $score['raw'] ) ? (float) $score['raw'] : null;
		$max   = isset( $score['max'] ) && is_numeric( $score['max'] ) ? (float) $score['max'] : null;
		if ( ( null !== $rawv && $rawv < 0 ) || ( null !== $max && $max < 0 ) || ( null !== $rawv && null !== $max && $rawv > $max ) ) {
			self::invalid( 'score' );
		}
		$scaled = isset( $score['scaled'] ) && is_numeric( $score['scaled'] ) ? (float) $score['scaled'] : ( null !== $rawv && null !== $max && $max > 0 ? round( $rawv / $max, 4 ) : null );
		if ( null !== $scaled && ( $scaled < 0 || $scaled > 1 ) ) {
			self::invalid( 'score' );
		}
		$duration = (int) ( $raw['duration_sec'] ?? 0 );
		if ( $duration < 0 || $duration > DAY_IN_SECONDS ) {
			self::invalid( 'duration_sec' );
		}
		$success = $raw['success'] ?? null;
		if ( null !== $success && ! is_bool( $success ) ) {
			$success = in_array( $success, array( 1, '1', 'true' ), true ) ? true : ( in_array( $success, array( 0, '0', 'false' ), true ) ? false : null );
		}
		$patterns = array();
		foreach ( array_slice( (array) ( $raw['correct_responses'] ?? array() ), 0, self::PATTERNS_MAX ) as $pattern ) {
			if ( is_scalar( $pattern ) ) {
				$patterns[] = mb_substr( (string) $pattern, 0, 1000 );
			}
		}
		$choices = array();
		foreach ( array_slice( (array) ( $raw['choices'] ?? array() ), 0, self::CHOICES_MAX ) as $choice ) {
			if ( is_array( $choice ) && isset( $choice['id'] ) && is_scalar( $choice['id'] ) ) {
				$choices[] = array(
					'id'          => mb_substr( (string) $choice['id'], 0, 200 ),
					'description' => mb_substr( (string) ( is_scalar( $choice['description'] ?? null ) ? $choice['description'] : '' ), 0, 500 ),
				);
			}
		}
		return array(
			'id'                => $id,
			'verb'              => $verb,
			'content_id'        => $content_id,
			'sub_content_id'    => $sub,
			'score'             => array(
				'raw'    => $rawv,
				'max'    => $max,
				'scaled' => $scaled,
			),
			'completion'        => (bool) ( $raw['completion'] ?? false ) || in_array( $verb, array( 'completed', 'passed', 'failed' ), true ),
			'success'           => null !== $success ? $success : ( 'passed' === $verb ? true : ( 'failed' === $verb ? false : null ) ),
			'duration_sec'      => $duration,
			'response'          => mb_substr( (string) ( is_scalar( $raw['response'] ?? null ) ? $raw['response'] : '' ), 0, self::RESPONSE_MAX ),
			'interaction_type'  => mb_substr( preg_replace( '/[^a-z-]/', '', strtolower( (string) ( is_scalar( $raw['interaction_type'] ?? null ) ? $raw['interaction_type'] : '' ) ) ), 0, 32 ),
			'correct_responses' => $patterns,
			'choices'           => $choices,
			'timestamp'         => mb_substr( (string) ( is_scalar( $raw['timestamp'] ?? null ) ? $raw['timestamp'] : '' ), 0, 40 ),
		);
	}

	public static function to_result( array $fact, int $user_id, int $item_id, int $cycle, array $content ): ActivityResult {
		return new ActivityResult(
			$user_id,
			$item_id,
			$cycle,
			Results::PROVIDER,
			Origin::CLIENT,
			$fact['score']['raw'],
			$fact['score']['max'],
			$fact['score']['scaled'],
			$fact['success'],
			(bool) $fact['completion'],
			(int) $fact['duration_sec'],
			0,
			(string) $fact['id'],
			array(
				'fact'            => $fact,
				'library'         => (string) ( $content['library'] ?? '' ),
				'library_version' => (string) ( $content['library_version'] ?? '' ),
				'params_hash'     => (string) ( $content['params_hash'] ?? '' ),
			)
		);
	}

	private static function invalid( string $field ): never {
		DomainError::raise(
			ErrorCode::INVALID,
			array(
				'reason' => 'fact',
				'field'  => $field,
			)
		);
	}
}
