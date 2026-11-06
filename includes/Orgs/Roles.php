<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Core\Capabilities;
use RoosterLMS\Core\Settings;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class Roles {

	public const LEARNER = 'rooster_learner';

	public const STAFF = 'rooster_org_staff';

	public const EDITOR = 'rooster_lms_editor';

	public const ORG_ADMINISTRATOR = 'rooster_org_administrator';

	public const CREATED = array( self::LEARNER, self::STAFF, self::EDITOR, \RoosterLMS\Attendance\DoorAccess::ROLE, self::ORG_ADMINISTRATOR );

	private const OURS = array( 'subscriber', self::LEARNER, self::STAFF );

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'rooster_lms_member_changed', array( $this, 'on_member_changed' ), 10, 2 );
		add_action( 'admin_init', array( self::class, 'ensure_editor' ), 1 );
		add_filter( 'gettext_with_context_default', array( self::class, 'translate_role' ), 10, 3 );
		add_filter( 'rooster_role_notes', array( self::class, 'role_notes' ) );
	}

	public static function role_notes( $notes ) {
		if ( ! is_array( $notes ) ) {
			return $notes;
		}
		$synced = true === Settings::get( 'learner_role' );
		foreach ( self::CREATED as $role ) {
			$notes[ $role ][] = $synced && in_array( $role, array( self::LEARNER, self::STAFF ), true )
				? __( 'Rooster LMS sets it from organisation memberships', 'rooster-lms' )
				: __( 'A role of Rooster LMS', 'rooster-lms' );
		}
		return $notes;
	}

	public static function translate_role( $translation, $text, $context ) {
		if ( 'User role' !== $context || ! is_string( $text ) ) {
			return $translation;
		}
		return self::role_label( $text ) ?? $translation;
	}

	public static function role_label( string $name ): ?string {
		return match ( $name ) {
			'Learner'                     => _x( 'Learner', 'User role', 'rooster-lms' ),
			'Organisation staff'          => _x( 'Organisation staff', 'User role', 'rooster-lms' ),
			'Rooster LMS editor'          => _x( 'Rooster LMS editor', 'User role', 'rooster-lms' ),
			'Door helper'                 => _x( 'Door helper', 'User role', 'rooster-lms' ),
			'Organisations administrator' => _x( 'Organisations administrator', 'User role', 'rooster-lms' ),
			default                       => null,
		};
	}

	public static function install(): void {
		if ( null === get_role( self::LEARNER ) ) {
			add_role( self::LEARNER, 'Learner', array( 'read' => true ) );
		}
		if ( null === get_role( self::STAFF ) ) {
			add_role( self::STAFF, 'Organisation staff', array( 'read' => true ) );
		}
		self::install_editor();
		self::install_org_administrator();
	}

	public static function editor_capabilities(): array {
		return array_values( array_merge( array( 'read', 'upload_files', 'view_admin_dashboard', 'manage_rooster_lms_categories', \RoosterLMS\Persons\PersonCaps::SITE_CAP ), Capabilities::post_type_capabilities() ) );
	}

	public static function install_editor(): void {
		$role = get_role( self::EDITOR );
		if ( null === $role ) {
			add_role( self::EDITOR, 'Rooster LMS editor', array_fill_keys( self::editor_capabilities(), true ) );
			return;
		}
		foreach ( self::editor_capabilities() as $cap ) {
			if ( ! $role->has_cap( $cap ) ) {
				$role->add_cap( $cap );
			}
		}
	}

	public static function org_administrator_capabilities(): array {
		return array( 'read', 'view_admin_dashboard', 'rooster_lms_manage_orgs', 'rooster_lms_manage_plans', 'rooster_lms_view_all_reports' );
	}

	public static function install_org_administrator(): void {
		$role = get_role( self::ORG_ADMINISTRATOR );
		if ( null === $role ) {
			add_role( self::ORG_ADMINISTRATOR, 'Organisations administrator', array_fill_keys( self::org_administrator_capabilities(), true ) );
			return;
		}
		foreach ( self::org_administrator_capabilities() as $cap ) {
			if ( ! $role->has_cap( $cap ) ) {
				$role->add_cap( $cap );
			}
		}
	}

	public static function ensure_editor(): void {
		$role = get_role( self::EDITOR );
		if ( null === $role || ! $role->has_cap( 'view_admin_dashboard' ) || ! $role->has_cap( \RoosterLMS\Persons\PersonCaps::SITE_CAP ) ) {
			self::install_editor();
		}
	}

	public function on_member_changed( $org_id, $user_id ): void {
		self::sync( (int) $user_id );
	}

	public static function sync( int $user_id ): void {
		if ( true !== Settings::get( 'learner_role' ) || $user_id <= 0 ) {
			return;
		}
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User ) {
			return;
		}
		$roles = (array) $user->roles;
		if ( array() !== array_diff( $roles, self::OURS ) ) {
			return;
		}
		Services::member_repo()->forget( $user_id );
		$memberships = Services::member_repo()->memberships_of( $user_id );
		$target      = 'subscriber';
		if ( array() !== $memberships ) {
			$staff   = MemberRole::MANAGER->value | MemberRole::INSTRUCTOR->value | MemberRole::REPORTER->value;
			$bits    = 0;
			$learner = false;
			foreach ( $memberships as $membership ) {
				$bits   |= $membership->roles;
				$learner = $learner || $membership->has( MemberRole::LEARNER );
			}
			$target = ( $bits & $staff ) !== 0 || self::assigned_any( $user_id, array_map( static fn( Membership $m ): int => $m->org_id, $memberships ) ) ? self::STAFF : ( $learner ? self::LEARNER : 'subscriber' );
		}
		if ( null === get_role( $target ) ) {
			return;
		}
		if ( array( $target ) !== array_values( $roles ) ) {
			$user->add_role( $target );
			foreach ( $roles as $role ) {
				if ( $role !== $target ) {
					$user->remove_role( $role );
				}
			}
			ProtectedAccounts::forget();
		}
	}

	private static function assigned_any( int $user_id, array $org_ids ): bool {
		Services::role_assignment_repo()->forget( $user_id );
		foreach ( Services::role_assignment_repo()->open_for_user( $user_id ) as $assignment ) {
			if ( in_array( $assignment->org_id, $org_ids, true ) ) {
				return true;
			}
		}
		return false;
	}
}
