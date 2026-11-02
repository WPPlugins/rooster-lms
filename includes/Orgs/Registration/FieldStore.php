<?php

namespace RoosterLMS\Orgs\Registration;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Lock;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\OrgSettings;
use RoosterLMS\Orgs\UnitTypes;

defined( 'ABSPATH' ) || exit;

final class FieldStore {

	public static function save( Org $org, array $input, string $lang, Actor $actor ): array {
		if ( ! OrgSettings::regf_ready() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'schema' ) );
		}
		$default = '' === $lang || Names::match( $lang ) === Names::match( Names::default_language() );
		$stored  = FieldSet::for_settings( $org->settings );
		$parsed  = FieldInput::parse( $input, $stored, $org->settings, $default );
		if ( array() !== $parsed['problems'] ) {
			self::refuse( $parsed['problems'] );
		}
		$visible = FieldSet::visible_types( $org, FieldSet::hidden_root( $org->id ) );
		$merged  = FieldSet::merge_visible( $stored, $parsed['set'], $visible );
		$next    = FieldSet::parse( $merged->to_array(), $org->settings );
		$lock    = array() !== FieldRules::switched_unique( $stored, $next );
		$rev     = (int) ( $input['rev'] ?? -1 );
		$context = array(
			'roles'  => count( Services::job_role_repo()->for_org( $org->id ) ),
			'labels' => self::labels( $org ),
			'before' => $stored,
			'org_id' => $org->id,
		);
		$saved   = Transaction::run(
			static function () use ( $org, $next, $lock, $rev, $context, $actor ): FieldSet {
			if ( $lock ) {
					Lock::exclusive( Lock::regf( $org->id ) );
				}
				$json = Db::value( 'SELECT settings FROM %i WHERE id = %d FOR UPDATE', Db::table( 'orgs' ), $org->id );
				$held = OrgSettings::from_json( null === $json ? null : (string) $json );
				$now  = FieldSet::for_settings( $held );
				if ( $now->rev !== $rev ) {
					DomainError::raise( ErrorCode::CONFLICT, array( 'reason' => 'stale' ) );
				}
				$problems = FieldRules::check( $next, $held, $context );
				if ( $lock ) {
					$problems = array_merge( $problems, FieldRules::unique_dupes( $org, $context['before'], $next ) );
				}
				if ( array() !== $problems ) {
					self::refuse( $problems );
				}
				$write = $next->with( $next->entries, $now->rev + 1 );
				Services::orgs()->update_settings( $org->id, array( 'registration' => $write->to_array() ), $actor );
				return $write;
			}
		);
		$after = Services::org_repo()->get( $org->id ) ?? $org;
		$gone  = array();
		foreach ( $stored->fields() as $def ) {
			if ( null === $saved->field( $def->id ) ) {
				$gone[] = $def->id;
			}
		}
		if ( array() !== $gone ) {
			FieldValues::schedule_purge( $org->id, $gone );
		}
		RegistrationTexts::sync( $after, $stored->stored ? $stored : null, $saved, $default ? '' : $lang, $parsed['translations'] );
		return array(
			'org'      => $after,
			'set'      => $saved,
			'warnings' => FieldRules::reach( $saved, $after->settings, $visible ),
		);
	}

	private static function refuse( array $problems ): never {
		$problems = array_values( $problems );
		DomainError::raise(
			ErrorCode::INVALID,
			array(
				'reason'  => (string) ( $problems[0]['reason'] ?? 'registration' ),
				'reasons' => array_map( static fn( array $p ): string => (string) ( $p['reason'] ?? '' ), $problems ),
				'keys'    => array_map( static fn( array $p ): string => (string) ( $p['key'] ?? ( isset( $p['type'] ) ? 't' . (int) $p['type'] : '' ) ), $problems ),
				'counts'  => array_map( static fn( array $p ): int => (int) ( $p['count'] ?? 0 ), $problems ),
			)
		);
	}

	public static function labels( Org $org ): array {
		$out = array();
		foreach ( array_merge( array( '' ), Names::other_languages() ) as $lang ) {
			foreach ( UnitTypes::labels( $org, (string) $lang ) as $pair ) {
				$out[] = (string) $pair[0];
				$out[] = (string) $pair[1];
			}
		}
		return array_values( array_unique( $out ) );
	}

	public static function view( Org $org, string $lang, int $root_unit, bool $editable = true ): array {
		$lang    = '' === $lang || Names::match( $lang ) === Names::match( Names::default_language() ) ? '' : $lang;
		$visible = FieldSet::visible_types( $org, $root_unit );
		$set     = FieldSet::of( $org, $lang )->visible( $visible );
		$fields  = array();
		foreach ( $editable ? $set->entries : $set->asked() as $def ) {
			$row = array(
				'key'   => $def->sheet_key(),
				'entry' => $def->entry,
				'mode'  => $def->mode,
				'label' => $def->shown(),
			);
			if ( FieldDef::CORE === $def->entry ) {
				$row['core'] = $def->core;
			} elseif ( FieldDef::LEVEL === $def->entry ) {
				$row[ $def->depth_ref ? 'depth' : 'type' ] = $def->type_id;
				$row['above']                              = $def->above;
			} else {
				$row += array(
					'id'     => $def->id,
					'slug'   => $def->key,
					'kind'   => $def->kind,
					'help'   => $def->help,
					'unique' => $def->unique,
				);
				if ( $editable ) {
					$row['origin'] = $def->origin;
					$row['aka']    = $def->aka;
				}
				if ( 'text' === $def->kind ) {
					$row['max'] = $def->max;
				}
				if ( 'date' === $def->kind ) {
					$row['min'] = $def->min_date;
					$row['max'] = $def->max_date;
				}
				if ( 'select' === $def->kind ) {
					$row['ordered'] = $def->ordered;
					$row['options'] = array();
					foreach ( $editable ? $def->opts : $def->active_options() as $opt ) {
						$row['options'][] = array(
							'id'      => (int) $opt['id'],
							'key'     => (string) $opt['key'],
							'label'   => (string) ( $opt['shown'] ?? $opt['label'] ),
							'retired' => ! empty( $opt['retired'] ),
						);
					}
				}
			}
			$fields[] = $row;
		}
		$out = array(
			'place'  => $set->place,
			'fields' => $fields,
		);
		if ( $editable ) {
			$out = array(
				'rev'      => $set->rev,
				'stored'   => $set->stored,
				'template' => $org->settings->template,
			) + $out + array( 'warnings' => FieldRules::reach( $set, $org->settings, $visible ) );
		}
		return $out;
	}
}
