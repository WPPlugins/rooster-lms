<?php

namespace RoosterLMS\Orgs\Registration;

defined( 'ABSPATH' ) || exit;

final class FieldDef {

	public const CORE  = 'core';
	public const LEVEL = 'level';
	public const FIELD = 'field';

	public const OFF      = 'off';
	public const OPTIONAL = 'optional';
	public const REQUIRED = 'required';

	public const MODES = array( self::OFF, self::OPTIONAL, self::REQUIRED );

	public const CORES = array( 'first_name', 'last_name', 'email', 'job_role', 'also_at' );

	public const KINDS = array( 'text', 'number', 'date', 'select', 'yesno' );

	public const TEXT_MAX = 190;

	public const UNIQUE_MAX = 64;

	public const LABEL_MAX = 60;
	public const HELP_MAX  = 190;

	public const KEY_MAX = 32;

	public function __construct(
		public readonly string $entry,
		public readonly string $mode,
		public readonly string $core = '',
		public readonly int $type_id = 0,
		public readonly bool $depth_ref = false,
		public readonly bool $above = false,
		public readonly int $id = 0,
		public readonly string $origin = '',
		public readonly string $key = '',
		public readonly array $aka = array(),
		public readonly string $kind = '',
		public readonly string $label = '',
		public readonly string $help = '',
		public readonly bool $unique = false,
		public readonly int $max = self::TEXT_MAX,
		public readonly string $min_date = '',
		public readonly string $max_date = '',
		public readonly bool $ordered = false,
		public readonly int $onext = 1,
		public readonly array $opts = array(),
		public readonly string $display = ''
	) {}

	public static function core( string $core, string $mode ): self {
		if ( 'email' === $core ) {
			$mode = self::REQUIRED;
		} elseif ( 'also_at' === $core && self::REQUIRED === $mode ) {
			$mode = self::OPTIONAL;
		}
		return new self( self::CORE, $mode, $core );
	}

	public static function level( int $type_id, string $mode, bool $depth_ref = false, bool $above = false ): self {
		return new self( self::LEVEL, $mode, '', $type_id, $depth_ref, $above && self::REQUIRED === $mode );
	}

	public function with_mode( string $mode, ?bool $above = null ): self {
		if ( self::CORE === $this->entry ) {
			return self::core( $this->core, $mode );
		}
		$above = ( $above ?? $this->above ) && self::LEVEL === $this->entry && self::REQUIRED === $mode;
		return $this->copy(
			array(
				'mode'  => $mode,
				'above' => $above,
			)
		);
	}

	public function copy( array $changes ): self {
		$values = get_object_vars( $this );
		foreach ( $changes as $name => $value ) {
			if ( array_key_exists( $name, $values ) ) {
				$values[ $name ] = $value;
			}
		}
		return new self( ...$values );
	}

	public function asked(): bool {
		return self::OFF !== $this->mode;
	}

	public function required(): bool {
		return self::REQUIRED === $this->mode;
	}

	public function ref(): string {
		return match ( $this->entry ) {
			self::CORE => 'core:' . $this->core,
			self::LEVEL => ( $this->depth_ref ? 'depth:' : 'level:' ) . $this->type_id,
			default => 'field:' . $this->id,
		};
	}

	public function sheet_key(): string {
		return match ( $this->entry ) {
			self::CORE => $this->core,
			self::LEVEL => ( $this->depth_ref ? 'd' : 't' ) . $this->type_id,
			default => 'x' . $this->id,
		};
	}

	public function shown(): string {
		if ( self::CORE === $this->entry ) {
			return FieldSet::core_label( $this->core );
		}
		return '' !== $this->display ? $this->display : $this->label;
	}

	public function active_options(): array {
		return array_values( array_filter( $this->opts, static fn( array $o ): bool => empty( $o['retired'] ) ) );
	}

	public function to_array(): array {
		if ( self::CORE === $this->entry ) {
			return 'email' === $this->core ? array( 'core' => 'email' ) : array(
				'core' => $this->core,
				'mode' => $this->mode,
			);
		}
		if ( self::LEVEL === $this->entry ) {
			$out = array(
				( $this->depth_ref ? 'depth' : 'type' ) => $this->type_id,
				'mode'                                  => $this->mode,
			);
			if ( $this->above ) {
				$out['above'] = true;
			}
			return $out;
		}
		$out = array(
			'id'     => $this->id,
			'origin' => $this->origin,
			'key'    => $this->key,
			'aka'    => array_values( $this->aka ),
			'kind'   => $this->kind,
		);
		if ( 'text' === $this->kind ) {
			$out['max'] = $this->max;
		}
		if ( 'date' === $this->kind ) {
			if ( '' !== $this->min_date ) {
				$out['min'] = $this->min_date;
			}
			if ( '' !== $this->max_date ) {
				$out['max'] = $this->max_date;
			}
		}
		if ( $this->unique ) {
			$out['unique'] = true;
		}
		$out['label'] = $this->label;
		if ( '' !== $this->help ) {
			$out['help'] = $this->help;
		}
		$out['mode'] = $this->mode;
		if ( 'select' === $this->kind ) {
			if ( $this->ordered ) {
				$out['ordered'] = true;
			}
			$out['onext'] = $this->onext;
			$out['opts']  = array_values( $this->opts );
		}
		return $out;
	}
}
