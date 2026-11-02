<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Users;

defined( 'ABSPATH' ) || exit;

final class ProtectedAccounts {

	private const SITE_CAPS = array( 'manage_options', 'edit_users', 'promote_users', 'rooster_lms_manage_orgs' );

	private static array $memo = array();

	public static function is_protected( int $user_id ): bool {
		if ( isset( self::$memo[ $user_id ] ) ) {
			return self::$memo[ $user_id ];
		}
		$user = Users::get( $user_id );
		if ( null === $user ) {
			self::$memo[ $user_id ] = false;
			return false;
		}
		$protected = is_super_admin( $user_id );
		foreach ( self::SITE_CAPS as $cap ) {
			$protected = $protected || user_can( $user, $cap );
		}
		if ( ! $protected ) {
			$protected = array() !== array_diff( (array) $user->roles, self::manageable_roles() );
		}
		self::$memo[ $user_id ] = $protected;
		return $protected;
	}

	public static function prime( array $user_ids ): void {
		$todo = array();
		foreach ( $user_ids as $user_id ) {
			$user_id = (int) $user_id;
			if ( $user_id > 0 && ! isset( self::$memo[ $user_id ] ) ) {
				$todo[] = $user_id;
			}
		}
		foreach ( array_chunk( array_values( array_unique( $todo ) ), 500 ) as $chunk ) {
			cache_users( $chunk );
		}
	}

	public static function manageable_roles(): array {
		$roles = array( 'subscriber' );
		foreach ( array( 'customer', 'rooster_learner', 'rooster_org_staff' ) as $role ) {
			if ( wp_roles()->is_role( $role ) ) {
				$roles[] = $role;
			}
		}
		foreach ( (array) \RoosterLMS\Core\Settings::get( 'manageable_roles_extra' ) as $role ) {
			$role = (string) $role;
			if ( '' !== $role && ! in_array( $role, $roles, true ) && wp_roles()->is_role( $role ) && ! self::role_is_site_level( $role ) ) {
				$roles[] = $role;
			}
		}
		$filtered = apply_filters( 'rooster_lms_manageable_roles', $roles );
		return is_array( $filtered ) ? array_values( array_map( 'strval', $filtered ) ) : $roles;
	}

	public static function role_is_site_level( string $role ): bool {
		$object = get_role( $role );
		if ( null === $object ) {
			return false;
		}
		foreach ( array_merge( self::SITE_CAPS, array( 'edit_posts' ) ) as $cap ) {
			if ( $object->has_cap( $cap ) ) {
				return true;
			}
		}
		return false;
	}

	public static function assert_manageable( int $target_user_id, Actor $actor ): void {
		if ( $actor->is_trusted() || $actor->user_id === $target_user_id ) {
			return;
		}
		if ( self::is_protected( $target_user_id ) && ! $actor->is_site_admin() ) {
			DomainError::raise( ErrorCode::PROTECTED_ACCOUNT );
		}
	}

	public static function forget(): void {
		self::$memo = array();
	}
}
