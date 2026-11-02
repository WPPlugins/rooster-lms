<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Slug;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class UnitTypes {

	private static array $texts = array();

	public static function of( Org $org, OrgUnit $unit ): ?UnitType {
		if ( $unit->is_root() ) {
			return null;
		}
		return $org->settings->type( $org->settings->type_mode() ? $unit->type_id : $unit->depth );
	}

	public static function labels( Org|int $org, string $lang = '' ): array {
		$org = $org instanceof Org ? $org : Services::org_repo()->get( $org );
		if ( null === $org ) {
			return array();
		}
		if ( ! $org->settings->type_mode() ) {
			$out = Levels::labels( $org->id, $lang );
			unset( $out[0] );
			return $out;
		}
		$texts = self::texts( $org, $lang );
		$out   = array();
		foreach ( $org->settings->types() as $type ) {
			$out[ $type->id ] = array(
				(string) ( $texts[ 'type_' . $type->id . '_singular' ] ?? $type->singular ),
				(string) ( $texts[ 'type_' . $type->id . '_plural' ] ?? $type->plural ),
			);
		}
		return $out;
	}

	public static function manager_titles( Org $org, string $lang = '' ): array {
		if ( ! $org->settings->type_mode() ) {
			return array();
		}
		$texts = null;
		$out   = array();
		foreach ( $org->settings->types() as $type ) {
			if ( ! $type->has_manager_title() ) {
				continue;
			}
			$texts          ??= self::texts( $org, $lang );
			$out[ $type->id ] = array(
				(string) ( $texts[ 'type_' . $type->id . '_manager_singular' ] ?? $type->manager_singular ),
				(string) ( $texts[ 'type_' . $type->id . '_manager_plural' ] ?? $type->manager_plural ),
			);
		}
		return $out;
	}

	public static function word( Org|int $org, string $name, bool $plural = false, string $lang = '' ): ?string {
		$org = $org instanceof Org ? $org : Services::org_repo()->get( $org );
		if ( null === $org ) {
			return null;
		}
		$stored = match ( $name ) {
			'cohort_word' => $org->settings->cohort_word( $plural ),
			'manager_word' => $org->settings->manager_word( $plural ),
			'top_word' => $org->settings->top_word( $plural ),
			default => $org->settings->unit_word( $plural ),
		};
		if ( null === $stored ) {
			return null;
		}
		$field = $name . '_' . ( $plural ? 'plural' : 'singular' );
		return (string) ( self::texts( $org, $lang )[ $field ] ?? $stored );
	}

	public static function parse_list( $raw ): ?array {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || array() === $raw || count( $raw ) > UnitType::MAX_TYPES ) {
			return null;
		}
		$out  = array();
		$ids  = array();
		$keys = array();
		foreach ( $raw as $entry ) {
			if ( $entry instanceof UnitType ) {
				$entry = $entry->to_array();
			}
			if ( ! is_array( $entry ) || ! is_numeric( $entry['id'] ?? null ) || ! is_string( $entry['key'] ?? null ) ) {
				return null;
			}
			foreach ( (array) ( $entry['children'] ?? array() ) as $child ) {
				if ( ! is_numeric( $child ) ) {
					return null;
				}
			}
			$type     = UnitType::from_array( $entry );
			$singular = Level::clean_label( $entry['singular'] ?? null );
			$plural   = Level::clean_label( $entry['plural'] ?? null );
			if ( null === $type || isset( $ids[ $type->id ] ) || isset( $keys[ $type->key ] ) || 1 !== preg_match( '/^[a-z0-9_]{1,32}$/', $type->key ) || null === $singular || null === $plural ) {
				return null;
			}
			$icon     = is_string( $entry['icon'] ?? null ) ? substr( (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( $entry['icon'] ) ), 0, 64 ) : '';
			$managers = self::manager_pair( $entry['manager_singular'] ?? null, $entry['manager_plural'] ?? null );
			if ( null === $managers ) {
				return null;
			}
			$ids[ $type->id ]   = true;
			$keys[ $type->key ] = true;
			$out[]              = new UnitType( $type->id, $type->key, $singular, $plural, $icon, $type->flags & Level::ALL, $type->children, $type->top, false, $managers[0], $managers[1] );
		}
		$top = false;
		foreach ( $out as $type ) {
			$top = $top || $type->top;
			foreach ( $type->children as $child ) {
				if ( ! isset( $ids[ $child ] ) ) {
					return null;
				}
			}
		}
		return $top ? $out : null;
	}

	public static function assert_types_fit( int $org_id, OrgSettings $old, OrgSettings $next ): void {
		if ( ! $next->type_mode() ) {
			return;
		}
		$types = array();
		foreach ( $next->types() as $type ) {
			$types[ $type->id ] = $type;
		}
		$pairs  = Db::rows( 'SELECT /* stable under tree lock */ CASE WHEN p.depth = 0 THEN 0 ELSE p.type_id END AS parent_type, u.type_id AS child_type, COUNT(*) AS n FROM %i u JOIN %i p ON p.id = u.parent_id WHERE u.org_id = %d AND u.state = %d AND u.depth > 0 GROUP BY parent_type, child_type ORDER BY parent_type, child_type', Db::table( 'org_units' ), Db::table( 'org_units' ), $org_id, OrgUnit::ACTIVE );
		$in_use = array();
		foreach ( $pairs as $row ) {
			$child = (int) $row['child_type'];
			if ( ! isset( $types[ $child ] ) ) {
				$in_use[ $child ] = ( $in_use[ $child ] ?? 0 ) + (int) $row['n'];
			}
		}
		foreach ( $in_use as $type_id => $count ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason'  => 'type_in_use',
					'type_id' => $type_id,
					'count'   => $count,
				)
			);
		}
		foreach ( $pairs as $row ) {
			$parent = (int) $row['parent_type'];
			$child  = (int) $row['child_type'];
			$fits   = 0 === $parent ? $types[ $child ]->top : ( isset( $types[ $parent ] ) && $types[ $parent ]->may_contain( $child ) );
			if ( ! $fits ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason'      => 'type_rule',
						'parent_type' => $parent,
						'child_type'  => $child,
						'count'       => (int) $row['n'],
					)
				);
			}
		}
		$from_depth = ! $old->type_mode();
		foreach ( array(
			'members'  => Level::ALLOWS_MEMBERS,
			'wallet'   => Level::ALLOWS_WALLET,
			'managers' => Level::ALLOWS_MANAGERS,
		) as $name => $flag ) {
			$check = array();
			foreach ( $types as $id => $type ) {
				if ( $type->allows( $flag ) ) {
					continue;
				}
				if ( ! $from_depth && ! ( $old->type( $id )?->allows( $flag ) ?? false ) ) {
					continue;
				}
				$check[] = $id;
			}
			if ( array() === $check ) {
				continue;
			}
			$found = Levels::held_types( $org_id, $name, $check, 0, $next->multi_unit );
			foreach ( $check as $id ) {
				if ( ( $found[ $id ] ?? 0 ) > 0 ) {
					DomainError::raise(
						ErrorCode::INVALID,
						array(
							'reason' => 'type_flags',
							'type'   => $id,
							'flag'   => $name,
							'count'  => $found[ $id ],
						)
					);
				}
			}
		}
	}

	public static function manager_pair( $singular, $plural ): ?array {
		foreach ( array( $singular, $plural ) as $text ) {
			if ( null !== $text && ! is_string( $text ) ) {
				return null;
			}
		}
		$singular = trim( (string) $singular );
		$plural   = trim( (string) $plural );
		if ( '' === $singular && '' === $plural ) {
			return array( '', '' );
		}
		$singular = Level::clean_label( '' !== $singular ? $singular : $plural );
		$plural   = Level::clean_label( '' !== $plural ? $plural : (string) $singular );
		return null === $singular || null === $plural ? null : array( $singular, $plural );
	}

	public const KEY_MAX = 32;

	public static function key_base( string $singular, int $id = 0 ): string {
		$slug = Slug::from_name( $singular, self::KEY_MAX );
		return '' !== $slug ? $slug : ( $id > 0 ? 'type_' . $id : 'type' );
	}

	public static function key_for( string $singular, int $id, array $taken ): string {
		return Slug::unique( self::key_base( $singular, $id ), static fn( string $key ): bool => isset( $taken[ $key ] ), self::KEY_MAX );
	}

	public static function key_follows( string $key, string $previous, int $id = 0 ): bool {
		if ( '' === $key || 1 === preg_match( '/^(type|level)(_[0-9]+)?$/', $key ) ) {
			return true;
		}
		return Slug::is_form_of( $key, self::key_base( $previous, $id ), self::KEY_MAX );
	}

	public static function clean_key( $key ): string {
		return is_scalar( $key ) ? Slug::clean( (string) $key, self::KEY_MAX ) : '';
	}

	public static function with_keys( array $entries, OrgSettings $before, bool $stored ): array {
		$fixed = array();
		$auto  = array();
		foreach ( $entries as $i => $entry ) {
			$had      = $before->type_mode() ? $before->type( (int) ( $entry['id'] ?? 0 ) ) : null;
			$given    = is_string( $entry['key'] ?? null ) ? $entry['key'] : '';
			$singular = is_string( $entry['singular'] ?? null ) ? trim( $entry['singular'] ) : '';
			if ( null !== $had && '' !== $given && $given !== $had->key ) {
				$fixed[ $i ] = self::clean_key( $given );
				continue;
			}
			if ( null !== $had ) {
				$renamed = $stored && '' !== $singular && $singular !== $had->singular;
				if ( ! $renamed || ! self::key_follows( $had->key, $had->singular, $had->id ) ) {
					$fixed[ $i ] = $had->key;
					continue;
				}
				$auto[ $i ] = $singular;
				continue;
			}
			if ( '' !== $given ) {
				$fixed[ $i ] = self::clean_key( $given );
				continue;
			}
			$auto[ $i ] = $singular;
		}
		$taken = array();
		foreach ( $fixed as $key ) {
			$taken[ $key ] = true;
		}
		foreach ( $auto as $i => $singular ) {
			$key           = self::key_for( $singular, (int) ( $entries[ $i ]['id'] ?? 0 ), $taken );
			$taken[ $key ] = true;
			$fixed[ $i ]   = $key;
		}
		foreach ( array_keys( $entries ) as $i ) {
			$entries[ $i ]['key'] = $fixed[ $i ];
		}
		return $entries;
	}

	private static function texts( Org $org, string $lang ): array {
		return self::texts_of( $org->id, $org->settings, $lang );
	}

	public static function texts_of( int $org_id, OrgSettings $settings, string $lang ): array {
		$key = $org_id . ':' . $lang . ':' . md5( (string) wp_json_encode( $settings->type_texts() ) );
		if ( ! isset( self::$texts[ $key ] ) ) {
			$texts               = $settings->type_texts();
			self::$texts[ $key ] = '' === $lang || array() === $texts ? $texts : Services::strings()->translate_fields( TextObject::ORG, $org_id, $texts, $lang );
		}
		return self::$texts[ $key ];
	}

	public static function forget(): void {
		self::$texts = array();
		ManagerTitles::forget();
	}
}
