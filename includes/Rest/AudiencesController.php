<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\Audience;

defined( 'ABSPATH' ) || exit;

final class AudiencesController extends Controller {

	public const MAX_SET = 500;

	public function register_routes(): void {
		$roles = Args::id_set( __( 'Job roles of the audience.', 'rooster-lms' ), self::MAX_SET );
		$this->route(
			'/audiences',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array( 'lang' => Args::lang() ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'name'         => Args::name( true ),
						'names'        => Args::names(),
						'slug'         => Args::slug(),
						'job_role_ids' => $roles,
						'lang'         => Args::lang(),
					),
				),
			)
		);
		$patch_roles = $roles;
		unset( $patch_roles['default'] );
		$this->route(
			'/audiences/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'id'           => Args::id( __( 'Audience ID.', 'rooster-lms' ) ),
						'name'         => Args::name( false ),
						'names'        => Args::names(),
						'job_role_ids' => $patch_roles,
						'confirm'      => Args::confirm(),
						'lang'         => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'id'      => Args::id( __( 'Audience ID.', 'rooster-lms' ) ),
						'confirm' => Args::confirm(),
						'lang'    => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/courses/(?P<id>\d+)/audiences',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'course_index' ),
					'permission_callback' => array( $this, 'can_edit_course' ),
					'args'                => array(
						'id'   => Args::id( __( 'Canonical course ID.', 'rooster-lms' ) ),
						'lang' => Args::lang(),
					),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'course_update' ),
					'permission_callback' => array( $this, 'can_edit_course' ),
					'args'                => array(
						'id'           => Args::id( __( 'Canonical course ID.', 'rooster-lms' ) ),
						'audience_ids' => Args::id_set( __( 'The complete set of audiences of the course.', 'rooster-lms' ), self::MAX_SET, true ),
						'confirm'      => Args::confirm(),
						'lang'         => Args::lang(),
					),
				),
			)
		);
	}

	public function can_manage( \WP_REST_Request $request ) {
		unset( $request );
		return $this->can( 'rooster_lms_manage_orgs' );
	}

	public function can_edit_course( \WP_REST_Request $request ) {
		if ( self::user() <= 0 ) {
			return Errors::not_logged_in();
		}
		if ( current_user_can( 'rooster_lms_manage_orgs' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			return true;
		}
		$course = Services::course_repo()->get( self::int( $request, 'id' ) );
		return null !== $course && $course->home_post_id > 0 && current_user_can( 'edit_post', $course->home_post_id ) ? true : Errors::forbidden();
	}

	public function index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ): array {
				return array( 'items' => self::shapes( Services::audience_repo()->all(), $lang ) );
			}
		);
	}

	public function create( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$actor           = self::site_actor();
				list( , $names ) = Translations::split( self::str( $request, 'name' ), self::names( $request ) );
				$audience        = Services::audiences()->create( self::str( $request, 'name' ), self::str( $request, 'slug' ), array_map( 'intval', self::values( $request, 'job_role_ids' ) ), $actor );
				Translations::save( TextObject::AUDIENCE, $audience->id, $names, $actor );
				return new \WP_REST_Response( self::shapes( array( $audience ), $lang )[0], 201 );
			}
		);
	}

	public function update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$id  = self::int( $request, 'id' );
				$old = Services::audience_repo()->get_many( array( $id ) )[ $id ] ?? null;
				if ( null === $old ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$actor                = self::site_actor();
				list( $name, $names ) = Translations::split( $request->has_param( 'name' ) ? self::str( $request, 'name' ) : null, self::names( $request ) );
				$name                 = $name ?? $old->name;
				$roles                = $request->has_param( 'job_role_ids' ) ? array_map( 'intval', self::values( $request, 'job_role_ids' ) ) : $old->job_role_ids;
				Translations::save( TextObject::AUDIENCE, $id, $names, $actor );
				$result = Services::audiences()->update( $id, $name, $roles, $actor, self::str( $request, 'confirm' ) );
				Services::audience_repo()->forget();
				$fresh = Services::audience_repo()->get_many( array( $id ) )[ $id ] ?? $old;
				return self::change( $result, array( 'item' => self::shapes( array( $fresh ), $lang )[0] ) );
			}
		);
	}

	public function delete( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$id = self::int( $request, 'id' );
				return self::change(
					Services::audiences()->delete( $id, self::site_actor(), self::str( $request, 'confirm' ) ),
					array( 'id' => $id )
				);
			}
		);
	}

	public function course_index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$id = self::int( $request, 'id' );
				if ( null === Services::course_repo()->get( $id ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				return array(
					'course_id'    => $id,
					'audience_ids' => array_values( Services::audience_repo()->for_courses( array( $id ) )[ $id ] ?? array() ),
				);
			}
		);
	}

	public function course_update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$id = self::int( $request, 'id' );
				$result = Services::audiences()->set_course_audiences( $id, array_map( 'intval', self::values( $request, 'audience_ids' ) ), self::site_actor(), self::str( $request, 'confirm' ) );
				Services::audience_repo()->forget();
				return self::change(
					$result,
					array(
						'course_id'    => $id,
						'audience_ids' => array_values( Services::audience_repo()->for_courses( array( $id ) )[ $id ] ?? array() ),
					)
				);
			}
		);
	}

	private static function shapes( array $audiences, string $lang ): array {
		$names = Translations::of( TextObject::AUDIENCE, array_map( static fn( Audience $a ): int => $a->id, $audiences ) );
		$out   = array();
		foreach ( $audiences as $audience ) {
			$out[] = Presenter::audience( $audience, $names[ $audience->id ] ?? array(), $lang );
		}
		return $out;
	}

	private static function names( \WP_REST_Request $request ): array {
		$names = $request->get_param( 'names' );
		return is_array( $names ) ? Args::sanitize_names( $names ) : array();
	}
}
