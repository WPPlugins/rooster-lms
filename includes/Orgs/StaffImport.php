<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Slug;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Jobs\CallbackHandler;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Jobs\RunHandler;
use RoosterLMS\Jobs\RunStatus;
use RoosterLMS\Orgs\Registration\FieldDef;
use RoosterLMS\Orgs\Registration\FieldParsers;
use RoosterLMS\Orgs\Registration\FieldSet;
use RoosterLMS\Orgs\Registration\ReservedKeys;
use RoosterLMS\Orgs\Registration\SheetKeys;
use RoosterLMS\Spreadsheet\CellDate;
use RoosterLMS\Spreadsheet\CsvReader;
use RoosterLMS\Spreadsheet\XlsxReader;

defined( 'ABSPATH' ) || exit;

final class StaffImport {

	public const RUN_KIND = 'staff_import';

	public const MAX_ROWS = 2000;

	public const INLINE_LIMIT = 200;

	private const BATCH = 25;

	private const EXAMPLE_DOMAINS = array( 'example.com', 'example.org', 'example.net' );

	private const HEADERS = array(
		'status'       => array( 'status', 'staffstatus', 'κατασταση' ),
		'active_until' => array( 'activeuntil', 'activetill', 'activeto', 'until', 'enddate', 'expires', 'expiry', 'expirydate', 'ενεργοσεωσ', 'ενεργοσμεχρι', 'ενεργηεωσ', 'ενεργημεχρι', 'εωσ', 'μεχρι', 'ληξη', 'ημερομηνιαληξησ' ),
	);

	private const COLUMNS = array(
		'email'      => array( 'email', 'emailaddress', 'mail', 'ηλεκτρονικοταχυδρομειο' ),
		'first_name' => array( 'firstname', 'first', 'name', 'givenname', 'forename', 'ονομα' ),
		'last_name'  => array( 'lastname', 'last', 'surname', 'familyname', 'επωνυμο' ),
		'job_role'   => array( 'jobrole', 'role', 'specialty', 'speciality', 'ειδικοτητα' ),
		'manager'    => array( 'manager', 'ismanager', 'υπευθυνοσ' ),
		'instructor' => array( 'instructor', 'isinstructor', 'εκπαιδευτησ' ),
		'manages'    => array( 'manages', 'managerof', 'διαχειριζεται' ),
		'teaches'    => array( 'teaches', 'instructorof', 'διδασκει' ),
	);

	private const ALSO_AT = array( 'alsoat', 'otherunits', 'memberof', 'επισησσε' );

	private const LOCATION = array( 'location', 'τοποθεσια' );

	private const POSITIONS = array(
		'first_name' => 0,
		'last_name'  => 1,
		'email'      => 2,
		'job_role'   => 3,
		'location'   => 4,
		'manager'    => 5,
		'instructor' => 6,
	);

	private const YES = array( 'yes', 'y', '1', 'true', 'x', '✓', 'ναι' );

	public const MODE_KEYS       = 'keys';
	public const MODE_HEADER     = 'header';
	public const MODE_POSITIONAL = 'positional';

	private const AMBIGUOUS = '?';

	private const STAFF_KEYS = array( 'manager', 'instructor', 'manages', 'teaches', 'status', 'active_until' );

	public function parse( int $org_id, string $path, string $ext ): StaffSheet {
		$ext = strtolower( $ext );
		if ( 'xlsx' === $ext ) {
			$sheet = XlsxReader::open( $path, self::MAX_ROWS + 2 );
		} elseif ( 'csv' === $ext ) {
			$sheet = CsvReader::open( $path, self::MAX_ROWS + 2 );
		} else {
			DomainError::raise( ErrorCode::FILE_REJECTED, array( 'reason' => 'type' ) );
		}
		$status_col = null;
		$until_col  = null;
		$mode       = null;
		$keys       = null;
		$map        = null;
		$ignored    = array();
		$rows       = array();
		$examples   = 0;
		$data       = 0;
		$lang       = Switcher::current();
		$aliases    = self::aliases();
		$org        = Services::org_repo()->get( $org_id );
		$also_col = null;
		$multi    = null;
		$is_multi = static function () use ( $org, &$multi ): bool {
			if ( null === $multi ) {
				$multi = (bool) $org?->settings->multi_unit;
			}
			return $multi;
		};
		$index = null;
		$tiers = static function () use ( $org, &$index ): array {
			$index ??= self::tiers( $org );
			return $index;
		};
		foreach ( $sheet->rows() as $number => $cells ) {
			if ( null === $mode ) {
				if ( SheetKeys::is_keys_row( array_map( 'strval', $cells ) ) ) {
					$mode = self::MODE_KEYS;
					$keys = $cells;
					continue;
				}
				$map = self::header_map( $org, $cells, $tiers, $is_multi );
				if ( null !== $map ) {
					$mode       = self::MODE_HEADER;
					$status_col = $map['fields']['status'] ?? null;
					$until_col  = $map['fields']['active_until'] ?? null;
					$also_col   = $map['fields']['also_at'] ?? null;
					$ignored    = $map['ignored'];
					continue;
				}
				$mode = self::MODE_POSITIONAL;
				foreach ( $cells as $index_col => $title ) {
					if ( $index_col < 7 || null === $title ) {
						continue;
					}
					$key = ReservedKeys::normal( (string) $title );
					if ( null === $status_col && in_array( $key, $aliases['status'], true ) ) {
						$status_col = $index_col;
					} elseif ( null === $until_col && in_array( $key, $aliases['active_until'], true ) ) {
						$until_col = $index_col;
					} elseif ( null === $also_col && in_array( $key, $aliases['also_at'], true ) && $is_multi() ) {
						$also_col = $index_col;
					} elseif ( '' !== trim( (string) $title ) ) {
						$ignored[] = trim( (string) $title );
					}
				}
				continue;
			}
			if ( self::MODE_KEYS === $mode && null === $map ) {
				$map        = self::keys_map( $org, (array) $keys, $cells, $tiers(), $is_multi );
				$status_col = $map['fields']['status'] ?? null;
				$until_col  = $map['fields']['active_until'] ?? null;
				$also_col   = $map['fields']['also_at'] ?? null;
				$ignored    = $map['ignored'];
				continue;
			}
			if ( ++$data > self::MAX_ROWS ) {
				DomainError::raise( ErrorCode::FILE_REJECTED, array( 'reason' => 'rows' ) );
			}
			if ( self::MODE_KEYS === $mode && 'csv' === $ext ) {
				$cells = array_map( array( self::class, 'unescape' ), $cells );
			}
			$at    = null === $map ? self::POSITIONS : $map['fields'];
			$email = self::text( $cells, $at['email'] ?? null );
			if ( '' === $email ) {
				continue;
			}
			if ( self::is_example_email( $email ) ) {
				++$examples;
				continue;
			}
			$problems = array();
			$status   = null;
			if ( null !== $status_col ) {
				$parsed = StaffStatus::parse_status( trim( (string) ( $cells[ $status_col ] ?? '' ) ) );
				if ( false === $parsed ) {
					$problems[] = 'status';
				} else {
					$status = $parsed;
				}
			}
			$until = null;
			if ( null !== $until_col ) {
				$parsed = self::date_cell( $cells[ $until_col ] ?? null, $sheet->date1904 );
				if ( false === $parsed ) {
					$problems[] = 'active_until';
				} else {
					$until = $parsed;
				}
			}
			$units    = null === $map ? array() : self::unit_path( $cells, $map['levels'] );
			$location = null === $map ? self::text( $cells, self::POSITIONS['location'] ) : ( $units[0] ?? '' );
			$siblings = array();
			$several = self::several( null === $map ? array( $location ) : $units, $is_multi );
			if ( null === $map ) {
				$location = $several['path'][0] ?? '';
				$siblings = $several['siblings'];
			} else {
				$units    = $several['path'];
				$location = $units[0] ?? '';
				$siblings = $several['siblings'];
			}
			$also_at = null === $also_col ? array() : self::also_at( self::text( $cells, $also_col ) );
			$row_cells = array();
			if ( null !== $map && null !== $org ) {
				$sheet_lang = '' !== $map['lang'] ? $map['lang'] : $lang;
				foreach ( $map['cells'] as $key => $column ) {
					if ( ! $map['keyed'] && 'x' !== $key[0] ) {
						continue;
					}
					$raw = $cells[ $column ] ?? null;
					$def = 'x' === $key[0] ? FieldSet::for_settings( $org->settings )->field( (int) substr( $key, 1 ) ) : null;
					if ( null !== $def && in_array( $def->kind, array( 'date', 'number' ), true ) ) {
						$value = FieldParsers::canonical( $def, is_string( $raw ) ? trim( $raw ) : $raw, $sheet_lang, $sheet->date1904 );
						if ( false === $value ) {
							$problems[]        = $key . '.kind';
							$row_cells[ $key ] = self::cell_text( $raw );
						} else {
							$row_cells[ $key ] = (string) $value;
						}
						continue;
					}
					$row_cells[ $key ] = self::cell_text( $raw );
				}
				if ( array() !== $siblings ) {
					foreach ( $row_cells as $key => $value ) {
						if ( 1 === preg_match( '/^[td]\d+$/', $key ) && str_contains( $value, '|' ) ) {
							$row_cells[ $key ] = (string) ( self::entries( $value )[0] ?? '' );
						}
					}
				}
				if ( array() !== $map['ambiguous'] ) {
					$problems[] = 'header_ambiguous';
				}
			}
			$rows[] = new StaffRow(
				(int) $number,
				self::text( $cells, $at['first_name'] ?? null ),
				self::text( $cells, $at['last_name'] ?? null ),
				$email,
				self::text( $cells, $at['job_role'] ?? null ),
				$location,
				self::flag( $cells, $at['manager'] ?? null ),
				self::flag( $cells, $at['instructor'] ?? null ),
				$status,
				$until,
				$lang,
				$problems,
				$units,
				self::entries( self::text( $cells, $at['manages'] ?? null ) ),
				self::entries( self::text( $cells, $at['teaches'] ?? null ) ),
				false,
				$siblings,
				$also_at,
				array(),
				$row_cells
			);
		}
		if ( self::MODE_KEYS === $mode && null === $map ) {
			$map     = self::keys_map( $org, (array) $keys, array(), $tiers(), $is_multi );
			$ignored = $map['ignored'];
		}
		$missing = null === $map || null === $org ? array() : self::missing( $org, $map );
		return new StaffSheet(
			$rows,
			$examples,
			array(
				'status'        => null !== $status_col,
				'active_until'  => null !== $until_col,
				'header_driven' => null !== $map,
				'levels'        => null === $map ? 1 : count( $map['levels'] ),
				'manages'       => isset( $map['fields']['manages'] ),
				'teaches'       => isset( $map['fields']['teaches'] ),
			)
			+ ( null === $also_col ? array() : array( 'also_at' => true ) ),
			$sheet->date1904,
			$ignored,
			$mode ?? self::MODE_POSITIONAL,
			null === $map ? array() : $map['columns'],
			$missing,
			null === $map ? array() : $map['ambiguous']
		);
	}

	private static function missing( Org $org, array $map ): array {
		$set    = FieldSet::of( $org )->visible( FieldSet::visible_types( $org, FieldSet::hidden_root( $org->id ) ) );
		$depths = $org->settings->type_mode() ? FieldSet::tree_order( $org->settings ) : array();
		$out    = array();
		foreach ( $set->asked() as $def ) {
			$key = $def->sheet_key();
			if ( 'email' === $key || isset( $map['fields'][ $key ] ) || isset( $map['cells'][ $key ] ) ) {
				continue;
			}
			if ( FieldDef::LEVEL === $def->entry ) {
				$depth = $def->depth_ref ? $def->type_id : (int) ( $depths[ $def->type_id ] ?? 0 );
				if ( isset( $map['cells']['path'] ) || isset( $map['levels'][ $depth ] ) ) {
					continue;
				}
			}
			$out[] = $key;
		}
		return $out;
	}

	public static function labels_of( int $org_id, array $keys ): array {
		$org = Services::org_repo()->get( $org_id );
		if ( null === $org ) {
			return array();
		}
		$set = FieldSet::of( $org, Switcher::current() );
		$out = array();
		foreach ( $keys as $key ) {
			$def   = $set->by_key( $key );
			$out[] = null === $def ? $key : $def->shown();
		}
		return $out;
	}

	private static function header_map( ?Org $org, array $cells, callable $tiers, ?callable $multi = null ): ?array {
		$emails = array_merge( array( 'email' ), self::aliases()['email'] );
		$named  = false;
		foreach ( $cells as $title ) {
			$named = $named || ( null !== $title && in_array( ReservedKeys::normal( (string) $title ), $emails, true ) );
		}
		if ( ! $named ) {
			return null;
		}
		$index = $tiers();
		$found = array();
		$email = false;
		foreach ( $cells as $column => $title ) {
			$title = null === $title ? '' : trim( (string) $title );
			if ( '' === $title ) {
				continue;
			}
			$target           = self::resolve( $index, ReservedKeys::normal( $title ), $multi );
			$found[ $column ] = array( $title, $target );
			$email            = $email || 'email' === $target;
		}
		if ( ! $email ) {
			return null;
		}
		return self::column_map( $org, $found, true, '' );
	}

	private static function keys_map( ?Org $org, array $keys, array $header, array $index, callable $multi ): array {
		$meta = null;
		foreach ( $keys as $cell ) {
			$meta ??= SheetKeys::parse_meta( (string) $cell );
		}
		$set   = null === $org ? null : FieldSet::of( $org )->visible( FieldSet::visible_types( $org, FieldSet::hidden_root( $org->id ) ) );
		$found = array();
		$last  = max( array() === $keys ? -1 : (int) max( array_keys( $keys ) ), array() === $header ? -1 : (int) max( array_keys( $header ) ) );
		for ( $column = 0; $column <= $last; $column++ ) {
			$title  = trim( (string) ( $header[ $column ] ?? '' ) );
			$cell   = trim( (string) ( $keys[ $column ] ?? '' ) );
			$parsed = '' === $cell ? null : SheetKeys::parse( $cell );
			if ( null !== $parsed && SheetKeys::META === $parsed['kind'] ) {
				continue;
			}
			$target = null === $parsed || null === $org || null === $set ? null : self::key_target( $parsed, $meta, $org, $set, $multi );
			if ( null === $target && '' !== $title ) {
				$target = self::resolve( $index, ReservedKeys::normal( $title ), $multi );
			}
			if ( '' === $title && '' === $cell ) {
				continue;
			}
			$found[ $column ] = array( '' !== $title ? $title : $cell, $target );
		}
		if ( null === $org ) {
			return self::empty_map( self::MODE_KEYS );
		}
		return self::column_map( $org, $found, false, null === $meta ? '' : $meta['l'] );
	}

	private static function key_target( array $key, ?array $meta, Org $org, FieldSet $set, callable $multi ): ?string {
		switch ( $key['kind'] ) {
			case SheetKeys::CORE:
				return 'also_at' === $key['key'] && ! $multi() ? null : $key['key'];
			case SheetKeys::STAFFED:
				return $key['key'];
			case SheetKeys::UNIT:
				return 'path';
			case SheetKeys::TYPE:
			case SheetKeys::DEPTH:
				if ( SheetKeys::level_trusted( $key, $meta, $org ) ) {
					$def = $set->level( $key['id'] );
					return null === $def ? null : $def->sheet_key();
				}
				foreach ( $set->levels() as $def ) {
					if ( SheetKeys::level_slug( $def, $org ) === $key['slug'] ) {
						return $def->sheet_key();
					}
				}
				return null;
			case SheetKeys::FIELD:
				$def = SheetKeys::field_trusted( $key, $meta, $org ) ? $set->field( $key['id'] ) : null;
				$def = null !== $def && $def->asked() ? $def : $set->by_key( $key['slug'] );
				return null !== $def && FieldDef::FIELD === $def->entry && $def->asked() ? $def->sheet_key() : null;
		}
		return null;
	}

	private static function column_map( ?Org $org, array $found, bool $e_fallback, string $lang ): array {
		$map    = self::empty_map( '' );
		$depths = null !== $org && $org->settings->type_mode() ? FieldSet::tree_order( $org->settings ) : array();
		$taken  = array();
		foreach ( $found as $column => $pair ) {
			[ $title, $target ] = $pair;
			if ( is_array( $target ) ) {
				$free = array_values( array_filter( $target, static fn( string $key ): bool => ! isset( $taken[ $key ] ) ) );
				if ( array() === $free ) {
					DomainError::raise( ErrorCode::FILE_REJECTED, array( 'reason' => 'header' ) );
				}
				$target = $free[0];
			}
			if ( null === $target ) {
				$map['ignored'][] = $title;
				continue;
			}
			if ( self::AMBIGUOUS === $target ) {
				$map['ambiguous'][] = $title;
				$map['ignored'][]   = $title;
				continue;
			}
			if ( isset( $taken[ $target ] ) ) {
				DomainError::raise( ErrorCode::FILE_REJECTED, array( 'reason' => 'header' ) );
			}
			$taken[ $target ]          = true;
			$map['columns'][ $target ] = $title;
			if ( 1 === preg_match( '/^([tdx])(\d+)$/', $target, $m ) || 'path' === $target ) {
				$map['cells'][ $target ] = (int) $column;
				if ( 'd' === ( $m[1] ?? '' ) ) {
					$map['levels'][ (int) $m[2] ][] = (int) $column;
				} elseif ( 't' === ( $m[1] ?? '' ) && isset( $depths[ (int) $m[2] ] ) && $depths[ (int) $m[2] ] < PHP_INT_MAX ) {
					$map['levels'][ $depths[ (int) $m[2] ] ][] = (int) $column;
				}
				continue;
			}
			$map['fields'][ $target ] = (int) $column;
		}
		if ( $e_fallback && array() === $map['levels'] && ! isset( $map['cells']['path'] ) && isset( $found[4] ) && null === $found[4][1] ) {
			$map['levels'][1]     = array( 4 );
			$map['cells']['d1']   = 4;
			$map['columns']['d1'] = $found[4][0];
			$map['ignored']       = array_values( array_diff( $map['ignored'], array( $found[4][0] ) ) );
		}
		ksort( $map['levels'] );
		$map['lang'] = $lang;
		$map['keyed'] = ! $e_fallback || isset( $map['cells']['path'] ) || array() !== preg_grep( '/^t\d+$/', array_keys( $map['cells'] ) );
		return $map;
	}

	private static function empty_map( string $lang ): array {
		unset( $lang );
		return array(
			'fields'    => array(),
			'cells'     => array(),
			'levels'    => array(),
			'ignored'   => array(),
			'ambiguous' => array(),
			'columns'   => array(),
			'lang'      => '',
			'keyed'     => false,
		);
	}

	private static function tiers( ?Org $org ): array {
		$index   = array();
		$add     = static function ( int $tier, string $alias, string $target, string $kind ) use ( &$index ): void {
			$alias = ReservedKeys::normal( $alias );
			if ( '' !== $alias ) {
				$index[ $alias ][ $tier ][ $target ] = $kind;
			}
		};
		$visible = null === $org ? null : FieldSet::visible_types( $org, FieldSet::hidden_root( $org->id ) );
		$set     = null === $org ? new FieldSet( array() ) : FieldSet::of( $org )->visible( $visible );
		$levels  = $set->levels();
		$fields  = array_values( array_filter( $set->fields(), static fn( FieldDef $d ): bool => $d->asked() ) );
		foreach ( FieldDef::CORES as $core ) {
			$add( 1, $core, $core, 'core' );
		}
		foreach ( self::STAFF_KEYS as $staff ) {
			$add( 1, $staff, $staff, 'staff' );
		}
		$add( 1, SheetKeys::PATH, 'path', 'level' );
		foreach ( $levels as $def ) {
			$add( 1, $def->sheet_key(), $def->sheet_key(), 'level' );
			$type = null !== $org && $org->settings->type_mode() ? $org->settings->type( $def->type_id ) : null;
			if ( null !== $type && '' !== $type->key ) {
				$add( 1, $type->key, $def->sheet_key(), 'level' );
			}
		}
		foreach ( $fields as $def ) {
			$add( 1, $def->sheet_key(), $def->sheet_key(), 'field' );
			foreach ( array_merge( array( $def->key ), $def->aka ) as $key ) {
				$add( 1, (string) $key, $def->sheet_key(), 'field' );
			}
		}
		foreach ( self::aliases() as $target => $list ) {
			foreach ( $list as $alias ) {
				$add( 2, $alias, $target, in_array( $target, self::STAFF_KEYS, true ) ? 'staff' : 'core' );
			}
		}
		foreach ( array( 'unitpath', 'διαδρομημοναδασ', __( 'Unit path', 'rooster-lms' ) ) as $alias ) {
			$add( 2, $alias, 'path', 'level' );
		}
		$current = Switcher::current();
		$labels  = static function ( string $lang, int $tier ) use ( $org, $visible, $add ): void {
			if ( null === $org ) {
				return;
			}
			$shown = FieldSet::of( $org, $lang )->visible( $visible );
			foreach ( $shown->levels() as $def ) {
				$add( $tier, $def->shown(), $def->sheet_key(), 'level' );
			}
			foreach ( $shown->fields() as $def ) {
				if ( $def->asked() ) {
					$add( $tier, $def->shown(), $def->sheet_key(), 'field' );
				}
			}
		};
		$labels( $current, 2 );
		foreach ( array_unique( array_merge( array( '', Names::default_language() ), Names::other_languages() ) ) as $lang ) {
			if ( (string) $lang !== $current ) {
				$labels( (string) $lang, 3 );
			}
		}
		foreach ( null === $org ? array() : self::level_aliases( $org->id ) as $alias => $depths ) {
			foreach ( $depths as $depth ) {
				$add( 4, $alias, 'd' . $depth, 'level' );
			}
		}
		foreach ( self::LOCATION as $alias ) {
			$add( 4, $alias, 'd1', 'level' );
		}
		$latin = array();
		foreach ( $index as $alias => $by_tier ) {
			foreach ( array( 2, 3 ) as $tier ) {
				foreach ( $by_tier[ $tier ] ?? array() as $target => $kind ) {
					if ( 'level' === $kind || 'field' === $kind ) {
						$translit = ReservedKeys::normal( Slug::transliterate( $alias ) );
						if ( '' !== $translit && $translit !== $alias ) {
							$latin[ $translit ][ $target ] = $kind;
						}
					}
				}
			}
		}
		foreach ( $latin as $alias => $targets ) {
			if ( ! isset( $index[ $alias ] ) ) {
				$index[ $alias ][5] = $targets;
			}
		}
		return $index;
	}

	private static function resolve( array $index, string $alias, ?callable $multi ): string|array|null {
		$by_tier = $index[ $alias ] ?? array();
		if ( array() === $by_tier ) {
			return null;
		}
		$off = null;
		foreach ( $by_tier as $tier => $targets ) {
			if ( isset( $targets['also_at'] ) ) {
				$off ??= null === $multi || ! $multi();
				if ( $off ) {
					unset( $by_tier[ $tier ]['also_at'] );
				}
			}
		}
		$kinds = array_unique( array_merge( array_values( $by_tier[1] ?? array() ), array_values( $by_tier[2] ?? array() ) ) );
		if ( count( $kinds ) > 1 ) {
			return self::AMBIGUOUS;
		}
		ksort( $by_tier );
		foreach ( $by_tier as $tier => $targets ) {
			if ( array() === $targets ) {
				continue;
			}
			if ( 1 === count( $targets ) ) {
				return (string) array_key_first( $targets );
			}
			$keys = array_map( 'strval', array_keys( $targets ) );
			if ( array() === array_filter( $keys, static fn( string $k ): bool => 1 !== preg_match( '/^[td]\d+$/', $k ) ) ) {
				if ( 4 === $tier ) {
					usort( $keys, static fn( string $a, string $b ): int => (int) substr( $a, 1 ) <=> (int) substr( $b, 1 ) );
				}
				return $keys;
			}
			return self::AMBIGUOUS;
		}
		return null;
	}

	private static function level_aliases( int $org_id ): array {
		if ( null === Services::org_repo()->get( $org_id ) ) {
			return array();
		}
		$out   = array();
		$above = UnitResolver::levels_hidden( $org_id );
		foreach ( array_unique( array_merge( array( Switcher::current(), '', Names::default_language() ), Names::other_languages() ) ) as $lang ) {
			foreach ( UnitLabels::depth_labels( $org_id, (string) $lang ) as $depth => $pair ) {
				$key = ReservedKeys::normal( (string) $pair[0] );
				if ( $depth > $above && '' !== $key && ! in_array( (int) $depth, $out[ $key ] ?? array(), true ) ) {
					$out[ $key ][] = (int) $depth;
				}
			}
		}
		foreach ( $out as $key => $depths ) {
			sort( $depths );
			$out[ $key ] = $depths;
		}
		return $out;
	}

	private static function aliases(): array {
		$aliases = self::legacy_aliases();
		$labels  = array(
			'email'        => __( 'E-mail', 'rooster-lms' ),
			'first_name'   => __( 'First name', 'rooster-lms' ),
			'last_name'    => __( 'Last name', 'rooster-lms' ),
			'job_role'     => __( 'Job role', 'rooster-lms' ),
			'manager'      => __( 'Manager', 'rooster-lms' ),
			'instructor'   => __( 'Instructor', 'rooster-lms' ),
			'manages'      => __( 'Manages', 'rooster-lms' ),
			'teaches'      => __( 'Teaches', 'rooster-lms' ),
			'status'       => __( 'Status', 'rooster-lms' ),
			'active_until' => __( 'Active until', 'rooster-lms' ),
			'also_at'      => self::also_at_header(),
		);
		foreach ( $labels as $key => $label ) {
			$label = ReservedKeys::normal( $label );
			if ( '' !== $label && ! in_array( $label, $aliases[ $key ], true ) ) {
				$aliases[ $key ][] = $label;
			}
		}
		return $aliases;
	}

	public static function legacy_aliases(): array {
		$out = array();
		foreach ( self::COLUMNS + self::HEADERS + array( 'also_at' => self::ALSO_AT ) as $key => $list ) {
			$out[ $key ] = array_values( array_intersect( $list, ReservedKeys::ALIASES ) );
		}
		return $out;
	}

	private static function unit_path( array $cells, array $levels ): array {
		$path    = array();
		$deepest = array() === $levels ? 0 : (int) max( array_keys( $levels ) );
		for ( $depth = 1; $depth <= $deepest; $depth++ ) {
			$cell = '';
			foreach ( $levels[ $depth ] ?? array() as $column ) {
				$cell = self::text( $cells, $column );
				if ( '' !== $cell ) {
					break;
				}
			}
			$path[] = $cell;
		}
		while ( array() !== $path && '' === end( $path ) ) {
			array_pop( $path );
		}
		return $path;
	}

	public static function unescape( $cell ) {
		if ( is_string( $cell ) && strlen( $cell ) >= 2 && "'" === $cell[0] && in_array( $cell[1], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			return substr( $cell, 1 );
		}
		return $cell;
	}

	private static function cell_text( $raw ): string {
		if ( is_float( $raw ) && is_finite( $raw ) ) {
			$fixed = number_format( $raw, 10, '.', '' );
			return rtrim( rtrim( $fixed, '0' ), '.' );
		}
		return trim( (string) $raw );
	}

	private static function several( array $path, callable $multi ): array {
		$bar = false;
		foreach ( $path as $cell ) {
			$bar = $bar || str_contains( $cell, '|' );
		}
		if ( ! $bar || ! $multi() ) {
			return array(
				'path'     => $path,
				'siblings' => array(),
			);
		}
		$last = count( $path ) - 1;
		if ( ! str_contains( $path[ $last ], '|' ) ) {
			return array(
				'path'     => $path,
				'siblings' => array(),
			);
		}
		$names = array();
		foreach ( self::entries( $path[ $last ] ) as $name ) {
			$key = mb_strtolower( $name, 'UTF-8' );
			if ( ! isset( $names[ $key ] ) ) {
				$names[ $key ] = $name;
			}
		}
		$names = array_values( $names );
		if ( array() === $names ) {
			array_pop( $path );
			while ( array() !== $path && '' === end( $path ) ) {
				array_pop( $path );
			}
			return array(
				'path'     => $path,
				'siblings' => array(),
			);
		}
		$path[ $last ] = (string) array_shift( $names );
		return array(
			'path'     => $path,
			'siblings' => array_slice( $names, 0, PlacementService::MAX - 1 ),
		);
	}

	private static function also_at( string $cell ): array {
		$out = array();
		foreach ( self::entries( $cell ) as $entry ) {
			$segments = array_values( array_filter( array_map( 'trim', (array) preg_split( '#[/>]#', $entry ) ), static fn( string $s ): bool => '' !== $s ) );
			$key      = mb_strtolower( implode( '/', $segments ), 'UTF-8' );
			if ( array() !== $segments && ! isset( $out[ $key ] ) ) {
				$out[ $key ] = $segments;
			}
		}
		return array_slice( array_values( $out ), 0, PlacementService::MAX - 1 );
	}

	public static function also_at_header(): string {
		return __( 'Also at', 'rooster-lms' );
	}

	private static function entries( string $cell ): array {
		return array_values( array_filter( array_map( 'trim', explode( '|', $cell ) ), static fn( string $entry ): bool => '' !== $entry ) );
	}

	private static function cell( array $cells, ?int $column ) {
		return null === $column ? null : ( $cells[ $column ] ?? null );
	}

	private static function flag( array $cells, ?int $column ): ?bool {
		return null === $column ? null : self::yes( $cells[ $column ] ?? null );
	}

	private static function text( array $cells, ?int $column ): string {
		return trim( (string) self::cell( $cells, $column ) );
	}

	public function preview( int $org_id, string $path, string $ext, Actor $actor, string $on_existing = Registration::OVERWRITE ): StaffPreview {
		Authorize::members( $actor, $org_id );
		$sheet   = $this->parse( $org_id, $path, $ext );
		$results = Services::registration()->predict_rows( $org_id, $sheet->rows, $actor, $on_existing );
		$rows    = array();
		$totals  = array_fill_keys( RegistrationResult::OUTCOMES, 0 );
		foreach ( $sheet->rows as $index => $row ) {
			$result = $results[ $index ] ?? RegistrationResult::typed( 'invalid', 0, array(), $row );
			++$totals[ $result->outcome ];
			$rows[] = array_merge(
				array(
					'sheet_row' => $row->sheet_row,
					'email'     => $row->email,
					'outcome'   => $result->outcome,
					'problems'  => array_values( $result->problems ),
					'values'    => self::values( $row ),
					'roles'     => $result->role_changes(),
					'fields'    => (object) self::fields_of( $row ),
				),
				$result->shape()
			);
		}
		$totals['examples_skipped'] = $sheet->examples_skipped;
		$columns = array(
			'manages' => ! empty( $sheet->columns['manages'] ),
			'teaches' => ! empty( $sheet->columns['teaches'] ),
			'ignored' => array_values( $sheet->ignored ),
		);
		if ( ! empty( $sheet->columns['also_at'] ) ) {
			$columns['also_at'] = true;
		}
		return new StaffPreview(
			$rows,
			$totals,
			self::hash( $path, $org_id, $actor ),
			$columns,
			$sheet->mode,
			$sheet->mapping,
			$sheet->missing,
			$sheet->needs_confirmation()
		);
	}

	public static function fields_of( StaffRow $row ): array {
		$out = array();
		foreach ( $row->cells as $key => $value ) {
			if ( 'x' === $key[0] && '' !== $value ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	public function apply( int $org_id, string $path, string $ext, string $preview_hash, Actor $actor, string $on_existing = Registration::OVERWRITE, bool $confirm_columns = false ): array {
		Authorize::members( $actor, $org_id );
		if ( ! hash_equals( self::hash( $path, $org_id, $actor ), $preview_hash ) ) {
			DomainError::raise( ErrorCode::FILE_REJECTED, array( 'reason' => 'header' ) );
		}
		$sheet = $this->parse( $org_id, $path, $ext );
		if ( ! $confirm_columns && $sheet->needs_confirmation() ) {
			DomainError::raise(
				ErrorCode::NEEDS_CONFIRMATION,
				array(
					'reason'  => 'columns',
					'missing' => $sheet->missing,
				)
			);
		}
		$unique     = array();
		$duplicates = 0;
		foreach ( $sheet->rows as $row ) {
			$key = strtolower( $row->email );
			if ( isset( $unique[ $key ] ) ) {
				++$duplicates;
				continue;
			}
			$unique[ $key ] = $row;
		}
		$rows = array_values( $unique );
		if ( count( $sheet->rows ) > self::INLINE_LIMIT ) {
			return array(
				'outcomes' => array(),
				'run_id'   => $this->queue( $org_id, $rows, $actor, $on_existing, $duplicates ),
			);
		}
		$outcomes            = array_fill_keys( RegistrationResult::OUTCOMES, 0 );
		$outcomes['invalid'] = $duplicates;
		foreach ( Services::registration()->register_rows( $org_id, $rows, $actor, $on_existing ) as $result ) {
			++$outcomes[ $result->outcome ];
		}
		return array(
			'outcomes' => $outcomes,
			'run_id'   => 0,
		);
	}

	public function queue( int $org_id, array $rows, Actor $actor, string $on_existing = Registration::OVERWRITE, int $duplicates = 0 ): int {
		Authorize::members( $actor, $org_id );
		$run = Services::runs()->create(
			self::RUN_KIND,
			array(
				'org'         => $org_id,
				'on_existing' => in_array( $on_existing, Registration::ON_EXISTING, true ) ? $on_existing : Registration::OVERWRITE,
				'rows'        => array_map( static fn( StaffRow $r ): array => $r->to_array(), $rows ),
			),
			$actor
		);
		if ( $duplicates > 0 ) {
			Services::runs()->add_totals( $run->id, array( 'outcomes' => array( 'invalid' => $duplicates ) ) );
		}
		Services::runs()->enqueue( $run->id );
		return $run->id;
	}

	public function handler(): RunHandler {
		return new CallbackHandler(
			self::RUN_KIND,
			function ( Run $run, array $cursor, float $deadline ): ?array {
				$rows  = array_values( (array) ( $run->options['rows'] ?? array() ) );
				$at    = max( 0, (int) ( $cursor['at'] ?? 0 ) );
				$end   = min( count( $rows ), $at + self::BATCH );
				$batch = array();
				for ( $i = $at; $i < $end; $i++ ) {
					if ( microtime( true ) >= $deadline ) {
						break;
					}
					$batch[] = StaffRow::from_array( (array) $rows[ $i ] );
				}
				$counts = array();
				foreach ( Services::registration()->register_rows( (int) ( $run->options['org'] ?? 0 ), $batch, $run->actor(), (string) ( $run->options['on_existing'] ?? Registration::OVERWRITE ) ) as $result ) {
					$counts[ $result->outcome ] = ( $counts[ $result->outcome ] ?? 0 ) + 1;
				}
				Services::runs()->add_totals( $run->id, array( 'outcomes' => $counts ) );
				$at += count( $batch );
				return $at >= count( $rows ) ? null : array( 'at' => $at );
			},
			static function ( Run $run, RunStatus $status ): void {
				unset( $status );
				Services::runs()->set_options( $run->id, array( 'org' => (int) ( $run->options['org'] ?? 0 ) ) );
			}
		);
	}

	public static function is_example_email( string $email ): bool {
		$at     = strrchr( trim( $email ), '@' );
		$domain = false === $at ? '' : strtolower( substr( $at, 1 ) );
		foreach ( self::EXAMPLE_DOMAINS as $reserved ) {
			if ( $domain === $reserved || str_ends_with( $domain, '.' . $reserved ) ) {
				return true;
			}
		}
		return false;
	}

	public static function values( StaffRow $row ): array {
		return array(
			'first_name'    => $row->first_name,
			'last_name'     => $row->last_name,
			'email'         => $row->email,
			'job_role'      => $row->job_role,
			'location'      => $row->location,
			'is_manager'    => $row->is_manager,
			'is_instructor' => $row->is_instructor,
			'status'        => null === $row->status ? '' : $row->status->slug(),
			'active_until'  => (string) $row->active_until,
		);
	}

	private static function hash( string $path, int $org_id, Actor $actor ): string {
		$bytes = is_readable( $path ) ? (string) file_get_contents( $path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the uploaded temporary file.
		return hash( 'sha256', $bytes . '|' . $org_id . '|' . $actor->user_id );
	}

	private static function date_cell( $value, bool $date1904 ) {
		if ( null === $value || '' === $value ) {
			return null;
		}
		if ( is_int( $value ) || is_float( $value ) || 1 === preg_match( '/^\d{5}(\.\d+)?$/', (string) $value ) ) {
			$date = CellDate::from_serial( (float) $value, $date1904 );
			return null === $date ? false : $date;
		}
		return StaffStatus::parse_date( (string) $value );
	}

	private static function yes( $value ): bool {
		return in_array( mb_strtolower( trim( (string) $value ), 'UTF-8' ), self::YES, true ) || 'ναί' === mb_strtolower( trim( (string) $value ), 'UTF-8' );
	}
}
