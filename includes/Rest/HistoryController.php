<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class HistoryController extends Controller {

	public const ROUTES = array(
		'/orgs/(?P<org>\d+)/members/(?P<user>\d+)/history' => array( 'GET' ),
		'/me/history'                                      => array( 'GET' ),
	);

	public function register_routes(): void {
		$this->route(
			'/orgs/(?P<org>\d+)/members/(?P<user>\d+)/history',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'member' ),
					'permission_callback' => array( $this, 'can_read_member' ),
					'args'                => array(
						'org'  => Args::id( __( 'Organisation ID.', 'rooster-lms' ) ),
						'user' => Args::id( __( 'User ID of the learner.', 'rooster-lms' ) ),
						'lang' => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/me/history',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'mine' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array( 'lang' => Args::lang() ),
				),
			)
		);
	}

	public function can_read_member( \WP_REST_Request $request ) {
		$org     = self::int( $request, 'org' );
		$allowed = $this->can( 'rooster_lms_manage_org', $org );
		if ( true !== $allowed ) {
			$allowed = $this->can( 'rooster_lms_view_org_reports', $org );
		}
		if ( true !== $allowed ) {
			return $allowed;
		}
		return null !== self::membership( $org, self::int( $request, 'user' ) ) ? true : Errors::not_found();
	}

	public function member( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$org    = self::int( $request, 'org' );
				$user   = self::int( $request, 'user' );
				$viewer = OrgScope::for_user( self::user() );
				$scope  = $viewer->unit_scope( $org, OrgScope::REPORT_MASK );
				$member = self::membership( $org, $user );
				if ( null !== $scope && null !== $member && $member['current'] && $member['location_id'] > 0 && $viewer->can_view_unit_reports( $org, $member['location_id'] ) ) {
					$scope = null;
				}
				if ( null !== $scope && null !== $member && $member['current'] && $viewer->multi_unit( $org ) ) {
					foreach ( Services::placement_repo()->units_of( $org, $user ) as $unit ) {
						if ( $viewer->can_view_unit_reports( $org, $unit ) ) {
							$scope = null;
							break;
						}
					}
				}
				$rows = Services::offering_repo()->history( $user, $org, $scope );
				if ( null !== $scope && array() === $rows ) {
					return Errors::not_found();
				}
				return self::no_store( self::shape( $user, $rows, $lang ) );
			}
		);
	}

	public function mine( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ): \WP_REST_Response {
				$user = self::user();
				return self::no_store( self::shape( $user, Services::offering_repo()->history( $user ), $lang ) );
			}
		);
	}

	private static function shape( int $user_id, array $rows, string $lang ): array {
		$by_org = array();
		foreach ( $rows as $i => $row ) {
			$by_org[ $row['offering']->org_id ][ $i ] = $row['offering'];
		}
		$offerings = array();
		foreach ( $by_org as $org_id => $list ) {
			$shapes = OfferingsController::present_many( array_values( $list ), CohortsController::zone( (int) $org_id ), $lang, false );
			foreach ( array_keys( $list ) as $n => $i ) {
				$offerings[ $i ] = $shapes[ $n ];
			}
		}
		$items = array();
		foreach ( $rows as $i => $row ) {
			$e       = $row['enrolment'];
			$items[] = array(
				'offering'  => $offerings[ $i ],
				'enrolment' => array(
					'id'        => $e->id,
					'cycle'     => $e->cycle,
					'status'    => $e->is_active() ? 'active' : 'withdrawn',
					'joined_at' => $e->joined_at,
					'left_at'   => $e->left_at,
				),
				'progress'  => array(
					'status'       => $row['progress']['status']->slug(),
					'percent'      => (int) $row['progress']['percent'],
					'completed_at' => $row['progress']['completed_at'],
				),
			);
		}
		return array(
			'user_id' => $user_id,
			'items'   => $items,
		);
	}

	private static function membership( int $org_id, int $user_id ): ?array {
		if ( $org_id <= 0 || $user_id <= 0 ) {
			return null;
		}
		$row = Db::row( 'SELECT location_id, left_at FROM %i WHERE org_id = %d AND user_id = %d', Db::table( 'org_members' ), $org_id, $user_id );
		return null === $row ? null : array(
			'location_id' => (int) ( $row['location_id'] ?? 0 ),
			'current'     => null === $row['left_at'],
		);
	}
}
