<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\Cohort;
use RoosterLMS\Orgs\CohortKind;
use RoosterLMS\Orgs\CohortService;

defined( 'ABSPATH' ) || exit;

final class CohortsController extends Controller {

	public const LOCAL_FORMAT = 'Y-m-d\TH:i';

	public function register_routes(): void {
		$org = Args::id( __( 'Organisation ID.', 'rooster-lms' ) );
		$id  = Args::id( __( 'Cohort ID.', 'rooster-lms' ) );
		$this->route(
			'/orgs/(?P<org>\d+)/cohorts',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_read' ),
					'args'                => array(
						'org'       => $org,
						'course_id' => Args::optional_id( __( 'Only cohorts of this course.', 'rooster-lms' ) ),
						'archived'  => Args::boolean( __( 'Include archived cohorts (managers).', 'rooster-lms' ), false ),
						'kind'      => Args::choice( array( '', 'course_intake', 'programme' ), '', __( 'Only cohorts of this kind ("" = both).', 'rooster-lms' ) ),
						'unit_id'   => Args::optional_id( __( 'Only cohorts of this unit of the structure and below it.', 'rooster-lms' ) ),
						'lang'      => Args::lang(),
						'counts'    => Args::boolean( __( 'Add the counts of the Active and Archived views over the cohorts this list may return (counts: {active, archived}; archived for managers only).', 'rooster-lms' ), false ),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'can_create' ),
					'args'                => array(
						'org'          => $org,
						'course_id'    => Args::optional_id( __( 'Canonical course ID (in the organisation\'s catalogue): required for a course intake, none for a programme cohort.', 'rooster-lms' ) ),
						'kind'         => Args::choice( array( 'course_intake', 'programme' ), 'course_intake', __( 'course_intake: an intake of one course; programme: a cohort of a study programme (programme_id; members join one by one).', 'rooster-lms' ) ),
						'unit_id'      => Args::optional_id( __( 'Unit of the organisation\'s structure (0 = the organisation itself).', 'rooster-lms' ) ),
						'programme_id' => Args::optional_id( __( 'Study programme (the Enterprise add-on\'s; required for a programme cohort).', 'rooster-lms' ) ),
						'name'         => Args::name( true ),
						'starts_at'    => self::local_arg( __( 'Start of the class period in the organisation\'s time zone (Y-m-d H:i).', 'rooster-lms' ), true ),
						'ends_at'      => self::local_arg( __( 'End of the class period in the organisation\'s time zone (Y-m-d H:i); withheld results are released then.', 'rooster-lms' ), true ),
						'lang'         => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/orgs/(?P<org>\d+)/cohorts/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_manage_cohort' ),
					'args'                => array(
						'org'       => $org,
						'id'        => $id,
						'name'      => Args::name( false ),
						'starts_at' => self::local_arg( __( 'Start of the class period in the organisation\'s time zone (Y-m-d H:i); absent = unchanged.', 'rooster-lms' ), false ),
						'ends_at'   => self::local_arg( __( 'End of the class period in the organisation\'s time zone (Y-m-d H:i); absent = unchanged.', 'rooster-lms' ), false ),
						'lang'      => Args::lang(),
						'state'     => Args::choice( array( '', 'active' ), '', __( 'active: restore the archived cohort (CohortService::restore()); "" = unchanged.', 'rooster-lms' ) ),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'archive' ),
					'permission_callback' => array( $this, 'can_manage_cohort' ),
					'args'                => array(
						'org'       => $org,
						'id'        => $id,
						'lang'      => Args::lang(),
						'permanent' => Args::boolean( __( 'Delete the cohort for good while nothing uses it (CohortService::delete(); 409 in_use naming the uses otherwise); false = archive.', 'rooster-lms' ), false ),
					),
				),
			)
		);
		$this->route(
			'/orgs/(?P<org>\d+)/cohorts/(?P<id>\d+)/members',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'members' ),
					'permission_callback' => array( $this, 'can_manage_cohort' ),
					'args'                => array(
						'org'      => $org,
						'id'       => $id,
						'user_ids' => Args::schema(
							array(
								'description' => __( 'Learners (current members of the organisation), at most 5,000.', 'rooster-lms' ),
								'type'        => 'array',
								'items'       => array(
									'type'    => 'integer',
									'minimum' => 1,
								),
								'minItems'    => 1,
								'maxItems'    => CohortService::MAX_ASSIGN,
								'uniqueItems' => true,
								'required'    => true,
							)
						),
						'cohort'   => Args::schema(
							array(
								'description' => __( 'A course intake: the cohort to put them in (this one or another of the same course), or 0 to take them out of this one. Required for a course intake.', 'rooster-lms' ),
								'type'        => 'integer',
								'minimum'     => 0,
								'default'     => null,
							)
						),
						'action'   => Args::choice( array( '', 'join', 'leave' ), '', __( 'A programme cohort: join or leave (required for one).', 'rooster-lms' ) ),
						'lang'     => Args::lang(),
					),
				),
			)
		);
	}

	public function can_read( \WP_REST_Request $request ) {
		$org = self::int( $request, 'org' );
		if ( true === $this->can( 'rooster_lms_manage_org', $org ) ) {
			return true;
		}
		return $this->can( 'rooster_lms_view_org_reports', $org );
	}

	public function can_manage( \WP_REST_Request $request ) {
		return $this->can( 'rooster_lms_manage_org', self::int( $request, 'org' ) );
	}

	public function can_create( \WP_REST_Request $request ) {
		$allowed = $this->can_manage( $request );
		if ( true === $allowed || 'programme' === self::str( $request, 'kind' ) ) {
			return $allowed;
		}
		return self::manages_unit( self::int( $request, 'org' ), self::int( $request, 'unit_id' ) ) ? true : $allowed;
	}

	public function can_manage_cohort( \WP_REST_Request $request ) {
		$allowed = $this->can_manage( $request );
		$cohort  = true === $allowed || ! is_user_logged_in() ? null : Services::cohort_repo()->get( self::int( $request, 'id' ) );
		if ( null !== $cohort && ! $cohort->is_programme() && $cohort->unit_id > 0 && self::int( $request, 'org' ) === $cohort->org_id && self::manages_unit( $cohort->org_id, $cohort->unit_id ) ) {
			return true;
		}
		if ( true !== $allowed ) {
			return $allowed;
		}
		$cohort = Services::cohort_repo()->get( self::int( $request, 'id' ) );
		return null !== $cohort && self::int( $request, 'org' ) === $cohort->org_id ? true : Errors::not_found();
	}

	private static function manages_unit( int $org_id, int $unit_id ): bool {
		$user = self::user();
		return $user > 0 && $unit_id > 0 && \RoosterLMS\Orgs\OrgScope::for_user( $user )->can_manage_unit( $org_id, $unit_id );
	}

	public function index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ): \WP_REST_Response {
				$org      = self::int( $request, 'org' );
				$archived = true === $request->get_param( 'archived' ) && true === $this->can_manage( $request );
				$kind     = match ( self::str( $request, 'kind' ) ) {
					'programme' => CohortKind::PROGRAMME->value,
					'course_intake' => CohortKind::COURSE_INTAKE->value,
					default => 0,
				};
				$scope   = \RoosterLMS\Orgs\OrgScope::for_user( self::user() );
				$cohorts = Services::cohort_repo()->for_org( $org, self::int( $request, 'course_id' ), $archived, $kind, self::int( $request, 'unit_id' ), $scope->unit_scope( $org, \RoosterLMS\Orgs\OrgScope::REPORT_MASK ) );
				$counts  = Services::cohort_repo()->member_counts( array_map( static fn( Cohort $c ): int => $c->id, $cohorts ), $scope, $org );
				$units   = array_values( array_filter( array_unique( array_map( static fn( Cohort $c ): int => $c->unit_id, $cohorts ) ) ) );
				$labels  = array() === $units ? array() : Services::org_unit_repo()->path_labels( $units, $lang );
				$zone    = self::zone( $org );
				$items   = array();
				foreach ( $cohorts as $cohort ) {
					$items[] = self::present( $cohort, $zone, $counts[ $cohort->id ] ?? 0 ) + array( 'unit_label' => (string) ( $labels[ $cohort->unit_id ] ?? '' ) );
				}
				if ( true === $request->get_param( 'counts' ) ) {
					$states = Services::cohort_repo()->state_counts( $org, self::int( $request, 'course_id' ), $kind, self::int( $request, 'unit_id' ), $scope->unit_scope( $org, \RoosterLMS\Orgs\OrgScope::REPORT_MASK ) );
					$views  = array( 'active' => (int) ( $states[ Cohort::ACTIVE ] ?? 0 ) );
					if ( true === $this->can_manage( $request ) ) {
						$views['archived'] = (int) ( $states[ Cohort::ARCHIVED ] ?? 0 );
					}
					return self::no_store(
						array(
							'items'    => $items,
							'timezone' => $zone->getName(),
							'counts'   => $views,
						)
					);
				}
				return self::no_store(
					array(
						'items'    => $items,
						'timezone' => $zone->getName(),
					)
				);
			}
		);
	}

	public function create( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$org    = self::int( $request, 'org' );
				$zone   = self::zone( $org );
				$cohort = 'programme' === self::str( $request, 'kind' )
					? Services::cohorts()->create_programme(
						$org,
						self::int( $request, 'unit_id' ),
						self::int( $request, 'programme_id' ),
						self::str( $request, 'name' ),
						self::to_utc( self::str( $request, 'starts_at' ), $zone ),
						self::to_utc( self::str( $request, 'ends_at' ), $zone ),
						self::org_actor()
					)
					: Services::cohorts()->create(
						$org,
						self::int( $request, 'course_id' ),
						self::str( $request, 'name' ),
						self::to_utc( self::str( $request, 'starts_at' ), $zone ),
						self::to_utc( self::str( $request, 'ends_at' ), $zone ),
						self::org_actor(),
						self::int( $request, 'unit_id' )
					);
				return self::no_store( self::present( $cohort, $zone, 0 ), 201 );
			}
		);
	}

	public function update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				if ( 'active' === self::str( $request, 'state' ) ) {
					Services::cohorts()->restore( self::int( $request, 'id' ), self::org_actor() );
				}
				$org      = self::int( $request, 'org' );
				$zone     = self::zone( $org );
				$old      = Services::cohort_repo()->get( self::int( $request, 'id' ) );
				$repinned = 0;
				if ( null === $old ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$cohort = Services::cohorts()->update(
					$old->id,
					null === $request->get_param( 'name' ) ? $old->name : self::str( $request, 'name' ),
					null === $request->get_param( 'starts_at' ) ? $old->starts_at : self::to_utc( self::str( $request, 'starts_at' ), $zone ),
					null === $request->get_param( 'ends_at' ) ? $old->ends_at : self::to_utc( self::str( $request, 'ends_at' ), $zone ),
					self::org_actor(),
					$repinned
				);
				$counts = Services::cohort_repo()->member_counts( array( $cohort->id ) );
				return self::no_store( array_merge( self::present( $cohort, $zone, $counts[ $cohort->id ] ?? 0 ), array( 'sealed_repinned' => (int) $repinned ) ) );
			}
		);
	}

	public function archive( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				if ( true === $request->get_param( 'permanent' ) ) {
					Services::cohorts()->delete( self::int( $request, 'id' ), self::org_actor() );
					return self::no_store(
						array(
							'outcome' => 'deleted',
							'id'      => self::int( $request, 'id' ),
						)
					);
				}
				$org    = self::int( $request, 'org' );
				$cohort = Services::cohorts()->archive( self::int( $request, 'id' ), self::org_actor() );
				$counts = Services::cohort_repo()->member_counts( array( $cohort->id ) );
				return self::no_store( array_merge( self::present( $cohort, self::zone( $org ), $counts[ $cohort->id ] ?? 0 ), array( 'outcome' => 'archived' ) ) );
			}
		);
	}

	public function members( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$org  = self::int( $request, 'org' );
				$id   = self::int( $request, 'id' );
				$here = Services::cohort_repo()->get( $id );
				if ( null === $here ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( $here->is_programme() ) {
					$action = self::str( $request, 'action' );
					if ( '' === $action ) {
						return self::missing( 'action' );
					}
					$users  = array_map( 'intval', self::values( $request, 'user_ids' ) );
					$result = 'leave' === $action ? Services::cohorts()->leave( $id, $users, self::org_actor() ) : Services::cohorts()->join( $id, $users, self::org_actor() );
					$counts = Services::cohort_repo()->member_counts( array( $id ) );
					$out    = self::change(
						$result,
						array(
							'cohort'  => $id,
							'action'  => $action,
							'members' => $counts[ $id ] ?? 0,
						)
					);
					if ( $out instanceof \WP_REST_Response ) {
						$out->header( 'Cache-Control', 'no-store, private, max-age=0' );
					}
					return $out;
				}
				if ( null === $request->get_param( 'cohort' ) ) {
					return self::missing( 'cohort' );
				}
				$target = self::int( $request, 'cohort' );
				if ( $target > 0 && $target !== $id ) {
					$other = Services::cohort_repo()->get( $target );
					if ( null === $other || $other->org_id !== $org ) {
						DomainError::raise( ErrorCode::NOT_FOUND );
					}
					if ( $other->course_id !== $here->course_id ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'course' ) );
					}
				}
				$result = Services::cohorts()->assign( $org, $target, array_map( 'intval', self::values( $request, 'user_ids' ) ), self::org_actor(), 0 === $target ? $id : 0 );
				$counts = Services::cohort_repo()->member_counts( array( $id ) );
				$out    = self::change(
					$result,
					array(
						'cohort'  => $target,
						'members' => $counts[ $id ] ?? 0,
					)
				);
				if ( $out instanceof \WP_REST_Response ) {
					$out->header( 'Cache-Control', 'no-store, private, max-age=0' );
				}
				return $out;
			}
		);
	}

	public static function present( Cohort $cohort, \DateTimeZone $zone, int $members ): array {
		return array_merge(
			$cohort->to_array(),
			array(
				'starts_local' => self::to_local( $cohort->starts_at, $zone ),
				'ends_local'   => self::to_local( $cohort->ends_at, $zone ),
				'timezone'     => $zone->getName(),
				'members'      => $members,
			)
		);
	}

	private static function missing( string $param ): \WP_Error {
		return new \WP_Error(
			'rest_missing_callback_param',
			/* translators: %s: parameter name. */
			sprintf( __( 'Missing parameter(s): %s', 'rooster-lms' ), $param ),
			array(
				'status' => 400,
				'params' => array( $param ),
			)
		);
	}

	public static function zone( int $org_id ): \DateTimeZone {
		$org = $org_id > 0 ? Services::org_repo()->get( $org_id ) : null;
		if ( null !== $org && '' !== $org->timezone ) {
			try {
				return new \DateTimeZone( $org->timezone );
			} catch ( \Exception $e ) {
				unset( $e );
			}
		}
		return wp_timezone();
	}

	public static function to_utc( string $local, \DateTimeZone $zone ): string {
		$clean = CohortService::utc( $local );
		$time  = null === $clean ? false : \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $clean, $zone );
		if ( false === $time ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'dates' ) );
		}
		return $time->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	public static function to_local( string $utc, \DateTimeZone $zone ): string {
		$time = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $utc, new \DateTimeZone( 'UTC' ) );
		return false === $time ? '' : $time->setTimezone( $zone )->format( self::LOCAL_FORMAT );
	}

	private static function local_arg( string $description, bool $required ): array {
		$schema = array(
			'description' => $description,
			'type'        => 'string',
			'maxLength'   => 19,
			'pattern'     => '^[0-9]{4}-[0-9]{2}-[0-9]{2}[ T][0-9]{2}:[0-9]{2}(:[0-9]{2})?$',
		);
		if ( $required ) {
			$schema['required'] = true;
		}
		return Args::schema( $schema );
	}
}
