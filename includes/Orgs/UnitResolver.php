<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Slug;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class UnitResolver {

	private array $labels = array();

	private array $names = array();

	private ?array $below = null;

	private function __construct(
		private readonly int $org_id,
		private readonly ?OrgSettings $settings,
		private readonly int $root_id,
		private readonly array $units,
		private readonly array $children,
		private readonly array $named,
		private readonly ?Org $org = null,
		private readonly int $start = 0,
		private readonly bool $hidden = false,
		private readonly array $by_type = array(),
		private readonly array $by_depth = array()
	) {}

	public static function for_org( int $org_id ): self {
		$org    = $org_id > 0 ? Services::org_repo()->get( $org_id ) : null;
		$root   = 0;
		$units  = array();
		$stored = array();
		foreach ( null === $org ? array() : Services::org_unit_repo()->for_org( $org_id ) as $unit ) {
			if ( $unit->is_root() ) {
				$root = $unit->id;
				continue;
			}
			$units[ $unit->id ]  = $unit;
			$stored[ $unit->id ] = $unit->name;
		}
		$passes = array( $stored );
		if ( array() !== $stored ) {
			foreach ( Names::other_languages() as $lang ) {
				$passes[] = Services::strings()->translate_many( TextObject::LOCATION, $stored, $lang );
			}
		}
		$children = array();
		$origin   = array();
		$named    = array();
		$by_type  = array();
		$by_depth = array();
		$typed    = null !== $org && $org->settings->type_mode();
		foreach ( $passes as $pass_no => $pass ) {
			foreach ( $pass as $id => $name ) {
				$key = Fold::fold( (string) $name );
				if ( '' === $key || ! isset( $units[ $id ] ) ) {
					continue;
				}
				$parent = $units[ $id ]->parent_id;
				if ( ! isset( $children[ $parent ][ $key ] ) ) {
					$children[ $parent ][ $key ] = (int) $id;
					$origin[ $parent ][ $key ]   = $pass_no;
				} elseif ( $origin[ $parent ][ $key ] === $pass_no && $children[ $parent ][ $key ] !== (int) $id ) {
					$children[ $parent ][ $key ] = -1;
				}
				if ( ! in_array( (int) $id, $named[ $key ] ?? array(), true ) ) {
					$named[ $key ][] = (int) $id;
				}
				$level = $typed ? $units[ $id ]->type_id : $units[ $id ]->depth;
				if ( ! in_array( (int) $id, $by_type[ $level ][ $key ] ?? array(), true ) ) {
					$by_type[ $level ][ $key ][] = (int) $id;
				}
				if ( ! in_array( (int) $id, $by_depth[ $units[ $id ]->depth ][ $key ] ?? array(), true ) ) {
					$by_depth[ $units[ $id ]->depth ][ $key ][] = (int) $id;
				}
			}
		}
		$latin = array();
		foreach ( $passes as $pass ) {
			foreach ( $pass as $id => $name ) {
				$key = Fold::fold( Slug::transliterate( (string) $name ) );
				if ( '' !== $key && isset( $units[ $id ] ) && Fold::fold( (string) $name ) !== $key ) {
					$latin[ (int) $id ][ $key ] = true;
				}
			}
		}
		$taken = array(
			'c' => array(),
			'n' => array(),
			't' => array(),
			'd' => array(),
		);
		foreach ( $latin as $id => $keys ) {
			$unit  = $units[ $id ];
			$level = $typed ? $unit->type_id : $unit->depth;
			foreach ( array_keys( $keys ) as $key ) {
				$key = (string) $key;
				if ( ! isset( $children[ $unit->parent_id ][ $key ] ) ) {
					$children[ $unit->parent_id ][ $key ]   = $id;
					$taken['c'][ $unit->parent_id ][ $key ] = true;
				} elseif ( isset( $taken['c'][ $unit->parent_id ][ $key ] ) && $children[ $unit->parent_id ][ $key ] !== $id ) {
					$children[ $unit->parent_id ][ $key ] = -1;
				}
				if ( ! isset( $named[ $key ] ) || isset( $taken['n'][ $key ] ) ) {
					$named[ $key ][]    = $id;
					$taken['n'][ $key ] = true;
				}
				if ( ! isset( $by_type[ $level ][ $key ] ) || isset( $taken['t'][ $level ][ $key ] ) ) {
					$by_type[ $level ][ $key ][]  = $id;
					$taken['t'][ $level ][ $key ] = true;
				}
				if ( ! isset( $by_depth[ $unit->depth ][ $key ] ) || isset( $taken['d'][ $unit->depth ][ $key ] ) ) {
					$by_depth[ $unit->depth ][ $key ][] = $id;
					$taken['d'][ $unit->depth ][ $key ] = true;
				}
			}
		}
		$start = ApparentRoot::unit_in( $org_id );
		$start = $start > 0 && isset( $units[ $start ] ) && ApparentRoot::filters() ? $start : 0;
		return new self( $org_id, $org?->settings, $root, $units, $children, $named, $org, $start, $start > 0 && ApparentRoot::hides(), $by_type, $by_depth );
	}

	public static function levels_hidden( int $org_id ): int {
		if ( ApparentRoot::unit_in( $org_id ) <= 0 || ! ApparentRoot::hides() ) {
			return 0;
		}
		return count( ApparentRoot::units_above( $org_id ) );
	}

	public function org_id(): int {
		return $this->org_id;
	}

	public function top( string $name ): int {
		return (int) ( $this->children[ $this->start > 0 ? $this->start : $this->root_id ][ Fold::fold( $name ) ] ?? 0 );
	}

	public function resolve_path( array $segments, ?callable $visible = null ): array {
		$walk = $this->walk( $segments, $visible );
		if ( '' !== $walk['problem'] || 0 === $walk['unit'] ) {
			return array(
				'unit'    => 0,
				'problem' => $walk['problem'],
			);
		}
		if ( ! $this->allows( $walk['unit'], Level::ALLOWS_MEMBERS ) ) {
			return array(
				'unit'    => 0,
				'problem' => 'unit',
			);
		}
		return array(
			'unit'    => $walk['unit'],
			'problem' => '',
		);
	}

	public function resolve_free( string $text, ?callable $visible = null ): int {
		$text = trim( $text );
		if ( '' === $text ) {
			return 0;
		}
		if ( ctype_digit( $text ) ) {
			$id = $this->id( (int) $text );
			if ( $id <= 0 || ( null !== $visible && ! $visible( $id ) ) ) {
				return 0;
			}
			foreach ( $this->named[ Fold::fold( $text ) ] ?? array() as $other ) {
				if ( $other !== $id && ( null === $visible || $visible( $other ) ) ) {
					return 0;
				}
			}
			return $id;
		}
		if ( 1 === preg_match( '#[/>]#', $text ) ) {
			$segments = array_values( array_filter( array_map( 'trim', (array) preg_split( '#[/>]#', $text ) ), static fn( string $s ): bool => '' !== $s ) );
			$walk     = $this->walk( $segments, $visible );
			if ( '' === $walk['problem'] && $walk['unit'] > 0 ) {
				return $walk['unit'];
			}
		}
		$found = $this->named[ Fold::fold( $text ) ] ?? array();
		if ( null !== $visible ) {
			$found = array_values( array_filter( $found, $visible ) );
		}
		return 1 === count( $found ) ? $found[0] : 0;
	}

	public function id( int $id ): int {
		return isset( $this->units[ $id ] ) ? $id : 0;
	}

	public function allows( int $unit, int $flag ): bool {
		if ( ! isset( $this->units[ $unit ] ) || null === $this->settings ) {
			return false;
		}
		return null !== $this->org && UnitLabels::allows_unit( $this->org, $this->units[ $unit ], $flag );
	}

	public function label( int $unit, string $lang ): string {
		if ( ! isset( $this->units[ $unit ] ) ) {
			return '';
		}
		if ( ! isset( $this->labels[ $lang ] ) ) {
			$this->labels[ $lang ] = Services::org_unit_repo()->path_labels( array_keys( $this->units ), $lang );
		}
		return (string) ( $this->labels[ $lang ][ $unit ] ?? '' );
	}

	public function segments( int $unit, string $lang ): array {
		if ( ! isset( $this->units[ $unit ] ) ) {
			return array();
		}
		if ( ! isset( $this->names[ $lang ] ) ) {
			$this->names[ $lang ] = Services::org_unit_repo()->names( array_keys( $this->units ), $lang );
		}
		$chain = array();
		$seen  = array();
		for ( $id = $unit; isset( $this->units[ $id ] ) && ! isset( $seen[ $id ] ); $id = $this->units[ $id ]->parent_id ) {
			$seen[ $id ] = true;
			array_unshift( $chain, (string) ( $this->names[ $lang ][ $id ] ?? $this->units[ $id ]->name ) );
		}
		return $chain;
	}

	public function chain( int $unit ): array {
		$out  = array();
		$seen = array();
		for ( $id = $unit; isset( $this->units[ $id ] ) && ! isset( $seen[ $id ] ); $id = $this->units[ $id ]->parent_id ) {
			$seen[ $id ] = true;
			$out[]       = $id;
		}
		return $out;
	}

	public function candidates( array $segments, bool $free = false ): array {
		$segments = array_values( array_map( static fn( $s ): string => trim( (string) $s ), $segments ) );
		$out      = array();
		if ( 1 === count( $segments ) && ctype_digit( $segments[0] ) && $this->id( (int) $segments[0] ) > 0 ) {
			$out[] = (int) $segments[0];
		}
		if ( $free && 1 === count( $segments ) ) {
			$text     = $segments[0];
			$out      = array_merge( $out, $this->named[ Fold::fold( $text ) ] ?? array() );
			$segments = 1 === preg_match( '#[/>]#', $text ) ? array_values( array_filter( array_map( 'trim', (array) preg_split( '#[/>]#', $text ) ), static fn( string $s ): bool => '' !== $s ) ) : array();
		}
		$walks = array( array( $this->root_id, $segments ) );
		if ( $this->start > 0 ) {
			$walks[] = array( $this->start, $this->relative( $segments ) );
		}
		foreach ( $walks as list( $parent, $path ) ) {
			foreach ( $path as $segment ) {
				$segment = trim( (string) $segment );
				$found   = '' === $segment || $parent <= 0 ? 0 : ( $this->children[ $parent ][ Fold::fold( $segment ) ] ?? 0 );
				if ( $found <= 0 ) {
					break;
				}
				$out[]  = $found;
				$parent = $found;
			}
		}
		return array_values( array_unique( $out ) );
	}

	public function pools_of( int $unit ): array {
		$out  = array();
		$seen = array();
		for ( $id = $unit; isset( $this->units[ $id ] ) && ! isset( $seen[ $id ] ); $id = $this->units[ $id ]->parent_id ) {
			$seen[ $id ] = true;
			if ( null !== $this->units[ $id ]->seat_limit ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	public function pools(): array {
		$out = array();
		foreach ( $this->units as $id => $unit ) {
			if ( null !== $unit->seat_limit ) {
				$out[ $id ] = $unit->seat_limit;
			}
		}
		return $out;
	}

	public function units(): array {
		return array_values( $this->units );
	}

	public function start(): int {
		return $this->start;
	}

	public function level_of( int $unit ): int {
		if ( ! isset( $this->units[ $unit ] ) ) {
			return 0;
		}
		return null !== $this->settings && $this->settings->type_mode() ? $this->units[ $unit ]->type_id : $this->units[ $unit ]->depth;
	}

	public function levels_below( int $unit ): array {
		if ( null === $this->below ) {
			$below = array();
			$ordered = $this->units;
			uasort( $ordered, static fn( OrgUnit $a, OrgUnit $b ): int => $b->depth <=> $a->depth );
			foreach ( $ordered as $id => $node ) {
				$below[ $node->parent_id ][ $this->level_of( (int) $id ) ] = true;
				foreach ( $below[ $id ] ?? array() as $level => $yes ) {
					$below[ $node->parent_id ][ $level ] = $yes;
				}
			}
			$this->below = $below;
		}
		return $this->below[ $unit > 0 && isset( $this->units[ $unit ] ) ? $unit : $this->root_id ] ?? array();
	}

	public function levels_on( int $unit ): array {
		$out = array();
		foreach ( $this->chain( $unit ) as $id ) {
			$out[ $this->level_of( $id ) ] = true;
		}
		return $out;
	}

	public function inside( int $unit, int $root ): bool {
		if ( $root <= 0 || $root === $this->root_id ) {
			return isset( $this->units[ $unit ] );
		}
		return in_array( $root, $this->chain( $unit ), true );
	}

	public function resolve_cells( array $cells, array $present, int $visible_root = 0, ?callable $visible = null ): array {
		$root  = $visible_root > 0 && isset( $this->units[ $visible_root ] ) ? $visible_root : 0;
		$typed = null !== $this->settings && $this->settings->type_mode();
		$given = array();
		foreach ( $cells as $key => $text ) {
			if ( 1 !== preg_match( '/^([td])([1-9][0-9]{0,5})$/', (string) $key, $m ) ) {
				continue;
			}
			$text = trim( (string) $text );
			if ( '' === $text ) {
				continue;
			}
			$id    = (int) $m[2];
			$index = 't' === $m[1] ? $this->by_type : $this->by_depth;
			$found = array();
			foreach ( $index[ $id ][ Fold::fold( $text ) ] ?? array() as $unit ) {
				if ( $this->inside( $unit, $root ) && ( null === $visible || $visible( $unit ) ) ) {
					$found[] = $unit;
				}
			}
			if ( array() === $found ) {
				return self::found( 0, 't' === $m[1] || ! $typed ? 'unit.t' . $id : 'level_' . $id );
			}
			$given[ (string) $key ] = $found;
		}
		$path = trim( (string) ( $cells['path'] ?? '' ) );
		$via  = '' === $path ? 0 : $this->path_unit( $path, $root, $visible );
		if ( array() === $given ) {
			if ( '' === $path ) {
				return self::found( 0, '' );
			}
			return $via > 0 ? $this->member_unit( $via ) : self::found( 0, 'path' );
		}
		$blank = array();
		foreach ( $present as $key ) {
			if ( '' === trim( (string) ( $cells[ $key ] ?? '' ) ) ) {
				$blank[ (string) $key ] = true;
			}
		}
		$valid   = array();
		$stopped = '';
		foreach ( array_values( array_unique( array_merge( ...array_values( $given ) ) ) ) as $unit ) {
			$chain = $this->chain( $unit );
			$at    = array_flip( $chain );
			$next  = PHP_INT_MAX;
			foreach ( $given as $found ) {
				$hit = PHP_INT_MAX;
				foreach ( $found as $candidate ) {
					$hit = isset( $at[ $candidate ] ) ? min( $hit, $at[ $candidate ] ) : $hit;
				}
				if ( PHP_INT_MAX === $hit ) {
					continue 2;
				}
				$next = $hit > 0 ? min( $next, $hit ) : $next;
			}
			$length = count( $chain );
			for ( $i = 1; $i < $next && $i < $length; $i++ ) {
				$between = $chain[ $i ];
				foreach ( array( ( $typed ? 't' : 'd' ) . $this->level_of( $between ), 'd' . $this->units[ $between ]->depth ) as $key ) {
					if ( isset( $blank[ $key ] ) ) {
						$stopped = '' !== $stopped ? $stopped : 'level.t' . $this->level_of( $between );
						continue 3;
					}
				}
			}
			$valid[] = $unit;
		}
		$final = array();
		foreach ( $valid as $unit ) {
			foreach ( $valid as $other ) {
				if ( $other !== $unit && in_array( $unit, $this->chain( $other ), true ) ) {
					continue 2;
				}
			}
			$final[] = $unit;
		}
		if ( $via > 0 ) {
			$below = array_values( array_filter( $final, fn( int $unit ): bool => in_array( $unit, $this->chain( $via ), true ) ) );
			if ( 1 === count( $below ) ) {
				return $this->member_unit( $via );
			}
		}
		if ( 1 === count( $final ) ) {
			return $this->member_unit( $final[0] );
		}
		if ( array() === $final ) {
			return self::found( 0, '' !== $stopped ? $stopped : 'branches' );
		}
		return self::found( 0, 'ambiguous' );
	}

	public function cell_candidates( array $cells ): array {
		$out = array();
		foreach ( $cells as $key => $text ) {
			if ( 1 === preg_match( '/^([td])([1-9][0-9]{0,5})$/', (string) $key, $m ) && '' !== trim( (string) $text ) ) {
				$out = array_merge( $out, ( 't' === $m[1] ? $this->by_type : $this->by_depth )[ (int) $m[2] ][ Fold::fold( trim( (string) $text ) ) ] ?? array() );
			}
		}
		$path = trim( (string) ( $cells['path'] ?? '' ) );
		if ( '' !== $path ) {
			$out = array_merge( $out, $this->named[ Fold::fold( $path ) ] ?? array(), $this->candidates( array( $path ), true ) );
		}
		foreach ( $out as $unit ) {
			$out = array_merge( $out, $this->chain( $unit ) );
		}
		return array_values( array_unique( array_map( 'intval', $out ) ) );
	}

	private function member_unit( int $unit ): array {
		return $this->allows( $unit, Level::ALLOWS_MEMBERS ) ? self::found( $unit, '' ) : self::found( 0, 'unit' );
	}

	private static function found( int $unit, string $problem ): array {
		return array(
			'unit'    => $unit,
			'problem' => $problem,
		);
	}

	private function path_unit( string $text, int $root, ?callable $visible ): int {
		$whole = array_values( array_filter( $this->named[ Fold::fold( $text ) ] ?? array(), fn( int $unit ): bool => $this->inside( $unit, $root ) && ( null === $visible || $visible( $unit ) ) ) );
		if ( 1 === count( $whole ) ) {
			return $whole[0];
		}
		foreach ( array( '#\s+[/>]\s+#u', '#[/>]#u' ) as $separator ) {
			$segments = array_values( array_filter( array_map( 'trim', (array) preg_split( $separator, $text ) ), static fn( string $s ): bool => '' !== $s ) );
			if ( count( $segments ) < 2 ) {
				continue;
			}
			$walk = $root > 0 ? $this->walk_from( $root, $this->units[ $root ]->depth, $segments, $visible ) : $this->walk( $segments, $visible );
			if ( '' === $walk['problem'] && $walk['unit'] > 0 && $this->inside( $walk['unit'], $root ) ) {
				return $walk['unit'];
			}
		}
		return 0;
	}

	private function walk( array $segments, ?callable $visible = null ): array {
		if ( $this->start <= 0 ) {
			return $this->walk_from( $this->root_id, 0, $segments, $visible );
		}
		$from_ar = $this->walk_from( $this->start, $this->start_depth(), $this->relative( $segments ), $visible );
		if ( $this->hidden || ( '' === $from_ar['problem'] && $from_ar['unit'] > 0 ) ) {
			return $from_ar;
		}
		return $this->walk_from( $this->root_id, 0, $segments, $visible );
	}

	private function start_depth(): int {
		return $this->start > 0 && isset( $this->units[ $this->start ] ) ? $this->units[ $this->start ]->depth : 0;
	}

	private function relative( array $segments ): array {
		$segments = array_values( array_map( static fn( $s ): string => (string) $s, $segments ) );
		$depth    = $this->start_depth();
		$above    = array_slice( $segments, 0, $depth );
		if ( $depth > 0 && count( $segments ) > $depth && array() === array_filter( $above, static fn( string $s ): bool => '' !== trim( $s ) ) ) {
			return array_slice( $segments, $depth );
		}
		$parent = $this->units[ $this->start ]->parent_id ?? 0;
		if ( isset( $segments[0] ) && '' !== trim( $segments[0] ) && ( $this->children[ $parent ][ Fold::fold( trim( $segments[0] ) ) ] ?? 0 ) === $this->start ) {
			return array_slice( $segments, 1 );
		}
		return $segments;
	}

	private function walk_from( int $from, int $offset, array $segments, ?callable $visible = null ): array {
		$parent   = $from;
		$unit     = 0;
		$segments = array_values( $segments );
		foreach ( $segments as $index => $segment ) {
			$segment = trim( (string) $segment );
			if ( '' === $segment ) {
				foreach ( array_slice( $segments, $index + 1 ) as $deeper ) {
					if ( '' !== trim( (string) $deeper ) ) {
						return array(
							'unit'    => 0,
							'problem' => 'level_' . ( $offset + $index + 1 ),
						);
					}
				}
				break;
			}
			$found = $parent > 0 ? ( $this->children[ $parent ][ Fold::fold( $segment ) ] ?? 0 ) : 0;
			if ( $found <= 0 || ( null !== $visible && ! $visible( $found ) ) ) {
				return array(
					'unit'    => 0,
					'problem' => 'level_' . ( $offset + $index + 1 ),
				);
			}
			$unit   = $found;
			$parent = $found;
		}
		return array(
			'unit'    => $unit,
			'problem' => '',
		);
	}
}
