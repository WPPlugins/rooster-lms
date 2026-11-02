<?php

namespace RoosterLMS\External\Rest;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\External\ExternalProvider;
use RoosterLMS\External\ExternalState;
use RoosterLMS\Rest\Args;
use RoosterLMS\Rest\Controller;
use RoosterLMS\Rest\Errors;

defined( 'ABSPATH' ) || exit;

final class ExternalCoursesController extends Controller {

	public const ROUTES = array(
		'/external-courses'                   => array( 'GET' ),
		'/courses/(?P<id>\d+)/external'       => array( 'GET', 'PUT', 'DELETE' ),
		'/external-courses/(?P<id>\d+)/go'    => array( 'GET' ),
	);

	private static function fields(): array {
		$int = static fn( string $description ): array => Args::schema(
			array(
				'description' => $description,
				'type'        => 'integer',
				'minimum'     => 0,
			)
		);
		$str = static fn( string $description, int $max ): array => Args::schema(
			array(
				'description' => $description,
				'type'        => 'string',
				'maxLength'   => $max,
			)
		);
		return array(
			'provider'          => Args::schema(
				array(
					'description' => __( 'Provider.', 'rooster-lms' ),
					'type'        => 'string',
					'enum'        => ExternalProvider::slugs(),
				)
			),
			'ref'               => $str( __( 'The provider\'s course ID.', 'rooster-lms' ), 64 ),
			'url'               => $str( __( 'The course\'s address at the provider (http or https).', 'rooster-lms' ), 2000 ),
			'affiliate_url'     => $str( __( 'Tracking link (empty = the site\'s link template, else the address).', 'rooster-lms' ), 2000 ),
			'button_label'      => $str( __( 'Label of the link out, in lang (empty = the default label).', 'rooster-lms' ), 100 ),
			'price_minor'       => $int( __( 'Price at the provider in minor units (cents).', 'rooster-lms' ) ),
			'sale_price_minor'  => $int( __( 'Sale price at the provider in minor units (cents).', 'rooster-lms' ) ),
			'currency'          => $str( __( 'Currency code (ISO 4217).', 'rooster-lms' ), 3 ),
			'rating_avg'        => Args::schema(
				array(
					'description' => __( 'The provider\'s average rating (0 to 5).', 'rooster-lms' ),
					'type'        => 'number',
					'minimum'     => 0,
					'maximum'     => 5,
				)
			),
			'rating_count'      => $int( __( 'The provider\'s number of ratings.', 'rooster-lms' ) ),
			'rating_dist'       => Args::schema(
				array(
					'description' => __( 'The provider\'s ratings per star, 1 to 5.', 'rooster-lms' ),
					'type'        => 'array',
					'maxItems'    => 5,
					'items'       => array(
						'type'    => 'integer',
						'minimum' => 0,
					),
				)
			),
			'students'          => $int( __( 'Students at the provider.', 'rooster-lms' ) ),
			'lectures'          => $int( __( 'Lectures.', 'rooster-lms' ) ),
			'quizzes'           => $int( __( 'Quizzes.', 'rooster-lms' ) ),
			'content_sec'       => $int( __( 'Video length in seconds.', 'rooster-lms' ) ),
			'has_certificate'   => Args::schema(
				array(
					'description' => __( 'The provider gives a certificate.', 'rooster-lms' ),
					'type'        => 'boolean',
				)
			),
			'caption_langs'     => Args::schema(
				array(
					'description' => __( 'Caption languages (codes).', 'rooster-lms' ),
					'type'        => 'array',
					'maxItems'    => 40,
					'items'       => array(
						'type'      => 'string',
						'maxLength' => 35,
					),
				)
			),
			'instructors_label' => $str( __( 'The provider\'s instructors, as shown.', 'rooster-lms' ), 255 ),
			'image_url'         => $str( __( 'Image address used when the course has no featured image.', 'rooster-lms' ), 2000 ),
			'outline'           => Args::schema(
				array(
					'description' => __( 'Read-only outline: sections with their items (title, kind, duration_sec).', 'rooster-lms' ),
					'type'        => 'array',
					'maxItems'    => 200,
					'items'       => array( 'type' => 'object' ),
				)
			),
			'state'             => Args::schema(
				array(
					'description' => __( 'Listed, or gone from the provider (hidden).', 'rooster-lms' ),
					'type'        => 'string',
					'enum'        => array_map( static fn( ExternalState $s ): string => $s->slug(), ExternalState::cases() ),
				)
			),
		);
	}

	protected function route( string $path, array $endpoints ): void {
		parent::route( $path, Args::strict( $path, $endpoints ) );
	}

	public function register_routes(): void {
		$id = Args::id( __( 'Course ID.', 'rooster-lms' ) );
		$this->route(
			'/external-courses',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_list' ),
					'args'                => array(
						'page'     => Args::page(),
						'per_page' => Args::per_page( 20 ),
						'provider' => Args::choice( array_merge( array( '' ), ExternalProvider::slugs() ), '', __( 'Provider filter.', 'rooster-lms' ) ),
						'state'    => Args::choice( array( '', 'listed', 'gone' ), '', __( 'State filter.', 'rooster-lms' ) ),
					),
				),
			)
		);
		$this->route(
			'/courses/(?P<id>\d+)/external',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'catalogue_reader' ),
					'args'                => array( 'id' => $id ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'save' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array_merge( array( 'id' => $id ), self::fields() ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'remove' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array( 'id' => $id ),
				),
			)
		);
		$this->route(
			'/external-courses/(?P<id>\d+)/go',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'go' ),
					'permission_callback' => array( $this, 'catalogue_reader' ),
					'args'                => array( 'id' => $id ),
				),
			)
		);
	}

	public function can_list( \WP_REST_Request $request ) {
		unset( $request );
		return $this->can( 'edit_rooster_courses' );
	}

	public function index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$per_page = max( 1, self::int( $request, 'per_page' ) );
				$user     = get_current_user_id();
				$only     = Users::can( $user, 'edit_others_rooster_courses' ) ? null : Services::external_courses()->editable_ids( $user );
				$page     = Services::external_courses()->repo()->page(
					max( 1, self::int( $request, 'page' ) ),
					$per_page,
					ExternalProvider::from_slug( self::str( $request, 'provider' ) ),
					ExternalState::from_slug( self::str( $request, 'state' ) ),
					$only
				);
				$rows     = array();
				foreach ( $page['rows'] as $row ) {
					$provider = ExternalProvider::tryFrom( (int) $row['provider'] ) ?? ExternalProvider::OTHER;
					$state    = ExternalState::tryFrom( (int) $row['state'] ) ?? ExternalState::LISTED;
					$rows[]   = array(
						'course_id' => (int) $row['course_id'],
						'post_id'   => (int) $row['home_post_id'],
						'title'     => (string) ( $row['post_title'] ?? '' ),
						'provider'  => $provider->slug(),
						'ref'       => (string) $row['ref'],
						'state'     => $state->slug(),
						'clicks'    => (int) $row['clicks'],
						'synced_at' => null === $row['synced_at'] ? null : (string) $row['synced_at'],
					);
				}
				return self::paged( array( 'items' => $rows ), $page['total'], $per_page );
			}
		);
	}

	public function show( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$id      = self::int( $request, 'id' );
				$service = Services::external_courses();
				$row     = $service->get( $id );
				$editor  = $service->can_edit( $id, self::user() );
				if ( null === $row || ( ! $editor && ! Services::gate()->can_view_course( self::user(), $id )->allowed ) ) {
					return Errors::not_found();
				}
				return $service->shape( $row, $lang, $editor );
			}
		);
	}

	public function save( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$id      = self::int( $request, 'id' );
				$service = Services::external_courses();
				$denied  = self::denied( $id );
				if ( null !== $denied ) {
					return $denied;
				}
				$fields = array();
				foreach ( array_keys( self::fields() ) as $key ) {
					if ( $request->has_param( $key ) ) {
						$fields[ $key ] = $request->get_param( $key );
					}
				}
				$row = $service->save( $id, $fields, Actor::admin( self::user() ), $lang );
				return $service->shape( $row, $lang, true );
			}
		);
	}

	public function remove( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$id     = self::int( $request, 'id' );
				$denied = self::denied( $id );
				if ( null !== $denied ) {
					return $denied;
				}
				return array(
					'course_id' => $id,
					'removed'   => Services::external_courses()->remove( $id, Actor::admin( self::user() ) ),
				);
			}
		);
	}

	public function go( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$link = Services::external_courses()->click( self::int( $request, 'id' ), self::user() );
				if ( null === $link ) {
					return Errors::not_found();
				}
				$response = new \WP_REST_Response( null, 302 );
				$response->header( 'Location', $link );
				$response->header( 'Cache-Control', 'no-store, private, max-age=0' );
				$response->header( 'X-Robots-Tag', 'noindex, nofollow' );
				return $response;
			}
		);
	}

	private static function denied( int $id ): ?\WP_Error {
		if ( null === Services::course_repo()->get( $id ) ) {
			return Errors::not_found();
		}
		if ( Services::external_courses()->can_edit( $id, self::user() ) ) {
			return null;
		}
		return Services::gate()->can_view_course( self::user(), $id )->allowed ? Errors::forbidden() : Errors::not_found();
	}
}
