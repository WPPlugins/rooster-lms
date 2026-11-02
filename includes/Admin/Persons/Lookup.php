<?php

namespace RoosterLMS\Admin\Persons;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Collate;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Persons\GroupState;
use RoosterLMS\Persons\Person;
use RoosterLMS\Persons\PersonCaps;
use RoosterLMS\Persons\PersonGroup;
use RoosterLMS\Persons\PersonState;
use RoosterLMS\Persons\PersonTarget;
use RoosterLMS\Persons\Vocabulary;

defined( 'ABSPATH' ) || exit;

final class Lookup {

	public const OPTIONS_MAX = 500;

	public static function person_names( array $persons, string $lang, bool $honorific = true ): array {
		$parts = self::person_parts( $persons, $lang );
		$out   = array();
		foreach ( $persons as $id => $person ) {
			$p          = $parts[ $id ] ?? array();
			$out[ $id ] = Person::full_name( (string) ( $p['given_name'] ?? $person->given_name ), (string) ( $p['family_name'] ?? $person->family_name ), $honorific ? (string) ( $p['honorific'] ?? $person->honorific ) : '' );
		}
		return $out;
	}

	public static function person_parts( array $persons, string $lang ): array {
		$defaults = array();
		foreach ( $persons as $id => $person ) {
			$defaults[ (int) $id ] = array(
				'given_name'  => $person->given_name,
				'family_name' => $person->family_name,
				'honorific'   => $person->honorific,
				'headline'    => $person->headline,
			);
		}
		if ( array() === $defaults || '' === $lang || Strings::writes_stored( $lang ) ) {
			return $defaults;
		}
		$translated = Services::strings()->get_many_fields( TextObject::PERSON, $defaults, $lang );
		foreach ( $defaults as $id => $fields ) {
			foreach ( $fields as $field => $value ) {
				$text = (string) ( $translated[ $id ][ $field ] ?? '' );
				if ( '' !== $text ) {
					$defaults[ $id ][ $field ] = $text;
				}
			}
		}
		return $defaults;
	}

	public static function group_names( array $groups, string $lang ): array {
		$out = array();
		foreach ( $groups as $id => $group ) {
			$out[ (int) $id ] = $group->name;
		}
		if ( array() === $out || '' === $lang || Strings::writes_stored( $lang ) ) {
			return $out;
		}
		return Services::strings()->translate_many( TextObject::PERSON_GROUP, $out, $lang );
	}

	public static function target_names( PersonTarget $type, array $ids, string $lang ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$out = array();
		switch ( $type ) {
			case PersonTarget::COURSE:
			case PersonTarget::LESSON:
				foreach ( Services::posts()->titles( PersonTarget::COURSE === $type ? ObjectType::COURSE : ObjectType::UNIT, $ids, $lang ) as $id => $entry ) {
					$out[ (int) $id ] = (string) $entry['title'];
				}
				return $out;
			case PersonTarget::CATEGORY:
				foreach ( Services::category_resolver()->nodes( $ids, $lang ) as $id => $node ) {
					$out[ (int) $id ] = $node->name;
				}
				return $out;
			case PersonTarget::COMMITTEE:
				return self::group_names( Services::person_repo()->groups( $ids ), $lang );
			case PersonTarget::ORG:
				return Services::org_repo()->names( $ids, $lang );
			default:
				$units  = Services::org_unit_repo()->get_many( $ids );
				$names  = Services::org_unit_repo()->names( array_keys( $units ), $lang );
				$orgs   = Services::org_repo()->names( array_values( array_unique( array_map( static fn( $u ): int => (int) $u->org_id, $units ) ) ), $lang );
				$suffix = ' › ';
				foreach ( $units as $id => $unit ) {
					$org        = (string) ( $orgs[ (int) $unit->org_id ] ?? '' );
					$name       = (string) ( $names[ $id ] ?? '' );
					$out[ $id ] = $unit->is_root() || '' === $org ? $name : $org . $suffix . $name;
				}
				return $out;
		}
	}

	public static function owner_labels( array $groups, string $lang ): array {
		$by_type = array();
		foreach ( $groups as $group ) {
			$owner = $group->owner();
			if ( null !== $owner ) {
				$by_type[ $owner->value ][] = $group->owner_id;
			}
		}
		$names = array();
		foreach ( $by_type as $type => $ids ) {
			$names[ $type ] = self::target_names( PersonTarget::from( (int) $type ), $ids, $lang );
		}
		$out = array();
		foreach ( $groups as $id => $group ) {
			$owner = $group->owner();
			if ( null === $owner ) {
				$out[ (int) $id ] = __( 'Site', 'rooster-lms' );
				continue;
			}
			$name             = (string) ( $names[ $owner->value ][ $group->owner_id ] ?? '#' . $group->owner_id );
			$out[ (int) $id ] = $owner->label() . ': ' . $name;
		}
		return $out;
	}

	public static function vocab_options( Vocabulary $vocabulary, string $lang, bool $with_archived = false ): array {
		$items = Services::person_vocabularies()->all( $vocabulary, $with_archived );
		$ids   = array_map( static fn( $item ): int => $item->id, $items );
		$names = array() === $ids ? array() : Services::person_vocabularies()->names( $vocabulary, $ids, $lang );
		$out   = array();
		foreach ( $items as $item ) {
			$name = (string) ( $names[ $item->id ] ?? $item->name );
			if ( \RoosterLMS\Persons\VocabState::ARCHIVED === $item->state ) {
				/* translators: %s: name of an archived item. */
				$name = sprintf( __( '%s (archived)', 'rooster-lms' ), $name );
			}
			$out[ $item->id ] = $name;
		}
		return $out;
	}

	public static function committee_options( string $lang ): array {
		global $wpdb;
		$rows   = Db::rows( SqlPart::of( 'SELECT g.* FROM %i g WHERE g.state IN (%d, %d)', Db::table( 'person_groups' ), GroupState::ACTIVE->value, GroupState::HIDDEN->value )->add( GroupsTable::scope_sql() )->add( SqlPart::of( ' ORDER BY g.owner_type, g.owner_id, g.position, g.id LIMIT %d', self::OPTIONS_MAX ) ) );
		$groups = array();
		foreach ( $rows as $row ) {
			$group                = PersonGroup::from_row( $row );
			$groups[ $group->id ] = $group;
		}
		$groups = self::groups_in_root_branch( $groups );
		$names  = self::group_names( $groups, $lang );
		$owners = self::owner_labels( $groups, $lang );
		$out    = array();
		foreach ( $groups as $id => $group ) {
			$out[ $owners[ $id ] ?? '' ][ $id ] = (string) ( $names[ $id ] ?? $group->name );
		}
		return $out;
	}

	private static function in_root_branch( array $units ): array {
		if ( array() === $units || ! \RoosterLMS\Orgs\ApparentRoot::filters() ) {
			return $units;
		}
		$keep     = array();
		$subtrees = array();
		foreach ( $units as $id => $unit ) {
			$root = \RoosterLMS\Orgs\ApparentRoot::unit_in( (int) $unit->org_id );
			if ( $root <= 0 ) {
				$keep[ $id ] = $unit;
				continue;
			}
			if ( ! isset( $subtrees[ $root ] ) ) {
				$subtrees[ $root ] = array_flip( array_merge( array( $root ), Services::org_unit_repo()->descendant_ids( $root ) ) );
			}
			if ( isset( $subtrees[ $root ][ $id ] ) ) {
				$keep[ $id ] = $unit;
			}
		}
		return $keep;
	}

	private static function groups_in_root_branch( array $groups ): array {
		if ( array() === $groups || ! \RoosterLMS\Orgs\ApparentRoot::filters() ) {
			return $groups;
		}
		$unit_ids = array();
		foreach ( $groups as $group ) {
			if ( PersonTarget::ORG_UNIT->value === $group->owner_type ) {
				$unit_ids[] = $group->owner_id;
			}
		}
		$units  = array() === $unit_ids ? array() : Services::org_unit_repo()->get_many( $unit_ids );
		$inside = self::in_root_branch( $units );
		return array_filter(
			$groups,
			static function ( PersonGroup $g ) use ( $units, $inside ): bool {
				if ( PersonTarget::ORG->value === $g->owner_type ) {
					return \RoosterLMS\Orgs\ApparentRoot::in_branch_org( $g->owner_id );
				}
				if ( PersonTarget::ORG_UNIT->value === $g->owner_type ) {
					$unit = $units[ $g->owner_id ] ?? null;
					return null !== $unit && isset( $inside[ $g->owner_id ] ) && \RoosterLMS\Orgs\ApparentRoot::in_branch_org( (int) $unit->org_id );
				}
				return true;
			}
		);
	}

	public static function org_options( string $lang, bool $org_wide = false ): array {
		global $wpdb;
		$user = get_current_user_id();
		if ( current_user_can( PersonCaps::SITE_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			$ids = array_map( 'intval', Db::col( SqlPart::of( 'SELECT id FROM %i WHERE status = %d', Db::table( 'orgs' ), \RoosterLMS\Orgs\OrgStatus::ACTIVE->value )->add( \RoosterLMS\Orgs\ApparentRoot::branch_where( 'id' ) )->add( SqlPart::of( ' ORDER BY id LIMIT %d', self::OPTIONS_MAX ) ) ) );
		} else {
			$scope = OrgScope::for_user( $user );
			$ids   = array_values( array_filter( array_map( 'intval', $scope->scoped_org_ids( MemberRole::MANAGER->value ) ), static fn( int $id ): bool => ! $org_wide || $scope->can_manage( $id ) ) );
		}
		$names = Services::org_repo()->names( $ids, $lang );
		return Collate::sort( $names, static fn( string $name ): string => $name, $lang );
	}

	public static function unit_options( string $lang ): array {
		$orgs = self::org_options( $lang );
		if ( array() === $orgs ) {
			return array();
		}
		$ids   = array_map(
			'intval',
			Db::col(
				'SELECT id FROM %i WHERE state = %d AND parent_id > 0 AND org_id IN (' . implode( ',', array_fill( 0, count( $orgs ), '%d' ) ) . ') ORDER BY org_id, id LIMIT %d', array_merge( array( Db::table( 'org_units' ), \RoosterLMS\Orgs\OrgUnit::ACTIVE ), array_keys( $orgs ), array( self::OPTIONS_MAX ) )
			)
		);
		$units = self::in_root_branch( Services::org_unit_repo()->get_many( $ids ) );
		$names = Services::org_unit_repo()->names( array_keys( $units ), $lang );
		$out   = array();
		foreach ( $orgs as $org_id => $org_name ) {
			foreach ( $units as $id => $unit ) {
				if ( (int) $unit->org_id === $org_id && current_user_can( 'rooster_lms_link_persons', PersonTarget::ORG_UNIT->value, $id ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- PE meta capability (Persons\PersonCaps).
					$out[ $org_name ][ $id ] = (string) ( $names[ $id ] ?? '#' . $id );
				}
			}
		}
		return $out;
	}

	public static function content_options( PersonTarget $type, string $lang ): array {
		if ( ! current_user_can( PersonCaps::SITE_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			return array();
		}
		if ( PersonTarget::COURSE === $type ) {
			$ids = Db::col( 'SELECT id FROM %i WHERE state = %d ORDER BY id DESC LIMIT %d', Db::table( 'courses' ), \RoosterLMS\Content\ObjectState::ACTIVE->value, self::OPTIONS_MAX );
		} else {
			$ids = Db::col( 'SELECT id FROM %i WHERE state = %d AND unit_type = %d ORDER BY id DESC LIMIT %d', Db::table( 'units' ), \RoosterLMS\Content\ObjectState::ACTIVE->value, \RoosterLMS\Content\UnitType::LESSON->value, self::OPTIONS_MAX );
		}
		$out = self::target_names( $type, array_map( 'intval', $ids ), $lang );
		return Collate::sort( $out, static fn( string $name ): string => $name, $lang );
	}

	public static function category_options( string $lang ): array {
		if ( ! current_user_can( PersonCaps::SITE_CAP ) || ! current_user_can( 'manage_rooster_lms_categories' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capabilities (Core\Capabilities::SITE).
			return array();
		}
		$ids = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE state = %d ORDER BY tree_rank, id LIMIT %d', Db::table( 'categories' ), \RoosterLMS\Categories\CategoryState::ACTIVE->value, self::OPTIONS_MAX ) );
		return self::target_names( PersonTarget::CATEGORY, $ids, $lang );
	}

	public static function person_options( string $lang, array $keep = array() ): array {
		global $wpdb;
		$scope = PersonCaps::pick_scope( get_current_user_id() );
		$table = Db::table( 'persons' );
		if ( $scope['all'] ) {
			$sql = SqlPart::of( 'SELECT * FROM %i WHERE state <> %d', $table, PersonState::ARCHIVED->value );
		} elseif ( array() !== $scope['orgs'] ) {
			$sql = SqlPart::of( 'SELECT * FROM %i WHERE state = %d AND ( org_id IS NULL OR org_id IN (' . implode( ',', array_fill( 0, count( $scope['orgs'] ), '%d' ) ) . ') )', array_merge( array( $table, PersonState::PUBLISHED->value ), $scope['orgs'] ) );
		} else {
			$sql = SqlPart::of( '' );
		}
		$keep = array_values( array_filter( array_map( 'intval', $keep ), static fn( int $id ): bool => $id > 0 ) );
		if ( ! $sql->is_empty() && array() !== $keep ) {
			$sql = SqlPart::of( '( ' )->add( $sql )->add( SqlPart::of( ' ORDER BY name_key, id LIMIT %d )', self::OPTIONS_MAX ) )->add( ' UNION ( ' )->add( SqlPart::of( 'SELECT * FROM %i WHERE 1 = 1', $table ) )->add( SqlPart::and_in( 'id', $keep ) )->add( ' )' );
		} elseif ( ! $sql->is_empty() ) {
			$sql = $sql->add( SqlPart::of( ' ORDER BY name_key, id LIMIT %d', self::OPTIONS_MAX ) );
		} elseif ( array() !== $keep ) {
			$sql = SqlPart::of( 'SELECT * FROM %i WHERE 1 = 1', $table )->add( SqlPart::and_in( 'id', $keep ) );
		} else {
			return array();
		}
		$persons = array();
		foreach ( Db::rows( $sql ) as $row ) {
			$person                 = Person::from_row( $row );
			$persons[ $person->id ] = $person;
		}
		$parts = self::person_parts( $persons, $lang );
		$out   = array();
		foreach ( $persons as $id => $person ) {
			$p     = $parts[ $id ];
			$label = Person::full_name( $p['given_name'], $p['family_name'] );
			if ( '' !== $p['headline'] ) {
				$label .= ' — ' . $p['headline'];
			}
			if ( ! $person->is_published() ) {
				/* translators: 1: a person's name, 2: their state ("Draft", "Archived"). */
				$label = sprintf( __( '%1$s (%2$s)', 'rooster-lms' ), $label, self::state_label( $person->state ) );
			}
			$out[ $id ] = $label;
		}
		$order = self::sort_persons( $persons, $parts, $lang );
		$keyed = array();
		foreach ( $order as $id ) {
			$keyed[ $id ] = $out[ $id ];
		}
		return $keyed;
	}

	public static function sort_persons( array $persons, array $parts, string $lang ): array {
		$written = 'written' === \RoosterLMS\Core\Settings::get( 'person_name_order' );
		$names   = array();
		foreach ( $persons as $id => $person ) {
			$names[ $id ] = $parts[ $id ] ?? array(
				'given_name'  => $person->given_name,
				'family_name' => $person->family_name,
			);
		}
		uksort( $names, static fn( $x, $y ): int => Person::compare_names( $names[ $x ], $names[ $y ], $written, $lang ) );
		return array_map( 'intval', array_keys( $names ) );
	}

	public static function state_label( PersonState $state ): string {
		return match ( $state ) {
			PersonState::PUBLISHED => __( 'Published', 'rooster-lms' ),
			PersonState::DRAFT => __( 'Draft', 'rooster-lms' ),
			PersonState::ARCHIVED => __( 'Archived', 'rooster-lms' ),
		};
	}

	public static function group_state_label( GroupState $state ): string {
		return match ( $state ) {
			GroupState::ACTIVE => __( 'Active', 'rooster-lms' ),
			GroupState::HIDDEN => _x( 'Hidden', 'committee state', 'rooster-lms' ),
			GroupState::ARCHIVED => __( 'Archived', 'rooster-lms' ),
		};
	}
}
