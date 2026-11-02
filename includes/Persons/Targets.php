<?php

namespace RoosterLMS\Persons;

use RoosterLMS\Categories\CategoryState;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\OrgStatus;

defined( 'ABSPATH' ) || exit;

final class Targets {

	public static function states( PersonTarget $type, array $ids, bool $lock = false ): array {
		$ids = PersonRepository::ids( $ids );
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;
		list( $table, $column ) = match ( $type ) {
			PersonTarget::COURSE => array( 'courses', 'state' ),
			PersonTarget::LESSON => array( 'units', 'state' ),
			PersonTarget::CATEGORY => array( 'categories', 'state' ),
			PersonTarget::COMMITTEE => array( 'person_groups', 'state' ),
			PersonTarget::ORG => array( 'orgs', 'status' ),
			PersonTarget::ORG_UNIT => array( 'org_units', 'state' ),
		};
		$rows = Db::rows( SqlPart::of( 'SELECT id, %i AS st FROM %i WHERE 1 = 1', $column, Db::table( $table ) )->add( SqlPart::and_in( 'id', $ids ) )->add( ( $lock ? ' LOCK IN SHARE MODE' : '' ) ) );
		$out  = array();
		foreach ( $rows as $row ) {
			$state = (int) $row['st'];
			$ok    = match ( $type ) {
				PersonTarget::COURSE, PersonTarget::LESSON => ObjectState::TRASHED->value !== $state,
				PersonTarget::CATEGORY => CategoryState::ACTIVE->value === $state,
				PersonTarget::COMMITTEE => GroupState::ARCHIVED->value !== $state,
				PersonTarget::ORG => ! in_array( $state, array( OrgStatus::DELETED->value, OrgStatus::ARCHIVED->value ), true ),
				PersonTarget::ORG_UNIT => 1 === $state,
			};
			if ( PersonTarget::ORG === $type && OrgStatus::DELETED->value === $state ) {
				continue;
			}
			if ( PersonTarget::CATEGORY === $type && CategoryState::ACTIVE->value !== $state ) {
				continue;
			}
			$out[ (int) $row['id'] ] = $ok;
		}
		return $out;
	}

	public static function exists( PersonTarget $type, int $id ): bool {
		return array_key_exists( $id, self::states( $type, array( $id ) ) );
	}

	public static function owner_exists( int $owner_type, int $owner_id ): bool {
		if ( PersonTarget::SITE_OWNER === $owner_type ) {
			return 0 === $owner_id;
		}
		$type = PersonTarget::tryFrom( $owner_type );
		return null !== $type && $type->can_own() && $owner_id > 0 && self::exists( $type, $owner_id );
	}

	public static function names( PersonTarget $type, array $ids, string $lang ): array {
		$ids = PersonRepository::ids( $ids );
		if ( array() === $ids ) {
			return array();
		}
		switch ( $type ) {
			case PersonTarget::COURSE:
			case PersonTarget::LESSON:
				$out = array();
				foreach ( Services::posts()->titles( PersonTarget::COURSE === $type ? ObjectType::COURSE : ObjectType::UNIT, $ids, $lang ) as $id => $title ) {
					$out[ (int) $id ] = (string) $title['title'];
				}
				return $out;
			case PersonTarget::CATEGORY:
				$out = array();
				foreach ( Services::category_resolver()->nodes( $ids, $lang ) as $id => $node ) {
					$out[ (int) $id ] = $node->name;
				}
				return $out;
			case PersonTarget::COMMITTEE:
				$groups = Services::person_repo()->groups( $ids );
				$names  = array_map( static fn( PersonGroup $g ): string => $g->name, $groups );
				return array() === $names ? array() : Services::strings()->translate_many( TextObject::PERSON_GROUP, $names, $lang );
			case PersonTarget::ORG:
				return Services::org_repo()->names( $ids, $lang );
			default:
				return self::unit_names( $ids, $lang );
		}
	}

	public static function unit_names( array $ids, string $lang ): array {
		$repo  = Services::org_unit_repo();
		$units = $repo->get_many( $ids );
		if ( array() === $units ) {
			return array();
		}
		$orgs  = Services::org_repo()->names( array_values( array_unique( array_map( static fn( $u ): int => (int) $u->org_id, $units ) ) ), $lang );
		$paths = $repo->path_labels( array_keys( $units ), $lang, ' › ' );
		$out   = array();
		foreach ( $units as $id => $unit ) {
			$org        = (string) ( $orgs[ $unit->org_id ] ?? '' );
			$path       = (string) ( $paths[ $id ] ?? '' );
			$out[ $id ] = '' === $path ? $org : $org . ' › ' . $path;
		}
		return $out;
	}

	public static function owner_name( PersonGroup $group, string $lang ): string {
		$owner = $group->owner();
		if ( null === $owner ) {
			return _x( 'Site', 'the owner of a committee that belongs to the whole site', 'rooster-lms' );
		}
		return (string) ( self::names( $owner, array( $group->owner_id ), $lang )[ $group->owner_id ] ?? '' );
	}
}
