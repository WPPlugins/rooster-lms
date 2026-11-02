<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Data\Db;

defined( 'ABSPATH' ) || exit;

final class OrgSizes {

	public const TRANSIENT = 'rooster_lms_largest_org_learners';

	public const TTL = DAY_IN_SECONDS;

	public static function largest_learner_count(): int {
		$cached = get_transient( self::TRANSIENT );
		if ( false !== $cached && is_numeric( $cached ) ) {
			return max( 0, (int) $cached );
		}
		$n = (int) Db::value( 'SELECT /* outside-tx */ COALESCE( MAX( t.n ), 0 ) FROM ( SELECT m.org_id, COUNT(*) AS n FROM %i m JOIN %i o ON o.id = m.org_id WHERE m.left_at IS NULL AND ( m.roles & %d ) <> 0 AND o.status NOT IN (%d, %d) GROUP BY m.org_id ) t', Db::table( 'org_members' ), Db::table( 'orgs' ), MemberRole::LEARNER->value, OrgStatus::ARCHIVED->value, OrgStatus::DELETED->value );
		set_transient( self::TRANSIENT, $n, self::TTL );
		return $n;
	}

	public static function forget(): void {
		delete_transient( self::TRANSIENT );
	}
}
