<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

final class QuestionKey {

	public function __construct(
		public readonly QuestionType $type,
		public readonly array $correct,
		public readonly array $order,
		public readonly array $pairs,
		public readonly array $gaps,
		public readonly array $answers,
		public readonly ?array $number,
		public readonly FoldOptions $fold,
		public readonly bool $partial,
		public readonly ?array $scale = null,
		public readonly ?array $h5p = null,
		public readonly ?array $zones = null,
		public readonly ?array $mark = null
	) {}

	public static function from_json( string $json ): self {
		$data = json_decode( $json, true );
		$data = is_array( $data ) ? $data : array();
		$type = QuestionType::from_slug( (string) ( $data['type'] ?? '' ) ) ?? QuestionType::SINGLE;
		$gaps = array();
		foreach ( (array) ( $data['gaps'] ?? array() ) as $gap ) {
			if ( is_array( $gap ) && isset( $gap['uuid'] ) ) {
				$gaps[] = array(
					'uuid'    => (string) $gap['uuid'],
					'answers' => self::strings( (array) ( $gap['answers'] ?? array() ) ),
					'number'  => self::number( $gap['number'] ?? null ),
				);
			}
		}
		$pairs = array();
		foreach ( (array) ( $data['pairs'] ?? array() ) as $left => $right ) {
			$pairs[ (string) $left ] = (string) $right;
		}
		return new self(
			$type,
			self::strings( (array) ( $data['correct'] ?? array() ) ),
			self::strings( (array) ( $data['order'] ?? array() ) ),
			$pairs,
			$gaps,
			self::strings( (array) ( $data['answers'] ?? array() ) ),
			self::number( $data['number'] ?? null ),
			FoldOptions::from_array( is_array( $data['fold'] ?? null ) ? $data['fold'] : array() ),
			(bool) ( $data['partial'] ?? $type->partial_by_default() ),
			QuestionType::RATING === $type ? self::scale( $data['scale'] ?? null ) : null,
			QuestionType::H5P === $type ? self::h5p( $data['h5p'] ?? null ) : null,
			QuestionType::HOTSPOT === $type ? Zones::list( $data['zones'] ?? null ) : null,
			QuestionType::MARK === $type ? self::mark( $data['mark'] ?? null ) : null
		);
	}

	public static function h5p( $h5p ): ?array {
		if ( ! is_array( $h5p ) || (int) ( $h5p['content_id'] ?? 0 ) <= 0 ) {
			return null;
		}
		return array(
			'content_id' => (int) $h5p['content_id'],
			'library'    => (string) ( $h5p['library'] ?? '' ),
			'hash'       => (string) ( $h5p['hash'] ?? '' ),
			'params'     => is_string( $h5p['params'] ?? null ) ? $h5p['params'] : '',
		);
	}

	public static function mark( $mark ): ?array {
		$count = is_array( $mark ) && is_numeric( $mark['count'] ?? null ) ? (int) $mark['count'] : 0;
		$words = $count > 0 ? MarkWords::indexes( (array) ( $mark['words'] ?? array() ), $count ) : null;
		if ( null === $words ) {
			return null;
		}
		return array(
			'count' => $count,
			'words' => $words,
		);
	}

	public static function scale( $scale ): array {
		if ( is_array( $scale ) && ! empty( $scale['nps'] ) ) {
			return array(
				'min' => 0,
				'max' => 10,
				'nps' => true,
			);
		}
		$min = is_array( $scale ) && is_numeric( $scale['min'] ?? null ) ? (int) $scale['min'] : 1;
		$max = is_array( $scale ) && is_numeric( $scale['max'] ?? null ) ? (int) $scale['max'] : 5;
		if ( $min < 1 || $max > 10 || $min >= $max ) {
			return array(
				'min' => 1,
				'max' => 5,
			);
		}
		return array(
			'min' => $min,
			'max' => $max,
		);
	}

	public function to_json(): string {
		$correct = $this->correct;
		sort( $correct, SORT_STRING );
		$pairs = $this->pairs;
		ksort( $pairs, SORT_STRING );
		$gaps = array();
		foreach ( $this->gaps as $gap ) {
			$gaps[] = array(
				'answers' => array_values( $gap['answers'] ),
				'number'  => $gap['number'],
				'uuid'    => $gap['uuid'],
			);
		}
		$data = array(
			'answers' => array_values( $this->answers ),
			'correct' => array_values( $correct ),
			'fold'    => array(
				'accents'    => $this->fold->accents->value,
				'homoglyphs' => $this->fold->homoglyphs,
			),
			'gaps'    => $gaps,
			'number'  => $this->number,
			'order'   => array_values( $this->order ),
			'pairs'   => (object) $pairs,
			'partial' => $this->partial,
			'type'    => $this->type->slug(),
		);
		if ( QuestionType::RATING === $this->type ) {
			$data = array_slice( $data, 0, 9, true ) + array( 'scale' => self::scale( $this->scale ) ) + array( 'type' => $data['type'] );
		}
		if ( QuestionType::H5P === $this->type ) {
			$data = array_slice( $data, 0, 4, true ) + array( 'h5p' => self::h5p( $this->h5p ) ) + array_slice( $data, 4, null, true );
		}
		if ( QuestionType::MARK === $this->type ) {
			$data = array_slice( $data, 0, 4, true ) + array( 'mark' => self::mark( $this->mark ) ) + array_slice( $data, 4, null, true );
		}
		if ( QuestionType::HOTSPOT === $this->type ) {
			$data['zones'] = Zones::list( $this->zones );
		}
		return (string) wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION );
	}

	public function hash( float $points ): string {
		return sha1( $this->to_json() . '|' . number_format( $points, 2, '.', '' ) );
	}

	public function is_gradable(): bool {
		return match ( $this->type ) {
			QuestionType::SINGLE, QuestionType::TRUE_FALSE => 1 === count( $this->correct ),
			QuestionType::MULTIPLE => array() !== $this->correct,
			QuestionType::ORDER => count( $this->order ) >= 2,
			QuestionType::MATCH => array() !== $this->pairs,
			QuestionType::GAPS => array() !== $this->gaps && array() === array_filter( $this->gaps, static fn( array $gap ): bool => array() === $gap['answers'] && null === $gap['number'] ),
			QuestionType::SHORT => array() !== $this->answers || null !== $this->number,
			QuestionType::ESSAY => true,
			QuestionType::RATING => false,
			QuestionType::H5P => null !== $this->h5p && '' !== $this->h5p['hash'],
			QuestionType::HOTSPOT => array() !== $this->correct && array() !== Zones::list( $this->zones ),
			QuestionType::LABEL => array() !== $this->pairs,
			QuestionType::MARK => null !== $this->mark && array() !== $this->mark['words'],
		};
	}

	public function gap( string $uuid ): ?array {
		foreach ( $this->gaps as $gap ) {
			if ( $gap['uuid'] === $uuid ) {
				return $gap;
			}
		}
		return null;
	}

	private static function strings( array $values ): array {
		$out = array();
		foreach ( $values as $value ) {
			if ( is_string( $value ) || is_int( $value ) || is_float( $value ) ) {
				$value = (string) $value;
				if ( '' !== trim( $value ) ) {
					$out[] = $value;
				}
			}
		}
		return $out;
	}

	public static function number( $n ): ?array {
		if ( ! is_array( $n ) || ! isset( $n['value'] ) || ! is_numeric( $n['value'] ) ) {
			return null;
		}
		return array(
			'value'     => (float) $n['value'],
			'tolerance' => max( 0.0, is_numeric( $n['tolerance'] ?? null ) ? (float) $n['tolerance'] : 0.0 ),
		);
	}
}
