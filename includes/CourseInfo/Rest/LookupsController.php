<?php

namespace RoosterLMS\CourseInfo\Rest;

use RoosterLMS\CourseInfo\Lookup;
use RoosterLMS\CourseInfo\LookupService;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Rest\Args;
use RoosterLMS\Rest\Controller;
use RoosterLMS\Rest\Errors;

defined( 'ABSPATH' ) || exit;

final class LookupsController extends Controller {

	private const BASES = array(
		'course-levels' => 'levels',
		'course-badges' => 'badges',
	);

	protected function route( string $path, array $endpoints ): void {
		parent::route( $path, Args::strict( $path, $endpoints ) );
	}

	public function register_routes(): void {
		foreach ( self::BASES as $base => $kind ) {
			$style = 'badges' === $kind
				? array(
					'color' => Args::color(),
					'icon'  => Args::icon(),
				)
				: array();
			$this->route(
				'/' . $base,
				array(
					array(
						'methods'             => \WP_REST_Server::READABLE,
						'callback'            => array( $this, 'index' ),
						'permission_callback' => array( $this, 'catalogue_reader' ),
						'args'                => array(
							'archived' => Args::boolean( __( 'Include archived rows (editors).', 'rooster-lms' ), false ),
							'lang'     => Args::lang(),
						),
					),
					array(
						'methods'             => \WP_REST_Server::CREATABLE,
						'callback'            => array( $this, 'create' ),
						'permission_callback' => array( $this, 'can_write' ),
						'args'                => array_merge(
							array(
								'label' => Args::name( true ),
								'slug'  => Args::slug(),
								'lang'  => Args::lang(),
							),
							$style
						),
					),
				)
			);
			$this->route(
				'/' . $base . '/order',
				array(
					array(
						'methods'             => 'PUT',
						'callback'            => array( $this, 'order' ),
						'permission_callback' => array( $this, 'can_write' ),
						'args'                => array(
							'ids'  => Args::ordered_ids( __( 'Rows in the new order.', 'rooster-lms' ), 500 ),
							'lang' => Args::lang(),
						),
					),
				)
			);
			$this->route(
				'/' . $base . '/(?P<id>\d+)',
				array(
					array(
						'methods'             => 'PATCH',
						'callback'            => array( $this, 'update' ),
						'permission_callback' => array( $this, 'can_write' ),
						'args'                => self::optional(
							array_merge(
								array(
									'label'    => Args::schema(
										array(
											'description' => __( 'Label in the request language; empty brings back a built-in\'s own label.', 'rooster-lms' ),
											'type'        => 'string',
											'maxLength'   => 100,
										)
									),
									'slug'     => Args::schema(
										array(
											'description' => __( 'Slug (a-z, 0-9, hyphens).', 'rooster-lms' ),
											'type'        => 'string',
											'maxLength'   => 100,
											'pattern'     => '^[a-z0-9_-]*$',
										)
									),
									'archived' => Args::schema(
										array(
											'description' => __( 'Archive (true) or restore (false).', 'rooster-lms' ),
											'type'        => 'boolean',
										)
									),
								),
								$style
							)
						) + array(
							'id'   => Args::id( __( 'Row ID.', 'rooster-lms' ) ),
							'lang' => Args::lang(),
						),
					),
					array(
						'methods'             => \WP_REST_Server::DELETABLE,
						'callback'            => array( $this, 'delete' ),
						'permission_callback' => array( $this, 'can_write' ),
						'args'                => array(
							'id'   => Args::id( __( 'Row ID.', 'rooster-lms' ) ),
							'lang' => Args::lang(),
						),
					),
				)
			);
		}
	}

	public function can_write( \WP_REST_Request $request ) {
		unset( $request );
		return $this->can( LookupService::CAP );
	}

	private static function service( \WP_REST_Request $request ): LookupService {
		return str_contains( (string) $request->get_route(), '/course-badges' ) ? Services::course_badges() : Services::course_levels();
	}

	public function index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ) {
				$service = self::service( $request );
				$editor  = LookupService::can_write( self::user() );
				$items   = (bool) $request->get_param( 'archived' ) && $editor ? array_values( $service->all() ) : $service->active();
				$labels  = $service->labels( $items, $lang );
				$uses    = $editor ? $service->uses_all() : array();
				return array(
					'items' => array_map( fn( Lookup $l ): array => $this->shape( $l, $labels[ $l->id ] ?? $l->slug, $editor ? ( $uses[ $l->id ] ?? 0 ) : null ), $items ),
				);
			}
		);
	}

	public function create( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ) {
				$service = self::service( $request );
				$item    = $service->create( self::str( $request, 'label' ), Actor::admin( self::user() ), self::str( $request, 'slug' ), $lang, self::str( $request, 'color' ), self::str( $request, 'icon' ) );
				return new \WP_REST_Response( $this->shape( $item, $service->label( $item, $lang ), 0 ), 201 );
			}
		);
	}

	public function update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ) {
				$service = self::service( $request );
				$id      = self::int( $request, 'id' );
				if ( null === $service->get( $id ) ) {
					return Errors::not_found();
				}
				$actor = Actor::admin( self::user() );
				$item  = $service->update(
					$id,
					$request->has_param( 'label' ) ? self::str( $request, 'label' ) : null,
					$actor,
					$lang,
					$request->has_param( 'slug' ) ? self::str( $request, 'slug' ) : null,
					$request->has_param( 'color' ) ? self::str( $request, 'color' ) : null,
					$request->has_param( 'icon' ) ? self::str( $request, 'icon' ) : null
				);
				if ( $request->has_param( 'archived' ) ) {
					$item = $service->set_archived( $id, (bool) $request->get_param( 'archived' ), $actor );
				}
				return $this->shape( $item, $service->label( $item, $lang ), $service->uses( $id ) );
			}
		);
	}

	public function delete( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function () use ( $request ) {
				$service = self::service( $request );
				$id      = self::int( $request, 'id' );
				if ( null === $service->get( $id ) ) {
					return Errors::not_found();
				}
				return array( 'result' => $service->delete( $id, Actor::admin( self::user() ) ) );
			}
		);
	}

	public function order( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function () use ( $request ) {
				$service = self::service( $request );
				$service->reorder( array_map( 'intval', self::values( $request, 'ids' ) ), Actor::admin( self::user() ) );
				return array( 'ids' => array_keys( $service->all() ) );
			}
		);
	}

	private function shape( Lookup $item, string $label, ?int $uses ): array {
		$out = array(
			'id'       => $item->id,
			'slug'     => $item->slug,
			'label'    => $label,
			'own'      => '' !== $item->label,
			'builtin'  => $item->builtin,
			'archived' => ! $item->is_active(),
			'position' => $item->position,
			'color'    => $item->color,
			'icon'     => $item->icon,
		);
		if ( null !== $uses ) {
			$out['courses'] = $uses;
		}
		return $out;
	}

	private static function optional( array $args ): array {
		foreach ( $args as $name => $arg ) {
			$args[ $name ] = $arg + array( 'default' => null );
		}
		return $args;
	}
}
