<?php

namespace RoosterLMS\Live\Calendar;

use RoosterLMS\Data\SqlPart;
use RoosterLMS\Events\EventRepository;
use RoosterLMS\Live\Lesson\RosterView;
use RoosterLMS\Live\Visibility;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Rest\Errors;

defined( 'ABSPATH' ) || exit;

final class CalendarScope {

	public const ADMIN = 'admin';

	public const MINE = 'mine';

	public const PUBLIC = 'public';

	public const ORG = 'org';

	public const ALL = array( self::ADMIN, self::MINE, self::PUBLIC, self::ORG );

	public function __construct(
		public readonly string $scope,
		public readonly int $user_id,
		public readonly int $org_id = 0
	) {}

	public static function permission( string $scope, int $user_id, int $org_id ): bool|\WP_Error {
		if ( self::PUBLIC === $scope ) {
			return true;
		}
		if ( $user_id <= 0 ) {
			return Errors::not_logged_in();
		}
		if ( self::MINE === $scope ) {
			return true;
		}
		if ( self::ADMIN === $scope ) {
			return user_can( $user_id, Visibility::SCREEN_CAP ) || user_can( $user_id, Visibility::STANDALONE_CAP ) ? true : Errors::forbidden(); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- the course post type's primitive (Core\Capabilities::POST_CAPABILITY_TYPES) and a Rooster site capability.
		}
		if ( self::ORG === $scope ) {
			if ( $org_id <= 0 ) {
				return new \WP_Error( 'rooster_lms_calendar_org', __( 'Scope org needs an organisation.', 'rooster-lms' ), array( 'status' => 400 ) );
			}
			return self::manages( $user_id, $org_id ) ? true : Errors::forbidden();
		}
		return Errors::forbidden();
	}

	public static function manages( int $user_id, int $org_id ): bool {
		if ( $user_id <= 0 || $org_id <= 0 ) {
			return false;
		}
		return Visibility::is_site_staff( $user_id ) || in_array( $org_id, OrgScope::for_user( $user_id )->org_ids( MemberRole::MANAGER->value ), true );
	}

	public function is_public_guest(): bool {
		return self::PUBLIC === $this->scope && $this->user_id <= 0;
	}

	public function allows_cancelled(): bool {
		return self::PUBLIC !== $this->scope;
	}

	public function where_sql(): ?SqlPart {
		switch ( $this->scope ) {
			case self::ADMIN:
				$sql = \RoosterLMS\Domain\Services::live_visibility()->sql_for_editor( $this->user_id, 's' );
				return '1=0' === $sql->text() ? null : $sql;
			case self::MINE:
				$sql = \RoosterLMS\Domain\Services::live_visibility()->sql_for_user( $this->user_id, 's' );
				return '1=0' === $sql->text() ? null : $sql;
			case self::PUBLIC:
				return EventRepository::showcase_sql( $this->user_id, $this->user_id > 0 ? EventRepository::VIEWER : EventRepository::GUEST );
			case self::ORG:
				return $this->org_id > 0 && self::manages( $this->user_id, $this->org_id ) ? RosterView::org_sessions_sql( $this->org_id ) : null;
		}
		return null;
	}
}
