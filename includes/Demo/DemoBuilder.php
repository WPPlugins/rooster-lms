<?php

namespace RoosterLMS\Demo;

defined( 'ABSPATH' ) || exit;

final class DemoBuilder {

	private const PLAIN = array( 'points', 'interactive', 'hint', 'explanation', 'answers', 'number', 'fold', 'partial', 'timeLimit', 'required', 'self', 'unitLabel', 'slider', 'nps', 'many', 'scale', 'lowLabel', 'highLabel', 'gapSelect', 'gapExtra', 'passage' );

	public static function quiz( array $lesson, int $image, array $contents ): string {
		$blocks = array();
		if ( ! empty( $lesson['stimulus'] ) ) {
			$blocks[] = self::block(
				'stimulus',
				array(
					'uuid' => wp_generate_uuid4(),
					'text' => '<p>' . esc_html( (string) $lesson['stimulus'] ) . '</p>',
				)
			);
		}
		foreach ( (array) ( $lesson['questions'] ?? array() ) as $spec ) {
			$attrs = self::question( $spec, $image, $contents );
			if ( null !== $attrs ) {
				$blocks[] = self::block( 'question', $attrs );
			}
		}
		return implode( "\n\n", $blocks );
	}

	public static function question( array $spec, int $image, array $contents ): ?array {
		$type  = (string) $spec['qtype'];
		$attrs = array(
			'uuid'  => wp_generate_uuid4(),
			'qtype' => $type,
			'text'  => (string) ( $spec['text'] ?? '' ),
		);
		foreach ( self::PLAIN as $key ) {
			if ( array_key_exists( $key, $spec ) ) {
				$attrs[ $key ] = $spec[ $key ];
			}
		}
		if ( ! empty( $spec['image'] ) ) {
			if ( $image <= 0 && in_array( $type, array( 'hotspot', 'label' ), true ) ) {
				return null;
			}
			if ( $image > 0 ) {
				$attrs['image'] = $image;
			}
		}
		if ( isset( $spec['options'] ) ) {
			$attrs['options'] = array();
			foreach ( $spec['options'] as $option ) {
				$row = array(
					'uuid'    => wp_generate_uuid4(),
					'label'   => (string) $option[0],
					'correct' => ! empty( $option[1] ),
				);
				if ( '' !== (string) ( $option[2] ?? '' ) ) {
					$row['feedback'] = (string) $option[2];
				}
				$attrs['options'][] = $row;
			}
		}
		if ( isset( $spec['pairs'] ) ) {
			$attrs['pairs'] = array();
			foreach ( $spec['pairs'] as $pair ) {
				$attrs['pairs'][] = array(
					'uuid'       => wp_generate_uuid4(),
					'label'      => (string) $pair[0],
					'matchUuid'  => wp_generate_uuid4(),
					'matchLabel' => (string) $pair[1],
				);
			}
		}
		if ( isset( $spec['gaps'] ) ) {
			$attrs['gaps'] = array();
			foreach ( $spec['gaps'] as $gap ) {
				$attrs['gaps'][] = array(
					'uuid'    => wp_generate_uuid4(),
					'answers' => array_values( (array) ( $gap['answers'] ?? array() ) ),
					'number'  => $gap['number'] ?? null,
				);
			}
		}
		if ( isset( $spec['zones'] ) ) {
			$attrs['zones'] = array();
			foreach ( $spec['zones'] as $zone ) {
				$row = array(
					'uuid'   => wp_generate_uuid4(),
					'shape'  => (string) $zone['shape'],
					'coords' => array_values( $zone['coords'] ),
				);
				if ( 'label' === $type ) {
					$row['matchUuid']  = wp_generate_uuid4();
					$row['matchLabel'] = (string) $zone['match'];
				} else {
					$row['label'] = (string) $zone['label'];
					if ( ! empty( $zone['correct'] ) ) {
						$row['correct'] = true;
					}
				}
				$attrs['zones'][] = $row;
			}
		}
		if ( 'h5p' === $type ) {
			$content = (int) ( $contents[ (string) ( $spec['h5p'] ?? '' ) ] ?? 0 );
			if ( $content <= 0 ) {
				return null;
			}
			$attrs['h5pContent'] = $content;
		}
		return $attrs;
	}

	private static function block( string $name, array $attrs ): string {
		return serialize_block(
			array(
				'blockName'    => 'rooster-lms/' . $name,
				'attrs'        => $attrs,
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);
	}
}
