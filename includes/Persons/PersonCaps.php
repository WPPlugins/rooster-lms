<?php

namespace RoosterLMS\Persons;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class PersonCaps {

	public const SITE_CAP = 'rooster_lms_manage_persons';

	public const META = array(
		'rooster_lms_pick_persons',
		'rooster_lms_create_person',
		'rooster_lms_edit_person',
		'rooster_lms_create_person_group',
		'rooster_lms_edit_person_group',
		'rooster_lms_link_persons',
	);

	public const TEXT_OBJECTS = array( TextObject::PERSON, TextObject::PERSON_GROUP, TextObject::PERSON_ROLE, TextObject::PERSON_TAG, TextObject::PERSON_FILE, TextObject::PERSON_LINK, TextObject::PERSON_GROUP_TYPE );

	private static array $persons = array();

	private static array $groups = array();

	public static function map( $caps, $cap, $user_id, $args ): array {
		if ( ! is_string( $cap ) || ! in_array( $cap, self::META, true ) ) {
			return is_array( $caps ) ? $caps : (array) $caps;
		}
		$user_id = is_numeric( $user_id ) ? (int) $user_id : 0;
		$args    = is_array( $args ) ? array_values( $args ) : array();
		if ( $user_id <= 0 ) {
			return array( 'do_not_allow' );
		}
		$site = Users::can( $user_id, self::SITE_CAP );
		switch ( $cap ) {
			case 'rooster_lms_pick_persons':
				if ( $site ) {
					return array( self::SITE_CAP );
				}
				return self::is_manager( $user_id ) ? array( 'exist' ) : array( 'do_not_allow' );
			case 'rooster_lms_create_person':
				$org_id = self::positive_int( $args[0] ?? 0 );
				if ( $site ) {
					return array( self::SITE_CAP );
				}
				return $org_id > 0 && OrgScope::for_user( $user_id )->can_manage( $org_id ) ? array( 'exist' ) : array( 'do_not_allow' );
			case 'rooster_lms_edit_person':
				$person = self::person( self::positive_int( $args[0] ?? 0 ) );
				if ( false === $person ) {
					return array( 'do_not_allow' );
				}
				if ( $site ) {
					return array( self::SITE_CAP );
				}
				return $person[0] > 0 && OrgScope::for_user( $user_id )->can_manage( $person[0] ) ? array( 'exist' ) : array( 'do_not_allow' );
			case 'rooster_lms_create_person_group':
				return self::owner_caps( $user_id, $site, self::int( $args[0] ?? -1 ), self::positive_int( $args[1] ?? 0 ) );
			case 'rooster_lms_edit_person_group':
				$group = self::group( self::positive_int( $args[0] ?? 0 ) );
				return false === $group ? array( 'do_not_allow' ) : self::owner_caps( $user_id, $site, $group[0], $group[1] );
			default:
				$type = self::target( $args[0] ?? null );
				$id   = self::positive_int( $args[1] ?? 0 );
				return null === $type || $id <= 0 ? array( 'do_not_allow' ) : self::link_caps( $user_id, $site, $type, $id );
		}
	}

	private static function owner_caps( int $user_id, bool $site, int $owner_type, int $owner_id ): array {
		if ( $site ) {
			return array( self::SITE_CAP );
		}
		if ( $owner_id <= 0 ) {
			return array( 'do_not_allow' );
		}
		$scope = OrgScope::for_user( $user_id );
		if ( PersonTarget::ORG->value === $owner_type ) {
			return $scope->can_manage( $owner_id ) ? array( 'exist' ) : array( 'do_not_allow' );
		}
		if ( PersonTarget::ORG_UNIT->value === $owner_type ) {
			$unit = Services::org_unit_repo()->get( $owner_id );
			return null !== $unit && $scope->can_manage_unit( $unit->org_id, $unit->id ) ? array( 'exist' ) : array( 'do_not_allow' );
		}
		return array( 'do_not_allow' );
	}

	private static function link_caps( int $user_id, bool $site, PersonTarget $type, int $id ): array {
		switch ( $type ) {
			case PersonTarget::COURSE:
				$post = (int) ( Services::course_repo()->get( $id )?->home_post_id ?? 0 );
				return $post > 0 ? array_values( array_unique( array_merge( array( self::SITE_CAP ), map_meta_cap( 'edit_post', $user_id, $post ) ) ) ) : array( 'do_not_allow' );
			case PersonTarget::LESSON:
				$unit = Services::unit_repo()->get_many( array( $id ) )[ $id ] ?? null;
				$post = null === $unit ? 0 : (int) $unit->home_post_id;
				return $post > 0 ? array_values( array_unique( array_merge( array( self::SITE_CAP ), map_meta_cap( 'edit_post', $user_id, $post ) ) ) ) : array( 'do_not_allow' );
			case PersonTarget::CATEGORY:
				return array( self::SITE_CAP, 'manage_rooster_lms_categories' );
			case PersonTarget::COMMITTEE:
				$group = self::group( $id );
				return false === $group ? array( 'do_not_allow' ) : self::owner_caps( $user_id, $site, $group[0], $group[1] );
			default:
				return self::owner_caps( $user_id, $site, $type->value, $id );
		}
	}

	public static function pickable( int $user_id, int $person_id ): bool {
		$person = self::person( $person_id );
		if ( $user_id <= 0 || false === $person ) {
			return false;
		}
		if ( Users::can( $user_id, 'rooster_lms_edit_person', $person_id ) ) {
			return true;
		}
		$scope = self::pick_scope( $user_id );
		if ( $scope['all'] ) {
			return true;
		}
		if ( PersonState::PUBLISHED->value !== $person[1] || array() === $scope['orgs'] ) {
			return false;
		}
		return 0 === $person[0] || in_array( $person[0], $scope['orgs'], true );
	}

	public static function pick_scope( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array(
				'all'  => false,
				'orgs' => array(),
			);
		}
		$scope = OrgScope::for_user( $user_id );
		if ( Users::can( $user_id, self::SITE_CAP ) || $scope->is_site_wide() ) {
			return array(
				'all'  => true,
				'orgs' => array(),
			);
		}
		return array(
			'all'  => false,
			'orgs' => array_values( array_map( 'intval', $scope->scoped_org_ids( MemberRole::MANAGER->value ) ) ),
		);
	}

	public static function require( Actor $actor, string $cap, ...$args ): void {
		if ( $actor->is_trusted() ) {
			return;
		}
		if ( $actor->user_id <= 0 || $actor->is_learner() || ! Users::can( $actor->user_id, $cap, ...$args ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
	}

	public static function authorize_text( TextObject $type, int $id, Actor $actor ): void {
		if ( $actor->is_trusted() ) {
			return;
		}
		switch ( $type ) {
			case TextObject::PERSON:
				self::require( $actor, 'rooster_lms_edit_person', $id );
				return;
			case TextObject::PERSON_GROUP:
				self::require( $actor, 'rooster_lms_edit_person_group', $id );
				return;
			case TextObject::PERSON_FILE:
				$person = (int) Db::value( 'SELECT person_id FROM %i WHERE id = %d', Db::table( 'person_files' ), $id );
				if ( $person <= 0 ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				self::require( $actor, 'rooster_lms_edit_person', $person );
				return;
			case TextObject::PERSON_LINK:
				$row = Db::row( 'SELECT person_id, target_type, target_id FROM %i WHERE id = %d', Db::table( 'person_links' ), $id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( $actor->user_id > 0 && ! $actor->is_learner() && Users::can( $actor->user_id, 'rooster_lms_link_persons', (int) $row['target_type'], (int) $row['target_id'] ) ) {
					return;
				}
				self::require( $actor, 'rooster_lms_edit_person', (int) $row['person_id'] );
				return;
			default:
				self::require( $actor, self::SITE_CAP );
		}
	}

	public static function prime( array $person_ids ): void {
		$miss = array();
		foreach ( $person_ids as $id ) {
			$id = (int) $id;
			if ( $id > 0 && ! array_key_exists( $id, self::$persons ) ) {
				$miss[]               = $id;
				self::$persons[ $id ] = false;
			}
		}
		if ( array() === $miss ) {
			return;
		}
		global $wpdb;
		foreach ( Db::rows( SqlPart::of( 'SELECT id, org_id, state FROM %i WHERE 1 = 1', Db::table( 'persons' ) )->add( SqlPart::and_in( 'id', $miss ) ) ) as $row ) {
			self::$persons[ (int) $row['id'] ] = array( (int) ( $row['org_id'] ?? 0 ), (int) $row['state'] );
		}
	}

	public static function forget(): void {
		self::$persons = array();
		self::$groups  = array();
	}

	private static function person( int $id ): array|false {
		if ( $id <= 0 ) {
			return false;
		}
		self::prime( array( $id ) );
		return self::$persons[ $id ];
	}

	private static function group( int $id ): array|false {
		if ( $id <= 0 ) {
			return false;
		}
		if ( ! array_key_exists( $id, self::$groups ) ) {
			$row                 = Db::row( 'SELECT owner_type, owner_id FROM %i WHERE id = %d', Db::table( 'person_groups' ), $id );
			self::$groups[ $id ] = null === $row ? false : array( (int) $row['owner_type'], (int) $row['owner_id'] );
		}
		return self::$groups[ $id ];
	}

	private static function is_manager( int $user_id ): bool {
		$scope = OrgScope::for_user( $user_id );
		return $scope->is_site_wide() || array() !== $scope->scoped_org_ids( MemberRole::MANAGER->value );
	}

	private static function target( $value ): ?PersonTarget {
		if ( $value instanceof PersonTarget ) {
			return $value;
		}
		if ( is_string( $value ) && ! is_numeric( $value ) ) {
			return PersonTarget::from_slug( $value );
		}
		return is_numeric( $value ) ? PersonTarget::tryFrom( (int) $value ) : null;
	}

	private static function positive_int( $value ): int {
		return max( 0, self::int( $value ) );
	}

	private static function int( $value ): int {
		if ( is_int( $value ) ) {
			return $value;
		}
		return is_string( $value ) && 1 === preg_match( '/^\d+$/', $value ) ? (int) $value : -1;
	}
}
