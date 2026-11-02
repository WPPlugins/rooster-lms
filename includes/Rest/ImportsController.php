<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\Findings;
use RoosterLMS\Import\OrgStructure;

defined( 'ABSPATH' ) || exit;

final class ImportsController extends Controller {

	public const MAX_FINDINGS = 100;

	public function register_routes(): void {
		$source  = Args::schema(
			array(
				'description' => __( 'Import source ID.', 'rooster-lms' ),
				'type'        => 'string',
				'maxLength'   => 20,
				'pattern'     => '^[a-z0-9_-]+$',
				'required'    => true,
			)
		);
		$options = Args::schema(
			array(
				'description'          => __( 'Import options.', 'rooster-lms' ),
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array(
					'allow_active_source'     => array(
						'description' => __( 'Import although the source plugins are still active.', 'rooster-lms' ),
						'type'        => 'boolean',
					),
					'apply_prerequisites'     => array(
						'description' => __( 'Apply the course prerequisites of the source (default true).', 'rooster-lms' ),
						'type'        => 'boolean',
					),
					'org_structure'           => array(
						'description' => __( 'Structure of the imported organisations: auto (default: the organisation only, or organisation and locations when it has locations in the source), or a structure template key.', 'rooster-lms' ),
						'type'        => 'string',
						'pattern'     => '^[a-z0-9_-]{1,64}$',
					),
					'email_templates_enabled' => array(
						'description' => __( 'Switch the imported e-mail templates on as they were in the source (default true).', 'rooster-lms' ),
						'type'        => 'boolean',
					),
				),
				'default'              => array(),
			)
		);
		$run = Args::id( __( 'Import run ID.', 'rooster-lms' ) );
		$this->route(
			'/imports/sources',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'sources' ),
					'permission_callback' => array( $this, 'can_import' ),
					'args'                => array( 'lang' => Args::lang() ),
				),
			)
		);
		$this->route(
			'/imports/preview',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'preview' ),
					'permission_callback' => array( $this, 'can_import' ),
					'args'                => array(
						'source'  => $source,
						'options' => $options,
						'lang'    => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/imports',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'start' ),
					'permission_callback' => array( $this, 'can_import' ),
					'args'                => array(
						'source'  => $source,
						'options' => $options,
						'lang'    => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/imports/(?P<run>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can_import' ),
					'args'                => array(
						'run'      => $run,
						'after_id' => Args::integer( __( 'Keyset cursor: the next value of the previous findings page (0 = start).', 'rooster-lms' ), 0, null, 0 ),
						'per_page' => Args::page_size( self::MAX_FINDINGS, self::MAX_FINDINGS ),
						'lang'     => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/imports/(?P<run>\d+)/undo',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'undo' ),
					'permission_callback' => array( $this, 'can_import' ),
					'args'                => array(
						'run'   => $run,
						'force' => Args::boolean( __( 'Undo although imported objects have later activity.', 'rooster-lms' ), false ),
						'lang'  => Args::lang(),
					),
				),
			)
		);
	}

	public function can_import( \WP_REST_Request $request ) {
		unset( $request );
		return $this->can( 'rooster_lms_import' );
	}

	public function sources( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function (): array {
				$items   = array();
				$imports = Services::imports();
				foreach ( $imports->sources() as $id => $source ) {
					$detection = $source->detect();
					$items[]   = array(
						'id'         => (string) $id,
						'label'      => $source->label(),
						'found'      => $detection->found,
						'components' => (object) $detection->components,
						'signals'    => (object) $detection->signals,
					);
				}
				return array( 'items' => $items );
			}
		);
	}

	public function preview( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$preview = Services::imports()->preview( self::str( $request, 'source' ), self::options( $request ), self::site_actor() )->to_array();
				return array(
					'source'     => self::str( $request, 'source' ),
					'steps'      => (object) $preview['steps'],
					'blocking'   => $preview['blocking'],
					'components' => (object) $preview['components'],
				);
			}
		);
	}

	public function start( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$run = Services::imports()->start( self::str( $request, 'source' ), self::options( $request ), self::site_actor() );
				Services::runs()->enqueue( $run->id );
				return new \WP_REST_Response(
					array(
						'run_id' => $run->id,
						'run'    => $run->to_array(),
					),
					202
				);
			}
		);
	}

	public function show( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$run = Services::runs()->get( self::int( $request, 'run' ) );
				if ( null === $run || ! in_array( $run->handler_kind(), array( 'import', 'import_undo' ), true ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$limit    = self::int( $request, 'per_page' );
				$findings = Services::imports()->report( $run->id, self::int( $request, 'after_id' ), $limit );
				$last     = end( $findings );
				return array(
					'run'      => $run->to_array(),
					'counts'   => (object) ( new Findings() )->counts( $run->id ),
					'findings' => array_map(
						static function ( array $f ): array {
							$f['detail'] = (object) $f['detail'];
							return $f;
						},
						$findings
					),
					'next'     => count( $findings ) === $limit && false !== $last ? (int) $last['id'] : null,
				);
			}
		);
	}

	public function undo( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$run = Services::imports()->undo( self::int( $request, 'run' ), self::site_actor(), (bool) $request->get_param( 'force' ) );
				Services::runs()->enqueue( $run->id );
				return new \WP_REST_Response(
					array(
						'run_id' => $run->id,
						'run'    => $run->to_array(),
					),
					202
				);
			}
		);
	}

	private static function options( \WP_REST_Request $request ): array {
		$options = $request->get_param( 'options' );
		$out     = array();
		if ( is_array( $options ) && array_key_exists( 'allow_active_source', $options ) ) {
			$out['allow_active_source'] = (bool) $options['allow_active_source'];
		}
		if ( is_array( $options ) && array_key_exists( 'apply_prerequisites', $options ) ) {
			$out['apply_prerequisites'] = (bool) $options['apply_prerequisites'];
		}
		if ( is_array( $options ) && array_key_exists( 'email_templates_enabled', $options ) ) {
			$out['email_templates_enabled'] = (bool) $options['email_templates_enabled'];
		}
		if ( is_array( $options ) && array_key_exists( OrgStructure::OPTION, $options ) ) {
			$structure = OrgStructure::clean( $options[ OrgStructure::OPTION ] );
			if ( null === $structure ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => OrgStructure::OPTION ) );
			}
			$out[ OrgStructure::OPTION ] = $structure;
		}
		return $out;
	}
}
