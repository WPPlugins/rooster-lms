<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class ReleasesController extends Controller {

	public function register_routes(): void {
		$this->route(
			'/items/(?P<id>\d+)/releases',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'can_release' ),
					'args'                => array(
						'id'      => Args::id( __( 'Canonical curriculum item ID of the quiz placement.', 'rooster-lms' ) ),
						'org'     => Args::integer( __( 'Organisation (0 = every organisation).', 'rooster-lms' ), 0, null, 0 ),
						'cohort'  => Args::integer( __( 'Cohort of the organisation (0 = every cohort).', 'rooster-lms' ), 0, null, 0 ),
						'dry_run' => Args::boolean( __( 'Preview the stored results without releasing anything.', 'rooster-lms' ), true ),
						'lang'    => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/releases/(?P<run>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can_view_run' ),
					'args'                => array(
						'run'  => Args::id( __( 'Release run ID.', 'rooster-lms' ) ),
						'lang' => Args::lang(),
					),
				),
			)
		);
	}

	public function can_release( \WP_REST_Request $request ) {
		$user = self::user();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		$item_id = self::int( $request, 'id' );
		if ( null === ( Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null ) ) {
			return Errors::not_found();
		}
		$org = self::int( $request, 'org' );
		$ok  = Services::releases()->can( $item_id, $org, self::int( $request, 'cohort' ), self::actor_for( $org ), (bool) $request->get_param( 'dry_run' ) );
		return $ok ? true : Errors::forbidden();
	}

	public function can_view_run( \WP_REST_Request $request ) {
		$run = Services::runs()->get( self::int( $request, 'run' ) );
		if ( null === $run || 'release' !== $run->handler_kind() ) {
			return $this->object_permission( false );
		}
		$org = (int) ( $run->options['org_id'] ?? 0 );
		return $this->object_permission( Services::releases()->can( (int) ( $run->options['item_id'] ?? 0 ), $org, (int) ( $run->options['cohort_id'] ?? 0 ), self::actor_for( $org ), true ) );
	}

	public function create( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$item   = self::int( $request, 'id' );
				$org    = self::int( $request, 'org' );
				$cohort = self::int( $request, 'cohort' );
				$actor  = self::actor_for( $org );
				$run    = (bool) $request->get_param( 'dry_run' )
					? Services::releases()->preview( $item, $org, $cohort, $actor )
					: Services::releases()->release_now( $item, $org, $cohort, $actor );
				$data   = self::shape( $run );
				if ( ! $run->status->is_final() ) {
					return self::no_store( array_merge( array( 'run_id' => $run->id ), $data ), 202 );
				}
				return self::no_store( $data );
			}
		);
	}

	public function show( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$run = Services::runs()->get( self::int( $request, 'run' ) );
				return self::no_store( null === $run ? array() : self::shape( $run ) );
			}
		);
	}

	private static function shape( Run $run ): array {
		$totals = $run->totals;
		$hist   = array_values( array_map( 'intval', (array) ( $totals['histogram'] ?? array() ) ) );
		unset( $totals['histogram'] );
		return array(
			'run'       => $run->to_array(),
			'totals'    => $totals,
			'histogram' => $hist,
		);
	}

	private static function actor_for( int $org_id ): Actor {
		$user = self::user();
		if ( $org_id > 0 && ! OrgScope::for_user( $user )->is_site_wide() ) {
			return Actor::manager( $user );
		}
		return Actor::admin( $user );
	}
}
