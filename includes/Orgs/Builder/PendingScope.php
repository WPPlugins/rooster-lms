<?php

namespace RoosterLMS\Orgs\Builder;

use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\OrgStatus;

defined( 'ABSPATH' ) || exit;

final class PendingScope {

	public static function applies( Org $org, int $user_id ): bool {
		return OrgStatus::PENDING === $org->status && $user_id > 0 && ! OrgScope::for_user( $user_id )->is_site_wide() && Access::pending_builder( $org, $user_id );
	}

	public static function with( Org $org, int $user_id, callable $work ): mixed {
		if ( OrgStatus::PENDING !== $org->status || ! self::applies( $org, $user_id ) ) {
			return $work();
		}
		return OrgScope::admit_pending( $user_id, $org->id, $work );
	}
}
