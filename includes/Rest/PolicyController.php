<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Assessment\PolicyLevel;
use RoosterLMS\Assessment\PolicyValues;
use RoosterLMS\Assessment\QuizService;
use RoosterLMS\Assessment\ReleaseService;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class PolicyController extends Controller {

	public const PAGE = 50;

	public function register_routes(): void {
		$scope = array(
			'id'     => Args::id( __( 'Canonical curriculum item ID of the quiz placement.', 'rooster-lms' ) ),
			'org'    => Args::integer( __( 'Organisation (0 = the site).', 'rooster-lms' ), 0, null, 0 ),
			'cohort' => Args::integer( __( 'Cohort of the organisation (0 = none).', 'rooster-lms' ), 0, null, 0 ),
			'lang'   => Args::lang(),
		);
		$this->route(
			'/items/(?P<id>\d+)/policy',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can_read' ),
					'args'                => $scope,
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'save' ),
					'permission_callback' => array( $this, 'can_write' ),
					'args'                => array_merge(
						$scope,
						array(
							'policy' => self::policy_arg(),
							'locks'  => self::locks_arg(),
						)
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'clear' ),
					'permission_callback' => array( $this, 'can_write' ),
					'args'                => $scope,
				),
			)
		);
		$this->route(
			'/orgs/(?P<org>\d+)/assessment-policy',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'org_show' ),
					'permission_callback' => array( $this, 'can_manage_org' ),
					'args'                => array(
						'org'    => Args::id( __( 'Organisation ID.', 'rooster-lms' ) ),
						'cohort' => Args::integer( __( 'Cohort of the organisation (0 = the organisation).', 'rooster-lms' ), 0, null, 0 ),
						'lang'   => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'org_save' ),
					'permission_callback' => array( $this, 'can_manage_org' ),
					'args'                => array(
						'org'    => Args::id( __( 'Organisation ID.', 'rooster-lms' ) ),
						'cohort' => Args::integer( __( 'Cohort of the organisation (0 = the organisation).', 'rooster-lms' ), 0, null, 0 ),
						'policy' => self::policy_arg(),
						'lang'   => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/orgs/(?P<org>\d+)/assessments',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'org_assessments' ),
					'permission_callback' => array( $this, 'can_view_org' ),
					'args'                => array(
						'org'   => Args::id( __( 'Organisation ID.', 'rooster-lms' ) ),
						'after' => Args::integer( __( 'Keyset cursor: the last item ID of the previous page.', 'rooster-lms' ), 0, null, 0 ),
						'lang'  => Args::lang(),
					),
				),
			)
		);
	}

	public function can_read( \WP_REST_Request $request ) {
		return $this->scope_permission( $request );
	}

	public function can_write( \WP_REST_Request $request ) {
		return $this->scope_permission( $request );
	}

	public function can_manage_org( \WP_REST_Request $request ) {
		return $this->can( 'rooster_lms_manage_org', self::int( $request, 'org' ) );
	}

	public function can_view_org( \WP_REST_Request $request ) {
		$org = self::int( $request, 'org' );
		if ( self::user() > 0 && current_user_can( 'rooster_lms_manage_org', $org ) ) {
			return true;
		}
		return $this->can( 'rooster_lms_view_org_reports', $org );
	}

	public function show( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			fn(): \WP_REST_Response => self::no_store( $this->scope_data( self::int( $request, 'id' ), self::int( $request, 'org' ), self::int( $request, 'cohort' ) ) )
		);
	}

	public function save( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function () use ( $request ): \WP_REST_Response {
				$item   = self::int( $request, 'id' );
				$org    = self::int( $request, 'org' );
				$cohort = self::int( $request, 'cohort' );
				$raw    = $request->get_param( 'policy' );
				$locks  = array_map( 'strval', (array) $request->get_param( 'locks' ) );
				$values = self::merged( is_array( $raw ) ? $raw : array(), $locks, $item, $org, $cohort );
				$change = Services::policies()->set( $item, $org, $cohort, $values, PolicyValues::lock_mask( $locks ), self::actor_for( $org ) );
				return self::no_store( array_merge( $this->scope_data( $item, $org, $cohort ), $change->to_array() ) );
			}
		);
	}

	public function clear( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function () use ( $request ): \WP_REST_Response {
				$item   = self::int( $request, 'id' );
				$org    = self::int( $request, 'org' );
				$cohort = self::int( $request, 'cohort' );
				$change = Services::policies()->clear( $item, $org, $cohort, self::actor_for( $org ) );
				return self::no_store( array_merge( $this->scope_data( $item, $org, $cohort ), $change->to_array() ) );
			}
		);
	}

	public function org_show( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			fn(): \WP_REST_Response => self::no_store( $this->org_row( self::int( $request, 'org' ), self::int( $request, 'cohort' ) ) )
		);
	}

	public function org_save( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function () use ( $request ): \WP_REST_Response {
				$org    = self::int( $request, 'org' );
				$cohort = self::int( $request, 'cohort' );
				$raw    = $request->get_param( 'policy' );
				$values = self::merged( is_array( $raw ) ? $raw : array(), array(), 0, $org, $cohort );
				$change = Services::policies()->set( 0, $org, $cohort, $values, 0, self::org_actor() );
				return self::no_store( array_merge( $this->org_row( $org, $cohort ), $change->to_array() ) );
			}
		);
	}

	public function org_assessments( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				global $wpdb;
				$org    = self::int( $request, 'org' );
				$after  = self::int( $request, 'after' );
				$viewer = OrgScope::for_user( self::user() );
				$units  = $viewer->unit_scope( $org, OrgScope::REPORT_MASK );
				$members = null === $units ? SqlPart::of( '' ) : SqlPart::of( ' AND user_id IN (SELECT rlm.user_id FROM %i rlm WHERE rlm.org_id = %d AND rlm.left_at IS NULL', Db::table( 'org_members' ), $org )->add( \RoosterLMS\Orgs\Branch::where( $viewer, $org, 'rlm', OrgScope::REPORT_MASK ) )->add( ')' );
				$rows = Db::rows( 'SELECT i.id AS item_id, i.course_id, i.unit_id, u.pass_percent, u.max_attempts, u.time_limit_sec, u.settings, u.quiz_mode FROM %i oc JOIN %i i ON i.course_id = oc.course_id AND i.state = 1 JOIN %i u ON u.id = i.unit_id AND u.unit_type = %d WHERE oc.org_id = %d AND i.id > %d ORDER BY i.id LIMIT %d', Db::table( 'org_catalogue' ), Db::table( 'items' ), Db::table( 'units' ), UnitType::QUIZ->value, $org, $after, self::PAGE + 1 );
				$more = count( $rows ) > self::PAGE;
				$rows = array_slice( $rows, 0, self::PAGE );
				$ids  = array_map( static fn( array $r ): int => (int) $r['item_id'], $rows );
				foreach ( $rows as $row ) {
					Services::quizzes()->prime( (int) $row['unit_id'], QuizService::from_row( $row ) );
				}
				Services::curriculum_repo()->items( $ids );
				Services::policy_repo()->prime_org( $ids, $org );
				$sealed = array() === $ids ? array() : ReleaseService::sealed_by_items( $org, array_map( static fn( array $r ): int => (int) $r['unit_id'], $rows ), $members );
				$titles = array() === $rows ? array() : Services::posts()->titles( ObjectType::UNIT, array_map( static fn( array $r ): int => (int) $r['unit_id'], $rows ), $lang );
				$items  = array();
				foreach ( $rows as $row ) {
					$item_id   = (int) $row['item_id'];
					$effective = Services::policy_resolver()->for_scope( $item_id, $org, 0 )->to_array();
					$items[]   = array(
						'item_id'         => $item_id,
						'course_id'       => (int) $row['course_id'],
						'quiz_title'      => (string) ( $titles[ (int) $row['unit_id'] ]['title'] ?? '' ),
						'effective'       => $effective,
						'sources'         => $effective['sources'],
						'sealed'          => (int) ( $sealed[ $item_id ]['count'] ?? 0 ),
						'next_release_at' => $sealed[ $item_id ]['next'] ?? null,
					);
				}
				return self::no_store(
					array(
						'items' => $items,
						'next'  => $more && array() !== $ids ? (int) end( $ids ) : null,
					)
				);
			}
		);
	}

	private function scope_data( int $item_id, int $org_id, int $cohort_id ): array {
		$item = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		if ( null === $item ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$actor     = self::actor_for( $org_id );
		$rows      = Services::policy_repo()->rows( $item_id, $org_id, $cohort_id );
		$effective = Services::policy_resolver()->for_scope( $item_id, $org_id, $cohort_id );
		$layers    = array(
			array(
				'level'    => PolicyLevel::QUIZ->slug(),
				'values'   => self::shown( Services::quizzes()->settings( $item->unit_id )->quiz_level() ),
				'locks'    => array(),
				'editable' => false,
			),
		);
		$levels    = array();
		if ( $org_id > 0 ) {
			$levels[ PolicyLevel::ORG_ALL->value ] = array( 0, $org_id, 0 );
			$levels[ PolicyLevel::ORG->value ]     = array( $item_id, $org_id, 0 );
			if ( $cohort_id > 0 ) {
				$levels[ PolicyLevel::COHORT_ALL->value ] = array( 0, $org_id, $cohort_id );
				$levels[ PolicyLevel::COHORT->value ]     = array( $item_id, $org_id, $cohort_id );
			}
		}
		foreach ( array( PolicyLevel::PLACEMENT, PolicyLevel::ORG_ALL, PolicyLevel::ORG, PolicyLevel::COHORT_ALL, PolicyLevel::COHORT ) as $level ) {
			$key = PolicyLevel::PLACEMENT === $level ? null : $level->value;
			$at  = null === $key ? array( $item_id, 0, 0 ) : ( $levels[ $key ] ?? null );
			if ( null === $at ) {
				continue;
			}
			$row      = $rows[ $level->value ] ?? null;
			$layers[] = array(
				'level'    => $level->slug(),
				'values'   => self::shown( null === $row ? new PolicyValues() : $row['values'] ),
				'locks'    => null === $row ? array() : self::locks_of( $row['values'], (int) $row['locks'] ),
				'editable' => Services::policies()->can_edit( $at[0], $at[1], $at[2], $actor ),
			);
		}
		$data = $effective->to_array();
		return array(
			'item_id'   => $item_id,
			'org_id'    => $org_id,
			'cohort_id' => $cohort_id,
			'effective' => $data,
			'layers'    => $layers,
			'sources'   => $data['sources'],
			'warnings'  => Services::policies()->warnings( $item_id, $org_id, $cohort_id ),
			'sealed'    => Services::policies()->last_sealed( $item_id, $org_id, $cohort_id ) ?? Services::releases()->sealed( $item_id, $org_id, $cohort_id ),
			'adaptive'  => array() !== Services::banks()->adaptive( $item->unit_id ),
		);
	}

	private static function shown( PolicyValues $values ): array {
		return array_intersect_key( $values->to_array(), array_flip( array_merge( PolicyValues::FIELDS, array_keys( PolicyValues::extra_fields() ) ) ) );
	}

	private static function locks_of( PolicyValues $values, int $mask ): array {
		return array_values( array_merge( PolicyValues::locked_fields( $mask ), array_intersect( $values->extra_locks, array_keys( PolicyValues::extra_fields() ) ) ) );
	}

	private static function merged( array $raw, array $locks, int $item_id, int $org_id, int $cohort_id ): PolicyValues {
		$level  = PolicyLevel::of_row( $item_id, $org_id, $cohort_id );
		$rows   = null === $level ? array() : Services::policy_repo()->rows( $item_id, $org_id, $cohort_id );
		$stored = null === $level ? null : ( $rows[ $level->value ]['values'] ?? null );
		$named  = array_merge( array_keys( $raw ), $locks );
		$a      = $raw;
		$extra  = array_keys( PolicyValues::extra_fields() );
		if ( null !== $stored && null !== $level ) {
			$allowed = PolicyValues::extras_at( $level );
			$locked  = $org_id > 0 && $item_id > 0 && isset( $rows[ PolicyLevel::PLACEMENT->value ] ) ? $rows[ PolicyLevel::PLACEMENT->value ]['values']->extra_locks : array();
			foreach ( $stored->extra as $key => $value ) {
				if ( ! array_key_exists( $key, $raw ) && in_array( $key, $allowed, true ) && ! in_array( $key, $locked, true ) ) {
					$a[ $key ] = $value;
				}
			}
			foreach ( $stored->kept as $key => $value ) {
				$a[ $key ] = $a[ $key ] ?? $value;
			}
		}
		$extra_locks = array_values( array_intersect( $locks, $extra ) );
		foreach ( null === $stored ? array() : $stored->extra_locks as $key ) {
			if ( ! in_array( $key, $named, true ) ) {
				$extra_locks[] = $key;
			}
		}
		if ( array() !== $extra_locks ) {
			$a[ PolicyValues::EXTRA_LOCKS_KEY ] = array_values( array_unique( $extra_locks ) );
		}
		return PolicyValues::from_array( $a, true );
	}

	private function org_row( int $org_id, int $cohort_id ): array {
		if ( $cohort_id > 0 ) {
			$cohort = Services::cohort_repo()->get( $cohort_id );
			if ( null === $cohort || $cohort->org_id !== $org_id ) {
				DomainError::raise( ErrorCode::NOT_FOUND );
			}
		}
		$level = $cohort_id > 0 ? PolicyLevel::COHORT_ALL : PolicyLevel::ORG_ALL;
		$row   = Services::policy_repo()->rows( 0, $org_id, $cohort_id )[ $level->value ] ?? null;
		return array(
			'org_id'    => $org_id,
			'cohort_id' => $cohort_id,
			'level'     => $level->slug(),
			'values'    => self::shown( null === $row ? new PolicyValues() : $row['values'] ),
			'sealed'    => Services::releases()->sealed( 0, $org_id, $cohort_id ),
		);
	}

	private function scope_permission( \WP_REST_Request $request ) {
		$user = self::user();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		$item_id = self::int( $request, 'id' );
		$item    = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		$unit    = null === $item ? null : ( Services::unit_repo()->get_many( array( $item->unit_id ) )[ $item->unit_id ] ?? null );
		if ( null === $item || null === $unit || UnitType::QUIZ !== $unit->type ) {
			return Errors::not_found();
		}
		$org = self::int( $request, 'org' );
		if ( $org > 0 && current_user_can( 'rooster_lms_manage_org', $org ) ) {
			return true;
		}
		$course = Services::course_repo()->get( $item->course_id );
		if ( null !== $course && Users::can( $user, 'edit_post', $course->home_post_id ) ) {
			return true;
		}
		return Errors::forbidden();
	}

	private static function actor_for( int $org_id ): Actor {
		$user = self::user();
		if ( $org_id > 0 ) {
			return OrgScope::for_user( $user )->is_site_wide() ? Actor::admin( $user ) : Actor::manager( $user );
		}
		return Actor::admin( $user );
	}

	private static function policy_arg(): array {
		return array(
			'description'       => __( 'Policy fields (the plugin\'s and those add-ons declare); null = inherit.', 'rooster-lms' ),
			'type'              => 'object',
			'default'           => array(),
			'validate_callback' => static function ( $value, $request, $param ) {
				unset( $request );
				if ( ! is_array( $value ) ) {
					return new \WP_Error( 'rest_invalid_param', __( 'The request is not valid.', 'rooster-lms' ), array( 'status' => 400, 'params' => array( (string) $param => 'shape' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- a compact error.
				}
				foreach ( array_keys( $value ) as $field ) {
					if ( ! PolicyValues::is_field( (string) $field ) ) {
						return new \WP_Error( 'rest_invalid_param', __( 'The request is not valid.', 'rooster-lms' ), array( 'status' => 400, 'params' => array( (string) $param => 'field' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- a compact error.
					}
				}
				return true;
			},
			'sanitize_callback' => static fn( $value ) => is_array( $value ) ? $value : array(),
		);
	}

	private static function locks_arg(): array {
		return array(
			'description'       => __( 'Fields locked for organisations (site rows only).', 'rooster-lms' ),
			'type'              => 'array',
			'items'             => array( 'type' => 'string' ),
			'default'           => array(),
			'validate_callback' => static function ( $value, $request, $param ) {
				$valid = rest_validate_request_arg( $value, $request, $param );
				if ( true !== $valid ) {
					return $valid;
				}
				foreach ( (array) $value as $field ) {
					if ( ! is_string( $field ) || ! PolicyValues::is_field( $field ) ) {
						return new \WP_Error( 'rest_invalid_param', __( 'The request is not valid.', 'rooster-lms' ), array( 'status' => 400, 'params' => array( (string) $param => 'field' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- a compact error.
					}
				}
				return true;
			},
			'sanitize_callback' => 'rest_sanitize_request_arg',
		);
	}
}
