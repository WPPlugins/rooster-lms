<?php

namespace RoosterLMS\Orgs\Builder;

use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\OrgStatus;

defined( 'ABSPATH' ) || exit;

final class Access {

	public const OK = '';

	public const NOT_LOGGED_IN = 'not_logged_in';

	public const FORBIDDEN = 'forbidden';

	public const NOT_FOUND = 'not_found';

	public static function check( int $org_id, int $user_id ): string {
		if ( $user_id <= 0 ) {
			return self::NOT_LOGGED_IN;
		}
		$scope = OrgScope::for_user( $user_id );
		$org   = $org_id > 0 ? Services::org_repo()->get( $org_id ) : null;
		if ( null === $org ) {
			return $scope->is_site_wide() ? self::NOT_FOUND : self::FORBIDDEN;
		}
		if ( OrgStatus::PENDING === $org->status ) {
			return $scope->is_site_wide() || self::pending_builder( $org, $user_id ) ? self::OK : self::FORBIDDEN;
		}
		if ( ! $org->is_active() ) {
			return self::FORBIDDEN;
		}
		if ( ! user_can( $user_id, 'rooster_lms_view_org_reports', $org->id ) ) {
			return self::FORBIDDEN;
		}
		return $scope->can_manage( $org->id ) || array() !== ( $scope->unit_scope( $org->id, OrgScope::MANAGE_MASK ) ?? array( 0 ) )
			? self::OK
			: self::FORBIDDEN;
	}

	public static function pending_builder( Org $org, int $user_id ): bool {
		if ( OrgStatus::PENDING !== $org->status || $user_id <= 0 ) {
			return false;
		}
		$applicant = apply_filters( 'rooster_lms_org_applicant', 0, $org );
		if ( is_numeric( $applicant ) && (int) $applicant === $user_id ) {
			return true;
		}
		return OrgScope::pending_manager( $org->id, $user_id );
	}
}
