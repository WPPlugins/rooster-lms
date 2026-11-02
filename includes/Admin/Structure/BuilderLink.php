<?php

namespace RoosterLMS\Admin\Structure;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\CategoryTreePage;
use RoosterLMS\Orgs\Builder\Access;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class BuilderLink {

	public static function url( int $org_id, int $unit_id = 0 ): string {
		return AdminModule::page_url(
			AdminModule::ORGS_SLUG,
			array(
				'action' => 'edit',
				'org'    => $org_id,
				'tab'    => 'structure',
			) + ( $unit_id > 0 ? array( 'unit' => $unit_id ) : array() )
		);
	}

	public static function available( int $org_id ): bool {
		if ( $org_id <= 0 || ! is_readable( CategoryTreePage::build_dir() . '/org-builder.js' ) ) {
			return false;
		}
		$user = get_current_user_id();
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
		if ( $user > 0 && current_user_can( AdminModule::ORGS_CAP ) ) {
			return true;
		}
		$scope = OrgScope::for_user( $user );
		if ( $user > 0 && ( $scope->is_site_wide() || ( $scope->can_view_reports( $org_id ) && ( $scope->can_manage( $org_id ) || array() !== ( $scope->unit_scope( $org_id, OrgScope::MANAGE_MASK ) ?? array( 0 ) ) ) ) ) ) {
			return true;
		}
		return Access::OK === Access::check( $org_id, $user );
	}

	public static function title_action( int $org_id, int $unit_id = 0 ): string {
		if ( ! self::available( $org_id ) ) {
			return '';
		}
		return ' <a href="' . esc_url( self::url( $org_id, $unit_id ) ) . '" class="page-title-action rooster-lms-open-builder">' . esc_html__( 'Open in the builder', 'rooster-lms' ) . '</a>';
	}
}
