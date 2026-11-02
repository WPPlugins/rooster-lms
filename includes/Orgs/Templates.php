<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Lock;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Collate;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Slug;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\Registration\FieldDef;
use RoosterLMS\Orgs\Registration\FieldRules;
use RoosterLMS\Orgs\Registration\FieldSet;
use RoosterLMS\Orgs\Registration\FieldStore;
use RoosterLMS\Orgs\Registration\RegistrationTexts;
use RoosterLMS\Orgs\Registration\ReservedKeys;

defined( 'ABSPATH' ) || exit;

final class Templates {

	public const KINDS = array( 'builtin', 'library', 'custom', 'imported', 'saved' );

	public const DEFAULT_KEY = 'flat';

	public const BUILTINS = array( 'flat', 'org_location' );

	public static function default_key(): string {
		return self::DEFAULT_KEY;
	}

	public static function ordered( array $templates ): array {
		$first = array();
		foreach ( self::BUILTINS as $key ) {
			if ( array_key_exists( $key, $templates ) ) {
				$first[ $key ] = $templates[ $key ];
			}
		}
		return $first + array_diff_key( $templates, $first );
	}

	public static function creation_key( ?string $key ): string {
		$key = $key ?? self::default_key();
		if ( ! isset( self::all()[ $key ] ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'template' ) );
		}
		return $key;
	}

	public static function creation_levels( string $key ): ?array {
		if ( 1 !== ( self::all()[ $key ]['version'] ?? 0 ) ) {
			return null;
		}
		$entry = Levels::v1_templates()[ $key ] ?? null;
		if ( null === $entry || $entry['defaults'] ) {
			return null;
		}
		foreach ( $entry['levels'] as $level ) {
			if ( empty( $level['default_labels'] ) ) {
				return null;
			}
		}
		return $entry['levels'];
	}

	public static function creation_apply( int $org_id, string $key, Actor $actor ): ?Org {
		if ( null !== self::creation_levels( $key ) ) {
			return null;
		}
		if ( 2 === ( self::all()[ $key ]['version'] ?? 1 ) ) {
			Transaction::after_commit(
				static function () use ( $org_id, $key, $actor ): void {
					try {
						Levels::apply( $org_id, $key, $actor );
					} catch ( DomainError $e ) {
						unset( $e );
					}
				}
			);
			return null;
		}
		return ( Levels::v1_templates()[ $key ]['defaults'] ?? true ) ? null : Levels::apply( $org_id, $key, $actor );
	}

	public static function all(): array {
		$out = array();
		foreach ( Levels::v1_templates() as $key => $template ) {
			$out[ $key ] = array(
				'label'   => (string) $template['label'],
				'kind'    => self::kind( $template['kind'] ?? null, in_array( $key, array( 'flat', 'org_location' ), true ) ? 'builtin' : 'library' ),
				'version' => 1,
				'offered' => true,
			);
		}
		foreach ( self::v2() as $key => $payload ) {
			$out[ $key ] = array(
				'label'   => self::text( $payload['label'] ?? null, Names::display_language(), $key ),
				'kind'    => self::kind( $payload['kind'] ?? null, 'library' ),
				'version' => 2,
				'offered' => false !== ( $payload['offered'] ?? true ),
			);
		}
		return self::ordered( Collate::sort( $out, static fn( array $t ): string => (string) $t['label'], Names::display_language() ) );
	}

	public static function get( string $key ): ?array {
		if ( 1 !== preg_match( '/^[a-z0-9_-]{1,64}$/', $key ) ) {
			return null;
		}
		$body = apply_filters( 'rooster_lms_structure_template', null, $key );
		if ( is_array( $body ) ) {
			return $body;
		}
		return Levels::v1_templates()[ $key ] ?? null;
	}

	public static function v2(): array {
		$filtered = apply_filters( 'rooster_lms_structure_templates', array() );
		$out      = array();
		foreach ( is_array( $filtered ) ? $filtered : array() as $key => $payload ) {
			if ( is_string( $key ) && 1 === preg_match( '/^[a-z0-9_-]{1,64}$/', $key ) && is_array( $payload ) ) {
				$out[ $key ] = $payload;
			}
		}
		return $out;
	}

	public static function chain( array $payload ): ?array {
		$types = array();
		foreach ( (array) ( $payload['types'] ?? array() ) as $type ) {
			if ( is_array( $type ) && is_string( $type['key'] ?? null ) ) {
				$types[ $type['key'] ] = $type;
			}
		}
		$tops = array_keys( array_filter( $types, static fn( array $t ): bool => ! empty( $t['top'] ) ) );
		if ( 1 !== count( $tops ) ) {
			return null;
		}
		$lang  = Names::default_language();
		$chain = array();
		$key   = $tops[0];
		while ( null !== $key ) {
			if ( isset( $chain[ $key ] ) || ! isset( $types[ $key ] ) ) {
				return null;
			}
			$type          = $types[ $key ];
			$chain[ $key ] = array(
				'singular' => self::text( $type['singular'] ?? null, $lang, $key ),
				'plural'   => self::text( $type['plural'] ?? null, $lang, $key ),
				'icon'     => is_string( $type['icon'] ?? null ) ? (string) $type['icon'] : '',
				'flags'    => max( 0, min( Level::ALL, (int) ( $type['flags'] ?? Level::ALL ) ) ),
			);
			$children      = array_values( array_diff( array_map( 'strval', (array) ( $type['children'] ?? array() ) ), array( $key ) ) );
			if ( count( $children ) > 1 ) {
				return null;
			}
			$key = $children[0] ?? null;
		}
		return count( $chain ) === count( $types ) && count( $chain ) <= OrgUnitService::MAX_DEPTH ? array_values( $chain ) : null;
	}

	public const MAX_SECTIONS = 100;

	private const CASE_BATCH = 500;

	public const PRESETS = array( 'multi_unit', 'multi_org' );

	public static function apply( int $org_id, string $key, Actor $actor, ?array $map = null ): array {
		$body = self::body( $key );
		if ( null === $body ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'template' ) );
		}
		Authorize::org_write( $actor, $org_id );
		if ( ! self::is_v2( $body ) ) {
			$org = Services::org_repo()->get( $org_id );
			if ( null === $org ) {
				DomainError::raise( ErrorCode::NOT_FOUND );
			}
			if ( ! $org->settings->type_mode() ) {
				return array(
					'org'             => Levels::apply_v1( $org_id, $key, $actor ),
					'presets_skipped' => array(),
					'created'         => array(),
				);
			}
			$body = self::upgrade_v1( $key, $body );
		}
		$plan   = self::plan( $body );
		$source = self::source( $body );
		$kind = OrgKind::of_template( $key, $body );
		$out  = Transaction::run(
			static function () use ( $org_id, $key, $actor, $map, $plan, $source, $kind ): array {
			Lock::exclusive( Lock::ORG_TREE . $org_id );
				if ( '' !== $source ) {
					if ( true !== apply_filters( 'rooster_lms_structure_template_current', true, $key, $source ) ) {
						DomainError::raise(
							ErrorCode::INVALID,
							array(
								'reason' => 'template',
								'stale'  => true,
							)
						);
					}
				}
				$row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'orgs' ), $org_id );
				if ( null === $row || OrgStatus::DELETED->value === (int) $row['status'] ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$org   = Org::from_row( $row );
				$units = Db::rows( 'SELECT id, parent_id, depth, position, type_id, seat_limit FROM %i WHERE org_id = %d AND state = %d ORDER BY id FOR UPDATE', Db::table( 'org_units' ), $org_id, OrgUnit::ACTIVE );
				$ids   = self::type_ids( $org->settings, $plan );
				if ( null === $map && count( $units ) > 1 ) {
					self::refuse_map(
						array(
							array(
								'unit_id' => 0,
								'reason'  => 'required',
							),
						)
					);
				}
				$held  = self::held( $org_id, $units, true );
				$check = self::check_units( $org->settings, $plan, $units, $map, $held );
				if ( array() !== $check['violations'] ) {
					self::refuse_map( $check['violations'] );
				}
				$retype = array();
				$now    = array_column( $units, 'type_id', 'id' );
				foreach ( $check['keys'] as $unit_id => $type_key ) {
					if ( (int) ( $now[ $unit_id ] ?? 0 ) !== $ids[ $type_key ] ) {
						$retype[ $unit_id ] = $ids[ $type_key ];
					}
				}
				if ( ! $org->settings->type_mode() ) {
					foreach ( Db::rows( 'SELECT id, depth FROM %i WHERE org_id = %d AND state = %d AND depth > 0 /* stable under tree lock */', Db::table( 'org_units' ), $org_id, OrgUnit::ARCHIVED ) as $archived ) {
						$type_key = self::mapped( $map, 'level_' . (int) $archived['depth'], (int) $archived['depth'], (int) $archived['id'] );
						if ( null !== $type_key && isset( $ids[ $type_key ] ) ) {
							$retype[ (int) $archived['id'] ] = $ids[ $type_key ];
						}
					}
				}
				foreach ( array_chunk( $retype, self::CASE_BATCH, true ) as $chunk ) {
					$case = '';
					$args = array( Db::table( 'org_units' ) );
					foreach ( $chunk as $unit_id => $type_id ) {
						$case  .= ' WHEN %d THEN %d';
						$args[] = $unit_id;
						$args[] = $type_id;
					}
					$args[] = $org_id;
					$args   = array_merge( $args, array_keys( $chunk ) );
					Db::query( 'UPDATE %i SET type_id = CASE id' . $case . ' END WHERE org_id = %d AND id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', $args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the CASE is constant WHEN %d THEN %d pairs and the IN list placeholders; every value is a replacement.
				}
				$patch = array(
					'types'           => self::types_of( $plan, $ids ),
					'types_next'      => max( array_merge( array( $org->settings->types_next ), array_map( static fn( int $id ): int => $id + 1, array_values( $ids ) ) ) ),
					'unit_word'       => self::word_of( $plan['unit_word'] ),
					'cohort_word'     => self::word_of( $plan['cohort_word'] ),
					'manager_word'    => self::word_of( $plan['manager_word'] ),
					'template'        => $key,
					'template_source' => $source,
				);
				if ( ! $org->settings->type_mode() ) {
					$patch['levels'] = null;
				}
				if ( '' !== $plan['ui_template'] && '' === $org->settings->ui_template ) {
					$patch['ui_template'] = $plan['ui_template'];
				}
				if ( '' !== $kind['text'] ) {
					$patch['kind_if_empty'] = $kind['text'];
				}
				$regf  = self::registration_patch( $org_id, $org->settings, $org->settings->with( $patch ), $plan, $ids, self::depth_map( $org->settings, $map, $units, $check['keys'], $ids ) );
				$patch = $patch + $regf['patch'];
				try {
					$fresh = Services::orgs()->template_write( static fn(): Org => Services::orgs()->update_settings( $org_id, $patch, $actor, false ) );
				} catch ( DomainError $e ) {
					if ( ErrorCode::INVALID === $e->error && in_array( (string) ( $e->data['reason'] ?? '' ), array( 'type_flags', 'type_rule', 'type_in_use' ), true ) ) {
						self::refuse_map( array( array( 'unit_id' => 0 ) + $e->data ) );
					}
					throw $e;
				}
				$skipped = array();
				foreach ( self::PRESETS as $preset ) {
					if ( empty( $plan['presets'][ $preset ] ) || $fresh->settings->{$preset} ) {
						continue;
					}
					try {
						$fresh = Transaction::run( static fn(): Org => Services::orgs()->update_settings( $org_id, array( $preset => true ), $actor ) );
					} catch ( DomainError $e ) {
						$skipped[] = $preset;
					}
				}
				$created = array();
				$refs    = array();
				foreach ( self::section_plan( $plan, $units, $check['keys'] ) as $op ) {
					$parent               = null !== $op['parent_ref'] ? ( $refs[ $op['parent_ref'] ] ?? 0 ) : $op['parent_unit'];
					$unit                 = Services::org_units()->create( $org_id, $parent, $op['name'], $actor, '', null, $ids[ $op['type'] ] );
					$refs[ $op['ref'] ]   = $unit->id;
					$created[ $unit->id ] = $op['i18n'];
				}
				$texts = isset( $regf['patch']['registration'] ) && null !== $plan['registration'] ? array(
					'before' => $regf['before'],
					'fields' => $plan['registration']['fields'],
				) : null;
				Transaction::after_commit(
					static function () use ( $org_id, $plan, $ids, $created, $texts, $kind ): void {
						self::write_i18n( $org_id, $plan, $ids, $created, $texts );
						OrgKind::import( $org_id, $kind['text'], $kind['i18n'] );
					}
				);
				return array(
					'org'             => $fresh,
					'presets_skipped' => $skipped,
					'created'         => array_keys( $created ),
					'fields_skipped'  => $regf['skipped'],
					'fields_adjusted' => $regf['adjusted'],
				);
			}
		);
		Services::org_unit_repo()->forget();
		return $out;
	}

	public static function preview( int $org_id, string $key, Actor $actor, ?array $map = null ): array {
		$body = self::body( $key );
		if ( null === $body ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'template' ) );
		}
		Authorize::org_write( $actor, $org_id );
		$org = Services::org_repo()->get( $org_id );
		if ( null === $org ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( ! self::is_v2( $body ) ) {
			$body = self::upgrade_v1( $key, $body );
		}
		$plan  = self::plan( $body );
		$units = array();
		foreach ( Services::org_unit_repo()->for_org( $org_id ) as $unit ) {
			$units[] = array(
				'id'         => $unit->id,
				'parent_id'  => $unit->parent_id,
				'depth'      => $unit->depth,
				'position'   => $unit->position,
				'type_id'    => $unit->type_id,
				'seat_limit' => $unit->seat_limit,
			);
		}
		$side     = $org->settings->type_mode() ? 'types' : 'levels';
		$proposal = array(
			$side   => self::propose( $org->settings, $plan, $units ),
			'units' => array(),
		);
		foreach ( array( 'types', 'levels', 'units' ) as $part ) {
			if ( is_array( $map[ $part ] ?? null ) ) {
				$proposal[ $part ] = array_replace( $proposal[ $part ] ?? array(), $map[ $part ] );
			}
		}
		$check = self::check_units( $org->settings, $plan, $units, $proposal, self::held( $org_id, $units, false ) );
		return array(
			'proposal'   => $proposal,
			'violations' => array_slice( $check['violations'], 0, 100 ),
			'counts'     => array(
				'units'      => count( array_filter( $units, static fn( array $u ): bool => (int) $u['depth'] > 0 ) ),
				'mapped'     => count( $check['keys'] ),
				'violations' => count( $check['violations'] ),
				'sections'   => count( self::section_plan( $plan, $units, $check['keys'] ) ),
			),
		);
	}

	public static function validate_sections( array $template ): array {
		$types = array();
		foreach ( (array) ( $template['types'] ?? array() ) as $type ) {
			if ( is_array( $type ) && is_string( $type['key'] ?? null ) ) {
				$types[ $type['key'] ] = array(
					'top'      => ! empty( $type['top'] ),
					'children' => array_map( 'strval', (array) ( $type['children'] ?? array() ) ),
				);
			}
		}
		$out   = array();
		$count = 0;
		$walk  = static function ( $sections, ?string $host, string $path, int $depth ) use ( &$walk, &$out, &$count, $types ): void {
			foreach ( is_array( $sections ) ? $sections : array() as $section ) {
				++$count;
				$name = is_array( $section ) ? self::text( $section['name'] ?? null, Names::default_language() ) : '';
				$here = ( '' === $path ? '' : $path . ' › ' ) . ( '' !== $name ? $name : '?' );
				$type = is_array( $section ) && is_string( $section['type'] ?? null ) ? $section['type'] : '';
				if ( '' === trim( $name ) ) {
					$out[] = array(
						'path'   => $here,
						'reason' => 'name',
					);
				}
				if ( $depth > OrgUnitService::MAX_DEPTH ) {
					$out[] = array(
						'path'   => $here,
						'reason' => 'depth',
					);
					continue;
				}
				if ( ! isset( $types[ $type ] ) ) {
					$out[] = array(
						'path'   => $here,
						'reason' => 'type',
					);
					continue;
				}
				if ( null === $host && ! $types[ $type ]['top'] ) {
					$out[] = array(
						'path'   => $here,
						'reason' => 'top',
					);
				} elseif ( null !== $host && ! in_array( $type, $types[ $host ]['children'] ?? array(), true ) ) {
					$out[] = array(
						'path'   => $here,
						'reason' => 'child',
					);
				}
				$walk( $section['children'] ?? array(), $type, $here, $depth + 1 );
			}
		};
		$walk( $template['sections'] ?? array(), null, '', 1 );
		if ( $count > self::MAX_SECTIONS ) {
			array_unshift(
				$out,
				array(
					'path'   => '',
					'reason' => 'count',
				)
			);
		}
		return $out;
	}

	private static function body( string $key ): ?array {
		$body = self::get( $key );
		if ( null === $body || ! self::is_v2( $body ) ) {
			$listed = self::v2()[ $key ] ?? null;
			if ( is_array( $listed ) && self::is_v2( $listed ) ) {
				return $listed;
			}
		}
		return $body;
	}

	private static function is_v2( array $body ): bool {
		return 2 === (int) ( $body['version'] ?? 0 ) || ( isset( $body['types'] ) && ! isset( $body['levels'] ) );
	}

	private static function upgrade_v1( string $key, array $body ): array {
		$default = Names::default_language();
		$levels  = array_values( array_filter( (array) ( $body['levels'] ?? array() ), static fn( $l ): bool => is_array( $l ) && (int) ( $l['depth'] ?? 0 ) >= 1 ) );
		$types   = array();
		$count   = count( $levels );
		foreach ( $levels as $i => $level ) {
			$depth    = (int) $level['depth'];
			$singular = array( $default => (string) ( $level['singular'] ?? '' ) );
			$plural   = array( $default => (string) ( $level['plural'] ?? '' ) );
			foreach ( is_array( $level['i18n'] ?? null ) ? $level['i18n'] : array() as $lang => $texts ) {
				if ( is_array( $texts ) ) {
					$singular[ (string) $lang ] = (string) ( $texts['singular'] ?? '' );
					$plural[ (string) $lang ]   = (string) ( $texts['plural'] ?? '' );
				}
			}
			$types[] = array(
				'key'      => 'level_' . $depth,
				'singular' => $singular,
				'plural'   => $plural,
				'icon'     => (string) ( $level['icon'] ?? '' ),
				'flags'    => (int) ( $level['flags'] ?? Level::ALL ),
				'top'      => 0 === $i,
				'children' => $i + 1 < $count ? array( 'level_' . ( $depth + 1 ) ) : array(),
			);
		}
		return array(
			'key'      => $key,
			'version'  => 2,
			'label'    => $body['label'] ?? $key,
			'types'    => $types,
			'sections' => array(),
		);
	}

	public static function type_slugs( array $body ): array {
		$default = Names::default_language();
		$out     = array();
		$taken   = array();
		foreach ( is_array( $body['types'] ?? null ) ? array_values( $body['types'] ) : array() as $type ) {
			$key = is_array( $type ) && is_string( $type['key'] ?? null ) ? $type['key'] : '';
			if ( '' === $key || isset( $out[ $key ] ) ) {
				continue;
			}
			$singular       = Level::clean_label( self::text( $type['singular'] ?? null, $default ) );
			$slug           = null === $singular ? '' : Slug::from_name( $singular, UnitTypes::KEY_MAX );
			$slug           = Slug::unique( '' !== $slug ? $slug : $key, static fn( string $k ): bool => isset( $taken[ $k ] ), UnitTypes::KEY_MAX );
			$taken[ $slug ] = true;
			$out[ $key ]    = $slug;
		}
		return $out;
	}

	private static function plan( array $body ): array {
		$default = Names::default_language();
		$types   = array();
		$raw     = is_array( $body['types'] ?? null ) ? array_values( $body['types'] ) : array();
		if ( array() === $raw || count( $raw ) > UnitType::MAX_TYPES ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'template' ) );
		}
		foreach ( $raw as $type ) {
			$key      = is_array( $type ) && is_string( $type['key'] ?? null ) ? $type['key'] : '';
			$singular = Level::clean_label( self::text( $type['singular'] ?? null, $default ) );
			$plural   = Level::clean_label( self::text( $type['plural'] ?? null, $default ) );
			if ( 1 !== preg_match( '/^[a-z0-9_]{1,32}$/', $key ) || isset( $types[ $key ] ) || null === $singular || null === $plural ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'template' ) );
			}
			$manager       = self::plan_word( $type['manager'] ?? null );
			$types[ $key ] = array(
				'singular' => $singular,
				'plural'   => $plural,
				'icon'     => is_string( $type['icon'] ?? null ) ? substr( (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( $type['icon'] ) ), 0, 64 ) : '',
				'flags'    => max( 0, min( Level::ALL, (int) ( $type['flags'] ?? Level::ALL ) ) ),
				'top'      => ! empty( $type['top'] ),
				'children' => array_values( array_unique( array_map( 'strval', (array) ( $type['children'] ?? array() ) ) ) ),
				'i18n'     => self::i18n( $type['singular'] ?? null, $type['plural'] ?? null ),
				'manager'  => $manager,
			);
		}
		$stored = array_intersect_key( self::type_slugs( $body ), $types );
		$top    = false;
		foreach ( $types as $type ) {
			$top = $top || $type['top'];
			foreach ( $type['children'] as $child ) {
				if ( ! isset( $types[ $child ] ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'template' ) );
				}
			}
		}
		if ( ! $top ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'template' ) );
		}
		$violations = self::validate_sections( $body );
		if ( array() !== $violations ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason'     => 'sections',
					'violations' => $violations,
				)
			);
		}
		$presets = array();
		foreach ( self::PRESETS as $preset ) {
			$presets[ $preset ] = true === ( $body['presets'][ $preset ] ?? false );
		}
		$registration = self::parse_registration( $body );
		if ( array() !== $registration['violations'] ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason'     => 'registration',
					'violations' => array_slice( $registration['violations'], 0, 100 ),
				)
			);
		}
		return array(
			'types'        => $types,
			'stored'       => $stored,
			'sections'     => is_array( $body['sections'] ?? null ) ? array_values( $body['sections'] ) : array(),
			'unit_word'    => self::plan_word( $body['unit_word'] ?? null ),
			'cohort_word'  => self::plan_word( $body['cohort_word'] ?? null ),
			'manager_word' => self::plan_word( $body['manager_word'] ?? null ),
			'presets'      => $presets,
			'ui_template'  => is_string( $body['ui_template'] ?? null ) && 1 === preg_match( OrgSettings::LOOK_KEY, $body['ui_template'] ) ? $body['ui_template'] : '',
			'registration' => $registration['registration'],
		);
	}

	private static function plan_word( $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$default  = Names::default_language();
		$singular = Level::clean_label( self::text( $raw['singular'] ?? null, $default ) );
		$plural   = Level::clean_label( self::text( $raw['plural'] ?? null, $default ) );
		if ( null === $singular || null === $plural ) {
			return null;
		}
		return array(
			'singular' => $singular,
			'plural'   => $plural,
			'i18n'     => self::i18n( $raw['singular'] ?? null, $raw['plural'] ?? null ),
		);
	}

	private static function word_of( ?array $word ): ?array {
		return null === $word ? null : array(
			'singular' => $word['singular'],
			'plural'   => $word['plural'],
		);
	}

	private static function i18n( $singular, $plural ): array {
		$out    = array();
		$others = Names::other_languages();
		foreach ( array(
			'singular' => $singular,
			'plural'   => $plural,
		) as $form => $texts ) {
			foreach ( is_array( $texts ) ? $texts : array() as $code => $text ) {
				$lang  = Names::match( (string) $code );
				$clean = Level::clean_label( $text );
				if ( '' !== $lang && in_array( $lang, $others, true ) && null !== $clean ) {
					$out[ $lang ][ $form ] = $clean;
				}
			}
		}
		return $out;
	}

	private static function type_ids( OrgSettings $settings, array $plan ): array {
		$have = array();
		$next = max( 1, $settings->types_next );
		if ( $settings->type_mode() ) {
			foreach ( $settings->types() as $type ) {
				$have[ $type->key ] = $type->id;
				$next               = max( $next, $type->id + 1 );
			}
		}
		$out  = array();
		$used = array();
		foreach ( array_keys( $plan['types'] ) as $key ) {
			$id = null;
			foreach ( array( $plan['stored'][ $key ] ?? '', (string) $key ) as $org_key ) {
				if ( null === $id && isset( $have[ $org_key ] ) && ! isset( $used[ $have[ $org_key ] ] ) ) {
					$id = $have[ $org_key ];
				}
			}
			$id        ??= $next++;
			$used[ $id ] = true;
			$out[ $key ] = $id;
		}
		if ( $next > UnitType::MAX_ID + 1 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'types' ) );
		}
		return $out;
	}

	private static function types_of( array $plan, array $ids ): array {
		$out = array();
		foreach ( $plan['types'] as $key => $type ) {
			$row = array(
				'id'       => $ids[ $key ],
				'key'      => (string) ( $plan['stored'][ $key ] ?? $key ),
				'singular' => $type['singular'],
				'plural'   => $type['plural'],
				'icon'     => $type['icon'],
				'flags'    => $type['flags'],
				'children' => array_map( static fn( string $c ): int => $ids[ $c ], $type['children'] ),
				'top'      => $type['top'],
			);
			if ( null !== $type['manager'] ) {
				$row['manager_singular'] = $type['manager']['singular'];
				$row['manager_plural']   = $type['manager']['plural'];
			}
			$out[] = $row;
		}
		return $out;
	}

	private static function held( int $org_id, array $units, bool $locked ): array {
		global $wpdb;
		$out  = array(
			'members'  => array(),
			'wallet'   => array(),
			'managers' => array(),
		);
		$lock = $locked ? ' LOCK IN SHARE MODE' : '';
		if ( count( $units ) <= 1 ) {
			return $out;
		}
		foreach ( $units as $unit ) {
			if ( null !== $unit['seat_limit'] ) {
				$out['wallet'][ (int) $unit['id'] ] = 1;
			}
		}
		foreach ( Db::rows( SqlPart::of( 'SELECT location_id AS u, COUNT(*) AS n FROM %i WHERE org_id = %d AND left_at IS NULL AND location_id IS NOT NULL GROUP BY location_id', Db::table( 'org_members' ), $org_id )->add( $lock ) ) as $row ) {
			$out['members'][ (int) $row['u'] ] = (int) $row['n'];
		}
		$out['managers'] = Levels::not_ended( Db::rows( SqlPart::of( 'SELECT unit_id AS u, starts_on, ends_on, COUNT(*) AS n FROM %i WHERE org_id = %d AND open_slot = 1 GROUP BY unit_id, starts_on, ends_on', Db::table( 'role_assignments' ), $org_id )->add( $lock ) ), 'u', InForce::day( $org_id ) );
		return $out;
	}

	private static function check_units( OrgSettings $settings, array $plan, array $units, ?array $map, array $held ): array {
		$keys = array();
		$out  = array();
		$by   = array();
		foreach ( $units as $unit ) {
			$by[ (int) $unit['id'] ] = $unit;
		}
		foreach ( $units as $unit ) {
			$id = (int) $unit['id'];
			if ( (int) $unit['depth'] <= 0 ) {
				continue;
			}
			if ( $settings->type_mode() ) {
				$old_key = $settings->type( (int) $unit['type_id'] )?->key ?? '';
				$key     = self::mapped( $map, $old_key, (int) $unit['type_id'], $id, true );
				$key   ??= self::template_key( $plan, $old_key );
			} else {
				$key = self::mapped( $map, 'level_' . (int) $unit['depth'], (int) $unit['depth'], $id );
			}
			if ( null === $key ) {
				$out[] = array(
					'unit_id' => $id,
					'reason'  => 'unmapped',
				);
				continue;
			}
			if ( ! isset( $plan['types'][ $key ] ) ) {
				$out[] = array(
					'unit_id' => $id,
					'reason'  => 'unknown_type',
					'type'    => $key,
				);
				continue;
			}
			$keys[ $id ] = $key;
		}
		foreach ( $keys as $id => $key ) {
			$parent = $by[ (int) $by[ $id ]['parent_id'] ] ?? null;
			if ( null === $parent || (int) $parent['depth'] <= 0 ) {
				$fits = $plan['types'][ $key ]['top'];
			} else {
				$parent_key = $keys[ (int) $parent['id'] ] ?? null;
				$fits       = null === $parent_key || in_array( $key, $plan['types'][ $parent_key ]['children'], true );
			}
			if ( ! $fits ) {
				$out[] = array(
					'unit_id'     => $id,
					'reason'      => 'type_rule',
					'parent_type' => null === $parent || (int) $parent['depth'] <= 0 ? '' : ( $keys[ (int) $parent['id'] ] ?? '' ),
					'child_type'  => $key,
				);
			}
			foreach ( array(
				'members'  => Level::ALLOWS_MEMBERS,
				'wallet'   => Level::ALLOWS_WALLET,
				'managers' => Level::ALLOWS_MANAGERS,
			) as $flag => $bit ) {
				$count = (int) ( $held[ $flag ][ $id ] ?? 0 );
				if ( $count > 0 && ( $plan['types'][ $key ]['flags'] & $bit ) !== $bit ) {
					$out[] = array(
						'unit_id' => $id,
						'reason'  => 'type_flags',
						'type'    => $key,
						'flag'    => $flag,
						'count'   => $count,
					);
				}
			}
		}
		return array(
			'keys'       => $keys,
			'violations' => $out,
		);
	}

	private static function template_key( array $plan, string $org_key ): ?string {
		if ( '' === $org_key ) {
			return null;
		}
		$found = array_search( $org_key, $plan['stored'] ?? array(), true );
		if ( false !== $found ) {
			return (string) $found;
		}
		return isset( $plan['types'][ $org_key ] ) ? $org_key : null;
	}

	private static function mapped( ?array $map, string $old_key, int $old_id, int $unit_id, bool $types = false ): ?string {
		if ( null === $map ) {
			return null;
		}
		$units = is_array( $map['units'] ?? null ) ? $map['units'] : array();
		if ( is_string( $units[ $unit_id ] ?? null ) && '' !== $units[ $unit_id ] ) {
			return $units[ $unit_id ];
		}
		foreach ( $types ? array( 'types', 'levels' ) : array( 'levels', 'types' ) as $part ) {
			$side = is_array( $map[ $part ] ?? null ) ? $map[ $part ] : array();
			foreach ( array( $old_key, (string) $old_id ) as $index ) {
				if ( '' !== $index && is_string( $side[ $index ] ?? null ) && '' !== $side[ $index ] ) {
					return $side[ $index ];
				}
			}
		}
		return null;
	}

	private static function propose( OrgSettings $settings, array $plan, array $units ): array {
		$out = array();
		if ( $settings->type_mode() ) {
			foreach ( $settings->types() as $type ) {
				$key = self::template_key( $plan, $type->key );
				if ( null !== $key ) {
					$out[ $type->key ] = $key;
				}
			}
			return $out;
		}
		$at    = array();
		$level = array();
		foreach ( $plan['types'] as $key => $type ) {
			if ( $type['top'] ) {
				$level[ $key ] = true;
			}
		}
		for ( $depth = 1; $depth <= OrgUnitService::MAX_DEPTH && array() !== $level; $depth++ ) {
			$at[ $depth ] = array_keys( $level );
			$next         = array();
			foreach ( array_keys( $level ) as $key ) {
				foreach ( $plan['types'][ $key ]['children'] as $child ) {
					$next[ $child ] = true;
				}
			}
			$level = $next;
		}
		$depths = array();
		foreach ( $units as $unit ) {
			if ( (int) $unit['depth'] > 0 ) {
				$depths[ (int) $unit['depth'] ] = true;
			}
		}
		foreach ( array_keys( $depths ) as $depth ) {
			if ( 1 === count( $at[ $depth ] ?? array() ) ) {
				$out[ 'level_' . $depth ] = (string) $at[ $depth ][0];
			}
		}
		ksort( $out );
		return $out;
	}

	private static function section_plan( array $plan, array $units, array $keys ): array {
		$children = array();
		$root     = 0;
		foreach ( $units as $unit ) {
			if ( (int) $unit['depth'] <= 0 ) {
				$root = (int) $unit['id'];
				continue;
			}
			$children[ (int) $unit['parent_id'] ][] = $unit;
		}
		foreach ( $children as $parent => $list ) {
			usort( $list, static fn( array $a, array $b ): int => array( (int) $a['position'], (int) $a['id'] ) <=> array( (int) $b['position'], (int) $b['id'] ) );
			$children[ $parent ] = $list;
		}
		$ops     = array();
		$default = Names::default_language();
		$create  = static function ( array $section, ?int $parent_unit, ?int $parent_ref ) use ( &$create, &$ops, $default ): void {
			$ref   = count( $ops );
			$ops[] = array(
				'ref'         => $ref,
				'parent_unit' => $parent_unit,
				'parent_ref'  => $parent_ref,
				'type'        => (string) $section['type'],
				'name'        => self::text( $section['name'] ?? null, $default ),
				'i18n'        => self::name_i18n( $section['name'] ?? null ),
			);
			foreach ( is_array( $section['children'] ?? null ) ? $section['children'] : array() as $child ) {
				if ( is_array( $child ) ) {
					$create( $child, null, $ref );
				}
			}
		};
		$match   = static function ( array $sections, int $host ) use ( &$match, &$create, $children, $keys ): void {
			$by_type = array();
			foreach ( $sections as $section ) {
				if ( is_array( $section ) && is_string( $section['type'] ?? null ) ) {
					$by_type[ $section['type'] ][] = $section;
				}
			}
			foreach ( $by_type as $type => $list ) {
				$existing = array_values( array_filter( $children[ $host ] ?? array(), static fn( array $u ): bool => ( $keys[ (int) $u['id'] ] ?? '' ) === $type ) );
				if ( array() === $existing ) {
					foreach ( $list as $section ) {
						$create( $section, $host, null );
					}
					continue;
				}
				foreach ( $list as $k => $section ) {
					if ( isset( $existing[ $k ] ) ) {
						$match( is_array( $section['children'] ?? null ) ? $section['children'] : array(), (int) $existing[ $k ]['id'] );
					}
				}
			}
		};
		if ( $root > 0 ) {
			$match( $plan['sections'], $root );
		}
		return $ops;
	}

	private static function name_i18n( $texts ): array {
		$out    = array();
		$others = Names::other_languages();
		foreach ( is_array( $texts ) ? $texts : array() as $code => $text ) {
			$lang = Names::match( (string) $code );
			if ( '' !== $lang && in_array( $lang, $others, true ) && is_string( $text ) && '' !== trim( $text ) ) {
				$out[ $lang ] = mb_substr( trim( sanitize_text_field( $text ) ), 0, 190 );
			}
		}
		return $out;
	}

	private static function refuse_map( array $violations ): never {
		DomainError::raise(
			ErrorCode::INVALID,
			array(
				'reason'     => 'map',
				'violations' => array_slice( $violations, 0, 100 ),
				'count'      => count( $violations ),
				'unit_ids'   => array_slice( TemplateMapping::refused_units( array( 'violations' => $violations ) ), 0, 100 ),
			)
		);
	}

	private static function write_i18n( int $org_id, array $plan, array $ids, array $created, ?array $regf = null ): void {
		Services::org_repo()->forget( $org_id );
		$org = Services::org_repo()->get( $org_id );
		if ( null === $org ) {
			return;
		}
		$strings = Services::strings();
		$texts   = $org->settings->type_texts();
		$sources = array();
		foreach ( $plan['types'] as $key => $type ) {
			$sources[ 'type_' . $ids[ $key ] ] = $type['i18n'];
			if ( null !== $type['manager'] ) {
				$sources[ 'type_' . $ids[ $key ] . '_manager' ] = $type['manager']['i18n'];
			}
		}
		foreach ( array( 'unit_word', 'cohort_word', 'manager_word' ) as $word ) {
			if ( null !== $plan[ $word ] ) {
				$sources[ $word ] = $plan[ $word ]['i18n'];
			}
		}
		foreach ( $sources as $prefix => $by_lang ) {
			foreach ( $by_lang as $lang => $forms ) {
				foreach ( $forms as $form => $text ) {
					$field = $prefix . '_' . $form;
					if ( isset( $texts[ $field ] ) ) {
						$strings->import_translation( TextObject::ORG, $org_id, $texts[ $field ], (string) $lang, $text, true, $field );
					}
				}
			}
		}
		$units = array() === $created ? array() : Services::org_unit_repo()->get_many( array_keys( $created ) );
		foreach ( $created as $unit_id => $by_lang ) {
			foreach ( isset( $units[ $unit_id ] ) ? $by_lang : array() as $lang => $name ) {
				$strings->import_translation( TextObject::LOCATION, $unit_id, $units[ $unit_id ]->name, (string) $lang, $name, true );
			}
		}
		if ( null !== $regf ) {
			self::import_field_texts( $org, $regf['before'], $regf['fields'] );
		}
		Levels::forget();
	}

	private const REG_ENTRIES = 100;

	public static function validate_registration( array $template ): array {
		return self::parse_registration( $template )['violations'];
	}

	private static function parse_registration( array $template ): array {
		$out = array(
			'registration' => null,
			'violations'   => array(),
		);
		if ( ! isset( $template['registration'] ) ) {
			return $out;
		}
		$raw = $template['registration'];
		$bad = static function ( string $path, string $reason ) use ( &$out ): void {
			$out['violations'][] = array(
				'path'   => $path,
				'reason' => $reason,
			);
		};
		if ( ! is_array( $raw ) || ! is_array( $raw['fields'] ?? null ) || ! array_is_list( $raw['fields'] ) || count( $raw['fields'] ) > self::REG_ENTRIES ) {
			$bad( 'registration', 'reg_entry' );
			return $out;
		}
		$types   = array();
		$tkeys   = array();
		$tlabels = array();
		foreach ( is_array( $template['types'] ?? null ) ? $template['types'] : array() as $type ) {
			if ( ! is_array( $type ) || ! is_string( $type['key'] ?? null ) ) {
				continue;
			}
			$types[ $type['key'] ]                       = $type;
			$tkeys[ ReservedKeys::normal( $type['key'] ) ] = true;
			foreach ( array( 'singular', 'plural' ) as $form ) {
				foreach ( is_array( $type[ $form ] ?? null ) ? $type[ $form ] : array( $type[ $form ] ?? '' ) as $text ) {
					$normal = is_string( $text ) ? ReservedKeys::normal( $text ) : '';
					if ( '' !== $normal ) {
						$tlabels[ $normal ] = true;
					}
				}
			}
		}
		foreach ( self::type_slugs( $template ) as $slug ) {
			$tkeys[ ReservedKeys::normal( $slug ) ] = true;
		}
		$place = $raw['place'] ?? FieldSet::PLACE_OPTIONAL;
		if ( ! in_array( $place, array( FieldSet::PLACE_OPTIONAL, FieldSet::PLACE_REQUIRED ), true ) ) {
			$bad( 'registration.place', 'reg_entry' );
		}
		$entries = array();
		$seen    = array();
		$keys    = array();
		$labels  = array();
		$asked   = 0;
		$fields  = 0;
		$opts    = 0;
		foreach ( $raw['fields'] as $i => $item ) {
			$path = 'registration.fields.' . $i;
			$mode = is_array( $item ) ? ( $item['mode'] ?? null ) : null;
			if ( ! is_array( $item ) || ( null !== $mode && ! in_array( $mode, FieldDef::MODES, true ) ) ) {
				$bad( $path, 'reg_entry' );
				continue;
			}
			if ( array_key_exists( 'core', $item ) ) {
				$core = $item['core'];
				if ( ! is_string( $core ) || ! in_array( $core, FieldDef::CORES, true ) ) {
					$bad( $path, 'reg_entry' );
				} elseif ( isset( $seen[ 'core:' . $core ] ) ) {
					$bad( $path, 'reg_dup' );
				} else {
					$seen[ 'core:' . $core ] = true;
					$entries[]               = array(
						'core' => $core,
						'mode' => (string) ( $mode ?? ( in_array( $core, array( 'first_name', 'last_name' ), true ) ? FieldDef::REQUIRED : FieldDef::OPTIONAL ) ),
					);
				}
				continue;
			}
			if ( array_key_exists( 'level', $item ) ) {
				$level = $item['level'];
				$mode  = (string) ( $mode ?? FieldDef::OPTIONAL );
				$above = ! empty( $item['above'] );
				if ( ! is_string( $level ) || ! isset( $types[ $level ] ) ) {
					$bad( $path, 'reg_type' );
				} elseif ( isset( $seen[ 'level:' . $level ] ) ) {
					$bad( $path, 'reg_dup' );
				} elseif ( $above && FieldDef::REQUIRED !== $mode ) {
					$bad( $path, 'reg_entry' );
				} else {
					$seen[ 'level:' . $level ] = true;
					$entries[]                 = array(
						'level' => $level,
						'mode'  => $mode,
						'above' => $above,
					);
				}
				continue;
			}
			$field = array_key_exists( 'uid', $item ) ? self::template_field( $item, (string) ( $mode ?? FieldDef::OFF ), $path, $bad ) : null;
			if ( ! array_key_exists( 'uid', $item ) ) {
				$bad( $path, 'reg_entry' );
			}
			if ( null === $field ) {
				continue;
			}
			if ( isset( $seen[ 'uid:' . $field['uid'] ] ) ) {
				$bad( $path, 'reg_dup' );
				continue;
			}
			$seen[ 'uid:' . $field['uid'] ] = true;
			$key                            = ReservedKeys::normal( $field['key'] );
			if ( ReservedKeys::reserved( $field['key'] ) || isset( $tkeys[ $key ] ) || isset( $tlabels[ $key ] ) || isset( $keys[ $key ] ) ) {
				$bad( $path, 'reg_key' );
			}
			$keys[ $key ] = true;
			foreach ( $field['labels'] as $text ) {
				$label = ReservedKeys::normal( $text );
				if ( ReservedKeys::reserved( $text ) || isset( $tlabels[ $label ] ) || isset( $labels[ $label ] ) ) {
					$bad( $path, 'reg_label_taken' );
					break;
				}
			}
			foreach ( $field['labels'] as $text ) {
				$labels[ ReservedKeys::normal( $text ) ] = true;
			}
			++$fields;
			$asked    += FieldDef::OFF !== $field['mode'] ? 1 : 0;
			$opts     += count( $field['options'] );
			$entries[] = $field;
		}
		if ( $asked > FieldSet::CAP_FIELDS || $fields > FieldRules::CAP_STORED || $opts > FieldSet::CAP_OPTS_ORG ) {
			$bad( 'registration', 'reg_caps' );
		}
		foreach ( self::registration_members( $types, $entries ) as $key ) {
			$bad( 'registration.level.' . $key, 'reg_members' );
		}
		if ( array() === $out['violations'] ) {
			$out['registration'] = array(
				'place'  => (string) $place,
				'fields' => $entries,
			);
		}
		return $out;
	}

	private static function template_field( array $item, string $mode, string $path, callable $bad ): ?array {
		$uid  = $item['uid'];
		$kind = $item['kind'] ?? null;
		if ( ! self::is_uid( $uid ) || ! is_string( $kind ) || ! in_array( $kind, FieldDef::KINDS, true ) ) {
			$bad( $path, 'reg_entry' );
			return null;
		}
		$labels = self::reg_texts( $item['label'] ?? null, FieldDef::LABEL_MAX );
		$helps  = isset( $item['help'] ) ? self::reg_texts( $item['help'], FieldDef::HELP_MAX ) : array();
		if ( null === $labels || null === $helps ) {
			$bad( $path, 'reg_label' );
			return null;
		}
		$key = $item['key'] ?? null;
		if ( null !== $key && ! self::is_uid( $key ) ) {
			$bad( $path, 'reg_key' );
			return null;
		}
		$date     = static fn( $v ): ?string => is_string( $v ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) ? $v : null;
		$max      = FieldDef::TEXT_MAX;
		$min_date = '';
		$max_date = '';
		if ( 'text' === $kind && isset( $item['max'] ) ) {
			if ( ! is_int( $item['max'] ) || $item['max'] < 1 || $item['max'] > FieldDef::TEXT_MAX ) {
				$bad( $path, 'reg_entry' );
				return null;
			}
			$max = $item['max'];
		}
		if ( 'date' === $kind ) {
			$min_date = isset( $item['min'] ) ? $date( $item['min'] ) : '';
			$max_date = isset( $item['max'] ) ? $date( $item['max'] ) : '';
			if ( null === $min_date || null === $max_date ) {
				$bad( $path, 'reg_entry' );
				return null;
			}
		}
		$unique = ! empty( $item['unique'] );
		if ( $unique && ! in_array( $kind, array( 'text', 'number' ), true ) ) {
			$bad( $path, 'reg_entry' );
			return null;
		}
		if ( $unique && 'text' === $kind && $max > FieldDef::UNIQUE_MAX ) {
			$bad( $path, 'reg_unique_max' );
			return null;
		}
		$options = array();
		if ( isset( $item['options'] ) ) {
			if ( 'select' !== $kind || ! is_array( $item['options'] ) || ! array_is_list( $item['options'] ) ) {
				$bad( $path, 'reg_entry' );
				return null;
			}
			if ( count( $item['options'] ) > FieldSet::CAP_OPTS ) {
				$bad( $path, 'reg_caps' );
				return null;
			}
			$seen = array();
			foreach ( $item['options'] as $j => $opt ) {
				$opath   = $path . '.options.' . $j;
				$ouid    = is_array( $opt ) ? ( $opt['uid'] ?? null ) : null;
				$olabels = is_array( $opt ) ? self::reg_texts( $opt['label'] ?? null, FieldDef::LABEL_MAX ) : null;
				$okey    = is_array( $opt ) ? ( $opt['key'] ?? null ) : null;
				if ( ! self::is_uid( $ouid ) || ( null !== $okey && ! self::is_uid( $okey ) ) ) {
					$bad( $opath, 'reg_entry' );
					return null;
				}
				if ( isset( $seen[ $ouid ] ) ) {
					$bad( $opath, 'reg_dup' );
					return null;
				}
				if ( null === $olabels ) {
					$bad( $opath, 'reg_label' );
					return null;
				}
				$seen[ $ouid ] = true;
				$options[]     = array(
					'uid'     => $ouid,
					'key'     => $okey ?? self::slug_or( $olabels['en'], $ouid ),
					'labels'  => $olabels,
					'label'   => self::text( $olabels, Names::default_language() ),
					'retired' => ! empty( $opt['retired'] ),
				);
			}
		}
		return array(
			'uid'      => $uid,
			'key'      => $key ?? self::slug_or( $labels['en'], $uid ),
			'kind'     => $kind,
			'mode'     => $mode,
			'labels'   => $labels,
			'helps'    => $helps,
			'label'    => mb_substr( self::text( $labels, Names::default_language() ), 0, FieldDef::LABEL_MAX ),
			'help'     => array() === $helps ? '' : mb_substr( self::text( $helps, Names::default_language() ), 0, FieldDef::HELP_MAX ),
			'max'      => $max,
			'min_date' => $min_date,
			'max_date' => $max_date,
			'unique'   => $unique,
			'ordered'  => 'select' === $kind && ! empty( $item['ordered'] ),
			'options'  => $options,
		);
	}

	private static function is_uid( $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^[a-z0-9_]{1,32}$/', $value );
	}

	private static function slug_or( string $name, string $fallback ): string {
		$slug = Slug::from_name( $name, FieldDef::KEY_MAX );
		return '' !== $slug ? $slug : $fallback;
	}

	private static function reg_texts( $map, int $max ): ?array {
		if ( ! is_array( $map ) ) {
			return null;
		}
		$out = array();
		foreach ( $map as $code => $text ) {
			$clean = is_string( $text ) ? trim( sanitize_text_field( $text ) ) : '';
			if ( is_string( $code ) && 1 === preg_match( '/^[A-Za-z]{2,3}([_-][A-Za-z0-9]{2,8})*$/', $code ) && '' !== $clean && mb_strlen( $clean ) <= $max ) {
				$out[ $code ] = $clean;
			}
		}
		return isset( $out['en'] ) ? $out : null;
	}

	private static function registration_members( array $types, array $entries ): array {
		$ids = array();
		foreach ( array_keys( $types ) as $i => $key ) {
			$ids[ $key ] = $i + 1;
		}
		$rows = array();
		foreach ( $types as $key => $type ) {
			$rows[] = array(
				'id'       => $ids[ $key ],
				'key'      => (string) $key,
				'singular' => 'T' . $ids[ $key ],
				'plural'   => 'T' . $ids[ $key ],
				'icon'     => '',
				'flags'    => max( 0, min( Level::ALL, (int) ( $type['flags'] ?? Level::ALL ) ) ),
				'children' => array_values( array_filter( array_map( static fn( $c ): int => $ids[ (string) $c ] ?? 0, (array) ( $type['children'] ?? array() ) ) ) ),
				'top'      => ! empty( $type['top'] ),
			);
		}
		$settings = OrgSettings::from_json( (string) wp_json_encode( array( 'types' => $rows ) ) );
		if ( ! $settings->type_mode() ) {
			return array();
		}
		$levels = array();
		foreach ( $entries as $entry ) {
			if ( isset( $entry['level'] ) ) {
				$levels[] = FieldDef::level( $ids[ $entry['level'] ], $entry['mode'], false, $entry['above'] );
			}
		}
		$keys = array_flip( $ids );
		return array_map( static fn( int $id ): string => (string) $keys[ $id ], FieldRules::members( new FieldSet( $levels ), $settings ) );
	}

	private static function has_registration( OrgSettings $settings ): bool {
		return null !== $settings->registration || ( null !== $settings->legacy_required && ! FieldSet::legacy_is_default( $settings->legacy_required ) );
	}

	private static function depth_map( OrgSettings $settings, ?array $map, array $units, array $keys, array $ids ): array {
		if ( $settings->type_mode() ) {
			return array();
		}
		$votes = array();
		foreach ( $units as $unit ) {
			$key = $keys[ (int) $unit['id'] ] ?? null;
			if ( null !== $key && (int) $unit['depth'] > 0 ) {
				$votes[ (int) $unit['depth'] ][ $key ] = ( $votes[ (int) $unit['depth'] ][ $key ] ?? 0 ) + 1;
			}
		}
		$out = array();
		foreach ( $settings->types() as $type ) {
			$depth = $type->id;
			$key   = null;
			if ( isset( $votes[ $depth ] ) ) {
				arsort( $votes[ $depth ] );
				$key = (string) array_key_first( $votes[ $depth ] );
			}
			$key ??= self::mapped( $map, 'level_' . $depth, $depth, 0 );
			if ( null !== $key && isset( $ids[ $key ] ) ) {
				$out[ $depth ] = $ids[ $key ];
			}
		}
		return $out;
	}

	private static function plan_labels( array $plan ): array {
		$out = array();
		foreach ( $plan['types'] as $type ) {
			$out[] = $type['singular'];
			$out[] = $type['plural'];
			foreach ( $type['i18n'] as $forms ) {
				foreach ( $forms as $text ) {
					$out[] = (string) $text;
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	private static function registration_patch( int $org_id, OrgSettings $before, OrgSettings $after, array $plan, array $ids, array $depth_map ): array {
		$out = array(
			'patch'    => array(),
			'skipped'  => array(),
			'adjusted' => array(),
			'before'   => null,
		);
		if ( ! OrgSettings::regf_ready() ) {
			return $out;
		}
		if ( ! $before->type_mode() ) {
			$out['patch']['types_epoch'] = $before->types_epoch + 1;
		}
		$tpl = $plan['registration'];
		$has = self::has_registration( $before );
		if ( ! $has && null === $tpl ) {
			return $out;
		}
		$base   = FieldSet::for_settings( $before );
		$report = array(
			'added'     => array(),
			'refreshed' => array(),
			'skipped'   => array(),
		);
		if ( ! $has ) {
			$merged = self::wholesale( $tpl, $after, $ids );
		} else {
			$out['before'] = $base;
			$kept          = array();
			$from          = $base;
			if ( $before->type_mode() ) {
				foreach ( $before->types() as $type ) {
					if ( in_array( $type->id, $ids, true ) ) {
						$kept[ $type->id ] = true;
					}
				}
			} else {
				$from = $base->remap_levels( $depth_map, true );
				foreach ( $depth_map as $id ) {
					$kept[ $id ] = true;
				}
			}
			$merged = null === $tpl ? $from : self::merge_registration( $from, $tpl, $ids, $kept, false, $report );
		}
		$settled = self::settle( $org_id, FieldSet::parse( $merged->to_array(), $after ), $after, self::plan_labels( $plan ) );
		if ( $has && self::same_list( $base, $settled['set'] ) ) {
			$out['skipped'] = self::kind_rows( $report['skipped'] );
			return $out;
		}
		$set                          = $settled['set'];
		$out['patch']['registration'] = $set->with( $set->entries, ( $has ? $base->rev : 0 ) + 1 )->to_array();
		$out['skipped']               = self::changed_rows( array_merge( $report['skipped'], $settled['skipped'] ), $has ? $base : null, $set );
		$out['adjusted']              = self::changed_rows( $settled['adjusted'], $has ? $base : null, $set );
		return $out;
	}

	private static function settle( int $org_id, FieldSet $merged, OrgSettings $settings, array $labels ): array {
		$roles = $merged->core_required( 'job_role' ) ? count( Services::job_role_repo()->for_org( $org_id ) ) : 1;
		return FieldRules::settle( $merged, $settings, $roles, array( 'labels' => $labels ) );
	}

	private static function same_list( FieldSet $a, FieldSet $b ): bool {
		$x = $a->to_array();
		$y = $b->to_array();
		unset( $x['rev'], $y['rev'] );
		return $x === $y;
	}

	private static function changed_rows( array $rows, ?FieldSet $base, FieldSet $set ): array {
		if ( null === $base ) {
			return array_values( $rows );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$key = (string) ( $row['key'] ?? '' );
			if ( 'kind' !== ( $row['reason'] ?? '' ) && 1 === preg_match( '/^x(\d+)$/', $key, $m ) ) {
				$was = $base->field( (int) $m[1] );
				$now = $set->field( (int) $m[1] );
				if ( null !== $was && ( null === $now ? false : $was->to_array() === $now->to_array() ) ) {
					continue;
				}
			}
			$out[] = $row;
		}
		return $out;
	}

	private static function kind_rows( array $rows ): array {
		return array_values( array_filter( $rows, static fn( array $r ): bool => 'kind' === ( $r['reason'] ?? '' ) ) );
	}

	private static function wholesale( array $tpl, OrgSettings $after, array $ids ): FieldSet {
		$entries = array();
		$next    = 1;
		foreach ( $tpl['fields'] as $entry ) {
			if ( isset( $entry['core'] ) ) {
				$entries[] = FieldDef::core( $entry['core'], $entry['mode'] );
			} elseif ( isset( $entry['level'] ) ) {
				if ( isset( $ids[ $entry['level'] ] ) ) {
					$entries[] = FieldDef::level( $ids[ $entry['level'] ], $entry['mode'], false, $entry['above'] );
				}
			} else {
				$entries[] = self::new_field( $entry, $next++ );
			}
		}
		return new FieldSet( $entries, 0, $next, $tpl['place'], true, $after->multi_unit );
	}

	private static function merge_registration( FieldSet $base, array $tpl, array $ids, array $kept, bool $fields_only, array &$report ): FieldSet {
		$list   = $base->entries;
		$next   = $base->next;
		$prev   = null;
		$find   = static function ( string $ref ) use ( &$list ): ?int {
			foreach ( $list as $i => $def ) {
				if ( $def->ref() === $ref ) {
					return $i;
				}
			}
			return null;
		};
		$insert = static function ( FieldDef $def ) use ( &$list, &$prev, $find ): void {
			$at = null === $prev ? 0 : ( $find( $prev ) ?? -1 ) + 1;
			array_splice( $list, $at, 0, array( $def ) );
			$prev = $def->ref();
		};
		foreach ( $tpl['fields'] as $entry ) {
			if ( isset( $entry['core'] ) ) {
				$prev = null !== $find( 'core:' . $entry['core'] ) ? 'core:' . $entry['core'] : $prev;
				continue;
			}
			if ( isset( $entry['level'] ) ) {
				$id = $ids[ $entry['level'] ] ?? 0;
				if ( $id <= 0 ) {
					continue;
				}
				$at = $find( 'level:' . $id );
				if ( $fields_only || isset( $kept[ $id ] ) ) {
					$prev = null !== $at ? 'level:' . $id : $prev;
					continue;
				}
				if ( null !== $at ) {
					array_splice( $list, $at, 1 );
				}
				$insert( FieldDef::level( $id, $entry['mode'], false, $entry['above'] ) );
				continue;
			}
			$at = null;
			foreach ( $list as $i => $def ) {
				if ( FieldDef::FIELD === $def->entry && $def->origin === $entry['uid'] ) {
					$at = $i;
					break;
				}
			}
			if ( null === $at ) {
				if ( $next > FieldSet::MAX_ID ) {
					$report['skipped'][] = array(
						'reason' => 'caps',
						'key'    => (string) $entry['key'],
					);
					continue;
				}
				$def = self::new_field( $entry, $next++ );
				$insert( $def );
				$report['added'][] = $def->ref();
				continue;
			}
			$def  = $list[ $at ];
			$prev = $def->ref();
			if ( $def->kind !== $entry['kind'] ) {
				$report['skipped'][] = array(
					'reason' => 'kind',
					'key'    => $def->sheet_key(),
				);
				continue;
			}
			$fresh = self::refresh_field( $def, $entry );
			if ( $fresh->to_array() !== $def->to_array() ) {
				$list[ $at ]           = $fresh;
				$report['refreshed'][] = $def->ref();
			}
		}
		return $base->with( $list );
	}

	private static function new_field( array $field, int $id ): FieldDef {
		$opts  = array();
		$taken = array();
		foreach ( $field['options'] as $n => $opt ) {
			$key           = Slug::unique( (string) $opt['key'], static fn( string $k ): bool => isset( $taken[ $k ] ), FieldDef::KEY_MAX );
			$taken[ $key ] = true;
			$row           = array(
				'id'     => $n + 1,
				'key'    => $key,
				'origin' => $opt['uid'],
				'label'  => $opt['label'],
			);
			if ( ! empty( $opt['retired'] ) ) {
				$row['retired'] = true;
			}
			$opts[] = $row;
		}
		$shape = array(
			'id'      => $id,
			'origin'  => $field['uid'],
			'key'     => $field['key'],
			'aka'     => array(),
			'kind'    => $field['kind'],
			'max'     => 'date' === $field['kind'] ? $field['max_date'] : $field['max'],
			'min'     => $field['min_date'],
			'unique'  => $field['unique'],
			'label'   => $field['label'],
			'help'    => $field['help'],
			'ordered' => $field['ordered'],
			'onext'   => count( $opts ) + 1,
			'opts'    => $opts,
		);
		return FieldSet::field_of( $shape, $field['mode'] ) ?? new FieldDef( FieldDef::FIELD, FieldDef::OFF, '', 0, false, false, $id, $field['uid'], $field['key'], array(), $field['kind'], $field['label'] );
	}

	private static function refresh_field( FieldDef $def, array $field ): FieldDef {
		$opts  = $def->opts;
		$onext = $def->onext;
		$taken = array();
		foreach ( $opts as $opt ) {
			$taken[ (string) $opt['key'] ] = true;
		}
		foreach ( 'select' === $def->kind ? $field['options'] : array() as $tpl ) {
			$found = null;
			foreach ( $opts as $j => $opt ) {
				if ( ( $opt['origin'] ?? '' ) === $tpl['uid'] ) {
					$found = $j;
					break;
				}
			}
			if ( null !== $found ) {
				$opts[ $found ]['label'] = $tpl['label'];
				continue;
			}
			if ( $onext > FieldSet::MAX_ID ) {
				continue;
			}
			$key           = Slug::unique( (string) $tpl['key'], static fn( string $k ): bool => isset( $taken[ $k ] ), FieldDef::KEY_MAX );
			$taken[ $key ] = true;
			$row           = array(
				'id'     => $onext++,
				'key'    => $key,
				'origin' => $tpl['uid'],
				'label'  => $tpl['label'],
			);
			if ( ! empty( $tpl['retired'] ) ) {
				$row['retired'] = true;
			}
			$opts[] = $row;
		}
		return $def->copy(
			array(
				'label' => $field['label'],
				'help'  => $field['help'],
				'opts'  => $opts,
				'onext' => $onext,
			)
		);
	}

	public static function sync_fields( Org $org, OrgSettings $settings, string $lang = '' ): array {
		$out  = array(
			'set'       => null,
			'added'     => array(),
			'refreshed' => array(),
			'skipped'   => array(),
			'adjusted'  => array(),
			'before'    => null,
			'fields'    => array(),
		);
		$body = '' === $settings->template ? null : self::body( $settings->template );
		if ( null === $body || ! self::is_v2( $body ) || ! isset( $body['registration'] ) ) {
			return $out;
		}
		$plan = self::plan( $body );
		$tpl  = $plan['registration'];
		$base = FieldSet::for_settings( $settings );
		$ids  = array();
		$have = array();
		foreach ( $settings->type_mode() ? $settings->types() : array() as $type ) {
			$have[ $type->key ] = $type->id;
		}
		foreach ( array_keys( $plan['types'] ) as $key ) {
			foreach ( array( $plan['stored'][ $key ] ?? '', (string) $key ) as $org_key ) {
				if ( ! isset( $ids[ $key ] ) && isset( $have[ $org_key ] ) ) {
					$ids[ $key ] = $have[ $org_key ];
				}
			}
		}
		$report  = array(
			'added'     => array(),
			'refreshed' => array(),
			'skipped'   => array(),
		);
		$merged  = FieldSet::parse( self::merge_registration( $base, $tpl, $ids, array(), true, $report )->to_array(), $settings );
		$settled = self::settle( $org->id, $merged, $settings, FieldStore::labels( $org ) );
		$set     = $settled['set'];
		if ( self::same_list( $base, $set ) ) {
			$out['skipped'] = self::kind_rows( $report['skipped'] );
			return $out;
		}
		$by_uid = array();
		foreach ( $tpl['fields'] as $entry ) {
			if ( isset( $entry['uid'] ) ) {
				$by_uid[ $entry['uid'] ] = $entry;
			}
		}
		$lang = '' !== $lang ? $lang : Names::default_language();
		foreach ( $report['added'] as $ref ) {
			$def = $set->find( $ref );
			if ( null !== $def ) {
				$out['added'][] = array(
					'key'   => $def->sheet_key(),
					'label' => '' !== $def->origin && isset( $by_uid[ $def->origin ] ) && $def->label === $by_uid[ $def->origin ]['label'] ? self::text( $by_uid[ $def->origin ]['labels'], $lang, $def->label ) : $def->label,
				);
			}
		}
		foreach ( $report['refreshed'] as $ref ) {
			$def = $set->find( $ref );
			if ( null !== $def ) {
				$out['refreshed'][] = $def->sheet_key();
			}
		}
		$out['set']      = $set->with( $set->entries, $base->rev + 1 );
		$out['skipped']  = self::changed_rows( array_merge( $report['skipped'], $settled['skipped'] ), $base, $set );
		$out['adjusted'] = self::changed_rows( $settled['adjusted'], $base, $set );
		$out['before']   = $base->stored ? $base : null;
		$out['fields']   = $tpl['fields'];
		return $out;
	}

	public static function import_field_texts( Org $org, ?FieldSet $before, array $fields ): void {
		if ( null === $org->settings->registration ) {
			return;
		}
		$after = FieldSet::for_settings( $org->settings );
		RegistrationTexts::sync( $org, $before, $after );
		$by_uid = array();
		foreach ( $fields as $entry ) {
			if ( isset( $entry['uid'] ) ) {
				$by_uid[ $entry['uid'] ] = $entry;
			}
		}
		$texts   = $org->settings->reg_texts();
		$strings = Services::strings();
		foreach ( $after->fields() as $def ) {
			$field = $by_uid[ $def->origin ] ?? null;
			if ( '' === $def->origin || null === $field || $def->kind !== $field['kind'] ) {
				continue;
			}
			$suffix  = $def->label !== $field['label'] && 1 === preg_match( '/ \((\d+)\)$/', $def->label, $m ) ? ' (' . $m[1] . ')' : '';
			$sources = array(
				'regf_' . $def->id . '_label' => self::other_texts( $field['labels'] ),
				'regf_' . $def->id . '_help'  => self::other_texts( $field['helps'] ),
			);
			foreach ( $def->opts as $opt ) {
				foreach ( $field['options'] as $tpl ) {
					if ( ( $opt['origin'] ?? '' ) === $tpl['uid'] ) {
						$sources[ 'regf_' . $def->id . '_o' . (int) $opt['id'] ] = self::other_texts( $tpl['labels'] );
					}
				}
			}
			foreach ( $sources as $name => $by_lang ) {
				if ( ! isset( $texts[ $name ] ) ) {
					continue;
				}
				foreach ( $by_lang as $lang => $text ) {
					if ( '' !== $suffix && str_ends_with( $name, '_label' ) ) {
						$text = mb_substr( $text, 0, FieldDef::LABEL_MAX - 5 ) . $suffix;
					}
					$strings->import_translation( TextObject::ORG, $org->id, $texts[ $name ], (string) $lang, $text, true, $name );
				}
			}
		}
	}

	private static function other_texts( array $map ): array {
		$out    = array();
		$others = Names::other_languages();
		foreach ( $map as $code => $text ) {
			$lang = Names::match( (string) $code );
			if ( '' !== $lang && in_array( $lang, $others, true ) && ! isset( $out[ $lang ] ) ) {
				$out[ $lang ] = $text;
			}
		}
		return $out;
	}

	public static function text( $texts, string $lang, string $fallback = '' ): string {
		if ( is_string( $texts ) ) {
			return '' !== trim( $texts ) ? sanitize_text_field( $texts ) : $fallback;
		}
		if ( ! is_array( $texts ) ) {
			return $fallback;
		}
		$texts = array_filter( $texts, static fn( $t ): bool => is_string( $t ) && '' !== trim( $t ) );
		foreach ( array( $lang, Language::primary( $lang ), Names::default_language(), Language::primary( Names::default_language() ), 'en' ) as $code ) {
			if ( '' !== $code && isset( $texts[ $code ] ) ) {
				return sanitize_text_field( (string) $texts[ $code ] );
			}
		}
		return array() === $texts ? $fallback : sanitize_text_field( (string) reset( $texts ) );
	}

	public static function source( array $body ): string {
		$source = $body['source'] ?? '';
		return is_string( $source ) && 1 === preg_match( '/^[a-z0-9_:-]{1,64}$/', $source ) ? $source : '';
	}

	private static function kind( $kind, string $default_kind ): string {
		return is_string( $kind ) && in_array( $kind, self::KINDS, true ) ? $kind : $default_kind;
	}
}
