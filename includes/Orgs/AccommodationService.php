<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class AccommodationService {

	public const NONE = 100;

	public function factors(): array {
		$default = array( 0, 100, 125, 150, 200, 300 );
		$filtered = apply_filters( 'rooster_lms_time_factors', $default );
		$out      = array();
		foreach ( is_array( $filtered ) ? $filtered : $default as $factor ) {
			if ( ! is_numeric( $factor ) ) {
				continue;
			}
			$factor = (int) $factor;
			if ( ( 0 === $factor || ( $factor >= 100 && $factor <= 1000 ) ) && ! in_array( $factor, $out, true ) ) {
				$out[] = $factor;
			}
		}
		if ( ! in_array( self::NONE, $out, true ) ) {
			$out[] = self::NONE;
		}
		sort( $out );
		return $out;
	}

	public function set( int $user_id, int $factor, int $org_id, Actor $actor ): bool {
		if ( ! in_array( $factor, $this->factors(), true ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'factor' ) );
		}
		if ( $user_id <= 0 || null === Users::get( $user_id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		self::authorize( $user_id, $org_id, $actor );
		$changed = (bool) Transaction::run(
			static function () use ( $user_id, $factor, $org_id, $actor ): bool {
			Services::people()->lock( $user_id );
				if ( $org_id > 0 ) {
					$unit = Db::value( 'SELECT COALESCE(location_id, 0) FROM %i WHERE org_id = %d AND user_id = %d AND left_at IS NULL LOCK IN SHARE MODE', Db::table( 'org_members' ), $org_id, $user_id );
					if ( null === $unit ) {
						DomainError::raise( ErrorCode::NOT_A_MEMBER );
					}
					if ( ! $actor->is_site_admin() && ! $actor->is_trusted() && $actor->user_id > 0 && OrgScope::for_user( $actor->user_id )->multi_org( $org_id )
						&& (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE user_id = %d AND left_at IS NULL LOCK IN SHARE MODE', Db::table( 'org_members' ), $user_id ) > 1 ) {
						DomainError::raise( ErrorCode::FORBIDDEN, array( 'reason' => 'shared_person' ) );
					}
					if ( ! $actor->is_site_admin() ) {
						Authorize::member_write( $actor, $org_id, (int) $unit );
						if ( ! $actor->is_trusted() && $actor->user_id > 0 ) {
							$scope = OrgScope::for_user( $actor->user_id );
							if ( ! $scope->can_manage( $org_id ) && $scope->multi_unit( $org_id ) ) {
								Services::placement_repo()->forget( $user_id );
								foreach ( Services::placement_repo()->rows_of_locked( $org_id, $user_id ) as $extra ) {
									Authorize::member_write( $actor, $org_id, $extra->unit_id );
								}
							}
						}
					}
				}
				$old = (int) Db::value( 'SELECT time_factor FROM %i WHERE user_id = %d FOR UPDATE', Db::table( 'people' ), $user_id );
				if ( $old === $factor ) {
					return false;
				}
				Db::query( 'UPDATE %i SET time_factor = %d, updated_at = %s WHERE user_id = %d', Db::table( 'people' ), $factor, Transaction::now(), $user_id );
				( new EventWriter() )->record( new Event( Verb::ACCOMMODATION_CHANGED, $actor, $user_id, 0, 0, $org_id, 0, (float) $factor ) );
				return true;
			}
		);
		if ( $changed ) {
			Services::policy_resolver()->forget();
		}
		return $changed;
	}

	public static function shared_person_message(): string {
		return __( 'Set by a site administrator; ask one to change it.', 'rooster-lms' );
	}

	public function get_many( array $user_ids ): array {
		$ids = CourseRepository::ids( $user_ids );
		if ( array() === $ids ) {
			return array();
		}
		$out = array_fill_keys( $ids, self::NONE );
		foreach ( Db::rows( 'SELECT user_id, time_factor FROM %i WHERE user_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') /* outside-tx */', array_merge( array( Db::table( 'people' ) ), $ids ) ) as $row ) {
			$out[ (int) $row['user_id'] ] = (int) $row['time_factor'];
		}
		return $out;
	}

	private static function authorize( int $user_id, int $org_id, Actor $actor ): void {
		if ( $actor->is_trusted() || $actor->is_site_admin() ) {
			return;
		}
		if ( $actor->is_learner() || $actor->user_id <= 0 || $org_id <= 0 || $actor->user_id === $user_id || ! Users::can( $actor->user_id, 'rooster_lms_manage_org_members', $org_id ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		ProtectedAccounts::assert_manageable( $user_id, $actor );
	}
}
