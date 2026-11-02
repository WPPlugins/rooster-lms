<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Strings;
use RoosterLMS\Persons\GroupState;
use RoosterLMS\Persons\PersonCaps;
use RoosterLMS\Persons\PersonGroup;
use RoosterLMS\Persons\PersonRepository;
use RoosterLMS\Persons\PersonTarget;

defined( 'ABSPATH' ) || exit;

final class PersonGroupsController extends PersonsBase {

	public static function owner_slugs(): array {
		return array_merge( array( 'site' ), array_map( static fn( PersonTarget $t ): string => $t->slug(), PersonTarget::owners() ) );
	}

	public static function owner_type( string $slug ): int {
		if ( 'site' === $slug ) {
			return PersonTarget::SITE_OWNER;
		}
		$type = PersonTarget::from_slug( $slug );
		return null !== $type && $type->can_own() ? $type->value : -1;
	}

	public function register_routes(): void {
		$id     = Args::id( __( 'Committee ID.', 'rooster-lms' ) );
		$states = array_map( static fn( GroupState $s ): string => $s->slug(), GroupState::cases() );
		$this->route(
			'/person-groups',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_pick' ),
					'args'                => array(
						'owner_type' => Args::choice( array_merge( array( '' ), self::owner_slugs() ), '', __( 'Owner type filter (site, org, org_unit, course, category; empty for any).', 'rooster-lms' ) ),
						'owner_id'   => Args::optional_id( __( 'Owner filter (with owner_type; 0 = any).', 'rooster-lms' ) ),
						'type'       => Args::optional_id( __( 'Committee type filter (0 = any).', 'rooster-lms' ) ),
						'state'      => self::state( $states, '', __( 'State filter (active, hidden, archived; empty for active and hidden).', 'rooster-lms' ) ),
						'search'     => Args::search(),
						'ids'        => Args::id_set( __( 'Only these committees, in this order.', 'rooster-lms' ), 100 ),
						'page'       => Args::page(),
						'per_page'   => Args::page_size( 50, 100 ),
						'lang'       => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'can_create' ),
					'args'                => self::fields( false ) + array(
						'text_lang' => self::text_lang(),
						'lang'      => Args::lang(),
					),
				),
				'schema' => self::schema_of( 'person-group' ),
			)
		);
		$this->route(
			'/person-groups/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array(
						'id'   => $id,
						'lang' => Args::lang(),
					),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array( 'id' => $id ) + self::fields( true ) + array(
						'names'     => self::field_names(
							array(
								'name' => 190,
								'html' => \RoosterLMS\Persons\GroupService::HTML_MAX,
							)
						),
						'text_lang' => self::text_lang(),
						'lang'      => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array(
						'id'   => $id,
						'lang' => Args::lang(),
					),
				),
				'schema' => self::schema_of( 'person-group' ),
			)
		);
		$this->route(
			'/person-groups/(?P<id>\d+)/members',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'members' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array(
						'id'      => $id,
						'members' => self::rows( false ),
						'expect'  => self::expect(),
						'lang'    => Args::lang(),
					),
				),
				'schema' => self::schema_of( 'person-links-set' ),
			)
		);
	}

	private static function fields( bool $patch ): array {
		$states = array_map( static fn( GroupState $s ): string => $s->slug(), GroupState::cases() );
		$owner  = Args::schema(
			array(
				'description' => __( 'Owner type: site, org, org_unit, course or category.', 'rooster-lms' ),
				'type'        => $patch ? array( 'string', 'null' ) : 'string',
				'enum'        => $patch ? array_merge( self::owner_slugs(), array( null ) ) : self::owner_slugs(),
			)
		);
		if ( $patch ) {
			$owner['default'] = null;
		} else {
			$owner['required'] = true;
		}
		return array(
			'name'       => self::text( __( 'Name.', 'rooster-lms' ), 190, $patch ? null : true ),
			'slug'       => Args::schema(
				array(
					'description' => __( 'Slug (a-z, 0-9, hyphens); empty to derive it from the name.', 'rooster-lms' ),
					'type'        => $patch ? array( 'string', 'null' ) : 'string',
					'maxLength'   => 60,
					'pattern'     => '^[a-z0-9-]*$',
					'default'     => $patch ? null : '',
				)
			),
			'type_id'    => self::optional_ref( __( 'Committee type (0 = none).', 'rooster-lms' ), $patch ),
			'owner_type' => $owner,
			'owner_id'   => self::optional_ref( __( 'Owner (0 for the site).', 'rooster-lms' ), $patch ),
			'page_id'    => self::optional_ref( __( 'The page that shows the committee (0 = none).', 'rooster-lms' ), $patch ),
			'html'       => Args::schema(
				array(
					'description'       => __( 'Description in text_lang (HTML).', 'rooster-lms' ),
					'type'              => $patch ? array( 'string', 'null' ) : 'string',
					'maxLength'         => \RoosterLMS\Persons\GroupService::HTML_MAX,
					'default'           => $patch ? null : '',
					'validate_callback' => 'rest_validate_request_arg',
					'sanitize_callback' => static fn( $value ) => is_string( $value ) ? wp_kses_post( $value ) : null,
				)
			),
			'state'      => self::state( $states, $patch ? null : 'active', __( 'State: active, hidden or archived.', 'rooster-lms' ) ),
			'position'   => Args::schema(
				array(
					'description' => __( 'Order among the owner\'s committees (PATCH; empty = unchanged; a new one goes last).', 'rooster-lms' ),
					'type'        => array( 'integer', 'null' ),
					'minimum'     => 0,
					'default'     => null,
				)
			),
		);
	}

	public function can_create( \WP_REST_Request $request ) {
		$type = self::owner_type( self::str( $request, 'owner_type' ) );
		return $type < 0 ? $this->can( 'do_not_allow' ) : $this->can( 'rooster_lms_create_person_group', $type, max( 0, self::int( $request, 'owner_id' ) ) );
	}

	public function can_edit( \WP_REST_Request $request ) {
		return $this->object_can( self::group_exists( $request ), 'rooster_lms_edit_person_group', self::int( $request, 'id' ) );
	}

	public function index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				global $wpdb;
				$where = SqlPart::of( '' );
				$owner = self::str( $request, 'owner_type' );
				if ( '' !== $owner ) {
					$type   = self::owner_type( $owner );
					$where = $where->add( SqlPart::of( ' AND g.owner_type = %d', $type ) );
					if ( PersonTarget::SITE_OWNER === $type ) {
						$where = $where->add( ' AND g.owner_id = 0' );
					} elseif ( self::int( $request, 'owner_id' ) > 0 ) {
						$where = $where->add( SqlPart::of( ' AND g.owner_id = %d', self::int( $request, 'owner_id' ) ) );
					}
				}
				if ( self::int( $request, 'type' ) > 0 ) {
					$where = $where->add( SqlPart::of( ' AND g.type_id = %d', self::int( $request, 'type' ) ) );
				}
				$state  = GroupState::from_slug( self::str( $request, 'state' ) );
				$where = $where->add( null !== $state ? SqlPart::of( ' AND g.state = %d', $state->value ) : SqlPart::and_in( 'g.state', array( GroupState::ACTIVE->value, GroupState::HIDDEN->value ) ) );
				$search = trim( self::str( $request, 'search' ) );
				if ( '' !== $search ) {
					$like   = '%' . $wpdb->esc_like( $search ) . '%';
					$where = $where->add( SqlPart::of( ' AND ( g.name LIKE %s OR g.slug LIKE %s )', $like, $like ) );
				}
				$ids = PersonRepository::ids( self::values( $request, 'ids' ) );
				if ( array() !== $ids ) {
					$where = $where->add( SqlPart::and_in( 'g.id', $ids ) );
				}
				if ( ! current_user_can( PersonCaps::SITE_CAP ) ) {
					$where = $where->add( \RoosterLMS\Persons\Sql::managed_groups_where( self::user() ) );
				}
				$per_page = max( 1, min( 100, self::int( $request, 'per_page' ) ) );
				$page     = max( 1, self::int( $request, 'page' ) );
				$order    = array() !== $ids ? SqlPart::of( 'FIELD(g.id, ' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids ) : SqlPart::of( 'g.owner_type, g.owner_id, g.position, g.id' );
				$rows     = Db::rows( SqlPart::of( 'SELECT g.* FROM %i g WHERE 1 = 1', Db::table( 'person_groups' ) )->add( $where->add( SqlPart::of( ' ORDER BY ' )->add( $order ) ) )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $per_page, ( $page - 1 ) * $per_page ) ) );
				$total    = 1 === $page && count( $rows ) < $per_page ? count( $rows ) : (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM %i g WHERE 1 = 1', Db::table( 'person_groups' ) )->add( $where ) );
				$groups   = array_map( static fn( array $row ): PersonGroup => PersonGroup::from_row( $row ), $rows );
				$response = self::paged(
					array(
						'groups' => PersonShapes::groups( $groups, $lang ),
						'total'  => $total,
					),
					$total,
					$per_page
				);
				$response->header( 'Cache-Control', 'no-store, private, max-age=0' );
				return $response;
			}
		);
	}

	public function create( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$group = Services::person_groups()->create( self::data( $request ), PersonShapes::actor(), self::str( $request, 'text_lang' ) );
				return self::no_store( PersonShapes::group( $group, $lang ), 201 );
			}
		);
	}

	public function show( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$group = Services::person_repo()->group( self::int( $request, 'id' ) );
				if ( null === $group ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				return self::no_store( PersonShapes::group( $group, $lang ) );
			}
		);
	}

	public function update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$id        = self::int( $request, 'id' );
				$text_lang = self::str( $request, 'text_lang' );
				$patch     = self::data( $request );
				$names     = $request->get_param( 'names' );
				$names     = is_array( $names ) ? $names : array();
				$default   = Names::default_language();
				foreach ( $names as $code => $fields ) {
					if ( Language::normalize( (string) $code ) === $default && is_array( $fields ) && Strings::writes_stored( $text_lang ) ) {
						foreach ( array( 'name', 'html' ) as $field ) {
							if ( ! array_key_exists( $field, $patch ) && isset( $fields[ $field ] ) && is_string( $fields[ $field ] ) ) {
								$patch[ $field ] = $fields[ $field ];
							}
						}
						unset( $names[ $code ] );
					}
				}
				$actor = PersonShapes::actor();
				$group = Services::person_groups()->update( $id, $patch, $actor, $text_lang );
				foreach ( $names as $code => $fields ) {
					$code = Language::normalize( (string) $code );
					if ( '' === $code || ! is_array( $fields ) ) {
						continue;
					}
					$parts = array_intersect_key( $fields, array_flip( array( 'name', 'html' ) ) );
					if ( array() !== $parts ) {
						$group = Services::person_groups()->update( $id, array_map( 'strval', $parts ), $actor, $code );
					}
				}
				return self::no_store( PersonShapes::group( $group, $lang ) );
			}
		);
	}

	public function delete( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$id = self::int( $request, 'id' );
				return self::no_store(
					array(
						'deleted'     => true,
						'id'          => $id,
						'memberships' => Services::person_groups()->delete( $id, PersonShapes::actor() ),
					)
				);
			}
		);
	}

	public function members( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$id = self::int( $request, 'id' );
				$of = array(
					'target_type' => PersonTarget::COMMITTEE->slug(),
					'target_id'   => $id,
				);
				try {
					$set = Services::person_links()->replace_for_target( PersonTarget::COMMITTEE, $id, self::values( $request, 'members' ), PersonShapes::actor(), self::str( $request, 'expect' ) );
				} catch ( DomainError $e ) {
					if ( ErrorCode::CONFLICT === $e->error ) {
						return PersonShapes::conflict( $e, $lang, $of );
					}
					throw $e;
				}
				return self::no_store( PersonShapes::set( $set, $lang, $of ) );
			}
		);
	}

	private static function data( \WP_REST_Request $request ): array {
		$out = array();
		foreach ( array_keys( self::fields( false ) ) as $key ) {
			$value = $request->get_param( $key );
			if ( null !== $value ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}
}
