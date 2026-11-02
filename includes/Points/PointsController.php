<?php

namespace RoosterLMS\Points;

use RoosterLMS\Core\Settings;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Rest\Args;
use RoosterLMS\Rest\Controller;

defined( 'ABSPATH' ) || exit;

final class PointsController extends Controller {

	public const ROUTES = array(
		'/me/points'          => array( 'GET' ),
		'/me/points/history'  => array( 'GET' ),
		'/points/leaderboard' => array( 'GET' ),
		'/points/rules'       => array( 'GET', 'PUT' ),
		'/points/adjustments' => array( 'POST' ),
	);

	public function register_routes(): void {
		$this->route(
			'/me/points',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'mine' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array( 'lang' => Args::lang() ),
				),
			)
		);
		$this->route(
			'/me/points/history',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'history' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'before'   => Args::optional_id( __( 'Rows older than this ledger ID (0 = from the newest).', 'rooster-lms' ) ),
						'per_page' => Args::per_page( 20 ),
						'lang'     => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/points/leaderboard',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'leaderboard' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'limit' => Args::integer( __( 'Number of learners.', 'rooster-lms' ), 1, 50, 10 ),
						'lang'  => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/points/rules',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'rules' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array( 'lang' => Args::lang() ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'save_rules' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'rules' => array(
							'description'       => __( 'The rules: [{event, points, state}] (state 1 on, 0 off).', 'rooster-lms' ),
							'type'              => 'array',
							'maxItems'          => 20,
							'required'          => true,
							'items'             => array(
								'type'       => 'object',
								'properties' => array(
									'event'  => array(
										'type' => 'string',
										'enum' => array_map( static fn( PointsEvent $e ): string => $e->slug(), PointsEvent::live() ),
									),
									'points' => array(
										'type'    => 'integer',
										'minimum' => -PointsService::MAX_POINTS,
										'maximum' => PointsService::MAX_POINTS,
									),
									'state'  => array(
										'type' => 'integer',
										'enum' => array( 0, 1 ),
									),
								),
							),
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'rest_sanitize_request_arg',
						),
						'lang'  => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/points/adjustments',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'adjust' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'user_id' => Args::id( __( 'The learner.', 'rooster-lms' ) ),
						'points'  => Args::integer( __( 'Points to add (negative: to take away; never 0).', 'rooster-lms' ), -PointsService::MAX_POINTS, PointsService::MAX_POINTS, null ),
						'lang'    => Args::lang(),
					),
				),
			)
		);
	}

	public function can_manage( \WP_REST_Request $request ) {
		unset( $request );
		return $this->can( PointsService::CAP );
	}

	public function mine( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function (): \WP_REST_Response {
				$user = self::user();
				$repo = Services::points_repo();
				return self::no_store(
					array(
						'enabled' => (bool) Settings::get( 'points_enabled' ),
						'label'   => self::label(),
						'total'   => $repo->total( $user ),
						'rank'    => $repo->rank( $user ),
						'count'   => $repo->history_count( $user ),
					)
				);
			}
		);
	}

	public function history( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$limit = max( 1, min( 100, self::int( $request, 'per_page' ) ) );
				$rows  = Services::points_repo()->history( self::user(), self::int( $request, 'before' ), $limit );
				$items = array();
				foreach ( $rows as $row ) {
					$event   = PointsEvent::tryFrom( $row['event'] );
					$object  = PointsObject::tryFrom( $row['object_type'] );
					$items[] = array(
						'id'          => $row['id'],
						'event'       => null === $event ? '' : $event->slug(),
						'event_label' => null === $event ? '' : $event->label(),
						'object_type' => null === $object ? '' : $object->slug(),
						'object_id'   => $row['object_id'],
						'points'      => $row['points'],
						'created_at'  => $row['created_at'],
					);
				}
				return self::no_store(
					array(
						'items'       => $items,
						'next_before' => count( $rows ) === $limit ? (int) end( $rows )['id'] : 0,
					)
				);
			}
		);
	}

	public function leaderboard( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$me    = self::user();
				$scope = \RoosterLMS\Orgs\OrgScope::for_user( $me );
				$all   = MemberRole::LEARNER->value | MemberRole::MANAGER->value | MemberRole::INSTRUCTOR->value | MemberRole::REPORTER->value;
				$top   = ! Settings::get( 'points_enabled' ) ? array() : Services::points_repo()->top( max( 1, min( 50, self::int( $request, 'limit' ) ) ), $scope->is_site_wide() ? null : $scope->org_ids( $all ) );
				$names = (bool) Settings::get( 'points_leaderboard_names' );
				cache_users( array_column( $top, 'user_id' ) );
				$items = array();
				$rank  = 0;
				$prev  = null;
				foreach ( $top as $i => $row ) {
					$rank    = $prev === $row['total'] ? $rank : $i + 1;
					$prev    = $row['total'];
					$user    = get_userdata( $row['user_id'] );
					$display = false === $user ? '' : (string) $user->display_name;
					$is_me   = $row['user_id'] === $me;
					$items[] = array(
						'rank'  => $rank,
						'name'  => $is_me || $names ? $display : self::initials( $display ),
						'total' => $row['total'],
						'is_me' => $is_me,
					);
				}
				return self::no_store(
					array(
						'label' => self::label(),
						'names' => $names ? 'names' : 'initials',
						'items' => $items,
					)
				);
			}
		);
	}

	public function rules( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static fn(): \WP_REST_Response => self::no_store( self::rules_shape( Services::points_repo()->rules() ) )
		);
	}

	public function save_rules( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$rules = $request->get_param( 'rules' );
				return self::no_store( self::rules_shape( Services::points()->set_rules( is_array( $rules ) ? $rules : array(), Actor::admin( self::user() ) ) ) );
			}
		);
	}

	public function adjust( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$user = self::int( $request, 'user_id' );
				$id   = Services::points()->adjust( $user, self::int( $request, 'points' ), Actor::admin( self::user() ) );
				return self::no_store(
					array(
						'id'    => $id,
						'total' => Services::points_repo()->total( $user ),
					),
					201
				);
			}
		);
	}

	private static function rules_shape( array $rules ): array {
		$out = array();
		foreach ( PointsEvent::live() as $event ) {
			$out[] = array(
				'event'   => $event->slug(),
				'label'   => $event->label(),
				'points'  => $rules[ $event->value ]['points'],
				'state'   => $rules[ $event->value ]['state'],
				'default' => $event->default_points(),
			);
		}
		return array(
			'enabled' => (bool) Settings::get( 'points_enabled' ),
			'rules'   => $out,
		);
	}

	public static function label(): string {
		$label = (string) Settings::get( 'points_label' );
		return '' !== $label ? $label : _x( 'points', 'gamification', 'rooster-lms' );
	}

	public static function initials( string $name ): string {
		$words = preg_split( '/\s+/u', trim( $name ), -1, PREG_SPLIT_NO_EMPTY );
		$words = is_array( $words ) ? array_slice( $words, 0, 2 ) : array();
		return implode( ' ', array_map( static fn( string $w ): string => mb_strtoupper( mb_substr( $w, 0, 1 ) ) . '.', $words ) );
	}
}
