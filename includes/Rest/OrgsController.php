<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\OrgDissolution;
use RoosterLMS\Orgs\OrgListQuery;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\OrgStatus;

defined( 'ABSPATH' ) || exit;

final class OrgsController extends Controller {

	public function register_routes(): void {
		$org = Args::id( __( 'Organisation ID.', 'rooster-lms' ) );
		$this->route(
			'/orgs',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'page'        => Args::page(),
						'per_page'    => Args::per_page( 20 ),
						'search'      => Args::search(),
						'with_counts' => Args::boolean( __( 'Also give the current members of each organisation the user manages.', 'rooster-lms' ), false ),
						'external_id' => self::external_id_arg( __( 'Only the organisation with this business ID.', 'rooster-lms' ), false ),
						'lang'        => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'site_wide' ),
					'args'                => array(
						'name'        => Args::schema(
							array(
								'description' => __( 'Name of the new organisation.', 'rooster-lms' ),
								'type'        => 'string',
								'minLength'   => 1,
								'maxLength'   => 190,
								'required'    => true,
							)
						),
						'external_id' => self::external_id_arg( __( 'Business ID shared with a remote system. When an organisation already has it, that organisation is returned unchanged (200, created false).', 'rooster-lms' ), false ),
						'names'       => array_merge( Args::names(), array( 'default' => array() ) ),
						'text_lang'   => array_merge( Args::lang(), array( 'description' => __( 'Language the name is written in (another language than the default: it keeps that text as its translation).', 'rooster-lms' ) ) ),
						'parent_id'   => Args::optional_id( __( 'Parent organisation (a hotel chain), or 0.', 'rooster-lms' ) ),
						'language'    => Args::schema(
							array(
								'description' => __( 'Language of the organisation\'s e-mails (BCP 47); empty for the site\'s.', 'rooster-lms' ),
								'type'        => 'string',
								'maxLength'   => 35,
								'default'     => '',
							)
						),
						'lang'        => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/orgs/(?P<org>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'site_wide' ),
					'args'                => array(
						'org'  => $org,
						'lang' => Args::lang(),
					),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'site_wide' ),
					'args'                => array(
						'org'         => $org,
						'status'      => Args::schema(
							array(
								'description' => __( 'active or archived; absent = unchanged.', 'rooster-lms' ),
								'type'        => 'string',
								'enum'        => array( 'active', 'archived' ),
							)
						),
						'external_id' => self::external_id_arg( __( 'Business ID; empty clears it; absent = unchanged.', 'rooster-lms' ), false, false ),
						'lang'        => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/orgs/external/(?P<external_id>[A-Za-z0-9._:-]{1,64})',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show_external' ),
					'permission_callback' => array( $this, 'site_wide' ),
					'args'                => array(
						'external_id' => self::external_id_arg( __( 'Business ID.', 'rooster-lms' ), true ),
						'lang'        => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/orgs/(?P<org>\d+)/dissolution',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'dissolution' ),
					'permission_callback' => array( $this, 'site_wide' ),
					'args'                => array(
						'org'  => $org,
						'lang' => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'dissolve' ),
					'permission_callback' => array( $this, 'site_wide' ),
					'args'                => array(
						'org'             => $org,
						'confirm_name'    => Args::schema(
							array(
								'description' => __( 'The organisation\'s name, typed to confirm.', 'rooster-lms' ),
								'type'        => 'string',
								'maxLength'   => 190,
								'required'    => true,
							)
						),
						'delete_accounts' => Args::boolean( __( 'Also delete the learner accounts that belong to no other organisation and hold nothing else (needs the delete_users capability).', 'rooster-lms' ), false ),
						'lang'            => Args::lang(),
					),
				),
			)
		);
	}

	public function site_wide( \WP_REST_Request $request ) {
		unset( $request );
		return $this->can( 'rooster_lms_manage_orgs' );
	}

	private static function external_id_arg( string $description, bool $required, bool $defaulted = true ): array {
		$arg = array(
			'description' => $description,
			'type'        => 'string',
			'maxLength'   => 64,
			'pattern'     => $required ? '^[A-Za-z0-9._:-]{1,64}$' : '^[A-Za-z0-9._:-]*$',
		);
		if ( $required ) {
			$arg['required'] = true;
		} elseif ( $defaulted ) {
			$arg['default'] = '';
		}
		return Args::schema( $arg );
	}

	public function index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$scope    = OrgScope::for_user( self::user() );
				$per_page = self::int( $request, 'per_page' );
				$result   = Services::org_repo()->page( $scope, new OrgListQuery( self::str( $request, 'search' ), null, self::int( $request, 'page' ), $per_page, self::str( $request, 'external_id' ), $lang ) );
				$counts   = array();
				if ( $scope->is_site_wide() ) {
					$ids    = array_map( static fn( Org $org ): int => $org->id, $result['rows'] );
					$counts = Services::member_repo()->counts_for_orgs( $scope, $ids );
					$names  = Translations::of( TextObject::ORG, $ids );
					$items  = array();
					foreach ( $result['rows'] as $org ) {
						$items[] = Presenter::org_record( $org, $scope->roles_in( $org->id ), $names[ $org->id ] ?? array(), $lang, $counts[ $org->id ] ?? 0 );
					}
					return self::paged(
						array(
							'items' => $items,
							'total' => $result['total'],
							'pages' => self::pages( $result['total'], $per_page ),
						),
						$result['total'],
						$per_page
					);
				}
				if ( true === $request->get_param( 'with_counts' ) ) {
					$managed = array();
					foreach ( $result['rows'] as $org ) {
						if ( $scope->can_manage( $org->id ) ) {
							$managed[] = $org->id;
						}
					}
					$counts = Services::member_repo()->counts_for_orgs( $scope, $managed );
				}
				$items = array();
				foreach ( $result['rows'] as $org ) {
					$item = Presenter::org( $org, $scope->roles_in( $org->id ) );
					if ( isset( $counts[ $org->id ] ) ) {
						$item['members'] = $counts[ $org->id ];
					}
					$items[] = $item;
				}
				return self::paged(
					array(
						'items' => $items,
						'total' => $result['total'],
						'pages' => self::pages( $result['total'], $per_page ),
					),
					$result['total'],
					$per_page
				);
			}
		);
	}

	public function create( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$external = self::str( $request, 'external_id' );
				$existing = Services::org_repo()->find_by_external_id( $external );
				if ( null !== $existing ) {
					return self::created( $existing, $lang, false );
				}
				$names                = $request->get_param( 'names' );
				list( $name, $names ) = Translations::split( sanitize_text_field( self::str( $request, 'name' ) ), is_array( $names ) ? Args::sanitize_names( $names ) : array() );
				$actor                = self::site_actor();
				try {
					$org = Transaction::run(
						static function () use ( $request, $name, $names, $external, $actor ): Org {
							$org = Services::orgs()->create( (string) $name, '', $actor, $external, self::int( $request, 'parent_id' ), self::str( $request, 'language' ) );
							Translations::save( TextObject::ORG, $org->id, $names, $actor );
							return $org;
						}
					);
				} catch ( DomainError $e ) {
					$winner = ErrorCode::EXTERNAL_ID_TAKEN === $e->error ? Services::org_repo()->find_by_external_id( $external ) : null;
					if ( null === $winner ) {
						throw $e;
					}
					return self::created( $winner, $lang, false );
				}
				Services::strings()->created_in( TextObject::ORG, $org->id, $org->name, self::str( $request, 'text_lang' ), $actor );
				return self::created( $org, $lang, true );
			}
		);
	}

	public function show( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$org = Services::org_repo()->get( self::int( $request, 'org' ) );
				return null === $org ? Errors::not_found() : self::record( $org, $lang );
			}
		);
	}

	public function show_external( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$org = Services::org_repo()->find_by_external_id( self::str( $request, 'external_id' ) );
				return null === $org ? Errors::not_found() : self::record( $org, $lang );
			}
		);
	}

	public function update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): array {
				$org_id   = self::int( $request, 'org' );
				$status   = self::str( $request, 'status' );
				$external = $request->get_param( 'external_id' );
				$actor    = self::site_actor();
				$org      = Transaction::run(
					static function () use ( $org_id, $status, $external, $actor ): Org {
						$org = Services::org_repo()->get( $org_id );
						if ( null === $org ) {
							DomainError::raise( ErrorCode::NOT_FOUND );
						}
						if ( '' !== $status ) {
							$org = Services::orgs()->set_status( $org_id, 'archived' === $status ? OrgStatus::ARCHIVED : OrgStatus::ACTIVE, $actor );
						}
						if ( is_string( $external ) ) {
							$org = Services::orgs()->set_external_id( $org_id, $external, $actor );
						}
						return $org;
					}
				);
				return self::record( $org, $lang );
			}
		);
	}

	private static function record( Org $org, string $lang ): array {
		$scope  = OrgScope::for_user( self::user() );
		$names  = Translations::of( TextObject::ORG, array( $org->id ) );
		$counts = Services::member_repo()->counts_for_orgs( $scope, array( $org->id ) );
		return Presenter::org_record( $org, $scope->roles_in( $org->id ), $names[ $org->id ] ?? array(), $lang, $counts[ $org->id ] ?? 0 );
	}

	private static function created( Org $org, string $lang, bool $created ): \WP_REST_Response {
		return new \WP_REST_Response( self::record( $org, $lang ) + array( 'created' => $created ), $created ? 201 : 200 );
	}

	public function dissolution( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				return self::no_store( ( new OrgDissolution() )->summary( self::int( $request, 'org' ), self::site_actor() ) );
			}
		);
	}

	public function dissolve( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$run = ( new OrgDissolution() )->start( self::int( $request, 'org' ), self::str( $request, 'confirm_name' ), true === $request->get_param( 'delete_accounts' ), self::site_actor() );
				return self::no_store( array( 'run_id' => $run->id ), 202 );
			}
		);
	}
}
