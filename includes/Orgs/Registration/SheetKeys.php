<?php

namespace RoosterLMS\Orgs\Registration;

use RoosterLMS\I18n\Slug;
use RoosterLMS\Orgs\Org;

defined( 'ABSPATH' ) || exit;

final class SheetKeys {

	public const PREFIX = 'rl1:';

	public const STAFF = array( 'manager', 'instructor', 'manages', 'teaches', 'status', 'active_until' );

	public const PATH = 'path';

	public const CORE    = 'core';
	public const STAFFED = 'staff';
	public const UNIT    = 'path';
	public const TYPE    = 'type';
	public const DEPTH   = 'depth';
	public const FIELD   = 'field';
	public const META    = 'meta';

	public static function cell( FieldDef $def, Org $org ): string {
		if ( FieldDef::CORE === $def->entry ) {
			return self::PREFIX . $def->core;
		}
		if ( FieldDef::FIELD === $def->entry ) {
			return self::PREFIX . 'x' . $def->id . ':' . $def->key;
		}
		return self::PREFIX . $def->sheet_key() . ':' . self::level_slug( $def, $org );
	}

	public static function level_slug( FieldDef $def, Org $org ): string {
		$type = $org->settings->type( $def->type_id );
		if ( null === $type ) {
			return 'level_' . $def->type_id;
		}
		if ( $org->settings->type_mode() ) {
			return $type->key;
		}
		$slug = Slug::from_name( $type->singular, FieldDef::KEY_MAX );
		return '' !== $slug ? $slug : 'level_' . $def->type_id;
	}

	public static function staff( string $key ): string {
		return self::PREFIX . $key;
	}

	public static function meta( Org $org, FieldSet $set, string $lang ): string {
		return self::PREFIX . 'meta;o=' . self::org_hash( $org->id ) . ';e=' . $org->settings->types_epoch . ';r=' . $set->rev . ';l=' . (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $lang );
	}

	public static function org_hash( int $org_id ): string {
		return substr( wp_hash( (string) $org_id ), 0, 12 );
	}

	public static function parse( string $cell ): ?array {
		$cell = strtolower( trim( $cell ) );
		if ( ! str_starts_with( $cell, self::PREFIX ) ) {
			return null;
		}
		$body = substr( $cell, strlen( self::PREFIX ) );
		if ( str_starts_with( $body, 'meta;' ) ) {
			return array(
				'kind' => self::META,
				'key'  => 'meta',
				'id'   => 0,
				'slug' => '',
			);
		}
		if ( in_array( $body, FieldDef::CORES, true ) ) {
			return self::parsed( self::CORE, $body );
		}
		if ( in_array( $body, self::STAFF, true ) ) {
			return self::parsed( self::STAFFED, $body );
		}
		if ( self::PATH === $body ) {
			return self::parsed( self::UNIT, $body );
		}
		if ( 1 === preg_match( '/^([tdx])([1-9][0-9]{0,4}):([a-z0-9_]{1,32})$/', $body, $m ) && (int) $m[2] <= 65535 ) {
			$kind = 't' === $m[1] ? self::TYPE : ( 'd' === $m[1] ? self::DEPTH : self::FIELD );
			return array(
				'kind' => $kind,
				'key'  => $m[1] . $m[2],
				'id'   => (int) $m[2],
				'slug' => $m[3],
			);
		}
		return null;
	}

	private static function parsed( string $kind, string $key ): array {
		return array(
			'kind' => $kind,
			'key'  => $key,
			'id'   => 0,
			'slug' => '',
		);
	}

	public static function parse_meta( string $cell ): ?array {
		$cell = trim( $cell );
		if ( ! str_starts_with( strtolower( $cell ), self::PREFIX . 'meta;' ) ) {
			return null;
		}
		$out = array(
			'o' => '',
			'e' => 0,
			'r' => 0,
			'l' => '',
		);
		foreach ( explode( ';', substr( $cell, strlen( self::PREFIX . 'meta;' ) ) ) as $part ) {
			[ $name, $value ] = array_pad( explode( '=', $part, 2 ), 2, '' );
			if ( 'o' === $name ) {
				$out['o'] = (string) preg_replace( '/[^a-f0-9]/', '', strtolower( $value ) );
			} elseif ( 'e' === $name || 'r' === $name ) {
				$out[ $name ] = max( 0, (int) $value );
			} elseif ( 'l' === $name ) {
				$out['l'] = (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $value );
			}
		}
		return $out;
	}

	public static function is_keys_row( array $row ): bool {
		foreach ( $row as $cell ) {
			if ( self::PREFIX . 'email' === strtolower( trim( (string) $cell ) ) ) {
				return true;
			}
		}
		return false;
	}

	public static function level_trusted( array $key, ?array $meta, Org $org ): bool {
		return null !== $meta
			&& self::org_hash( $org->id ) === $meta['o']
			&& $org->settings->types_epoch === $meta['e']
			&& ( $org->settings->type_mode() ? self::TYPE : self::DEPTH ) === $key['kind']
			&& null !== $org->settings->type( $key['id'] );
	}

	public static function field_trusted( array $key, ?array $meta, Org $org ): bool {
		return null !== $meta && self::FIELD === $key['kind'] && self::org_hash( $org->id ) === $meta['o'] && null !== FieldSet::for_settings( $org->settings )->field( $key['id'] );
	}
}
