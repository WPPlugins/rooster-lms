<?php

namespace Rooster\Blocks\Elementor;

defined( 'ABSPATH' ) || exit;

final class ControlMap {

	public const SKIPPED = array( 'align', 'style', 'className', 'lock', 'metadata', 'anchor', 'backgroundColor', 'textColor', 'linkColor', 'gradient', 'fontSize', 'fontFamily', 'borderColor' );

	public const TYPES = array( 'switcher', 'number', 'select', 'select2', 'text', 'textarea', 'color', 'repeater' );

	public const MAX_ITEMS = 500;

	public static function short( string $block ): string {
		$at = strpos( $block, '/' );
		return false === $at ? $block : substr( $block, $at + 1 );
	}

	public static function groups( string $block, array $rules ): array {
		$out = array();
		foreach ( (array) ( $rules['groups'] ?? array() ) as $group => $members ) {
			if ( in_array( $block, (array) $members, true ) || in_array( self::short( $block ), (array) $members, true ) ) {
				$out[] = (string) $group;
			}
		}
		return $out;
	}

	private static function keys( string $block, string $name, array $rules ): array {
		$keys = array( $name, '*.' . $name );
		foreach ( self::groups( $block, $rules ) as $group ) {
			$keys[] = $group . ':' . $name;
		}
		$keys[] = self::short( $block ) . '.' . $name;
		$keys[] = $block . '.' . $name;
		return array_values( array_unique( $keys ) );
	}

	public static function spec( string $block, string $key, array $labels, array $rules = array() ): array {
		$out = array();
		foreach ( self::keys( $block, $key, $rules ) as $at ) {
			if ( ! array_key_exists( $at, $labels ) ) {
				continue;
			}
			$entry = $labels[ $at ];
			$out   = array_merge( $out, is_array( $entry ) ? $entry : array( 'label' => (string) $entry ) );
		}
		return $out;
	}

	private static function value_label( string $block, string $value, array $spec, array $labels, array $rules ): string {
		if ( isset( $spec['options'][ $value ] ) ) {
			return (string) $spec['options'][ $value ];
		}
		foreach ( array_reverse( self::keys( $block, $value, $rules ) ) as $at ) {
			if ( '*.' . $value === $at ) {
				continue;
			}
			if ( isset( $labels[ $at ] ) && is_string( $labels[ $at ] ) ) {
				return $labels[ $at ];
			}
		}
		return $value;
	}

	public static function label_from_key( string $key ): string {
		$words = (string) preg_replace( '/([a-z0-9])([A-Z])/', '$1 $2', $key );
		$words = str_replace( array( '_', '-' ), ' ', $words );
		return ucfirst( strtolower( trim( $words ) ) );
	}

	public static function labels( array $rules ): array {
		$labels = $rules['labels'] ?? array();
		if ( is_callable( $labels ) ) {
			$labels = call_user_func( $labels );
		}
		return is_array( $labels ) ? $labels : array();
	}

	public static function controls( string $block, array $attributes, array $rules = array() ): array {
		$labels = self::labels( $rules );
		$skip   = array_merge( self::SKIPPED, array_map( 'strval', (array) ( $rules['skip'] ?? array() ) ) );
		$out    = array();
		foreach ( $attributes as $key => $schema ) {
			$key = (string) $key;
			if ( in_array( $key, $skip, true ) || ! is_array( $schema ) ) {
				continue;
			}
			$spec    = self::spec( $block, $key, $labels, $rules );
			$control = self::describe( $block, $key, $schema, $spec, $labels, $rules );
			if ( null !== $control && isset( $rules['describe'] ) && is_callable( $rules['describe'] ) ) {
				$control = call_user_func( $rules['describe'], $control, $block, $attributes );
			}
			if ( is_array( $control ) && in_array( $control['type'] ?? '', self::TYPES, true ) ) {
				$out[] = $control;
			}
		}
		return $out;
	}

	private static function describe( string $block, string $key, array $schema, array $spec, array $labels, array $rules ): ?array {
		$force = (string) ( $spec['type'] ?? '' );
		if ( 'skip' === $force || ( is_array( $schema['type'] ?? null ) && '' === $force ) ) {
			return null;
		}
		$type    = is_string( $schema['type'] ?? null ) ? $schema['type'] : 'string';
		$default = $schema['default'] ?? null;
		$numeric = 'number' === $type || 'integer' === $type;
		$control = array(
			'key'     => $key,
			'label'   => isset( $spec['label'] ) ? (string) $spec['label'] : self::label_from_key( $key ),
			'default' => $default,
		);
		foreach ( array( 'help', 'condition', 'section', 'order', 'sanitize' ) as $extra ) {
			if ( isset( $spec[ $extra ] ) ) {
				$control[ $extra ] = $spec[ $extra ];
			}
		}
		if ( 'color' === $force ) {
			$control['type']    = 'color';
			$control['default'] = is_scalar( $default ) ? (string) $default : '';
			return $control;
		}
		if ( 'repeater' === $force ) {
			$properties = $schema['items']['properties'] ?? null;
			if ( 'array' !== $type || ! is_array( $properties ) ) {
				return null;
			}
			$control['type']    = 'repeater';
			$control['default'] = array();
			$control['fields']  = self::fields( $block, $properties, (array) ( $spec['fields'] ?? array() ), $labels, $rules );
			return array() === $control['fields'] ? null : $control;
		}
		if ( isset( $spec['source'] ) || ( ! empty( $spec['multiple'] ) && isset( $spec['options'] ) ) ) {
			$control['type']     = 'select2';
			$control['multiple'] = ! empty( $spec['multiple'] );
			foreach ( array( 'source', 'post_type', 'taxonomy', 'zero', 'options' ) as $extra ) {
				if ( isset( $spec[ $extra ] ) ) {
					$control[ $extra ] = $spec[ $extra ];
				}
			}
			if ( $control['multiple'] ) {
				$control['out']     = isset( $spec['out'] ) ? (string) $spec['out'] : ( 'array' === $type ? 'array' : 'csv' );
				$control['default'] = array();
			} else {
				$control['value']   = $numeric ? 'id' : 'key';
				$control['default'] = $numeric ? (string) (int) $default : ( is_scalar( $default ) ? (string) $default : '' );
			}
			return $control;
		}
		if ( 'boolean' === $type ) {
			$control['type']    = 'switcher';
			$control['default'] = ! empty( $default ) ? 'yes' : '';
			return $control;
		}
		if ( $numeric && is_array( $schema['enum'] ?? null ) ) {
			$control['type']    = 'select';
			$control['cast']    = 'int';
			$control['options'] = array();
			foreach ( $schema['enum'] as $value ) {
				$control['options'][ (string) $value ] = self::value_label( $block, (string) $value, $spec, $labels, $rules );
			}
			$control['default'] = (string) $default;
			return $control;
		}
		if ( $numeric ) {
			$control['type'] = 'number';
			$control['min']  = isset( $spec['min'] ) ? (int) $spec['min'] : 0;
			if ( isset( $spec['max'] ) ) {
				$control['max'] = (int) $spec['max'];
			}
			return $control;
		}
		if ( 'string' === $type && ( is_array( $schema['enum'] ?? null ) || isset( $spec['options'] ) ) ) {
			$values = is_array( $schema['enum'] ?? null ) ? array_map( 'strval', $schema['enum'] ) : array_map( 'strval', array_keys( (array) $spec['options'] ) );
			$control['type']    = 'select';
			$control['options'] = array();
			foreach ( $values as $value ) {
				$control['options'][ $value ] = self::value_label( $block, $value, $spec, $labels, $rules );
			}
			$control['default'] = is_scalar( $default ) ? (string) $default : '';
			return $control;
		}
		if ( 'string' === $type ) {
			$control['type']    = 'textarea' === $force ? 'textarea' : 'text';
			$control['default'] = is_scalar( $default ) ? (string) $default : '';
			return $control;
		}
		return null;
	}

	private static function fields( string $block, array $properties, array $fields, array $labels, array $rules ): array {
		$out = array();
		foreach ( $properties as $key => $schema ) {
			$key = (string) $key;
			if ( ! is_array( $schema ) || ! in_array( $schema['type'] ?? '', array( 'number', 'integer', 'string', 'boolean' ), true ) ) {
				continue;
			}
			$spec  = array_merge( self::spec( $block, $key, $labels, $rules ), is_array( $fields[ $key ] ?? null ) ? $fields[ $key ] : array() );
			$field = self::describe( $block, $key, $schema, $spec, $labels, $rules );
			if ( null === $field || in_array( $field['type'], array( 'repeater', 'color' ), true ) || ! empty( $field['multiple'] ) ) {
				continue;
			}
			if ( 'number' === $field['type'] && ! isset( $schema['default'] ) ) {
				$field['default'] = $field['min'];
			}
			unset( $field['section'], $field['order'] );
			$out[] = $field;
		}
		return $out;
	}

	public static function sections( array $controls, array $sections ): array {
		$out = array();
		foreach ( $sections as $key => $label ) {
			$out[ (string) $key ] = array(
				'label'    => (string) $label,
				'controls' => array(),
			);
		}
		$first = (string) array_key_first( $out );
		$place = array();
		foreach ( $controls as $i => $control ) {
			$section = isset( $control['section'] ) && '' !== $control['section'] ? (string) $control['section'] : $first;
			if ( ! isset( $out[ $section ] ) ) {
				$out[ $section ] = array(
					'label'    => self::label_from_key( $section ),
					'controls' => array(),
				);
			}
			$place[ $section ][] = array( isset( $control['order'] ) ? (int) $control['order'] : PHP_INT_MAX, $i, $control );
		}
		foreach ( $place as $section => $list ) {
			usort( $list, static fn( array $a, array $b ): int => array( $a[0], $a[1] ) <=> array( $b[0], $b[1] ) );
			$out[ $section ]['controls'] = array_column( $list, 2 );
		}
		return $out;
	}

	public static function attrs( string $block, array $attributes, array $settings, array $rules = array() ): array {
		$out = array();
		foreach ( self::controls( $block, $attributes, $rules ) as $control ) {
			$key = (string) $control['key'];
			if ( ! array_key_exists( $key, $settings ) ) {
				continue;
			}
			$value = self::value( $control, $settings[ $key ] );
			if ( null !== $value ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	public static function value( array $control, $value ) {
		if ( isset( $control['sanitize'] ) && is_callable( $control['sanitize'] ) ) {
			return call_user_func( $control['sanitize'], $value );
		}
		switch ( $control['type'] ) {
			case 'switcher':
				return 'yes' === $value || true === $value || '1' === $value || 1 === $value;
			case 'number':
				if ( ! is_numeric( $value ) ) {
					return null;
				}
				$n = (int) $value;
				$n = isset( $control['min'] ) ? max( (int) $control['min'], $n ) : $n;
				return isset( $control['max'] ) ? min( (int) $control['max'], $n ) : $n;
			case 'select':
				if ( ( is_string( $value ) || is_int( $value ) ) && isset( $control['options'][ (string) $value ] ) ) {
					return 'int' === ( $control['cast'] ?? '' ) ? (int) $value : (string) $value;
				}
				return null;
			case 'select2':
				return self::picked( $control, $value );
			case 'color':
				return is_string( $value ) ? sanitize_hex_color( $value ) : null;
			case 'repeater':
				return self::rows( $control, $value );
			case 'textarea':
				return is_scalar( $value ) ? sanitize_textarea_field( (string) $value ) : null;
			default:
				return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : null;
		}
	}

	private static function picked( array $control, $value ) {
		if ( empty( $control['multiple'] ) ) {
			if ( 'key' === ( $control['value'] ?? 'id' ) ) {
				return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : null;
			}
			return is_numeric( $value ) ? max( 0, (int) $value ) : null;
		}
		$list = is_array( $value ) ? $value : ( is_string( $value ) ? explode( ',', $value ) : array() );
		$keep = array();
		foreach ( $list as $one ) {
			if ( ! is_scalar( $one ) ) {
				continue;
			}
			$one = trim( (string) $one );
			if ( isset( $control['options'] ) ) {
				if ( isset( $control['options'][ $one ] ) && ! in_array( $one, $keep, true ) ) {
					$keep[] = $one;
				}
			} elseif ( ctype_digit( $one ) && (int) $one > 0 && ! in_array( (int) $one, $keep, true ) ) {
				$keep[] = (int) $one;
			}
		}
		return 'array' === ( $control['out'] ?? 'csv' ) ? $keep : implode( ',', $keep );
	}

	private static function rows( array $control, $value ): array {
		$rows = array();
		foreach ( is_array( $value ) ? $value : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$item = array();
			foreach ( (array) ( $control['fields'] ?? array() ) as $field ) {
				$one = array_key_exists( $field['key'], $row ) ? self::value( $field, $row[ $field['key'] ] ) : null;
				if ( null === $one ) {
					$one = self::value( $field, $field['default'] );
				}
				$item[ $field['key'] ] = $one;
			}
			$rows[] = $item;
		}
		return $rows;
	}
}
