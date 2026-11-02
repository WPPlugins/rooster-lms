<?php

namespace RoosterLMS\Orgs\Builder;

use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\Level;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\UnitType;
use RoosterLMS\Orgs\UnitTypes;

defined( 'ABSPATH' ) || exit;

final class TypeOps {

	public static function add( int $org_id, array $fields, Actor $actor, string $text_lang = '' ): UnitType {
		$org = Services::orgs()->for_update( $org_id );
		if ( ! $org->settings->type_mode() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'type_mode' ) );
		}
		$list = array();
		$next = max( 1, $org->settings->types_next );
		$keys = array();
		foreach ( $org->settings->types() as $type ) {
			$list[]             = $type->to_array();
			$next               = max( $next, $type->id + 1 );
			$keys[ $type->key ] = true;
		}
		if ( count( $list ) >= UnitType::MAX_TYPES ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'types' ) );
		}
		$id       = $next;
		$singular = Level::clean_label( $fields['singular'] ?? null );
		$plural   = Level::clean_label( $fields['plural'] ?? null );
		if ( null === $singular || null === $plural ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'types' ) );
		}
		$given = UnitTypes::clean_key( $fields['key'] ?? '' );
		$key   = '' === $given || UnitTypes::key_base( $singular, $id ) === $given ? UnitTypes::key_for( $singular, $id, $keys ) : $given;
		if ( isset( $keys[ $key ] ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'type_key' ) );
		}
		$managers = UnitTypes::manager_pair( $fields['manager_singular'] ?? null, $fields['manager_plural'] ?? null );
		if ( null === $managers ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'types' ) );
		}
		$parents = self::ids( $fields['parents'] ?? array() );
		foreach ( $list as $i => $row ) {
			if ( in_array( (int) $row['id'], $parents, true ) && ! in_array( $id, $row['children'], true ) ) {
				$list[ $i ]['children'][] = $id;
			}
		}
		$list[] = array(
			'id'               => $id,
			'key'              => $key,
			'singular'         => $singular,
			'plural'           => $plural,
			'icon'             => is_string( $fields['icon'] ?? null ) ? (string) $fields['icon'] : '',
			'flags'            => isset( $fields['flags'] ) && is_numeric( $fields['flags'] ) ? (int) $fields['flags'] : Level::ALL,
			'children'         => self::ids( $fields['children'] ?? array() ),
			'top'              => ! empty( $fields['top'] ),
			'manager_singular' => $managers[0],
			'manager_plural'   => $managers[1],
		);
		$type   = self::save( $org_id, $list, $actor, $id + 1 )->settings->type( $id );
		if ( null === $type ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'types' ) );
		}
		if ( ! Strings::writes_stored( $text_lang ) ) {
			Transaction::after_commit(
				static function () use ( $org_id, $type, $text_lang, $actor ): void {
					Services::strings()->created_in( TextObject::ORG, $org_id, $type->singular, $text_lang, $actor, 'type_' . $type->id . '_singular' );
					Services::strings()->created_in( TextObject::ORG, $org_id, $type->plural, $text_lang, $actor, 'type_' . $type->id . '_plural' );
					if ( $type->has_manager_title() ) {
						Services::strings()->created_in( TextObject::ORG, $org_id, $type->manager_singular, $text_lang, $actor, 'type_' . $type->id . '_manager_singular' );
						Services::strings()->created_in( TextObject::ORG, $org_id, $type->manager_plural, $text_lang, $actor, 'type_' . $type->id . '_manager_plural' );
					}
				}
			);
		}
		return $type;
	}

	public static function update( int $org_id, int $type_id, array $fields, Actor $actor, string $text_lang = '' ): array {
		$org = Services::orgs()->for_update( $org_id );
		if ( ! $org->settings->type_mode() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'type_mode' ) );
		}
		$type = $org->settings->type( $type_id );
		if ( null === $type ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$stored = Strings::writes_stored( $text_lang );
		$now    = $type->to_array() + array(
			'manager_singular' => '',
			'manager_plural'   => '',
		);
		$old    = array();
		$labels = array();
		$keys   = array();
		foreach ( $org->settings->types() as $one ) {
			if ( $one->id !== $type_id ) {
				$keys[ $one->key ] = true;
			}
		}
		foreach ( self::titles( $org_id, $type, $fields, $stored, $text_lang ) as $field => $change ) {
			$old[ $field ] = $change['old'];
			if ( array_key_exists( 'store', $change ) ) {
				$now[ $field ] = $change['store'];
			}
			if ( array_key_exists( 'text', $change ) ) {
				$labels[ $field ] = $change['text'];
			}
		}
		foreach ( array( 'singular', 'plural', 'icon', 'flags', 'top', 'children' ) as $field ) {
			if ( ! array_key_exists( $field, $fields ) ) {
				continue;
			}
			if ( 'singular' === $field || 'plural' === $field ) {
				$text = Level::clean_label( $fields[ $field ] );
				if ( null === $text ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'types' ) );
				}
				$old[ $field ] = $stored ? $now[ $field ] : Services::strings()->edit_value( TextObject::ORG, $org_id, (string) $now[ $field ], $text_lang, 'type_' . $type_id . '_' . $field );
				if ( $stored ) {
					$now[ $field ] = $text;
				} else {
					$labels[ $field ] = $text;
				}
				continue;
			}
			$old[ $field ] = $now[ $field ];
			$now[ $field ] = match ( $field ) {
				'flags' => is_numeric( $fields['flags'] ) ? (int) $fields['flags'] : $now['flags'],
				'top' => ! empty( $fields['top'] ),
				'children' => self::ids( $fields['children'] ),
				default => is_string( $fields[ $field ] ) ? (string) $fields[ $field ] : $now[ $field ],
			};
		}
		if ( array_key_exists( 'key', $fields ) ) {
			$old['key'] = $now['key'];
			$given      = UnitTypes::clean_key( $fields['key'] );
			$now['key'] = '' === $given ? UnitTypes::key_for( (string) $now['singular'], $type_id, $keys ) : $given;
			if ( isset( $keys[ $now['key'] ] ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'type_key' ) );
			}
		} elseif ( $stored && array_key_exists( 'singular', $fields ) && $now['singular'] !== $type->singular && UnitTypes::key_follows( $type->key, $type->singular, $type_id ) ) {
			$key = UnitTypes::key_for( (string) $now['singular'], $type_id, $keys );
			if ( $key !== $type->key ) {
				$old['key'] = $type->key;
				$now['key'] = $key;
			}
		}
		$list = array();
		foreach ( $org->settings->types() as $one ) {
			$list[] = $one->id === $type_id ? $now : $one->to_array();
		}
		self::save( $org_id, $list, $actor );
		if ( array() !== $labels ) {
			Transaction::after_commit(
				static function () use ( $org_id, $type_id, $labels, $text_lang, $actor, $now ): void {
					foreach ( $labels as $form => $text ) {
						if ( null === $text ) {
							Services::strings()->created_in( TextObject::ORG, $org_id, (string) $now[ $form ], $text_lang, $actor, 'type_' . $type_id . '_' . $form );
							continue;
						}
						Services::strings()->save_translation( TextObject::ORG, $org_id, (string) $now[ $form ], $text_lang, $text, $actor, 'type_' . $type_id . '_' . $form );
					}
				}
			);
		}
		return $old;
	}

	public static function remove( int $org_id, int $type_id, Actor $actor ): void {
		$org = Services::orgs()->for_update( $org_id );
		if ( ! $org->settings->type_mode() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'type_mode' ) );
		}
		if ( null === $org->settings->type( $type_id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$list = array();
		foreach ( $org->settings->types() as $type ) {
			if ( $type->id === $type_id ) {
				continue;
			}
			$row             = $type->to_array();
			$row['children'] = array_values( array_diff( $row['children'], array( $type_id ) ) );
			$list[]          = $row;
		}
		if ( array() === $list ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'types' ) );
		}
		self::save( $org_id, $list, $actor );
	}

	public static function order( int $org_id, array $ids, Actor $actor ): array {
		$org = Services::orgs()->for_update( $org_id );
		if ( ! $org->settings->type_mode() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'type_mode' ) );
		}
		$by_id = array();
		foreach ( $org->settings->types() as $type ) {
			$by_id[ $type->id ] = $type->to_array();
		}
		$old  = array_keys( $by_id );
		$want = self::ids( $ids );
		$a    = $want;
		$b    = $old;
		sort( $a );
		sort( $b );
		if ( count( $want ) !== count( $ids ) || $a !== $b ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'set_mismatch' ) );
		}
		if ( $want !== $old ) {
			self::save( $org_id, array_map( static fn( int $id ): array => $by_id[ $id ], $want ), $actor );
		}
		return $old;
	}

	private static function not_built(): never {
		DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'not_built' ) );
	}

	private static function save( int $org_id, array $types, Actor $actor, int $next = 0 ): Org {
		if ( null === UnitTypes::parse_list( $types ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'types' ) );
		}
		$patch = array( 'types' => $types );
		if ( $next > 0 ) {
			$patch['types_next'] = $next;
		}
		return Services::orgs()->update_settings( $org_id, $patch, $actor );
	}

	private static function ids( $raw ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $id ) {
			if ( is_numeric( $id ) && (int) $id > 0 && ! in_array( (int) $id, $out, true ) ) {
				$out[] = (int) $id;
			}
		}
		return $out;
	}

	private static function titles( int $org_id, UnitType $type, array $fields, bool $stored, string $text_lang ): array {
		$given = array();
		foreach ( array( 'singular', 'plural' ) as $form ) {
			if ( array_key_exists( 'manager_' . $form, $fields ) ) {
				if ( ! is_string( $fields[ 'manager_' . $form ] ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'types' ) );
				}
				$given[ $form ] = trim( $fields[ 'manager_' . $form ] );
			}
		}
		if ( array() === $given ) {
			return array();
		}
		$had   = array(
			'singular' => $type->manager_singular,
			'plural'   => $type->manager_plural,
		);
		$out   = array();
		$clear = array_key_exists( 'singular', $given ) && '' === $given['singular'] && '' === ( $given['plural'] ?? '' );
		if ( ! $clear && ! array_key_exists( 'singular', $given ) && '' === $given['plural'] && ! $type->has_manager_title() ) {
			return array();
		}
		if ( $clear ) {
			foreach ( $had as $form => $text ) {
				$out[ 'manager_' . $form ] = array(
					'old'   => $text,
					'store' => '',
				);
			}
			return $out;
		}
		if ( $stored || ! $type->has_manager_title() ) {
			$pair = UnitTypes::manager_pair( $given['singular'] ?? $had['singular'], $given['plural'] ?? ( '' !== $had['singular'] ? $had['plural'] : '' ) );
			if ( null === $pair ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'types' ) );
			}
			foreach ( array( 'singular', 'plural' ) as $i => $form ) {
				$out[ 'manager_' . $form ] = array(
					'old'   => $had[ $form ],
					'store' => $pair[ $i ],
				) + ( $stored ? array() : array( 'text' => null ) );
			}
			return $out;
		}
		foreach ( $given as $form => $text ) {
			if ( '' === $text ) {
				continue;
			}
			$clean = Level::clean_label( $text );
			if ( null === $clean ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'types' ) );
			}
			$field         = 'manager_' . $form;
			$out[ $field ] = array(
				'old'  => Services::strings()->edit_value( TextObject::ORG, $org_id, $had[ $form ], $text_lang, 'type_' . $type->id . '_' . $field ),
				'text' => $clean,
			);
		}
		return $out;
	}
}
