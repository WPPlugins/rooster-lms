<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\Offering;
use RoosterLMS\Orgs\OfferingEnrolment;
use RoosterLMS\Orgs\OfferingRepository;
use RoosterLMS\Orgs\OfferingRoster;
use RoosterLMS\Orgs\OfferingService;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Spreadsheet\CsvWriter;

defined( 'ABSPATH' ) || exit;

class OfferingsController extends Controller {

	public const ROUTES = array(
		'/orgs/(?P<org>\d+)/offerings'                    => array( 'GET', 'POST' ),
		'/orgs/(?P<org>\d+)/offerings/(?P<id>\d+)'        => array( 'GET', 'PATCH', 'DELETE' ),
		'/orgs/(?P<org>\d+)/offerings/(?P<id>\d+)/roster' => array( 'GET', 'PUT', 'DELETE' ),
	);

	public const ROSTER_PAGE_MAX = 200;

	private const CSV_BATCH = 500;

	public function register_routes(): void {
		$org   = array( 'org' => Args::id( __( 'Organisation ID.', 'rooster-lms' ) ) );
		$id    = array( 'id' => Args::id( __( 'Offering ID.', 'rooster-lms' ) ) );
		$lang  = array( 'lang' => Args::lang() );
		$users = array(
			'user_ids' => Args::schema(
				array(
					'description' => __( 'Learners (current members of the organisation), at most 5,000.', 'rooster-lms' ),
					'type'        => 'array',
					'items'       => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'minItems'    => 1,
					'maxItems'    => OfferingService::MAX_ROSTER,
					'uniqueItems' => true,
					'required'    => true,
				)
			),
		);
		$this->route(
			'/orgs/(?P<org>\d+)/offerings',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_read' ),
					'args'                => $org + array(
						'unit_id'   => Args::optional_id( __( 'Only offerings of this unit and below it.', 'rooster-lms' ) ),
						'course_id' => Args::optional_id( __( 'Only offerings of this course.', 'rooster-lms' ) ),
						'cohort_id' => Args::optional_id( __( 'Only offerings of this cohort.', 'rooster-lms' ) ),
						'period_id' => Args::optional_id( __( 'Only offerings of this period (the Enterprise add-on\'s).', 'rooster-lms' ) ),
						'state'     => Args::choice( array( '', 'open', 'closed', 'archived' ), '', __( 'Only offerings in this state ("" = any).', 'rooster-lms' ) ),
						'after'     => Args::optional_id( __( 'Keyset: offerings with a smaller ID than this one (the next_after of the previous page).', 'rooster-lms' ) ),
						'per_page'  => Args::page_size( 50, OfferingRepository::MAX ),
						'counts'    => Args::boolean( __( 'Add the counts of the Open, Closed and Archived views over the offerings this list may return to the viewer with these filters (counts: {open, closed, archived}).', 'rooster-lms' ), false ),
					) + $lang,
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => $org + array(
						'course_id' => Args::id( __( 'Canonical course ID (in the organisation\'s catalogue).', 'rooster-lms' ) ),
						'unit_id'   => Args::optional_id( __( 'Unit of the organisation\'s structure (0 = the organisation itself).', 'rooster-lms' ) ),
						'cohort_id' => Args::optional_id( __( 'Cohort of the organisation (0 = none; a course intake must be of the course).', 'rooster-lms' ) ),
						'period_id' => Args::optional_id( __( 'Period (opaque; the Enterprise add-on\'s; 0 = none).', 'rooster-lms' ) ),
						'stage_id'  => Args::optional_id( __( 'Stage (opaque; the Enterprise add-on\'s; 0 = none).', 'rooster-lms' ) ),
						'name'      => self::text_arg( __( 'Name ("" = the course\'s title is shown).', 'rooster-lms' ), 190, '' ),
						'starts_at' => self::local_arg( __( 'Start in the organisation\'s time zone (Y-m-d H:i).', 'rooster-lms' ), true ),
						'ends_at'   => self::local_arg( __( 'End in the organisation\'s time zone (Y-m-d H:i).', 'rooster-lms' ), true ),
					) + $lang,
				),
			)
		);
		$this->route(
			'/orgs/(?P<org>\d+)/offerings/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can_read_offering' ),
					'args'                => $org + $id + $lang,
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_manage_offering' ),
					'args'                => $org + $id + array(
						'state'     => Args::choice( array( '', 'open', 'closed' ), '', __( 'closed: close the offering (its learners keep it read only), or restore an archived one as closed (HC-1.1); open: open it again; "" = unchanged.', 'rooster-lms' ) ),
						'name'      => self::text_arg( __( 'Name; absent = unchanged.', 'rooster-lms' ), 190, null ),
						'starts_at' => self::local_arg( __( 'Start in the organisation\'s time zone (Y-m-d H:i); absent = unchanged.', 'rooster-lms' ), false ),
						'ends_at'   => self::local_arg( __( 'End in the organisation\'s time zone (Y-m-d H:i); absent = unchanged.', 'rooster-lms' ), false ),
					) + $lang,
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'archive' ),
					'permission_callback' => array( $this, 'can_manage_offering' ),
					'args'                => $org + $id + array(
						'force'     => Args::boolean( __( 'Archive although learners are active in it (site administrators).', 'rooster-lms' ), false ),
						'permanent' => Args::boolean( __( 'Delete the offering for good while nobody was ever in it (OfferingService::delete(); 409 in_use naming the uses otherwise); false = archive.', 'rooster-lms' ), false ),
					) + $lang,
				),
			)
		);
		$this->route(
			'/orgs/(?P<org>\d+)/offerings/(?P<id>\d+)/roster',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'roster' ),
					'permission_callback' => array( $this, 'can_read_offering' ),
					'args'                => $org + $id + array(
						'status'   => Args::choice( array( '', 'active', 'withdrawn' ), '', __( 'Only learners with this status ("" = both).', 'rooster-lms' ) ),
						'after'    => Args::optional_id( __( 'Keyset: learners with a larger user ID (the next_after of the previous page).', 'rooster-lms' ) ),
						'per_page' => Args::page_size( 50, self::ROSTER_PAGE_MAX ),
						'format'   => Args::choice( array( 'json', 'csv' ), 'json', __( 'json: one page; csv: every learner as a download.', 'rooster-lms' ) ),
					) + $lang,
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'enrol' ),
					'permission_callback' => array( $this, 'can_manage_offering' ),
					'args'                => $org + $id + $users + array(
						'move' => Args::boolean( __( 'Move learners whose current attempt belongs to another open offering of the course into this one, keeping their progress (otherwise they start the course again here).', 'rooster-lms' ), false ),
					) + $lang,
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'withdraw' ),
					'permission_callback' => array( $this, 'can_manage_offering' ),
					'args'                => $org + $id + $users + $lang,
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

	public function can_read_offering( \WP_REST_Request $request ) {
		$allowed = $this->can_read( $request );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$offering = self::offering_of( $request );
		return null !== $offering && self::in_scope( $offering ) ? true : Errors::not_found();
	}

	public function can_manage_offering( \WP_REST_Request $request ) {
		$allowed = $this->can_manage( $request );
		if ( true !== $allowed ) {
			return $allowed;
		}
		return null !== self::offering_of( $request ) ? true : Errors::not_found();
	}

	public function index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$org   = self::int( $request, 'org' );
				$per   = max( 1, min( OfferingRepository::MAX, self::int( $request, 'per_page' ) ) );
				$scope = OrgScope::for_user( self::user() )->unit_scope( $org, OrgScope::REPORT_MASK );
				$page   = Services::offering_repo()->for_org_counted(
					$org,
					$scope,
					array(
						'unit_id'   => self::int( $request, 'unit_id' ),
						'course_id' => self::int( $request, 'course_id' ),
						'cohort_id' => self::int( $request, 'cohort_id' ),
						'period_id' => self::int( $request, 'period_id' ),
						'state'     => Offering::state_of( self::str( $request, 'state' ) ),
					),
					self::int( $request, 'after' ),
					$per + 1
				);
				$more   = count( $page ) > $per;
				$page   = array_slice( $page, 0, $per );
				$rows   = array_map( static fn( array $r ): Offering => $r['offering'], $page );
				$counts = array();
				foreach ( $page as $r ) {
					$counts[ $r['offering']->id ] = array(
						'active'    => $r['active'],
						'withdrawn' => $r['withdrawn'],
					);
				}
				$zone = CohortsController::zone( $org );
				if ( true === $request->get_param( 'counts' ) ) {
					$states = Services::offering_repo()->state_counts(
						$org,
						$scope,
						array(
							'unit_id'   => self::int( $request, 'unit_id' ),
							'course_id' => self::int( $request, 'course_id' ),
							'cohort_id' => self::int( $request, 'cohort_id' ),
							'period_id' => self::int( $request, 'period_id' ),
						)
					);
					return self::no_store(
						array(
							'items'      => self::present_many( $rows, $zone, $lang, true, $counts ),
							'next_after' => $more && array() !== $rows ? end( $rows )->id : 0,
							'timezone'   => $zone->getName(),
							'counts'     => array(
								'open'     => (int) ( $states[ Offering::OPEN ] ?? 0 ),
								'closed'   => (int) ( $states[ Offering::CLOSED ] ?? 0 ),
								'archived' => (int) ( $states[ Offering::ARCHIVED ] ?? 0 ),
							),
						)
					);
				}
				return self::no_store(
					array(
						'items'      => self::present_many( $rows, $zone, $lang, true, $counts ),
						'next_after' => $more && array() !== $rows ? end( $rows )->id : 0,
						'timezone'   => $zone->getName(),
					)
				);
			}
		);
	}

	public function create( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$org      = self::int( $request, 'org' );
				$zone     = CohortsController::zone( $org );
				$created  = false;
				$offering = Services::offerings()->create(
					$org,
					self::int( $request, 'unit_id' ),
					self::int( $request, 'course_id' ),
					self::int( $request, 'cohort_id' ),
					self::int( $request, 'period_id' ),
					self::int( $request, 'stage_id' ),
					self::str( $request, 'name' ),
					CohortsController::to_utc( self::str( $request, 'starts_at' ), $zone ),
					CohortsController::to_utc( self::str( $request, 'ends_at' ), $zone ),
					self::org_actor(),
					0,
					$created
				);
				return self::no_store( self::present_many( array( $offering ), $zone, $lang, true )[0] + array( 'created' => $created ), $created ? 201 : 200 );
			}
		);
	}

	public function show( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$offering = self::offering_of( $request ) ?? DomainError::raise( ErrorCode::NOT_FOUND );
				return self::no_store( self::present_many( array( $offering ), CohortsController::zone( $offering->org_id ), $lang, true )[0] );
			}
		);
	}

	public function update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$offering = self::offering_of( $request ) ?? DomainError::raise( ErrorCode::NOT_FOUND );
				$actor    = self::org_actor();
				$zone     = CohortsController::zone( $offering->org_id );
				$details  = null !== $request->get_param( 'name' ) || null !== $request->get_param( 'starts_at' ) || null !== $request->get_param( 'ends_at' );
				if ( $details ) {
					$offering = Services::offerings()->update(
						$offering->id,
						null === $request->get_param( 'name' ) ? $offering->name : self::str( $request, 'name' ),
						null === $request->get_param( 'starts_at' ) ? $offering->starts_at : CohortsController::to_utc( self::str( $request, 'starts_at' ), $zone ),
						null === $request->get_param( 'ends_at' ) ? $offering->ends_at : CohortsController::to_utc( self::str( $request, 'ends_at' ), $zone ),
						$actor
					);
				}
				$state = self::str( $request, 'state' );
				if ( 'closed' === $state && Offering::ARCHIVED === $offering->state ) {
					$offering = Services::offerings()->restore( $offering->id, $actor );
					$state    = '';
				}
				if ( 'closed' === $state ) {
					$offering = Services::offerings()->close( $offering->id, $actor );
				} elseif ( 'open' === $state ) {
					$offering = Services::offerings()->reopen( $offering->id, $actor );
				}
				return self::no_store( self::present_many( array( $offering ), $zone, $lang, true )[0] );
			}
		);
	}

	public function archive( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$offering = self::offering_of( $request ) ?? DomainError::raise( ErrorCode::NOT_FOUND );
				if ( true === $request->get_param( 'permanent' ) ) {
					Services::offerings()->delete( $offering->id, self::org_actor() );
					return self::no_store(
						array(
							'outcome' => 'deleted',
							'id'      => $offering->id,
						)
					);
				}
				$offering = Services::offerings()->archive( $offering->id, self::org_actor(), true === $request->get_param( 'force' ) );
				return self::no_store( self::present_many( array( $offering ), CohortsController::zone( $offering->org_id ), $lang, true )[0] + array( 'outcome' => 'archived' ) );
			}
		);
	}

	public function roster( \WP_REST_Request $request ) {
		$offering = self::offering_of( $request );
		if ( null === $offering ) {
			return Errors::not_found();
		}
		$status = match ( self::str( $request, 'status' ) ) {
			'active' => OfferingEnrolment::ACTIVE,
			'withdrawn' => OfferingEnrolment::WITHDRAWN,
			default => 0,
		};
		if ( 'csv' === self::str( $request, 'format' ) ) {
			return $this->run(
				$request,
				fn() => $this->deliver( self::roster_csv( $offering, $status ) )
			);
		}
		return $this->run(
			$request,
			static function () use ( $request, $offering, $status ): \WP_REST_Response {
				$per  = max( 1, min( self::ROSTER_PAGE_MAX, self::int( $request, 'per_page' ) ) );
				$page = Services::offering_repo()->roster( $offering->id, self::int( $request, 'after' ), $per + 1, $status );
				$more = count( $page ) > $per;
				$rows = self::roster_rows( array_slice( $page, 0, $per ) );
				return self::no_store(
					array(
						'offering_id' => $offering->id,
						'items'       => $rows,
						'next_after'  => $more && array() !== $rows ? end( $rows )['user_id'] : 0,
					)
				);
			}
		);
	}

	private static function roster_csv( Offering $offering, int $status ): callable {
		return static function ( $out ) use ( $offering, $status ): void {
			$stream = null === $out ? fopen( 'php://output', 'wb' ) : $out; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- the download stream.
			if ( null === $out ) {
				nocache_headers();
				header( 'Content-Type: text/csv; charset=utf-8' );
				header( 'Content-Disposition: attachment; filename="offering-' . $offering->id . '-roster.csv"' );
				header( 'X-Content-Type-Options: nosniff' );
			}
			$csv   = new CsvWriter( $stream, self::roster_headers() );
			$after = 0;
			do {
				$page = Services::offering_repo()->roster( $offering->id, $after, self::CSV_BATCH, $status );
				$read = count( $page );
				foreach ( self::roster_rows( $page ) as $row ) {
					$csv->add_row( array( $row['name'], $row['email'], $row['cycle'], $row['status_label'], $row['joined_at'], $row['left_at'] ?? '', $row['progress']['status_label'], $row['progress']['percent'], $row['progress']['completed_at'] ?? '' ) );
					$after = $row['user_id'];
				}
			} while ( $read >= self::CSV_BATCH );
		};
	}

	public function enrol( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$offering = self::offering_of( $request ) ?? DomainError::raise( ErrorCode::NOT_FOUND );
				$actor    = self::org_actor();
				$move     = true === $request->get_param( 'move' );
				$ids      = self::values( $request, 'user_ids' );
				if ( count( $ids ) > OfferingService::INLINE_ROSTER ) {
					$run = OfferingRoster::queue( $offering, array_map( 'intval', $ids ), $actor, $move );
					return self::no_store(
						array(
							'offering_id' => $offering->id,
							'run_id'      => $run->id,
						),
						202
					);
				}
				$counts  = array(
					'continued'   => 0,
					'transferred' => 0,
					'repeated'    => 0,
					'reactivated' => 0,
					'unchanged'   => 0,
				);
				$items   = array();
				$refused = array();
				foreach ( Services::offerings()->enrol_many( $offering->id, array_map( 'intval', $ids ), $actor, 0, $move ) as $user_id => $result ) {
					if ( 'refused' === $result['outcome'] ) {
						$refused[] = array(
							'user_id' => (int) $user_id,
							'reason'  => $result['reason'],
						);
						continue;
					}
					$counts[ $result['outcome'] ] = ( $counts[ $result['outcome'] ] ?? 0 ) + 1;
					$items[]                      = array(
						'user_id' => (int) $user_id,
						'cycle'   => $result['row']->cycle,
						'outcome' => $result['outcome'],
					);
				}
				return self::no_store(
					array(
						'offering_id' => $offering->id,
						'enrolled'    => $counts['continued'] + $counts['transferred'] + $counts['repeated'] + $counts['reactivated'],
						'counts'      => $counts,
						'items'       => $items,
						'refused'     => $refused,
					)
				);
			}
		);
	}

	public function withdraw( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$offering  = self::offering_of( $request ) ?? DomainError::raise( ErrorCode::NOT_FOUND );
				$actor     = self::org_actor();
				$withdrawn = 0;
				$unchanged = 0;
				$refused   = array();
				foreach ( self::values( $request, 'user_ids' ) as $user_id ) {
					try {
						if ( Services::offerings()->withdraw( $offering->id, (int) $user_id, $actor ) ) {
							++$withdrawn;
						} else {
							++$unchanged;
						}
					} catch ( DomainError $e ) {
						$refused[] = array(
							'user_id' => (int) $user_id,
							'reason'  => self::reason( $e ),
						);
					}
				}
				return self::no_store(
					array(
						'offering_id' => $offering->id,
						'withdrawn'   => $withdrawn,
						'unchanged'   => $unchanged,
						'refused'     => $refused,
					)
				);
			}
		);
	}

	public static function present_many( array $rows, \DateTimeZone $zone, string $lang, bool $counts, ?array $known = null ): array {
		if ( array() === $rows ) {
			return array();
		}
		$courses = array_values( array_unique( array_map( static fn( Offering $o ): int => $o->course_id, $rows ) ) );
		$titles  = Services::posts()->titles( ObjectType::COURSE, $courses, $lang );
		$cohorts = Services::cohort_repo()->get_many( array_map( static fn( Offering $o ): int => $o->cohort_id, $rows ) );
		$units   = array_values( array_filter( array_unique( array_map( static fn( Offering $o ): int => $o->unit_id, $rows ) ) ) );
		$labels  = array() === $units ? array() : Services::org_unit_repo()->path_labels( $units, $lang );
		$learned = $counts ? ( $known ?? Services::offering_repo()->counts( array_map( static fn( Offering $o ): int => $o->id, $rows ) ) ) : array();
		$out     = array();
		foreach ( $rows as $o ) {
			$title = (string) ( $titles[ $o->course_id ]['title'] ?? '' );
			$item  = $o->to_array() + array(
				'display_name' => '' !== $o->name ? $o->name : $title,
				'course_title' => $title,
				'cohort_name'  => isset( $cohorts[ $o->cohort_id ] ) ? $cohorts[ $o->cohort_id ]->name : '',
				'unit_label'   => (string) ( $labels[ $o->unit_id ] ?? '' ),
				'starts_local' => CohortsController::to_local( $o->starts_at, $zone ),
				'ends_local'   => CohortsController::to_local( $o->ends_at, $zone ),
				'timezone'     => $zone->getName(),
			);
			if ( $counts ) {
				$item['learners'] = $learned[ $o->id ] ?? array(
					'active'    => 0,
					'withdrawn' => 0,
				);
			}
			$out[] = $item;
		}
		return $out;
	}

	public static function roster_headers(): array {
		return array( __( 'Learner', 'rooster-lms' ), __( 'E-mail', 'rooster-lms' ), __( 'Cycle', 'rooster-lms' ), __( 'Status', 'rooster-lms' ), __( 'Joined', 'rooster-lms' ), __( 'Left', 'rooster-lms' ), __( 'Progress', 'rooster-lms' ), __( 'Percent', 'rooster-lms' ), __( 'Completed', 'rooster-lms' ) );
	}

	public static function roster_rows( array $page ): array {
		$out = array();
		foreach ( $page as $r ) {
			$e     = $r['enrolment'];
			$out[] = array(
				'user_id'      => $e->user_id,
				'name'         => (string) $r['name'],
				'email'        => (string) $r['email'],
				'cycle'        => $e->cycle,
				'status'       => $e->is_active() ? 'active' : 'withdrawn',
				'status_label' => $e->is_active() ? __( 'Active', 'rooster-lms' ) : __( 'Withdrawn', 'rooster-lms' ),
				'joined_at'    => $e->joined_at,
				'left_at'      => $e->left_at,
				'progress'     => array(
					'status'       => $r['progress']['status']->slug(),
					'status_label' => $r['progress']['status']->label(),
					'percent'      => (int) $r['progress']['percent'],
					'completed_at' => $r['progress']['completed_at'],
				),
			);
		}
		return $out;
	}

	private static function offering_of( \WP_REST_Request $request ): ?Offering {
		$offering = Services::offering_repo()->get( self::int( $request, 'id' ) );
		return null !== $offering && self::int( $request, 'org' ) === $offering->org_id ? $offering : null;
	}

	private static function in_scope( Offering $offering ): bool {
		$scope = OrgScope::for_user( self::user() );
		if ( null === $scope->unit_scope( $offering->org_id, OrgScope::REPORT_MASK ) ) {
			return true;
		}
		return $offering->unit_id > 0 && $scope->can_view_unit_reports( $offering->org_id, $offering->unit_id );
	}

	private static function reason( DomainError $e ): string {
		$reason = $e->data['reason'] ?? '';
		return is_string( $reason ) && '' !== $reason ? $reason : str_replace( 'rooster_lms_', '', $e->error->value );
	}

	private static function text_arg( string $description, int $max, ?string $default_value ): array {
		return Args::schema(
			array(
				'description' => $description,
				'type'        => 'string',
				'maxLength'   => $max,
				'default'     => $default_value,
			)
		);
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
		} else {
			$schema['default'] = null;
		}
		return Args::schema( $schema );
	}
}
