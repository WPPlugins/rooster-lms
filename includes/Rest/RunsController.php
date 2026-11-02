<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\Services;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Jobs\RunControl;

defined( 'ABSPATH' ) || exit;

final class RunsController extends Controller {

	public const CONTROLS = array(
		'pause'  => RunControl::PAUSE,
		'resume' => RunControl::NONE,
		'cancel' => RunControl::CANCEL,
	);

	public function register_routes(): void {
		$id = Args::id( __( 'Run ID.', 'rooster-lms' ) );
		$this->route(
			'/runs/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can_see' ),
					'args'                => array(
						'id'   => $id,
						'lang' => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'control' ),
					'permission_callback' => array( $this, 'can_see' ),
					'args'                => array(
						'id'      => $id,
						'control' => Args::schema(
							array(
								'description' => __( 'pause, resume or cancel.', 'rooster-lms' ),
								'type'        => 'string',
								'enum'        => array_keys( self::CONTROLS ),
								'required'    => true,
							)
						),
						'lang'    => Args::lang(),
					),
				),
			)
		);
	}

	public function can_see( \WP_REST_Request $request ) {
		$user = self::user();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		$run = Services::runs()->get( self::int( $request, 'id' ) );
		return $this->object_permission( null !== $run && self::may_see( $run, $user ) );
	}

	public static function may_see( Run $run, int $user ): bool {
		if ( in_array( $run->handler_kind(), array( 'import', 'import_undo' ), true ) ) {
			return user_can( $user, 'rooster_lms_import' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability.
		}
		return $run->actor_id === $user || user_can( $user, 'rooster_lms_manage_orgs' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability.
	}

	public function show( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$run = Services::runs()->get( self::int( $request, 'id' ) );
				return null === $run ? array() : $run->to_array();
			}
		);
	}

	public function control( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$user  = self::user();
				$actor = user_can( $user, 'rooster_lms_manage_orgs' ) ? self::site_actor() : self::org_actor(); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability.
				return Services::runs()->control( self::int( $request, 'id' ), self::CONTROLS[ self::str( $request, 'control' ) ] ?? RunControl::NONE, $actor )->to_array();
			}
		);
	}
}
