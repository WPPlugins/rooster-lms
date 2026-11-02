<?php

namespace RoosterLMS\Domain;

use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class Authorize {

	public static function org_write( Actor $actor, int $org_id ): void {
		if ( $actor->is_trusted() ) {
			return;
		}
		if ( $actor->is_learner() || $actor->user_id <= 0 ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		OrgScope::for_user( $actor->user_id )->require_manage( $org_id );
	}

	public static function unit_write( Actor $actor, int $org_id, int $unit_id ): void {
		if ( $actor->is_trusted() ) {
			return;
		}
		if ( $actor->is_learner() || $actor->user_id <= 0 ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$scope = OrgScope::for_user( $actor->user_id );
		if ( $scope->is_site_wide() && $org_id > 0 ) {
			return;
		}
		$scope->require_manage_unit( $org_id, $unit_id );
	}

	public static function unit_delete( Actor $actor, int $org_id, int $parent_id ): void {
		if ( $actor->is_trusted() ) {
			return;
		}
		if ( $actor->is_learner() || $actor->user_id <= 0 || ! OrgScope::for_user( $actor->user_id )->can_delete_below( $org_id, $parent_id ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
	}

	public static function member_write( Actor $actor, int $org_id, int $unit_id ): void {
		if ( $actor->is_trusted() ) {
			return;
		}
		if ( $actor->is_learner() || $actor->user_id <= 0 ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$scope = OrgScope::for_user( $actor->user_id );
		if ( $scope->can_manage( $org_id ) ) {
			return;
		}
		if ( $unit_id <= 0 ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$scope->require_manage_unit( $org_id, $unit_id );
	}

	public static function placement_write( Actor $actor, int $org_id, int $user_id, int $unit_id, bool $adding ): void {
		if ( $actor->is_trusted() ) {
			return;
		}
		if ( $actor->is_learner() || $actor->user_id <= 0 || $actor->user_id === $user_id ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$scope = OrgScope::for_user( $actor->user_id );
		if ( ! $scope->is_site_wide() ) {
			$target = OrgScope::target( $org_id, $user_id );
			$roles  = $target['roles'];
			if ( ( $roles & \RoosterLMS\Orgs\MemberRole::MANAGER->value ) !== 0 ) {
				DomainError::raise( ErrorCode::FORBIDDEN );
			}
			if ( ! $scope->can_manage( $org_id ) ) {
				$scope->require_manage_unit( $org_id, $unit_id );
				$wide = \RoosterLMS\Orgs\MemberRole::MANAGER->value | \RoosterLMS\Orgs\MemberRole::INSTRUCTOR->value | \RoosterLMS\Orgs\MemberRole::REPORTER->value;
				if ( $adding ? ( $roles & $wide ) !== 0 : ! $scope->outranks( $org_id, $roles, $target['units'] ) ) {
					DomainError::raise( ErrorCode::FORBIDDEN );
				}
			}
		}
		\RoosterLMS\Orgs\ProtectedAccounts::assert_manageable( $user_id, $actor );
	}

	public static function members( Actor $actor, int $org_id ): void {
		if ( $actor->is_trusted() ) {
			return;
		}
		if ( $actor->is_learner() || $actor->user_id <= 0 ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		OrgScope::for_user( $actor->user_id )->require_members( $org_id );
	}

	public static function site_admin( Actor $actor ): void {
		if ( $actor->is_trusted() ) {
			return;
		}
		if ( $actor->is_learner() || ! $actor->is_site_admin() ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
	}

	public static function edit_post( Actor $actor, int $post_id ): void {
		if ( $actor->is_trusted() ) {
			return;
		}
		if ( $actor->is_learner() || $actor->user_id <= 0 || $post_id <= 0 || ! Users::can( $actor->user_id, 'edit_post', $post_id ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
	}

	public static function manage_categories( Actor $actor ): void {
		if ( $actor->is_trusted() ) {
			return;
		}
		if ( $actor->is_learner() || $actor->user_id <= 0 || ! Users::can( $actor->user_id, 'manage_rooster_lms_categories' ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
	}
}
