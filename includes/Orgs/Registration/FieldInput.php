<?php

namespace RoosterLMS\Orgs\Registration;

use RoosterLMS\I18n\Slug;
use RoosterLMS\Orgs\OrgSettings;

defined( 'ABSPATH' ) || exit;

final class FieldInput {

	public static function parse( array $input, FieldSet $stored, OrgSettings $settings, bool $default_lang ): array {
		$problems     = array();
		$translations = array();
		$entries      = array();
		$next         = $stored->next;
		$types        = array();
		foreach ( $settings->types() as $type ) {
			$types[ $type->id ] = true;
		}
		$typed  = $settings->type_mode();
		$sent   = is_array( $input['fields'] ?? null ) ? $input['fields'] : array();
		$keys   = array();
		$fields = array();
		foreach ( $sent as $item ) {
			if ( ! is_array( $item ) ) {
				$problems[] = array( 'reason' => 'reg_entry' );
				continue;
			}
			$mode = $item['mode'] ?? FieldDef::OPTIONAL;
			if ( ! in_array( $mode, FieldDef::MODES, true ) ) {
				$problems[] = array( 'reason' => 'reg_entry' );
				continue;
			}
			if ( isset( $item['core'] ) ) {
				if ( ! in_array( $item['core'], FieldDef::CORES, true ) ) {
					$problems[] = array( 'reason' => 'reg_entry' );
					continue;
				}
				$entries[] = FieldDef::core( (string) $item['core'], (string) $mode );
				continue;
			}
			if ( isset( $item['type'] ) || isset( $item['depth'] ) ) {
				$depth = isset( $item['depth'] );
				$id    = (int) ( $depth ? $item['depth'] : $item['type'] );
				if ( $depth === $typed || ! isset( $types[ $id ] ) ) {
					$problems[] = array(
						'reason' => 'reg_type',
						'key'    => ( $depth ? 'd' : 't' ) . $id,
					);
					continue;
				}
				$entries[] = FieldDef::level( $id, (string) $mode, $depth, ! empty( $item['above'] ) );
				continue;
			}
			$id  = (int) ( $item['id'] ?? 0 );
			$was = $id > 0 ? $stored->field( $id ) : null;
			if ( $id > 0 && null === $was ) {
				$problems[] = array(
					'reason' => 'reg_entry',
					'key'    => 'x' . $id,
				);
				continue;
			}
			if ( null === $was ) {
				$id = $next++;
			}
			$label = is_string( $item['label'] ?? null ) ? trim( sanitize_text_field( $item['label'] ) ) : '';
			if ( '' === $label || mb_strlen( $label ) > FieldDef::LABEL_MAX ) {
				$problems[] = array(
					'reason' => 'reg_label',
					'key'    => 'x' . $id,
				);
				continue;
			}
			$help = is_string( $item['help'] ?? null ) ? trim( sanitize_text_field( $item['help'] ) ) : ( $was->help ?? '' );
			if ( ! $default_lang && null !== $was ) {
				$translations[ $id ]['label'] = $label;
				if ( '' !== $help && $help !== $was->help ) {
					$translations[ $id ]['help'] = $help;
				}
				$label = $was->label;
				$help  = $was->help;
			}
			$kind = (string) ( $item['kind'] ?? ( $was->kind ?? '' ) );
			if ( ! in_array( $kind, FieldDef::KINDS, true ) ) {
				$problems[] = array(
					'reason' => 'reg_entry',
					'key'    => 'x' . $id,
				);
				continue;
			}
			[ $key, $aka, $typed_key ] = self::key( $item, $was, $label, $id, $default_lang );
			if ( ! $typed_key ) {
				$key = Slug::unique(
					$key,
					static fn( string $k ): bool => isset( $keys[ $k ] ) || ReservedKeys::reserved( $k ),
					FieldDef::KEY_MAX
				);
			}
			$keys[ $key ] = true;
			[ $opts, $onext, $otrans ] = 'select' === $kind ? self::options( $item, $was, $default_lang ) : array( array(), 1, array() );
			foreach ( $otrans as $name => $text ) {
				$translations[ $id ][ $name ] = $text;
			}
			$raw = array(
				'id'      => $id,
				'origin'  => null === $was ? '' : $was->origin,
				'key'     => $key,
				'aka'     => $aka,
				'kind'    => $kind,
				'max'     => 'date' === $kind ? ( $item['max'] ?? '' ) : ( $item['max'] ?? ( $was->max ?? FieldDef::TEXT_MAX ) ),
				'min'     => $item['min'] ?? '',
				'unique'  => ! empty( $item['unique'] ),
				'label'   => $label,
				'help'    => $help,
				'ordered' => ! empty( $item['ordered'] ),
				'onext'   => $onext,
				'opts'    => $opts,
			);
			$def           = FieldSet::field_of( $raw, (string) $mode );
			$fields[ $id ] = true;
			if ( null === $def ) {
				$problems[] = array(
					'reason' => 'reg_entry',
					'key'    => 'x' . $id,
				);
				continue;
			}
			$entries[] = $def;
		}
		foreach ( $stored->fields() as $def ) {
			if ( ! isset( $fields[ $def->id ] ) && '' !== $def->origin ) {
				$problems[] = array(
					'reason' => 'reg_origin',
					'key'    => $def->sheet_key(),
				);
			}
		}
		$place = in_array( $input['place'] ?? null, array( FieldSet::PLACE_OPTIONAL, FieldSet::PLACE_REQUIRED ), true ) ? (string) $input['place'] : $stored->place;
		$set   = new FieldSet( $entries, $stored->rev, max( $next, $stored->next ), $place, true, $stored->multi_unit );
		return array(
			'set'          => $set->with( $entries ),
			'problems'     => $problems,
			'translations' => $translations,
		);
	}

	private static function key( array $item, ?FieldDef $was, string $label, int $id, bool $default_lang ): array {
		$given = is_string( $item['key'] ?? null ) ? trim( $item['key'] ) : '';
		$aka   = null === $was ? array() : $was->aka;
		if ( null !== $was && ( '' === $given || $given === $was->key ) ) {
			$key = $was->key;
			if ( $default_lang && $label !== $was->label && Slug::follows( $was->key, $was->label, FieldDef::KEY_MAX ) ) {
				$key = self::base( $label, $id );
			}
			return array( $key, self::aka( $aka, $was->key, $key ), false );
		}
		if ( '' !== $given ) {
			$key = Slug::clean( $given, FieldDef::KEY_MAX );
			$key = '' === $key ? 'field_' . $id : $key;
			return array( $key, null === $was ? array() : self::aka( $aka, $was->key, $key ), true );
		}
		return array( self::base( $label, $id ), array(), false );
	}

	public static function base( string $label, int $id ): string {
		$slug = Slug::from_name( $label, FieldDef::KEY_MAX );
		return '' !== $slug ? $slug : 'field_' . $id;
	}

	private static function aka( array $aka, string $old, string $new ): array {
		if ( $old !== $new ) {
			array_unshift( $aka, $old );
		}
		$aka = array_values( array_unique( array_filter( $aka, static fn( string $k ): bool => $k !== $new ) ) );
		return array_slice( $aka, 0, FieldSet::CAP_AKA );
	}

	private static function options( array $item, ?FieldDef $was, bool $default_lang ): array {
		$stored = array();
		foreach ( null === $was ? array() : $was->opts as $opt ) {
			$stored[ (int) $opt['id'] ] = $opt;
		}
		$onext = null === $was ? 1 : $was->onext;
		$out   = array();
		$trans = array();
		$seen  = array();
		$keys  = array();
		foreach ( (array) ( $item['opts'] ?? array() ) as $opt ) {
			if ( ! is_array( $opt ) ) {
				continue;
			}
			$label = is_string( $opt['label'] ?? null ) ? trim( sanitize_text_field( $opt['label'] ) ) : '';
			if ( '' === $label ) {
				continue;
			}
			$oid = (int) ( $opt['id'] ?? 0 );
			$old = $stored[ $oid ] ?? null;
			if ( null === $old ) {
				$oid = $onext++;
			}
			if ( isset( $seen[ $oid ] ) ) {
				continue;
			}
			$seen[ $oid ] = true;
			if ( ! $default_lang && null !== $old ) {
				$trans[ 'o' . $oid ] = $label;
				$label               = (string) $old['label'];
			}
			$given = is_string( $opt['key'] ?? null ) ? Slug::clean( $opt['key'], FieldDef::KEY_MAX ) : '';
			$key   = '' !== $given ? $given : ( null !== $old && ! Slug::follows( (string) $old['key'], (string) $old['label'], FieldDef::KEY_MAX ) ? (string) $old['key'] : self::option_base( $label, $oid ) );
			$key   = Slug::unique( $key, static fn( string $k ): bool => isset( $keys[ $k ] ), FieldDef::KEY_MAX );
			$keys[ $key ] = true;
			$row          = array(
				'id'     => $oid,
				'key'    => $key,
				'origin' => null === $old ? '' : (string) $old['origin'],
				'label'  => mb_substr( $label, 0, FieldDef::LABEL_MAX ),
			);
			if ( ! empty( $opt['retired'] ) ) {
				$row['retired'] = true;
			}
			$out[] = $row;
		}
		foreach ( $stored as $oid => $old ) {
			if ( ! isset( $seen[ $oid ] ) ) {
				$old['retired'] = true;
				$out[]          = $old;
			}
		}
		return array( $out, $onext, $trans );
	}

	private static function option_base( string $label, int $id ): string {
		$slug = Slug::from_name( $label, FieldDef::KEY_MAX );
		return '' !== $slug ? $slug : 'o' . $id;
	}
}
