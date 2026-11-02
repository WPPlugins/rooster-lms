<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\Builder\Access;
use RoosterLMS\Orgs\Builder\Conflict;
use RoosterLMS\Orgs\Builder\Impact;
use RoosterLMS\Orgs\Builder\Ops;
use RoosterLMS\Orgs\Builder\Payload;
use RoosterLMS\Orgs\Builder\PendingScope;

defined( 'ABSPATH' ) || exit;

final class BuilderController extends Controller {

	public function register_routes(): void {
		$org = Args::id( __( 'Organisation ID.', 'rooster-lms' ) );
		$this->route(
			'/orgs/(?P<org>\d+)/structure/builder',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'boot' ),
					'permission_callback' => array( $this, 'can_build' ),
					'args'                => array(
						'org'      => $org,
						'archived' => Args::boolean( __( 'The Archived view: archived units instead of the active ones.', 'rooster-lms' ), false ),
						'if_rev'   => Args::schema(
							array(
								'description' => __( 'The revision the client holds; when it is still current the answer is only {rev, unchanged: true}.', 'rooster-lms' ),
								'type'        => 'string',
								'pattern'     => '^([0-9a-f]{16})?$',
								'default'     => '',
							)
						),
						'lang'     => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/orgs/(?P<org>\d+)/structure/ops',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'ops' ),
					'permission_callback' => array( $this, 'can_build' ),
					'args'                => array(
						'org'       => $org,
						'base_rev'  => Args::schema(
							array(
								'description' => __( 'The revision the step was made on (16 hex characters; empty: unknown).', 'rooster-lms' ),
								'type'        => 'string',
								'pattern'     => '^([0-9a-f]{16})?$',
								'default'     => '',
							)
						),
						'op_key'    => Args::schema(
							array(
								'description' => __( 'The step\'s idempotency key (32 hex characters); a retry sends the same key.', 'rooster-lms' ),
								'type'        => 'string',
								'pattern'     => '^[0-9a-f]{32}$',
								'required'    => true,
							)
						),
						'text_lang' => array_merge(
							Args::lang(),
							array( 'description' => __( 'Language the names and labels are written in (empty or the default language: the stored values; another language: their translations).', 'rooster-lms' ) )
						),
						'undo'      => Args::boolean( __( 'Whether the batch is the undo of an earlier step (the inverse ops R135 answered).', 'rooster-lms' ), false ),
						'ops'       => Args::schema(
							array(
								'description' => __( 'The ops of one step, in order (1 to 100).', 'rooster-lms' ),
								'type'        => 'array',
								'minItems'    => 1,
								'maxItems'    => Ops::MAX_OPS,
								'items'       => array(
									'type'                 => 'object',
									'properties'           => array(
										'op' => array(
											'type' => 'string',
											'enum' => array_keys( Ops::OPS ),
										),
									),
									'required'             => array( 'op' ),
									'additionalProperties' => true,
								),
								'required'    => true,
							)
						),
						'lang'      => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/orgs/(?P<org>\d+)/structure/impact',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'impact' ),
					'permission_callback' => array( $this, 'can_build' ),
					'args'                => array(
						'org'  => $org,
						'op'   => Args::schema(
							array(
								'description' => __( 'One op (archive, move, type change, type update or removal, delete, or {op: "template.apply", template, map}).', 'rooster-lms' ),
								'type'        => 'object',
								'properties'  => array(
									'op' => array(
										'type' => 'string',
										'enum' => Impact::KINDS,
									),
								),
								'required'    => true,
							)
						),
						'lang' => Args::lang(),
					),
				),
			)
		);
	}

	public function can_build( \WP_REST_Request $request ) {
		return match ( Access::check( self::int( $request, 'org' ), self::user() ) ) {
			Access::OK => true,
			Access::NOT_LOGGED_IN => Errors::not_logged_in(),
			Access::NOT_FOUND => Errors::not_found(),
			default => Errors::forbidden(),
		};
	}

	public function boot( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$org = Services::org_repo()->get( self::int( $request, 'org' ) );
				if ( null === $org ) {
					return Errors::not_found();
				}
				return PendingScope::with(
					$org,
					self::user(),
					static fn() => self::no_store(
						Payload::build(
							$org,
							self::org_actor(),
							array(
								'archived' => (bool) $request->get_param( 'archived' ),
								'if_rev'   => self::str( $request, 'if_rev' ),
								'lang'     => $lang,
							)
						)
					)
				);
			}
		);
	}

	public function ops( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$org = Services::org_repo()->get( self::int( $request, 'org' ) );
				if ( null === $org ) {
					return Errors::not_found();
				}
				try {
					return PendingScope::with(
						$org,
						self::user(),
						static fn() => self::no_store(
							Ops::run(
								$org,
								self::org_actor(),
								array(
									'base_rev'  => self::str( $request, 'base_rev' ),
									'op_key'    => self::str( $request, 'op_key' ),
									'text_lang' => self::str( $request, 'text_lang' ),
									'undo'      => (bool) $request->get_param( 'undo' ),
									'ops'       => array_values( (array) $request->get_param( 'ops' ) ),
								)
							)
						)
					);
				} catch ( Conflict $e ) {
					return new \WP_Error( $e->error_code, $e->message(), $e->data() );
				}
			}
		);
	}

	public function impact( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$org = Services::org_repo()->get( self::int( $request, 'org' ) );
				if ( null === $org ) {
					return Errors::not_found();
				}
				$op = $request->get_param( 'op' );
				return PendingScope::with(
					$org,
					self::user(),
					static fn() => self::no_store( Impact::of( $org, self::org_actor(), is_array( $op ) ? $op : array() ) )
				);
			}
		);
	}
}
