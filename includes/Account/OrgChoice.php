<?php

namespace RoosterLMS\Account;

use RoosterLMS\Blocks\Request;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class OrgChoice {

	public const COOKIE = 'rooster_lms_org';

	public const ARG = 'rl_org';

	public static function requested(): int {
		$picked = Request::int( self::ARG );
		if ( $picked > 0 ) {
			return $picked;
		}
		return isset( $_COOKIE[ self::COOKIE ] ) && is_scalar( $_COOKIE[ self::COOKIE ] ) ? absint( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : 0;
	}

	public static function scope_orgs( OrgScope $scope ): array {
		return $scope->org_ids( MemberRole::mask( ...MemberRole::cases() ) );
	}

	public static function shows( AccountViewer $viewer ): bool {
		return count( self::scope_orgs( $viewer->scope ) ) >= 2;
	}

	public static function for_viewer( AccountViewer $viewer ): int {
		return self::for_scope( $viewer->id(), $viewer->scope );
	}

	public static function for_scope( int $user_id, OrgScope $scope ): int {
		if ( $user_id <= 0 ) {
			return 0;
		}
		$orgs = self::scope_orgs( $scope );
		if ( count( $orgs ) < 2 && self::requested() <= 0 ) {
			return $orgs[0] ?? 0;
		}
		return self::choose( $user_id );
	}

	public static function for_user( int $user_id ): int {
		return $user_id > 0 ? self::choose( $user_id ) : 0;
	}

	private static function choose( int $user_id ): int {
		$requested = self::requested();
		if ( $requested > 0 && null !== Services::member_repo()->membership_in( $requested, $user_id ) ) {
			return $requested;
		}
		return (int) ( Services::orgs()->home_membership( $user_id )->org_id ?? 0 );
	}

	public static function link_args( AccountViewer $viewer ): array {
		return self::scope_link_args( $viewer->id(), $viewer->scope );
	}

	public static function scope_link_args( int $user_id, OrgScope $scope ): array {
		if ( count( self::scope_orgs( $scope ) ) < 2 ) {
			return array();
		}
		$org = self::for_scope( $user_id, $scope );
		return $org > 0 ? array( self::ARG => $org ) : array();
	}

	public static function remember_request(): void {
		$picked  = Request::int( self::ARG );
		$user_id = get_current_user_id();
		if ( $picked <= 0 || $user_id <= 0 ) {
			return;
		}
		$orgs = self::scope_orgs( OrgScope::for_user( $user_id ) );
		if ( count( $orgs ) < 2 || ! in_array( $picked, $orgs, true ) ) {
			return;
		}
		$_COOKIE[ self::COOKIE ] = (string) $picked;
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			self::COOKIE,
			(string) $picked,
			array(
				'expires'  => time() + YEAR_IN_SECONDS,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => (string) COOKIE_DOMAIN,
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	public static function reset(): void {
	}
}
