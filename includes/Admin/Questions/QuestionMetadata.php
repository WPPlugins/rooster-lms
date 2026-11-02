<?php

namespace RoosterLMS\Admin\Questions;

use RoosterLMS\Assessment\QuestionParser;

defined( 'ABSPATH' ) || exit;

final class QuestionMetadata {

	public const TYPES = array( 'text', 'number', 'select', 'checkbox' );

	public const TEXT_MAX = 500;

	private static ?array $fields = null;

	public static function fields(): array {
		if ( null !== self::$fields ) {
			return self::$fields;
		}
		$raw  = apply_filters( 'rooster_lms_question_metadata_fields', array() );
		$out  = array();
		$seen = array();
		foreach ( is_array( $raw ) ? $raw : array() as $field ) {
			$field = is_array( $field ) ? self::descriptor( $field ) : null;
			if ( null === $field || isset( $seen[ $field['key'] ] ) ) {
				continue;
			}
			$seen[ $field['key'] ] = true;
			$out[]                 = $field;
		}
		self::$fields = $out;
		return $out;
	}

	public static function forget(): void {
		self::$fields = null;
	}

	public static function descriptor( array $field ): ?array {
		$key   = is_string( $field['key'] ?? null ) ? $field['key'] : '';
		$label = is_string( $field['label'] ?? null ) ? trim( wp_strip_all_tags( $field['label'] ) ) : '';
		$type  = is_string( $field['type'] ?? null ) ? $field['type'] : '';
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{0,63}$/', $key ) || '' === $label || ! in_array( $type, self::TYPES, true ) ) {
			return null;
		}
		$options = array();
		foreach ( (array) ( $field['options'] ?? array() ) as $option ) {
			if ( is_array( $option ) && is_scalar( $option['value'] ?? null ) ) {
				$options[] = array(
					'value' => (string) $option['value'],
					'label' => is_string( $option['label'] ?? null ) ? wp_strip_all_tags( $option['label'] ) : (string) $option['value'],
				);
			}
		}
		if ( 'select' === $type && array() === $options ) {
			return null;
		}
		$num = static fn( $v ): ?float => is_numeric( $v ) ? (float) $v : null;
		return array(
			'key'     => $key,
			'label'   => $label,
			'type'    => $type,
			'options' => 'select' === $type ? $options : array(),
			'help'    => is_string( $field['help'] ?? null ) ? wp_strip_all_tags( $field['help'] ) : '',
			'min'     => 'number' === $type ? $num( $field['min'] ?? null ) : null,
			'max'     => 'number' === $type ? $num( $field['max'] ?? null ) : null,
			'step'    => 'number' === $type ? $num( $field['step'] ?? null ) : null,
		);
	}

	public static function clean( $extra, ?array $fields = null ): array {
		$out = QuestionParser::extra( $extra );
		foreach ( $fields ?? self::fields() as $field ) {
			$key = (string) $field['key'];
			if ( ! array_key_exists( $key, $out ) ) {
				continue;
			}
			$value = self::value( $field, $out[ $key ] );
			if ( null === $value ) {
				unset( $out[ $key ] );
			} else {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	private static function value( array $field, $value ) {
		switch ( $field['type'] ) {
			case 'number':
				if ( ! is_numeric( $value ) ) {
					return null;
				}
				$n = (float) $value;
				if ( ( null !== $field['min'] && $n < $field['min'] ) || ( null !== $field['max'] && $n > $field['max'] ) ) {
					return null;
				}
				return $n;
			case 'select':
				return is_scalar( $value ) && in_array( (string) $value, array_column( (array) $field['options'], 'value' ), true ) ? (string) $value : null;
			case 'checkbox':
				return true === $value || 1 === $value || '1' === $value ? true : null;
			default:
				$text = is_scalar( $value ) ? mb_substr( trim( sanitize_text_field( (string) $value ) ), 0, self::TEXT_MAX ) : '';
				return '' !== $text ? $text : null;
		}
	}
}
