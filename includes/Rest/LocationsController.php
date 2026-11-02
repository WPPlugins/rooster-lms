<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\Location;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class LocationsController extends Controller {

	public const MAX_SET = 500;

	public function register_routes(): void {
		$org = Args::id( __( 'Organisation ID.', 'rooster-lms' ) );
		$this->route(
			'/orgs/(?P<org>\d+)/locations',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_read' ),
					'args'                => array(
						'org'      => $org,
						'archived' => Args::boolean( __( 'Include archived locations (managers).', 'rooster-lms' ), false ),
						'lang'     => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'org'       => $org,
						'name'      => Args::name( true ),
						'names'     => Args::names(),
						'address'   => self::address_arg( '' ),
						'text_lang' => self::text_lang_arg(),
						'lang'      => Args::lang(),
					),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'order' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'org'  => $org,
						'ids'  => Args::ordered_ids( __( 'Every active location of the organisation exactly once, in the new order.', 'rooster-lms' ), self::MAX_SET ),
						'lang' => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/orgs/(?P<org>\d+)/locations/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_manage_location' ),
					'args'                => array(
						'org'       => $org,
						'id'        => Args::id( __( 'Location ID.', 'rooster-lms' ) ),
						'name'      => array_merge( Args::name( false ), array( 'minLength' => 0 ) ),
						'names'     => Args::names(),
						'address'   => self::address_arg( null ),
						'text_lang' => self::text_lang_arg(),
						'lang'      => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete' ),
					'permission_callback' => array( $this, 'can_manage_location' ),
					'args'                => array(
						'org'  => $org,
						'id'   => Args::id( __( 'Location ID.', 'rooster-lms' ) ),
						'lang' => Args::lang(),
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

	public function can_manage_location( \WP_REST_Request $request ) {
		$allowed = $this->can_manage( $request );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$location = Services::location_repo()->get( self::int( $request, 'id' ) );
		return null !== $location && self::int( $request, 'org' ) === $location->org_id ? true : Errors::not_found();
	}

	public function index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ): array {
				$org       = self::int( $request, 'org' );
				$archived  = (bool) $request->get_param( 'archived' ) && current_user_can( 'rooster_lms_manage_org', $org ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- organisation meta capability (Core\Capabilities::map_org_caps()).
				$scope     = OrgScope::for_user( self::user() );
				$locations = self::scoped( $org, Services::location_repo()->for_org( $org, $archived ), $scope->unit_scope( $org, OrgScope::REPORT_MASK ), $scope );
				$locations = array_values( array_filter( $locations, static fn( $l ): bool => ! \RoosterLMS\Orgs\ApparentRoot::is_above( $org, $l->id ) ) );
				return array( 'items' => self::shapes( $locations, $lang ) );
			}
		);
	}

	private static function scoped( int $org, array $locations, ?array $units, OrgScope $scope ): array {
		if ( null === $units ) {
			return array_values( $locations );
		}
		$scope->prime_units( $units );
		$tops = array();
		foreach ( $units as $unit_id ) {
			$chain = $scope->chain( (int) $unit_id );
			foreach ( array_slice( $chain, 1 ) as $id ) {
				if ( ! \RoosterLMS\Orgs\ApparentRoot::is_above( $org, (int) $id ) ) {
					$tops[ (int) $id ] = true;
					break;
				}
			}
		}
		$out = array_values( array_filter( $locations, static fn( Location $l ): bool => isset( $tops[ $l->id ] ) ) );
		foreach ( $out as $location ) {
			unset( $tops[ $location->id ] );
		}
		foreach ( Services::location_repo()->get_many( array_keys( $tops ) ) as $location ) {
			if ( $location->org_id === $org && $location->is_active() ) {
				$out[] = $location;
			}
		}
		return $out;
	}

	public function create( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$actor           = self::org_actor();
				list( , $names ) = Translations::split( self::str( $request, 'name' ), self::names( $request ) );
				$location        = Services::locations()->create( self::int( $request, 'org' ), self::str( $request, 'name' ), $actor, self::str( $request, 'address' ) );
				Translations::save( TextObject::LOCATION, $location->id, $names, $actor );
				$text_lang = self::str( $request, 'text_lang' );
				Services::strings()->created_in( TextObject::LOCATION, $location->id, $location->name, $text_lang, $actor );
				Services::strings()->created_in( TextObject::LOCATION, $location->id, $location->address, $text_lang, $actor, 'address' );
				return new \WP_REST_Response( self::shapes( array( $location ), $lang )[0], 201 );
			}
		);
	}

	public function order( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): array {
				$org = self::int( $request, 'org' );
				Services::locations()->reorder( $org, array_map( 'intval', self::values( $request, 'ids' ) ), self::org_actor() );
				Services::location_repo()->forget();
				return array( 'items' => self::shapes( Services::location_repo()->for_org( $org ), $lang ) );
			}
		);
	}

	public function update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): array {
				$id        = self::int( $request, 'id' );
				$actor     = self::org_actor();
				$given     = $request->has_param( 'name' ) ? self::str( $request, 'name' ) : null;
				$location  = Services::location_repo()->get( $id );
				$address   = is_string( $request->get_param( 'address' ) ) ? self::str( $request, 'address' ) : null;
				$text_lang = self::str( $request, 'text_lang' );
				if ( null !== $location && ! Strings::writes_stored( $text_lang ) ) {
					self::translate( $location, $given, $address, $text_lang, $actor );
					Translations::save( TextObject::LOCATION, $id, self::names( $request ), $actor );
					Services::location_repo()->forget();
					$location = Services::location_repo()->get( $id );
					return self::shapes( null === $location ? array() : array( $location ), $lang )[0] ?? array();
				}
				list( $name, $names ) = Translations::split( $given, self::names( $request ) );
				if ( null !== $name || ( null !== $address && null !== $location ) ) {
					$location = Services::locations()->rename( $id, $name ?? (string) $location?->name, $actor, $address );
				}
				Translations::save( TextObject::LOCATION, $id, $names, $actor );
				return self::shapes( null === $location ? array() : array( $location ), $lang )[0] ?? array();
			}
		);
	}

	public function delete( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				return array(
					'outcome'         => 'archived',
					'members_cleared' => Services::locations()->archive( self::int( $request, 'id' ), self::org_actor() ),
				);
			}
		);
	}

	private static function translate( Location $location, ?string $name, ?string $address, string $lang, \RoosterLMS\Domain\Actor $actor ): void {
		$strings = Services::strings();
		if ( null !== $name ) {
			$strings->save_translation( TextObject::LOCATION, $location->id, $location->name, $lang, $name, $actor );
		}
		if ( null === $address ) {
			return;
		}
		if ( '' === trim( $location->address ) && '' !== trim( $address ) ) {
			$location = Services::locations()->rename( $location->id, $location->name, $actor, $address );
			$strings->created_in( TextObject::LOCATION, $location->id, $location->address, $lang, $actor, 'address' );
			return;
		}
		$strings->save_translation( TextObject::LOCATION, $location->id, $location->address, $lang, $address, $actor, 'address' );
	}

	private static function text_lang_arg(): array {
		return array_merge(
			Args::lang(),
			array( 'description' => __( 'Language the name and address are written in (empty or the default language: the stored values; another language: its translations).', 'rooster-lms' ) )
		);
	}

	private static function address_arg( ?string $default_value ): array {
		return array(
			'description'       => __( 'Address of the location (one line).', 'rooster-lms' ),
			'type'              => null === $default_value ? array( 'string', 'null' ) : 'string',
			'maxLength'         => 255,
			'default'           => $default_value,
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => array( self::class, 'sanitize_address' ),
		);
	}

	public static function sanitize_address( $value ): ?string {
		return null === $value ? null : Args::sanitize_text( $value );
	}

	private static function shapes( array $locations, string $lang ): array {
		$names     = Translations::of( TextObject::LOCATION, array_map( static fn( Location $l ): int => $l->id, $locations ) );
		$addresses = array();
		foreach ( $locations as $location ) {
			$addresses[ $location->id ] = $location->address;
		}
		$addresses = Services::strings()->translate_many( TextObject::LOCATION, $addresses, $lang, 'address' );
		$out       = array();
		foreach ( $locations as $location ) {
			$out[] = Presenter::location( $location, $names[ $location->id ] ?? array(), $lang, $addresses[ $location->id ] ?? $location->address );
		}
		return $out;
	}

	private static function names( \WP_REST_Request $request ): array {
		$names = $request->get_param( 'names' );
		return is_array( $names ) ? Args::sanitize_names( $names ) : array();
	}
}
