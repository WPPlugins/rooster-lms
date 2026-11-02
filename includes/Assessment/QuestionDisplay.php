<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

final class QuestionDisplay {

	public const FORMAT = 1;

	public function __construct(
		public readonly QuestionType $type,
		public readonly float $points,
		public readonly string $text,
		public readonly string $explanation,
		public readonly array $options,
		public readonly array $gaps,
		public readonly bool $exact = true,
		public readonly array $meta = array()
	) {}

	public static function from_block( QuestionBlock $b ): self {
		$options = array();
		foreach ( $b->options as $option ) {
			$options[] = self::option_row( $option );
		}
		return new self( $b->type, $b->points, $b->text, $b->explanation, $options, array_map( static fn( array $gap ): string => (string) $gap['uuid'], $b->key->gaps ), true, self::clean_meta( $b->meta ) );
	}

	public static function from_json( string $json, bool $exact = true ): ?self {
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) ) {
			return null;
		}
		$type = QuestionType::from_slug( (string) ( $data['type'] ?? '' ) );
		if ( null === $type ) {
			return null;
		}
		$options = array();
		foreach ( (array) ( $data['options'] ?? array() ) as $option ) {
			if ( is_array( $option ) && isset( $option['uuid'] ) ) {
				$option['label'] = is_scalar( $option['label'] ?? null ) ? (string) $option['label'] : '';
				$options[]       = self::option_row( $option );
			}
		}
		$gaps = array();
		foreach ( (array) ( $data['gaps'] ?? array() ) as $gap ) {
			if ( is_string( $gap ) ) {
				$gaps[] = $gap;
			}
		}
		return new self(
			$type,
			is_numeric( $data['points'] ?? null ) ? (float) $data['points'] : 0.0,
			is_string( $data['text'] ?? null ) ? $data['text'] : '',
			is_string( $data['explanation'] ?? null ) ? $data['explanation'] : '',
			$options,
			$gaps,
			$exact,
			self::clean_meta( is_array( $data['meta'] ?? null ) ? $data['meta'] : array() )
		);
	}

	public static function clean_meta( array $meta ): array {
		$out = array();
		foreach ( array( 'required', 'self', 'nps', 'many' ) as $flag ) {
			if ( ! empty( $meta[ $flag ] ) ) {
				$out[ $flag ] = true;
			}
		}
		foreach ( array( 'min', 'max' ) as $bound ) {
			if ( isset( $meta[ $bound ] ) && is_numeric( $meta[ $bound ] ) ) {
				$out[ $bound ] = (int) $meta[ $bound ];
			}
		}
		foreach ( array( 'low', 'high', 'hint' ) as $label ) {
			if ( isset( $meta[ $label ] ) && is_string( $meta[ $label ] ) && '' !== $meta[ $label ] ) {
				$out[ $label ] = $meta[ $label ];
			}
		}
		if ( isset( $meta['image'] ) && is_numeric( $meta['image'] ) && (int) $meta['image'] > 0 ) {
			$out['image'] = (int) $meta['image'];
		}
		if ( in_array( $meta['interactive'] ?? '', array( 'on', 'off' ), true ) ) {
			$out['interactive'] = (string) $meta['interactive'];
		}
		if ( isset( $meta['media'] ) && is_numeric( $meta['media'] ) && (int) $meta['media'] > 0 ) {
			$out['media'] = (int) $meta['media'];
		}
		if ( ! empty( $meta['numeric'] ) ) {
			$out['numeric'] = true;
			if ( isset( $meta['unit'] ) && is_string( $meta['unit'] ) && '' !== trim( $meta['unit'] ) ) {
				$out['unit'] = trim( $meta['unit'] );
			}
			$slider = QuestionParser::slider( $meta['slider'] ?? null );
			if ( null !== $slider ) {
				$out['slider'] = $slider;
			}
		}
		if ( is_array( $meta['stimulus'] ?? null ) ) {
			$case = array(
				'id'    => (string) ( $meta['stimulus']['id'] ?? '' ),
				'text'  => is_string( $meta['stimulus']['text'] ?? null ) ? $meta['stimulus']['text'] : '',
				'media' => isset( $meta['stimulus']['media'] ) && is_numeric( $meta['stimulus']['media'] ) ? max( 0, (int) $meta['stimulus']['media'] ) : 0,
			);
			if ( '' !== $case['id'] && ( '' !== trim( wp_strip_all_tags( $case['text'] ) ) || $case['media'] > 0 ) ) {
				$out['stimulus'] = $case;
			}
		}
		if ( isset( $meta['choices'] ) && is_array( $meta['choices'] ) ) {
			$choices = array_values( array_filter( $meta['choices'], static fn( $c ): bool => is_string( $c ) && '' !== trim( $c ) ) );
			if ( count( $choices ) >= 2 ) {
				$out['choices'] = $choices;
				$inputs = array_values( array_filter( (array) ( $meta['gap_inputs'] ?? array() ), static fn( $u ): bool => is_string( $u ) && '' !== $u ) );
				if ( array() !== $inputs ) {
					$out['gap_inputs'] = $inputs;
				}
			}
		}
		if ( is_array( $meta['h5p'] ?? null ) && (int) ( $meta['h5p']['content_id'] ?? 0 ) > 0 ) {
			$out['h5p'] = array(
				'content_id' => (int) $meta['h5p']['content_id'],
				'library'    => (string) ( $meta['h5p']['library'] ?? '' ),
			);
		}
		if ( isset( $meta['stage'] ) && is_numeric( $meta['stage'] ) && (int) $meta['stage'] > 0 ) {
			$out['stage'] = (int) $meta['stage'];
		}
		if ( ! empty( $meta['multi'] ) ) {
			$out['multi'] = true;
		}
		$zones = Zones::list( $meta['zones'] ?? null );
		if ( array() !== $zones ) {
			$out['zones'] = $zones;
		}
		$parts = MarkWords::clean_parts( $meta['words'] ?? null );
		if ( array() !== $parts ) {
			$out['words'] = $parts;
		}
		return $out;
	}

	public static function option_row( array $option ): array {
		$row = array(
			'uuid'  => (string) $option['uuid'],
			'label' => (string) $option['label'],
			'side'  => (int) ( $option['side'] ?? 0 ),
		);
		if ( isset( $option['image'] ) && is_numeric( $option['image'] ) && (int) $option['image'] > 0 ) {
			$row['image'] = (int) $option['image'];
		}
		if ( isset( $option['feedback'] ) && is_string( $option['feedback'] ) && '' !== trim( wp_strip_all_tags( $option['feedback'] ) ) ) {
			$row['feedback'] = $option['feedback'];
		}
		return $row;
	}

	public function to_json(): string {
		$options = array();
		foreach ( $this->options as $option ) {
			$options[] = self::option_row( $option );
		}
		$data = array(
			'v'           => self::FORMAT,
			'type'        => $this->type->slug(),
			'points'      => round( $this->points, 2 ),
			'text'        => $this->text,
			'explanation' => $this->explanation,
			'options'     => $options,
			'gaps'        => array_values( $this->gaps ),
		);
		if ( array() !== $this->meta ) {
			$data['meta'] = $this->meta;
		}
		return (string) wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION );
	}

	public function hash(): string {
		return sha1( $this->to_json() );
	}

	public function uuids( int $side ): array {
		$out = array();
		foreach ( $this->options as $option ) {
			if ( (int) $option['side'] === $side ) {
				$out[] = (string) $option['uuid'];
			}
		}
		return $out;
	}

	public function texts(): array {
		$labels = array();
		foreach ( $this->options as $option ) {
			$labels[ (string) $option['uuid'] ] = (string) $option['label'];
			if ( isset( $option['feedback'] ) && '' !== (string) $option['feedback'] ) {
				$labels[ 'fb:' . (string) $option['uuid'] ] = (string) $option['feedback'];
			}
		}
		foreach ( array( 'low', 'high', 'hint', 'unit' ) as $end ) {
			if ( isset( $this->meta[ $end ] ) ) {
				$labels[ '_' . $end ] = (string) $this->meta[ $end ];
			}
		}
		if ( isset( $this->meta['stimulus']['text'] ) && '' !== (string) $this->meta['stimulus']['text'] ) {
			$labels['_stimulus'] = (string) $this->meta['stimulus']['text'];
		}
		return array(
			'text'        => $this->text,
			'explanation' => $this->explanation,
			'labels'      => $labels,
		);
	}

	public function with_texts( array $texts ): self {
		$labels  = is_array( $texts['labels'] ?? null ) ? $texts['labels'] : array();
		$options = array();
		foreach ( $this->options as $option ) {
			$label = $labels[ (string) $option['uuid'] ] ?? null;
			$row   = array_merge( self::option_row( $option ), array( 'label' => is_string( $label ) && '' !== $label ? $label : (string) $option['label'] ) );
			$feedback = $labels[ 'fb:' . (string) $option['uuid'] ] ?? null;
			if ( isset( $row['feedback'] ) && is_string( $feedback ) && '' !== $feedback ) {
				$row['feedback'] = $feedback;
			}
			$options[] = $row;
		}
		$text        = is_string( $texts['text'] ?? null ) && '' !== $texts['text'] && self::marker_set( $texts['text'] ) === self::marker_set( $this->text ) ? $texts['text'] : $this->text;
		$explanation = is_string( $texts['explanation'] ?? null ) && '' !== $texts['explanation'] ? $texts['explanation'] : $this->explanation;
		$meta        = $this->meta;
		foreach ( array( 'low', 'high', 'hint', 'unit' ) as $end ) {
			$label = $labels[ '_' . $end ] ?? null;
			if ( isset( $meta[ $end ] ) && is_string( $label ) && '' !== $label ) {
				$meta[ $end ] = $label;
			}
		}
		$case = $labels['_stimulus'] ?? null;
		if ( isset( $meta['stimulus'] ) && is_array( $meta['stimulus'] ) && is_string( $case ) && '' !== $case ) {
			$meta['stimulus']['text'] = $case;
		}
		return new self( $this->type, $this->points, $text, $explanation, $options, $this->gaps, $this->exact, $meta );
	}

	public static function marker_set( string $text ): array {
		$set = array_values( array_unique( QuestionParser::markers( $text ) ) );
		sort( $set );
		return $set;
	}

	public static function texts_json( array $texts ): string {
		return (string) wp_json_encode(
			array(
				'v'           => self::FORMAT,
				'text'        => (string) ( $texts['text'] ?? '' ),
				'explanation' => (string) ( $texts['explanation'] ?? '' ),
				'labels'      => (object) ( is_array( $texts['labels'] ?? null ) ? $texts['labels'] : array() ),
			),
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
	}

	public static function texts_from_json( string $json ): array {
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) ) {
			return array();
		}
		$labels = array();
		foreach ( (array) ( $data['labels'] ?? array() ) as $uuid => $label ) {
			if ( is_scalar( $label ) ) {
				$labels[ (string) $uuid ] = (string) $label;
			}
		}
		return array(
			'text'        => is_string( $data['text'] ?? null ) ? $data['text'] : '',
			'explanation' => is_string( $data['explanation'] ?? null ) ? $data['explanation'] : '',
			'labels'      => $labels,
		);
	}

	public static function texts_of_post( array $t ): array {
		$labels = array();
		foreach ( array( 'options', 'targets' ) as $field ) {
			foreach ( (array) ( $t[ $field ] ?? array() ) as $uuid => $label ) {
				$labels[ (string) $uuid ] = (string) $label;
			}
		}
		foreach ( array( 'low', 'high', 'hint', 'unit' ) as $end ) {
			if ( isset( $t[ $end ] ) && is_string( $t[ $end ] ) && '' !== $t[ $end ] ) {
				$labels[ '_' . $end ] = $t[ $end ];
			}
		}
		foreach ( (array) ( $t['feedback'] ?? array() ) as $uuid => $feedback ) {
			if ( is_string( $feedback ) && '' !== $feedback ) {
				$labels[ 'fb:' . (string) $uuid ] = $feedback;
			}
		}
		if ( isset( $t['stimulus'] ) && is_string( $t['stimulus'] ) && '' !== $t['stimulus'] ) {
			$labels['_stimulus'] = $t['stimulus'];
		}
		return array(
			'text'        => (string) ( $t['text'] ?? '' ),
			'explanation' => (string) ( $t['explanation'] ?? '' ),
			'labels'      => $labels,
		);
	}

	public function to_array(): array {
		return array(
			'text'    => $this->text,
			'options' => array_values( $this->options ),
			'gaps'    => array_values( $this->gaps ),
		);
	}
}
