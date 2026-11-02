<?php

namespace RoosterLMS\Persons;

use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\ManagerTitles;

defined( 'ABSPATH' ) || exit;

final class ManagerTitle {

	public static function of_unit( int $unit_id, string $lang = '' ): string {
		return ManagerTitles::for_unit( $unit_id, $lang )['singular'];
	}

	public static function of_org( int $org_id, string $lang = '' ): string {
		$org = $org_id > 0 ? Services::org_repo()->get( $org_id ) : null;
		return null === $org ? self::neutral( $lang ) : ManagerTitles::for_org( $org, $lang )['singular'];
	}

	public static function neutral( string $lang = '' ): string {
		return ManagerTitles::neutral( $lang )['singular'];
	}
}
