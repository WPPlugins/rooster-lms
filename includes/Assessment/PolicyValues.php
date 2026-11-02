<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;

defined( 'ABSPATH' ) || exit;

final class PolicyValues {

	public const FIELDS = array( 'delivery', 'allow_back', 'timed', 'question_time_sec', 'time_factor', 'disclosure', 'review', 'max_attempts', 'retake_after_pass', 'window', 'sealed_progress' );

	public const ORG_FIELDS = array( 'allow_back', 'timed', 'time_factor', 'disclosure', 'review', 'max_attempts', 'retake_after_pass', 'window', 'sealed_progress' );

	public const QUESTION_TIME_MIN = 5;

	public const QUESTION_TIME_MAX = 3600;

	public const FACTOR_MAX = 1000;

	public const EXTRA_LOCKS_KEY = '_locks';

	public const EXTRA_TYPES = array( 'bool', 'int', 'float', 'enum', 'set' );

	public const LEVEL_SLUGS = array( 'quiz', 'placement', 'org_all', 'org', 'cohort_all', 'cohort' );

	public const KEY_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/';

	private static ?array $extra_fields = null;

	private static ?array $extra_defaults = null;

	public function __construct(
		public readonly ?Delivery $delivery = null,
		public readonly ?bool $allow_back = null,
		public readonly ?bool $timed = null,
		public readonly ?int $question_time_sec = null,
		public readonly ?int $time_factor = null,
		public readonly ?Disclosure $disclosure = null,
		public readonly ?ReviewMode $review = null,
		public readonly ?int $max_attempts = null,
		public readonly ?bool $retake_after_pass = null,
		public readonly ?AssessmentWindow $window = null,
		public readonly ?SealedProgress $sealed_progress = null,
		public readonly array $extra = array(),
		public readonly array $extra_locks = array(),
		public readonly array $kept = array()
	) {}

	public static function from_json( ?string $json ): self {
		$data = is_string( $json ) && '' !== $json ? json_decode( $json, true ) : null;
		return self::from_array( is_array( $data ) ? $data : array() );
	}

	public static function from_array( array $a, bool $strict = false ): self {
		$out = array();
		foreach ( self::FIELDS as $field ) {
			if ( ! array_key_exists( $field, $a ) || null === $a[ $field ] ) {
				$out[ $field ] = null;
				continue;
			}
			$value         = self::parse( $field, $a[ $field ] );
			$out[ $field ] = $value;
			if ( null === $value && $strict ) {
				self::bad_value( $field );
			}
		}
		$fields = self::extra_fields();
		$extra  = array();
		foreach ( $fields as $key => $descriptor ) {
			if ( ! array_key_exists( $key, $a ) || null === $a[ $key ] ) {
				continue;
			}
			$value = self::parse_extra( $descriptor, $a[ $key ] );
			if ( null === $value ) {
				if ( $strict ) {
					self::bad_value( $key );
				}
				continue;
			}
			$extra[ $key ] = $value;
		}
		$locks = array();
		foreach ( is_array( $a[ self::EXTRA_LOCKS_KEY ] ?? null ) ? $a[ self::EXTRA_LOCKS_KEY ] : array() as $key ) {
			if ( is_string( $key ) && 1 === preg_match( self::KEY_PATTERN, $key ) && ! in_array( $key, self::FIELDS, true ) ) {
				$locks[ $key ] = $key;
			}
		}
		$kept = array();
		foreach ( $a as $key => $value ) {
			if ( is_string( $key ) && null !== $value && ! isset( $fields[ $key ] ) && ! in_array( $key, self::FIELDS, true ) && 1 === preg_match( self::KEY_PATTERN, $key ) ) {
				$kept[ $key ] = $value;
			}
		}
		ksort( $locks );
		$out['extra']       = $extra;
		$out['extra_locks'] = array_values( $locks );
		$out['kept']        = $kept;
		return new self( ...$out );
	}

	public function to_json(): string {
		$out = $this->to_array( false );
		if ( array() !== $this->extra_locks ) {
			$out[ self::EXTRA_LOCKS_KEY ] = $this->extra_locks;
		}
		return (string) wp_json_encode( (object) $out, JSON_UNESCAPED_SLASHES );
	}

	public function to_array( bool $all = true ): array {
		$out = array();
		foreach ( self::FIELDS as $field ) {
			$value = $this->{$field};
			if ( null === $value && ! $all ) {
				continue;
			}
			$out[ $field ] = self::export( $value );
		}
		foreach ( array_keys( self::extra_fields() ) as $key ) {
			if ( isset( $this->extra[ $key ] ) || $all ) {
				$out[ $key ] = $this->extra[ $key ] ?? null;
			}
		}
		foreach ( $this->kept as $key => $value ) {
			if ( ! array_key_exists( $key, $out ) ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	public function over( PolicyValues $base ): self {
		$out = array();
		foreach ( self::FIELDS as $field ) {
			$out[ $field ] = $this->{$field} ?? $base->{$field};
		}
		$out['extra']       = array_merge( $base->extra, $this->extra );
		$out['extra_locks'] = $this->extra_locks;
		$out['kept']        = array_merge( $base->kept, $this->kept );
		return new self( ...$out );
	}

	public function only( array $fields ): self {
		$out = array();
		foreach ( self::FIELDS as $field ) {
			$out[ $field ] = in_array( $field, $fields, true ) ? $this->{$field} : null;
		}
		$out['extra'] = array_intersect_key( $this->extra, array_flip( array_map( 'strval', $fields ) ) );
		return new self( ...$out );
	}

	public function at_level( PolicyLevel $level ): self {
		$allowed = self::extras_at( $level );
		if ( count( array_intersect_key( $this->extra, array_flip( $allowed ) ) ) === count( $this->extra ) ) {
			return $this;
		}
		$out = array();
		foreach ( self::FIELDS as $field ) {
			$out[ $field ] = $this->{$field};
		}
		$out['extra']       = array_intersect_key( $this->extra, array_flip( $allowed ) );
		$out['extra_locks'] = $this->extra_locks;
		$out['kept']        = $this->kept;
		return new self( ...$out );
	}

	public function set_fields(): array {
		$out = array();
		foreach ( self::FIELDS as $field ) {
			if ( null !== $this->{$field} ) {
				$out[] = $field;
			}
		}
		foreach ( array_keys( $this->extra ) as $key ) {
			$out[] = (string) $key;
		}
		return $out;
	}

	public function is_empty(): bool {
		return array() === $this->set_fields() && array() === $this->extra_locks && array() === $this->kept;
	}

	public function equals( PolicyValues $other ): bool {
		return $this->to_array() === $other->to_array() && $this->extra_locks === $other->extra_locks;
	}

	public function extra( string $key ): mixed {
		return $this->extra[ $key ] ?? null;
	}

	public static function lock_bit( string $field ): int {
		$i = array_search( $field, self::FIELDS, true );
		return false === $i ? 0 : 1 << (int) $i;
	}

	public static function locked_fields( int $locks ): array {
		$out = array();
		foreach ( self::FIELDS as $i => $field ) {
			if ( 0 !== ( $locks & ( 1 << $i ) ) ) {
				$out[] = $field;
			}
		}
		return $out;
	}

	public static function lock_mask( array $fields ): int {
		$mask = 0;
		foreach ( $fields as $field ) {
			$mask |= self::lock_bit( (string) $field );
		}
		return $mask;
	}

	public static function extra_fields(): array {
		if ( null !== self::$extra_fields ) {
			return self::$extra_fields;
		}
		self::$extra_fields = array();
		$raw = apply_filters( 'rooster_lms_policy_fields', array() );
		foreach ( is_array( $raw ) ? $raw : array() as $candidate ) {
			$field = self::descriptor( $candidate );
			if ( null !== $field && ! isset( self::$extra_fields[ $field['key'] ] ) ) {
				self::$extra_fields[ $field['key'] ] = $field;
			}
		}
		$defaults = array();
		foreach ( self::$extra_fields as $key => $field ) {
			$defaults[ $key ] = $field['default'];
		}
		$given = apply_filters( 'rooster_lms_policy_defaults', $defaults );
		if ( is_array( $given ) ) {
			foreach ( self::$extra_fields as $key => $field ) {
				if ( array_key_exists( $key, $given ) ) {
					self::$extra_fields[ $key ]['default'] = null === $given[ $key ] ? null : ( self::parse_extra( $field, $given[ $key ] ) ?? $field['default'] );
				}
			}
		}
		return self::$extra_fields;
	}

	public static function extra_defaults(): array {
		if ( null === self::$extra_defaults ) {
			self::$extra_defaults = array();
			foreach ( self::extra_fields() as $key => $field ) {
				self::$extra_defaults[ $key ] = $field['default'];
			}
		}
		return self::$extra_defaults;
	}

	public static function extras_at( PolicyLevel $level ): array {
		$out = array();
		foreach ( self::extra_fields() as $key => $field ) {
			if ( in_array( $level->slug(), $field['levels'], true ) ) {
				$out[] = $key;
			}
		}
		return $out;
	}

	public static function is_field( string $key ): bool {
		return in_array( $key, self::FIELDS, true ) || isset( self::extra_fields()[ $key ] );
	}

	public static function forget_fields(): void {
		self::$extra_fields   = null;
		self::$extra_defaults = null;
	}

	private static function descriptor( $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$key  = $raw['key'] ?? null;
		$type = $raw['type'] ?? null;
		if ( ! is_string( $key ) || 1 !== preg_match( self::KEY_PATTERN, $key ) || in_array( $key, self::FIELDS, true ) || ! is_string( $type ) || ! in_array( $type, self::EXTRA_TYPES, true ) ) {
			return null;
		}
		$values = array();
		$labels = array();
		if ( 'enum' === $type || 'set' === $type ) {
			foreach ( is_array( $raw['values'] ?? null ) ? $raw['values'] : array() as $value ) {
				if ( is_string( $value ) && '' !== $value && strlen( $value ) <= 64 && ! in_array( $value, $values, true ) ) {
					$values[] = $value;
				}
			}
			if ( array() === $values ) {
				return null;
			}
			foreach ( is_array( $raw['labels'] ?? null ) ? $raw['labels'] : array() as $value => $label ) {
				if ( in_array( (string) $value, $values, true ) && is_string( $label ) && '' !== $label ) {
					$labels[ (string) $value ] = $label;
				}
			}
		}
		$min = null;
		$max = null;
		if ( 'int' === $type || 'float' === $type ) {
			$min = isset( $raw['min'] ) && is_numeric( $raw['min'] ) ? ( 'int' === $type ? (int) $raw['min'] : (float) $raw['min'] ) : null;
			$max = isset( $raw['max'] ) && is_numeric( $raw['max'] ) ? ( 'int' === $type ? (int) $raw['max'] : (float) $raw['max'] ) : null;
			if ( null !== $min && null !== $max && $min > $max ) {
				return null;
			}
		}
		$levels = self::LEVEL_SLUGS;
		if ( array_key_exists( 'levels', $raw ) ) {
			$levels = array_values( array_intersect( self::LEVEL_SLUGS, is_array( $raw['levels'] ) ? array_map( 'strval', $raw['levels'] ) : array() ) );
			if ( array() === $levels ) {
				return null;
			}
		}
		$field            = array(
			'key'     => $key,
			'type'    => $type,
			'values'  => $values,
			'labels'  => $labels,
			'min'     => $min,
			'max'     => $max,
			'default' => null,
			'levels'  => $levels,
			'label'   => is_string( $raw['label'] ?? null ) && '' !== $raw['label'] ? $raw['label'] : $key,
			'help'    => is_string( $raw['help'] ?? null ) ? $raw['help'] : '',
			'hidden'  => true === ( $raw['hidden'] ?? false ),
			'group'   => is_string( $raw['group'] ?? null ) ? $raw['group'] : '',
		);
		$field['default'] = null === ( $raw['default'] ?? null ) ? null : self::parse_extra( $field, $raw['default'] );
		return $field;
	}

	public static function parse_extra( array $field, $value ) {
		switch ( $field['type'] ) {
			case 'bool':
				return is_bool( $value ) ? $value : ( in_array( $value, array( 0, 1, '0', '1' ), true ) ? (bool) (int) $value : null );
			case 'int':
				if ( is_string( $value ) && 1 === preg_match( '/^-?\d{1,9}$/', trim( $value ) ) ) {
					$value = (int) trim( $value );
				} elseif ( is_float( $value ) && floor( $value ) === $value && abs( $value ) < 1e9 ) {
					$value = (int) $value;
				}
				if ( ! is_int( $value ) ) {
					return null;
				}
				return self::in_range( $field, $value ) ? $value : null;
			case 'float':
				if ( is_bool( $value ) || ! is_numeric( $value ) ) {
					return null;
				}
				$number = round( (float) $value, 6 );
				return is_finite( $number ) && self::in_range( $field, $number ) ? $number : null;
			case 'enum':
				return is_string( $value ) && in_array( $value, $field['values'], true ) ? $value : null;
			case 'set':
				if ( ! is_array( $value ) ) {
					return null;
				}
				foreach ( $value as $item ) {
					if ( ! is_string( $item ) || ! in_array( $item, $field['values'], true ) ) {
						return null;
					}
				}
				return array_values( array_intersect( $field['values'], $value ) );
		}
		return null;
	}

	private static function in_range( array $field, int|float $number ): bool {
		return ( null === $field['min'] || $number >= $field['min'] ) && ( null === $field['max'] || $number <= $field['max'] );
	}

	private static function bad_value( string $field ): never {
		DomainError::raise(
			ErrorCode::INVALID,
			array(
				'reason' => 'bad_value',
				'field'  => $field,
			)
		);
	}

	private static function parse( string $field, $value ) {
		switch ( $field ) {
			case 'delivery':
				return self::enum_value( Delivery::class, $value );
			case 'disclosure':
				return self::enum_value( Disclosure::class, $value );
			case 'sealed_progress':
				return self::enum_value( SealedProgress::class, $value );
			case 'review':
				return is_string( $value ) ? ReviewMode::tryFrom( $value ) : null;
			case 'allow_back':
			case 'timed':
			case 'retake_after_pass':
				return is_bool( $value ) ? $value : ( in_array( $value, array( 0, 1, '0', '1' ), true ) ? (bool) (int) $value : null );
			case 'question_time_sec':
				$n = self::int_value( $value );
				return null !== $n && $n >= self::QUESTION_TIME_MIN && $n <= self::QUESTION_TIME_MAX ? $n : null;
			case 'time_factor':
				$n = self::int_value( $value );
				return null !== $n && ( 0 === $n || ( $n >= 100 && $n <= self::FACTOR_MAX ) ) ? $n : null;
			case 'max_attempts':
				$n = self::int_value( $value );
				return null !== $n && $n >= 0 && $n <= 65535 ? $n : null;
			case 'window':
				if ( ! is_array( $value ) ) {
					return null;
				}
				$window = AssessmentWindow::from_array( $value );
				$kind   = strtolower( (string) ( $value['kind'] ?? '' ) );
				if ( WindowKind::NONE === $window->kind && ! in_array( $kind, array( 'none', '0' ), true ) ) {
					return null;
				}
				return $window->is_valid() || 'window_order' === $window->problem() ? $window : null;
		}
		return null;
	}

	private static function enum_value( string $enum_class, $value ) {
		if ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) {
			return $enum_class::tryFrom( (int) $value );
		}
		return is_string( $value ) ? $enum_class::from_slug( strtolower( trim( $value ) ) ) : null;
	}

	private static function int_value( $value ): ?int {
		if ( is_int( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) && 1 === preg_match( '/^\d{1,6}$/', $value ) ) {
			return (int) $value;
		}
		if ( is_float( $value ) && floor( $value ) === $value ) {
			return (int) $value;
		}
		return null;
	}

	private static function export( $value ) {
		if ( $value instanceof AssessmentWindow ) {
			return $value->to_array();
		}
		if ( $value instanceof ReviewMode ) {
			return $value->value;
		}
		if ( $value instanceof \UnitEnum && method_exists( $value, 'slug' ) ) {
			return $value->slug();
		}
		return $value;
	}
}
