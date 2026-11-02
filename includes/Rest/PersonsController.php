<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Strings;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Persons\Person;
use RoosterLMS\Persons\PersonCaps;
use RoosterLMS\Persons\PersonRepository;
use RoosterLMS\Persons\PersonState;
use RoosterLMS\Persons\Sql;
use RoosterLMS\Persons\TextPosts;

defined( 'ABSPATH' ) || exit;

final class PersonsController extends PersonsBase {

	public function register_routes(): void {
		$id    = Args::id( __( 'Person ID.', 'rooster-lms' ) );
		$state = PersonState::cases();
		$slugs = array_map( static fn( PersonState $s ): string => $s->slug(), $state );
		$this->route(
			'/persons',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_pick' ),
					'args'                => array(
						'search'   => Args::search(),
						'ids'      => Args::id_set( __( 'Only these persons, in this order.', 'rooster-lms' ), 100 ),
						'state'    => self::state( $slugs, '', __( 'State filter (published, draft, archived; empty for published and draft).', 'rooster-lms' ) ),
						'org'      => Args::optional_id( __( 'Home organisation filter (0 = any).', 'rooster-lms' ) ),
						'page'     => Args::page(),
						'per_page' => Args::page_size( 20, 50 ),
						'lang'     => Args::lang(),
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
				'schema' => self::schema_of( 'person' ),
			)
		);
		$this->route(
			'/persons/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array(
						'id'        => $id,
						'text_lang' => self::text_lang(),
						'lang'      => Args::lang(),
					),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array( 'id' => $id ) + self::fields( true ) + array(
						'names'          => self::field_names(
							array(
								'given_name'  => 190,
								'family_name' => 190,
								'honorific'   => 60,
								'headline'    => 255,
							)
						),
						'expect_updated' => Args::schema(
							array(
								'description' => __( 'The updated_at the editor opened; another value answers 409 rooster_lms_conflict.', 'rooster-lms' ),
								'type'        => 'string',
								'pattern'     => '^([0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2})?$',
								'default'     => '',
							)
						),
						'text_lang'      => self::text_lang(),
						'lang'           => Args::lang(),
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
				'schema' => self::schema_of( 'person' ),
			)
		);
		$this->route(
			'/persons/(?P<id>\d+)/links',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'links' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array(
						'id'     => $id,
						'links'  => self::rows( true ),
						'expect' => self::expect(),
						'lang'   => Args::lang(),
					),
				),
				'schema' => self::schema_of( 'person-links-set' ),
			)
		);
	}

	private static function fields( bool $patch ): array {
		$states = array_map( static fn( PersonState $s ): string => $s->slug(), PersonState::cases() );
		return array(
			'given_name'  => self::text( __( 'Given name.', 'rooster-lms' ), 190, $patch ? null : '' ),
			'family_name' => self::text( __( 'Family name.', 'rooster-lms' ), 190, $patch ? null : true ),
			'honorific'   => self::text( __( 'Honorific (Dr, Prof.).', 'rooster-lms' ), 60, $patch ? null : '' ),
			'headline'    => self::text( __( 'Headline: position and affiliation.', 'rooster-lms' ), 255, $patch ? null : '' ),
			'slug'        => Args::schema(
				array(
					'description' => __( 'Slug (a-z, 0-9, hyphens); empty to derive it from the name.', 'rooster-lms' ),
					'type'        => $patch ? array( 'string', 'null' ) : 'string',
					'maxLength'   => 100,
					'pattern'     => '^[a-z0-9-]*$',
					'default'     => $patch ? null : '',
				)
			),
			'org_id'      => self::optional_ref( __( 'Home organisation (0 = site-wide).', 'rooster-lms' ), $patch ),
			'user_id'     => self::optional_ref( __( 'Linked account (0 = none).', 'rooster-lms' ), $patch ),
			'photo_id'    => self::optional_ref( __( 'Photo (an attachment; 0 = none).', 'rooster-lms' ), $patch ),
			'links'       => self::social( $patch ),
			'email'       => Args::schema(
				array(
					'description' => __( 'Private contact address (never shown; privacy requests).', 'rooster-lms' ),
					'type'        => $patch ? array( 'string', 'null' ) : 'string',
					'maxLength'   => 190,
					'default'     => $patch ? null : '',
				)
			),
			'has_page'    => self::flag( __( 'Whether the person has a public page.', 'rooster-lms' ), $patch ? null : true ),
			'noindex'     => self::flag( __( 'Whether the page is hidden from search engines.', 'rooster-lms' ), $patch ? null : false ),
			'state'       => self::state( $states, $patch ? null : 'draft', __( 'State: published, draft or archived.', 'rooster-lms' ) ),
			'consent_at'  => Args::schema(
				array(
					'description' => __( 'When the person agreed to be shown (UTC, Y-m-d H:i:s; empty for none).', 'rooster-lms' ),
					'type'        => $patch ? array( 'string', 'null' ) : 'string',
					'pattern'     => '^([0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2})?$',
					'default'     => $patch ? null : '',
				)
			),
			'summary'     => self::text( __( 'Summary in text_lang (plain text).', 'rooster-lms' ), TextPosts::SUMMARY_MAX, $patch ? null : '' ),
			'cv'          => Args::schema(
				array(
					'description'       => __( 'CV in text_lang (HTML: paragraphs, headings, lists, links).', 'rooster-lms' ),
					'type'              => $patch ? array( 'string', 'null' ) : 'string',
					'maxLength'         => TextPosts::CV_MAX,
					'default'           => $patch ? null : '',
					'validate_callback' => 'rest_validate_request_arg',
					'sanitize_callback' => static fn( $value ) => is_string( $value ) ? TextPosts::clean_cv( $value ) : null,
				)
			),
			'tags'        => Args::schema(
				array(
					'description' => __( 'Specialities, in order (the whole set).', 'rooster-lms' ),
					'type'        => $patch ? array( 'array', 'null' ) : 'array',
					'items'       => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'maxItems'    => 50,
					'uniqueItems' => true,
					'default'     => $patch ? null : array(),
				)
			),
			'files'       => Args::schema(
				array(
					'description' => __( 'Files, in order (the whole set): an attachment or an address, with a title.', 'rooster-lms' ),
					'type'        => $patch ? array( 'array', 'null' ) : 'array',
					'maxItems'    => 50,
					'items'       => array(
						'type'                 => 'object',
						'properties'           => array(
							'id'            => array(
								'type'    => 'integer',
								'minimum' => 0,
							),
							'attachment_id' => array(
								'type'    => 'integer',
								'minimum' => 0,
							),
							'url'           => array(
								'type'      => 'string',
								'maxLength' => 2048,
							),
							'title'         => array(
								'type'      => 'string',
								'maxLength' => 190,
							),
						),
						'required'             => array( 'title' ),
						'additionalProperties' => false,
					),
					'default'     => $patch ? null : array(),
				)
			),
		);
	}

	public function can_create( \WP_REST_Request $request ) {
		return $this->can( 'rooster_lms_create_person', max( 0, self::int( $request, 'org_id' ) ) );
	}

	public function can_edit( \WP_REST_Request $request ) {
		return $this->object_can( self::person_exists( $request ), 'rooster_lms_edit_person', self::int( $request, 'id' ) );
	}

	public function index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				global $wpdb;
				$user   = self::user();
				$scope  = PersonCaps::pick_scope( $user );
				$where  = SqlPart::of( '' );
				$state  = PersonState::from_slug( self::str( $request, 'state' ) );
				$where = $where->add( null !== $state ? SqlPart::of( ' AND p.state = %d', $state->value ) : SqlPart::and_in( 'p.state', array( PersonState::PUBLISHED->value, PersonState::DRAFT->value ) ) );
				$org    = self::int( $request, 'org' );
				if ( $org > 0 ) {
					$where = $where->add( SqlPart::of( ' AND p.org_id = %d', $org ) );
				}
				$names  = Sql::translated_names( $lang );
				$search = trim( self::str( $request, 'search' ) );
				if ( '' !== $search ) {
					$folded     = '%' . $wpdb->esc_like( Fold::fold( $search ) ) . '%';
					$like       = '%' . $wpdb->esc_like( $search ) . '%';
					$translated = '' !== $names['family'] ? SqlPart::of( ' OR ' . $names['family'] )->add( SqlPart::of( ' LIKE %s', $like ) )->add( '' !== $names['given'] ? SqlPart::of( ' OR ' . $names['given'] )->add( SqlPart::of( ' LIKE %s', $like ) ) : SqlPart::of( '' ) ) : SqlPart::of( '' );
					$where = $where->add( SqlPart::of( ' AND ( p.name_key LIKE %s OR p.slug LIKE %s OR p.headline LIKE %s', $folded, $like, $like )->add( $translated->add( ' )' ) ) );
				}
				$ids = PersonRepository::ids( self::values( $request, 'ids' ) );
				if ( array() !== $ids ) {
					$where = $where->add( SqlPart::and_in( 'p.id', $ids ) );
				}
				if ( ! $scope['all'] ) {
					$orgs    = $scope['orgs'];
					$managed = array_values( array_filter( $orgs, static fn( int $o ): bool => OrgScope::for_user( $user )->can_manage( $o ) ) );
					$pick    = SqlPart::of( 'p.state = %d AND ( p.org_id IS NULL', PersonState::PUBLISHED->value )->add( array() !== $orgs ? SqlPart::of( ' OR p.org_id' )->add( Sql::in( $orgs ) ) : SqlPart::of( '' ) )->add( ' )' );
					$where = $where->add( SqlPart::of( ' AND ( ( ' )->add( $pick )->add( ' )' )->add( array() !== $managed ? SqlPart::of( ' OR p.org_id' )->add( Sql::in( $managed ) ) : SqlPart::of( '' ) )->add( ' )' ) );
				}
				$per_page = max( 1, min( 50, self::int( $request, 'per_page' ) ) );
				$page     = max( 1, self::int( $request, 'page' ) );
				$by_name  = '' !== $names['family'] ? 'COALESCE(' . $names['family'] . ', p.family_name), ' . ( '' !== $names['given'] ? 'COALESCE(' . $names['given'] . ', p.given_name)' : 'p.given_name' ) . ', p.id' : 'p.name_key, p.id';
				$order    = array() !== $ids ? SqlPart::of( 'FIELD(p.id, ' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids ) : SqlPart::of( $by_name );
				$from     = SqlPart::of( '%i p', Db::table( 'persons' ) )->add( $names['join'] );
				$rows     = Db::rows( SqlPart::of( 'SELECT p.* FROM ' )->add( $from )->add( ' WHERE 1 = 1' )->add( $where )->add( ' ORDER BY ' )->add( $order )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $per_page, ( $page - 1 ) * $per_page ) ) );
				$total    = 1 === $page && count( $rows ) < $per_page ? count( $rows ) : (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM ' )->add( $from )->add( ' WHERE 1 = 1' )->add( $where ) );
				$persons  = array_map( static fn( array $row ): Person => Person::from_row( $row ), $rows );
				$response = self::paged(
					array(
						'persons' => PersonShapes::summaries( $persons, $lang, current_user_can( PersonCaps::SITE_CAP ) ),
						'total'   => $total,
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
				$text_lang = self::str( $request, 'text_lang' );
				$person    = Services::persons()->create( self::data( $request ), PersonShapes::actor(), $text_lang );
				return self::no_store( PersonShapes::person( $person, $lang, $text_lang ), 201 );
			}
		);
	}

	public function show( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$person = Services::person_repo()->get( self::int( $request, 'id' ) );
				if ( null === $person ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				return self::no_store( PersonShapes::person( $person, $lang, self::str( $request, 'text_lang' ) ) );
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
						foreach ( $fields as $field => $value ) {
							if ( ! array_key_exists( $field, $patch ) && is_string( $value ) && in_array( $field, PersonShapes::NAME_FIELDS, true ) ) {
								$patch[ $field ] = $value;
							}
						}
						unset( $names[ $code ] );
					}
				}
				$actor = PersonShapes::actor();
				try {
					$person = Services::persons()->update( $id, $patch, $actor, $text_lang, self::str( $request, 'expect_updated' ) );
				} catch ( DomainError $e ) {
					if ( ErrorCode::CONFLICT === $e->error ) {
						return PersonShapes::conflict( $e, $lang );
					}
					throw $e;
				}
				foreach ( $names as $code => $fields ) {
					$code = Language::normalize( (string) $code );
					if ( '' === $code || ! is_array( $fields ) ) {
						continue;
					}
					$parts = array_intersect_key( $fields, array_flip( PersonShapes::NAME_FIELDS ) );
					if ( array() !== $parts ) {
						$person = Services::persons()->update( $id, array_map( 'strval', $parts ), $actor, $code );
					}
				}
				return self::no_store( PersonShapes::person( $person, $lang, $text_lang ) );
			}
		);
	}

	public function delete( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$id      = self::int( $request, 'id' );
				$removed = Services::persons()->delete( $id, PersonShapes::actor() );
				return self::no_store(
					array(
						'deleted' => true,
						'id'      => $id,
						'removed' => $removed,
					)
				);
			}
		);
	}

	public function links( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$id = self::int( $request, 'id' );
				try {
					$set = Services::person_links()->replace_for_person( $id, self::values( $request, 'links' ), PersonShapes::actor(), self::str( $request, 'expect' ) );
				} catch ( DomainError $e ) {
					if ( ErrorCode::CONFLICT === $e->error ) {
						return PersonShapes::conflict( $e, $lang, array( 'person_id' => $id ) );
					}
					throw $e;
				}
				return self::no_store( PersonShapes::set( $set, $lang, array( 'person_id' => $id ) ) );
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
