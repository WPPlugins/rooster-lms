<?php

namespace RoosterLMS\Elementor;

use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class Options {

	public static function apparent_roots(): array {
		$out = array( '' => __( 'The site\'s apparent root', 'rooster-lms' ) );
		if ( ! OrgScope::for_user( get_current_user_id() )->is_site_wide() ) {
			return $out;
		}
		return $out + \RoosterLMS\Orgs\ApparentRoot::choices( Switcher::current() );
	}

	public static function orgs(): ?array {
		$out = array( '0' => __( 'The viewer\'s own', 'rooster-lms' ) );
		if ( ! OrgScope::for_user( get_current_user_id() )->is_site_wide() ) {
			return $out;
		}
		$names = Services::org_repo()->names_page( 0, ControlMap::MAX_ORGS + 1, Switcher::current() );
		if ( count( $names ) > ControlMap::MAX_ORGS ) {
			return null;
		}
		foreach ( $names as $id => $name ) {
			$out[ (string) $id ] = $name;
		}
		return $out;
	}
}
