<?php

namespace RoosterLMS\H5P;

defined( 'ABSPATH' ) || exit;

final class QuestionAnswer {

	public const RESPONSE_MAX = 4000;
	public const PATTERNS_MAX = 20;
	public const CHOICES_MAX  = 50;

	public static function clean( $raw ): array {
		if ( ! is_array( $raw ) || array() === $raw ) {
			return array();
		}
		$max    = isset( $raw['max'] ) && is_numeric( $raw['max'] ) ? max( 0.0, (float) $raw['max'] ) : 0.0;
		$score  = isset( $raw['raw'] ) && is_numeric( $raw['raw'] ) ? max( 0.0, min( $max, (float) $raw['raw'] ) ) : 0.0;
		$scaled = isset( $raw['scaled'] ) && is_numeric( $raw['scaled'] ) ? (float) $raw['scaled'] : ( $max > 0.0 ? $score / $max : 0.0 );
		$scaled = round( max( 0.0, min( 1.0, $scaled ) ), 4 );
		$id     = strtolower( trim( (string) ( is_scalar( $raw['statement_id'] ?? null ) ? $raw['statement_id'] : '' ) ) );
		if ( 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id ) ) {
			$id = '';
		}
		$success = $raw['success'] ?? null;
		if ( null !== $success && ! is_bool( $success ) ) {
			$success = in_array( $success, array( 1, '1', 'true' ), true ) ? true : ( in_array( $success, array( 0, '0', 'false' ), true ) ? false : null );
		}
		$patterns = array();
		foreach ( array_slice( (array) ( $raw['pattern'] ?? array() ), 0, self::PATTERNS_MAX ) as $pattern ) {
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
		$out = array(
			'raw'          => round( $score, 4 ),
			'max'          => round( $max, 4 ),
			'scaled'       => $scaled,
			'success'      => $success,
			'completion'   => (bool) ( $raw['completion'] ?? false ),
			'response'     => mb_substr( (string) ( is_scalar( $raw['response'] ?? null ) ? $raw['response'] : '' ), 0, self::RESPONSE_MAX ),
			'pattern'      => $patterns,
			'type'         => mb_substr( (string) preg_replace( '/[^a-z-]/', '', strtolower( (string) ( is_scalar( $raw['type'] ?? null ) ? $raw['type'] : '' ) ) ), 0, 32 ),
			'choices'      => $choices,
			'statement_id' => $id,
			'duration'     => max( 0, min( DAY_IN_SECONDS, (int) ( $raw['duration'] ?? 0 ) ) ),
		);
		if ( ! empty( $raw['verified'] ) ) {
			$out['verified'] = true;
			if ( isset( $raw['client'] ) && is_numeric( $raw['client'] ) ) {
				$out['client'] = round( max( 0.0, min( 1.0, (float) $raw['client'] ) ), 4 );
			}
		}
		return $out;
	}

	public static function from_fact( array $fact ): array {
		$score = is_array( $fact['score'] ?? null ) ? $fact['score'] : array();
		return self::clean(
			array(
				'raw'          => $score['raw'] ?? 0,
				'max'          => $score['max'] ?? 0,
				'scaled'       => $score['scaled'] ?? null,
				'success'      => $fact['success'] ?? null,
				'completion'   => ! empty( $fact['completion'] ) || in_array( (string) ( $fact['verb'] ?? '' ), array( 'completed', 'passed', 'failed', 'answered' ), true ),
				'response'     => $fact['response'] ?? '',
				'pattern'      => $fact['correct_responses'] ?? array(),
				'type'         => $fact['interaction_type'] ?? '',
				'choices'      => $fact['choices'] ?? array(),
				'statement_id' => $fact['id'] ?? '',
				'duration'     => $fact['duration_sec'] ?? 0,
			)
		);
	}

	public static function describe( array $h ): string {
		$response = (string) ( $h['response'] ?? '' );
		if ( '' === trim( $response ) ) {
			return '';
		}
		$names = array();
		foreach ( (array) ( $h['choices'] ?? array() ) as $choice ) {
			if ( is_array( $choice ) && isset( $choice['id'] ) ) {
				$names[ (string) $choice['id'] ] = '' !== (string) ( $choice['description'] ?? '' ) ? (string) $choice['description'] : (string) $choice['id'];
			}
		}
		$name = static fn( string $id ): string => $names[ $id ] ?? $id;
		switch ( (string) ( $h['type'] ?? '' ) ) {
			case 'fill-in':
			case 'long-fill-in':
				$parts = array();
				foreach ( Responses::fill_in( $response ) as $i => $text ) {
					$shown = '—';
					if ( '' !== trim( $text ) ) {
						$shown = $text;
					}
					/* translators: 1: the number of a blank, 2: what the learner typed. */
					$parts[] = sprintf( __( '%1$d: %2$s', 'rooster-lms' ), $i + 1, $shown );
				}
				return implode( ' · ', $parts );
			case 'choice':
				return implode( ' · ', array_map( $name, Responses::choice( $response ) ) );
			case 'sequencing':
				return implode( ' → ', array_map( $name, Responses::sequencing( $response ) ) );
			case 'matching':
				$parts = array();
				foreach ( Responses::matching( $response ) as $source => $target ) {
					$parts[] = $name( (string) $source ) . ' → ' . $name( (string) $target );
				}
				return implode( ' · ', $parts );
			case 'true-false':
				$value = Responses::true_false( $response );
				return null === $value ? $response : ( $value ? __( 'True', 'rooster-lms' ) : __( 'False', 'rooster-lms' ) );
		}
		return $response;
	}

	public static function describe_pattern( array $h ): string {
		$pattern = (string) ( ( (array) ( $h['pattern'] ?? array() ) )[0] ?? '' );
		if ( '' === $pattern ) {
			return '';
		}
		return self::describe( array_merge( $h, array( 'response' => $pattern ) ) );
	}
}
