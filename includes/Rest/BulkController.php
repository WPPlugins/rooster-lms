<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\BulkSelection;

defined( 'ABSPATH' ) || exit;

final class BulkController extends Controller {

	public function register_routes(): void {
		foreach ( array(
			'bulk-enrolments'   => 'enrol',
			'bulk-unenrolments' => 'unenrol',
		) as $path => $method ) {
			$this->route(
				'/orgs/(?P<org>\d+)/' . $path,
				array(
					array(
						'methods'             => \WP_REST_Server::CREATABLE,
						'callback'            => array( $this, $method ),
						'permission_callback' => array( $this, 'can_bulk' ),
						'args'                => self::args(),
					),
				)
			);
		}
	}

	private static function args(): array {
		return array(
			'org'           => Args::org_or_site(),
			'mode'          => Args::mode(),
			'token'         => Args::schema(
				array(
					'description' => __( 'The token of the preview (apply).', 'rooster-lms' ),
					'type'        => 'string',
					'maxLength'   => 64,
					'pattern'     => '^[a-f0-9]*$',
					'default'     => '',
				)
			),
			'notify'        => Args::boolean( __( 'Send each learner one consolidated e-mail (when the site\'s switch is on too).', 'rooster-lms' ), false ),
			'wp_roles'      => Args::schema(
				array(
					'description' => __( 'WordPress roles of the learners.', 'rooster-lms' ),
					'type'        => 'array',
					'items'       => array(
						'type'      => 'string',
						'maxLength' => 64,
						'pattern'   => '^[a-z0-9_-]+$',
					),
					'maxItems'    => 50,
					'uniqueItems' => true,
					'default'     => array(),
				)
			),
			'job_role_ids'  => Args::id_set( __( 'Job roles of the learners.', 'rooster-lms' ), 500 ),
			'location_ids'  => Args::id_set( __( 'Locations of the learners (each with the units below it).', 'rooster-lms' ), 500 ),
			'unit_ids'      => Args::id_set( __( 'Units of the organisation whose learners are selected, each with the units below it.', 'rooster-lms' ), 500 ),
			'user_ids'      => Args::id_set( __( 'Learners by user ID.', 'rooster-lms' ), 5000 ),
			'course_ids'    => Args::id_set( __( 'Courses.', 'rooster-lms' ), 1000 ),
			'category_ids'  => Args::id_set( __( 'Course categories whose courses are added.', 'rooster-lms' ), 500 ),
			'subcategories' => Args::boolean( __( 'Include the courses of subcategories.', 'rooster-lms' ), true ),
			'lang'          => Args::lang(),
		);
	}

	public function can_bulk( \WP_REST_Request $request ) {
		$org = self::int( $request, 'org' );
		return 0 === $org ? $this->can( 'rooster_lms_manage_orgs' ) : $this->can( 'rooster_lms_manage_org_members', $org );
	}

	public function enrol( \WP_REST_Request $request ) {
		return $this->handle( $request, true );
	}

	public function unenrol( \WP_REST_Request $request ) {
		return $this->handle( $request, false );
	}

	private function handle( \WP_REST_Request $request, bool $enrol ) {
		return $this->run(
			$request,
			static function () use ( $request, $enrol ) {
				$org       = self::int( $request, 'org' );
				$selection = new BulkSelection(
					$org,
					array_map( 'strval', self::values( $request, 'wp_roles' ) ),
					array_map( 'intval', self::values( $request, 'job_role_ids' ) ),
					array_map( 'intval', self::values( $request, 'location_ids' ) ),
					array_map( 'intval', self::values( $request, 'user_ids' ) ),
					array_map( 'intval', self::values( $request, 'course_ids' ) ),
					array_map( 'intval', self::values( $request, 'category_ids' ) ),
					(bool) $request->get_param( 'subcategories' ),
					array_map( 'intval', self::values( $request, 'unit_ids' ) )
				);
				$actor     = 0 === $org ? self::site_actor() : self::org_actor();
				$bulk      = Services::bulk_enroller();
				if ( 'apply' !== self::str( $request, 'mode' ) ) {
					return ( $enrol ? $bulk->preview_enrol( $selection, $actor ) : $bulk->preview_unenrol( $selection, $actor ) )->to_array();
				}
				$token = self::str( $request, 'token' );
				if ( '' === $token ) {
					return new \WP_Error(
						'rest_missing_callback_param',
						/* translators: %s: parameter name. */
						sprintf( __( 'Missing parameter(s): %s', 'rooster-lms' ), 'token' ),
						array(
							'status' => 400,
							'params' => array( 'token' ),
						)
					);
				}
				$notify = (bool) $request->get_param( 'notify' );
				$run_id = $enrol ? $bulk->enrol( $selection, $token, $notify, $actor ) : $bulk->unenrol( $selection, $token, $notify, $actor );
				return new \WP_REST_Response( array( 'run_id' => $run_id ), 202 );
			}
		);
	}
}
