<?php

namespace RoosterLMS\Orgs\Registration;

use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\ApparentRoot;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\OrgSettings;
use RoosterLMS\Orgs\UnitTypes;

defined( 'ABSPATH' ) || exit;

final class FieldSet {

	public const LEGACY = array( 'first_name', 'last_name', 'job_role', 'location' );

	public const PLACE_OPTIONAL = 'optional';
	public const PLACE_REQUIRED = 'required';

	public const CAP_FIELDS   = 20;
	public const CAP_OPTS     = 50;
	public const CAP_OPTS_ORG = 200;
	public const CAP_AKA      = 3;

	public const MAX_ID = 65535;

	private static ?\WeakMap $structure = null;

	private static ?\WeakMap $shown = null;

	public function __construct(
		public readonly array $entries,
		public readonly int $rev = 0,
		public readonly int $next = 1,
		public readonly string $place = self::PLACE_OPTIONAL,
		public readonly bool $stored = false,
		public readonly bool $multi_unit = false
	) {}

	public static function of( Org $org, string $lang = '' ): self {
		self::$shown ??= new \WeakMap();
		$memo = self::$shown[ $org->settings ] ?? array();
		if ( isset( $memo[ $lang ] ) ) {
			return $memo[ $lang ];
		}
		$set    = self::for_settings( $org->settings );
		$levels = UnitTypes::labels( $org, $lang );
		$texts  = $org->settings->reg_texts();
		if ( '' !== $lang && array() !== $texts ) {
			$texts = Services::strings()->translate_fields( TextObject::ORG, $org->id, $texts, $lang );
		}
		$out = array();
		foreach ( $set->entries as $def ) {
			if ( FieldDef::CORE === $def->entry ) {
				$out[] = $def;
			} elseif ( FieldDef::LEVEL === $def->entry ) {
				$out[] = $def->copy( array( 'display' => (string) ( $levels[ $def->type_id ][0] ?? '' ) ) );
			} else {
				$opts = array();
				foreach ( $def->opts as $opt ) {
					$opt['shown'] = (string) ( $texts[ 'regf_' . $def->id . '_o' . (int) $opt['id'] ] ?? $opt['label'] );
					$opts[]       = $opt;
				}
				$out[] = $def->copy(
					array(
						'display' => (string) ( $texts[ 'regf_' . $def->id . '_label' ] ?? $def->label ),
						'opts'    => $opts,
					)
				);
			}
		}
		$memo[ $lang ]                  = new self( $out, $set->rev, $set->next, $set->place, $set->stored, $set->multi_unit );
		self::$shown[ $org->settings ] = $memo;
		return $memo[ $lang ];
	}

	public static function for_settings( OrgSettings $settings ): self {
		self::$structure ??= new \WeakMap();
		if ( ! isset( self::$structure[ $settings ] ) ) {
			if ( null !== $settings->registration ) {
				$set = self::parse( $settings->registration, $settings );
			} elseif ( null !== $settings->legacy_required ) {
				$set = self::from_legacy( $settings->legacy_required, $settings );
			} else {
				$set = self::derived( $settings );
			}
			self::$structure[ $settings ] = $set;
		}
		return self::$structure[ $settings ];
	}

	public static function forget(): void {
		self::$structure = null;
		self::$shown     = null;
	}

	public static function derived( OrgSettings $settings ): self {
		return new self( self::defaults( $settings ), 0, 1, self::PLACE_OPTIONAL, false, $settings->multi_unit );
	}

	public static function from_legacy( array $required, OrgSettings $settings ): self {
		$required = array_map( static fn( $f ): string => 'specialty' === $f ? 'job_role' : (string) $f, $required );
		$out      = array();
		foreach ( self::defaults( $settings ) as $def ) {
			if ( FieldDef::CORE === $def->entry && in_array( $def->core, array( 'first_name', 'last_name', 'job_role' ), true ) ) {
				$def = FieldDef::core( $def->core, in_array( $def->core, $required, true ) ? FieldDef::REQUIRED : FieldDef::OPTIONAL );
			}
			$out[] = $def;
		}
		return new self( $out, 0, 1, in_array( 'location', $required, true ) ? self::PLACE_REQUIRED : self::PLACE_OPTIONAL, false, $settings->multi_unit );
	}

	public static function legacy_is_default( array $required ): bool {
		$required = array_values( array_intersect( self::LEGACY, array_map( static fn( $f ): string => 'specialty' === $f ? 'job_role' : (string) $f, $required ) ) );
		return array( 'first_name', 'last_name' ) === $required;
	}

	public static function parse( $raw, OrgSettings $settings ): self {
		if ( ! is_array( $raw ) || ! is_array( $raw['fields'] ?? null ) ) {
			return self::derived( $settings );
		}
		$types   = self::type_ids( $settings );
		$typed   = $settings->type_mode();
		$entries = array();
		$seen    = array();
		$next    = max( 1, (int) ( $raw['next'] ?? 1 ) );
		foreach ( $raw['fields'] as $item ) {
			$def = self::entry_of( $item, $types, $typed );
			if ( null === $def || isset( $seen[ $def->ref() ] ) ) {
				continue;
			}
			if ( FieldDef::FIELD === $def->entry ) {
				$next = max( $next, $def->id + 1 );
			}
			$seen[ $def->ref() ] = true;
			$entries[]           = $def;
		}
		$place = self::PLACE_REQUIRED === ( $raw['place'] ?? '' ) ? self::PLACE_REQUIRED : self::PLACE_OPTIONAL;
		return new self( self::insert_missing( $entries, self::defaults( $settings ) ), max( 0, (int) ( $raw['rev'] ?? 0 ) ), min( self::MAX_ID + 1, $next ), $place, true, $settings->multi_unit );
	}

	private static function entry_of( $item, array $types, bool $typed ): ?FieldDef {
		if ( ! is_array( $item ) ) {
			return null;
		}
		$mode = in_array( $item['mode'] ?? null, FieldDef::MODES, true ) ? (string) $item['mode'] : FieldDef::OPTIONAL;
		if ( isset( $item['core'] ) ) {
			return in_array( $item['core'], FieldDef::CORES, true ) ? FieldDef::core( (string) $item['core'], $mode ) : null;
		}
		if ( isset( $item['type'] ) || isset( $item['depth'] ) ) {
			$depth = isset( $item['depth'] );
			$id    = (int) ( $depth ? $item['depth'] : $item['type'] );
			if ( $depth === $typed || ! isset( $types[ $id ] ) ) {
				return null;
			}
			return FieldDef::level( $id, $mode, $depth, ! empty( $item['above'] ) );
		}
		if ( isset( $item['id'] ) ) {
			return self::field_of( $item, $mode );
		}
		return null;
	}

	public static function field_of( array $item, string $mode ): ?FieldDef {
		$id    = (int) ( $item['id'] ?? 0 );
		$kind  = (string) ( $item['kind'] ?? '' );
		$label = is_string( $item['label'] ?? null ) ? trim( $item['label'] ) : '';
		if ( $id < 1 || $id > self::MAX_ID || ! in_array( $kind, FieldDef::KINDS, true ) || '' === $label ) {
			return null;
		}
		$aka = array();
		foreach ( (array) ( $item['aka'] ?? array() ) as $old ) {
			if ( is_string( $old ) && 1 === preg_match( '/^[a-z0-9_]{1,32}$/', $old ) && ! in_array( $old, $aka, true ) ) {
				$aka[] = $old;
			}
		}
		$opts  = array();
		$onext = max( 1, (int) ( $item['onext'] ?? 1 ) );
		if ( 'select' === $kind ) {
			$ids = array();
			foreach ( (array) ( $item['opts'] ?? array() ) as $opt ) {
				$oid = is_array( $opt ) ? (int) ( $opt['id'] ?? 0 ) : 0;
				$lab = is_array( $opt ) && is_string( $opt['label'] ?? null ) ? trim( $opt['label'] ) : '';
				if ( $oid < 1 || $oid > self::MAX_ID || '' === $lab || isset( $ids[ $oid ] ) ) {
					continue;
				}
				$ids[ $oid ] = true;
				$row         = array(
					'id'     => $oid,
					'key'    => self::key_or( $opt['key'] ?? '', 'o' . $oid ),
					'origin' => self::origin_or( $opt['origin'] ?? '' ),
					'label'  => mb_substr( $lab, 0, FieldDef::LABEL_MAX ),
				);
				if ( ! empty( $opt['retired'] ) ) {
					$row['retired'] = true;
				}
				$opts[] = $row;
				$onext  = max( $onext, $oid + 1 );
			}
		}
		$date = static fn( $v ): string => is_string( $v ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) ? $v : '';
		return new FieldDef(
			FieldDef::FIELD,
			$mode,
			'',
			0,
			false,
			false,
			$id,
			self::origin_or( $item['origin'] ?? '' ),
			self::key_or( $item['key'] ?? '', 'field_' . $id ),
			array_slice( $aka, 0, self::CAP_AKA ),
			$kind,
			mb_substr( $label, 0, FieldDef::LABEL_MAX ),
			is_string( $item['help'] ?? null ) ? mb_substr( trim( $item['help'] ), 0, FieldDef::HELP_MAX ) : '',
			! empty( $item['unique'] ) && in_array( $kind, array( 'text', 'number' ), true ),
			'text' === $kind ? max( 1, min( FieldDef::TEXT_MAX, (int) ( $item['max'] ?? FieldDef::TEXT_MAX ) ) ) : FieldDef::TEXT_MAX,
			'date' === $kind ? $date( $item['min'] ?? '' ) : '',
			'date' === $kind ? $date( $item['max'] ?? '' ) : '',
			'select' === $kind && ! empty( $item['ordered'] ),
			min( self::MAX_ID + 1, $onext ),
			$opts
		);
	}

	private static function key_or( $key, string $fallback ): string {
		return is_string( $key ) && 1 === preg_match( '/^[a-z0-9_]{1,32}$/', $key ) ? $key : $fallback;
	}

	private static function origin_or( $origin ): string {
		return is_string( $origin ) && 1 === preg_match( '/^[a-z0-9_]{1,32}$/', $origin ) ? $origin : '';
	}

	private static function defaults( OrgSettings $settings ): array {
		$out = array(
			FieldDef::core( 'first_name', FieldDef::REQUIRED ),
			FieldDef::core( 'last_name', FieldDef::REQUIRED ),
			FieldDef::core( 'email', FieldDef::REQUIRED ),
			FieldDef::core( 'job_role', FieldDef::OPTIONAL ),
		);
		$typed = $settings->type_mode();
		foreach ( array_keys( self::tree_order( $settings ) ) as $type_id ) {
			$out[] = FieldDef::level( $type_id, FieldDef::OPTIONAL, ! $typed );
		}
		$out[] = FieldDef::core( 'also_at', FieldDef::OPTIONAL );
		return $out;
	}

	private static function insert_missing( array $entries, array $defaults ): array {
		$have = array();
		foreach ( $entries as $def ) {
			$have[ $def->ref() ] = true;
		}
		$previous = null;
		foreach ( $defaults as $def ) {
			if ( ! isset( $have[ $def->ref() ] ) ) {
				$at = 0;
				if ( null !== $previous ) {
					foreach ( $entries as $i => $e ) {
						if ( $e->ref() === $previous ) {
							$at = $i + 1;
							break;
						}
					}
				}
				array_splice( $entries, $at, 0, array( $def ) );
				$have[ $def->ref() ] = true;
			}
			$previous = $def->ref();
		}
		return array_values( $entries );
	}

	private static function type_ids( OrgSettings $settings ): array {
		$out = array();
		foreach ( $settings->types() as $type ) {
			$out[ $type->id ] = true;
		}
		return $out;
	}

	public static function tree_order( OrgSettings $settings ): array {
		$types = $settings->types();
		$depth = array();
		$level = array();
		foreach ( $types as $type ) {
			if ( $type->top ) {
				$level[] = $type->id;
			}
		}
		$by_id = array();
		foreach ( $types as $type ) {
			$by_id[ $type->id ] = $type;
		}
		for ( $d = 1; array() !== $level && $d <= 64; $d++ ) {
			$next = array();
			foreach ( $level as $id ) {
				if ( ! isset( $depth[ $id ] ) ) {
					$depth[ $id ] = $d;
					foreach ( $by_id[ $id ]->children as $child ) {
						if ( isset( $by_id[ $child ] ) && ! isset( $depth[ $child ] ) ) {
							$next[] = $child;
						}
					}
				}
			}
			$level = $next;
		}
		$pos = array();
		foreach ( $types as $i => $type ) {
			$pos[ $type->id ] = $i;
			$depth[ $type->id ] ??= PHP_INT_MAX;
		}
		uksort( $depth, static fn( int $a, int $b ): int => array( $depth[ $a ], $pos[ $a ] ) <=> array( $depth[ $b ], $pos[ $b ] ) );
		return $depth;
	}

	public static function core_label( string $core ): string {
		return match ( $core ) {
			'first_name' => __( 'First name', 'rooster-lms' ),
			'last_name' => __( 'Last name', 'rooster-lms' ),
			'email' => __( 'E-mail', 'rooster-lms' ),
			'job_role' => __( 'Job role', 'rooster-lms' ),
			default => __( 'Also at', 'rooster-lms' ),
		};
	}

	public function to_array(): array {
		return array(
			'rev'    => $this->rev,
			'next'   => $this->next,
			'place'  => $this->place,
			'fields' => array_map( static fn( FieldDef $d ): array => $d->to_array(), $this->entries ),
		);
	}

	public function with( array $entries, ?int $rev = null, ?string $place = null ): self {
		$next = $this->next;
		foreach ( $entries as $def ) {
			if ( FieldDef::FIELD === $def->entry ) {
				$next = max( $next, $def->id + 1 );
			}
		}
		return new self( array_values( $entries ), $rev ?? $this->rev, min( self::MAX_ID + 1, $next ), $place ?? $this->place, $this->stored, $this->multi_unit );
	}

	public function find( string $ref ): ?FieldDef {
		foreach ( $this->entries as $def ) {
			if ( $def->ref() === $ref ) {
				return $def;
			}
		}
		return null;
	}

	public function core( string $core ): ?FieldDef {
		return $this->find( 'core:' . $core );
	}

	public function level( int $type_id ): ?FieldDef {
		foreach ( $this->entries as $def ) {
			if ( FieldDef::LEVEL === $def->entry && $def->type_id === $type_id ) {
				return $def;
			}
		}
		return null;
	}

	public function field( int $id ): ?FieldDef {
		return $this->find( 'field:' . $id );
	}

	public function by_key( string $key ): ?FieldDef {
		foreach ( $this->entries as $def ) {
			if ( $def->sheet_key() === $key ) {
				return $def;
			}
		}
		foreach ( $this->fields() as $def ) {
			if ( $def->key === $key || in_array( $key, $def->aka, true ) ) {
				return $def;
			}
		}
		return null;
	}

	public function of_kind( string $entry ): array {
		return array_values( array_filter( $this->entries, static fn( FieldDef $d ): bool => $d->entry === $entry ) );
	}

	public function fields(): array {
		return $this->of_kind( FieldDef::FIELD );
	}

	public function levels(): array {
		return $this->of_kind( FieldDef::LEVEL );
	}

	public function asked(): array {
		return array_values( array_filter( $this->entries, fn( FieldDef $d ): bool => $d->asked() && ( 'also_at' !== $d->core || $this->multi_unit ) ) );
	}

	public function core_required( string $core ): bool {
		return (bool) $this->core( $core )?->required();
	}

	public function place_required(): bool {
		return self::PLACE_REQUIRED === $this->place;
	}

	public function requires( string $legacy ): bool {
		return 'location' === $legacy ? $this->place_required() : $this->core_required( $legacy );
	}

	public function legacy_required(): array {
		return array_values( array_filter( self::LEGACY, fn( string $f ): bool => $this->requires( $f ) ) );
	}

	public function has_unique(): bool {
		foreach ( $this->fields() as $def ) {
			if ( $def->unique && $def->asked() ) {
				return true;
			}
		}
		return false;
	}

	public function has_fields(): bool {
		return array() !== $this->fields();
	}

	public function texts(): array {
		$out = array();
		foreach ( $this->fields() as $def ) {
			$out[ 'regf_' . $def->id . '_label' ] = $def->label;
			if ( '' !== $def->help ) {
				$out[ 'regf_' . $def->id . '_help' ] = $def->help;
			}
			foreach ( $def->opts as $opt ) {
				$out[ 'regf_' . $def->id . '_o' . (int) $opt['id'] ] = (string) $opt['label'];
			}
		}
		return $out;
	}

	public static function hidden_root( int $org_id ): int {
		$unit = ApparentRoot::unit_in( $org_id );
		return $unit > 0 && ApparentRoot::hides() ? $unit : 0;
	}

	public static function visible_types( Org $org, int $root_unit ): ?array {
		if ( $root_unit <= 0 ) {
			return null;
		}
		$unit = Services::org_unit_repo()->get( $root_unit );
		if ( null === $unit || $unit->org_id !== $org->id || $unit->is_root() ) {
			return null;
		}
		$root = UnitTypes::of( $org, $unit );
		if ( null === $root ) {
			return array();
		}
		$by_id = array();
		foreach ( $org->settings->types() as $type ) {
			$by_id[ $type->id ] = $type;
		}
		$out  = array();
		$todo = $root->children;
		while ( array() !== $todo ) {
			$id = (int) array_shift( $todo );
			if ( isset( $out[ $id ] ) || ! isset( $by_id[ $id ] ) ) {
				continue;
			}
			$out[ $id ] = true;
			foreach ( $by_id[ $id ]->children as $child ) {
				$todo[] = $child;
			}
		}
		return $out;
	}

	public function visible( ?array $types ): self {
		if ( null === $types ) {
			return $this;
		}
		return $this->with( array_values( array_filter( $this->entries, static fn( FieldDef $d ): bool => FieldDef::LEVEL !== $d->entry || isset( $types[ $d->type_id ] ) ) ) );
	}

	public static function merge_visible( FieldSet $stored, FieldSet $sent, ?array $types ): self {
		if ( null === $types ) {
			return $sent;
		}
		$hidden = static fn( FieldDef $d ): bool => FieldDef::LEVEL === $d->entry && ! isset( $types[ $d->type_id ] );
		$out    = array_values( array_filter( $sent->entries, static fn( FieldDef $d ): bool => ! $hidden( $d ) ) );
		$anchor = null;
		$after  = array();
		foreach ( $stored->entries as $def ) {
			if ( $hidden( $def ) ) {
				$after[ $anchor ?? '' ][] = $def;
				$anchor                   = $def->ref();
				continue;
			}
			$anchor = $def->ref();
		}
		$result = array();
		$place  = static function ( string $ref ) use ( &$place, &$result, $after ): void {
			foreach ( $after[ $ref ] ?? array() as $h ) {
				$result[] = $h;
				$place( $h->ref() );
			}
		};
		$place( '' );
		foreach ( $out as $def ) {
			$result[] = $def;
			$place( $def->ref() );
		}
		$have = array();
		foreach ( $result as $def ) {
			$have[ $def->ref() ] = true;
		}
		foreach ( $stored->entries as $def ) {
			if ( $hidden( $def ) && ! isset( $have[ $def->ref() ] ) ) {
				$result[] = $def;
			}
		}
		return $sent->with( $result );
	}

	public function remap_levels( array $map, bool $to_types ): self {
		$rank = array(
			FieldDef::OFF      => 0,
			FieldDef::OPTIONAL => 1,
			FieldDef::REQUIRED => 2,
		);
		$out  = array();
		$at   = array();
		foreach ( $this->entries as $def ) {
			if ( FieldDef::LEVEL !== $def->entry ) {
				$out[] = $def;
				continue;
			}
			if ( ! isset( $map[ $def->type_id ] ) ) {
				continue;
			}
			$new = (int) $map[ $def->type_id ];
			$ref = FieldDef::level( $new, $def->mode, ! $to_types, $def->above );
			if ( ! isset( $at[ $new ] ) ) {
				$at[ $new ] = count( $out );
				$out[]      = $ref;
				continue;
			}
			$was   = $out[ $at[ $new ] ];
			$mode  = $rank[ $def->mode ] > $rank[ $was->mode ] ? $def->mode : $was->mode;
			$above = FieldDef::REQUIRED === $mode && ( FieldDef::REQUIRED !== $was->mode || $was->above ) && ( FieldDef::REQUIRED !== $def->mode || $def->above );
			$out[ $at[ $new ] ] = FieldDef::level( $new, $mode, ! $to_types, $above );
		}
		return $this->with( $out );
	}
}
