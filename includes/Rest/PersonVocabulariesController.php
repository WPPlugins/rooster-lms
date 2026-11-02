<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Strings;
use RoosterLMS\Persons\PersonCaps;
use RoosterLMS\Persons\VocabItem;
use RoosterLMS\Persons\Vocabulary;
use RoosterLMS\Persons\VocabState;

defined( 'ABSPATH' ) || exit;

final class PersonVocabulariesController extends PersonsBase {

	public function register_routes(): void {
		$id     = Args::id( __( 'Item ID.', 'rooster-lms' ) );
		$states = array_map( static fn( VocabState $s ): string => $s->slug(), VocabState::cases() );
		foreach ( Vocabulary::cases() as $vocabulary ) {
			$base = '/' . $vocabulary->route();
			$this->route(
				$base,
				array(
					array(
						'methods'             => \WP_REST_Server::READABLE,
						'callback'            => array( $this, 'index' ),
						'permission_callback' => array( $this, 'can_pick' ),
						'args'                => array(
							'search'   => Args::search(),
							'archived' => Args::boolean( __( 'Whether archived items are listed too.', 'rooster-lms' ), false ),
							'lang'     => Args::lang(),
						),
					),
					array(
						'methods'             => \WP_REST_Server::CREATABLE,
						'callback'            => array( $this, 'create' ),
						'permission_callback' => array( $this, 'can_manage' ),
						'args'                => array(
							'name'      => self::text( __( 'Name, in text_lang.', 'rooster-lms' ), 190, true ),
							'slug'      => Args::schema(
								array(
									'description' => __( 'Slug (a-z, 0-9, hyphens); empty to derive it from the name.', 'rooster-lms' ),
									'type'        => 'string',
									'maxLength'   => Vocabulary::SLUG_MAX,
									'pattern'     => '^[a-z0-9-]*$',
									'default'     => '',
								)
							),
							'text_lang' => self::text_lang(),
							'lang'      => Args::lang(),
						),
					),
					'schema' => self::schema_of( 'person-vocabulary-item' ),
				)
			);
			$this->route(
				$base . '/(?P<id>\d+)',
				array(
					array(
						'methods'             => 'PATCH',
						'callback'            => array( $this, 'update' ),
						'permission_callback' => array( $this, 'can_manage' ),
						'args'                => array(
							'id'        => $id,
							'name'      => self::text( __( 'Name, in text_lang.', 'rooster-lms' ), 190, null ),
							'names'     => Args::names() + array( 'default' => null ),
							'slug'      => Args::schema(
								array(
									'description' => __( 'Slug (a-z, 0-9, hyphens).', 'rooster-lms' ),
									'type'        => array( 'string', 'null' ),
									'maxLength'   => Vocabulary::SLUG_MAX,
									'pattern'     => '^[a-z0-9-]*$',
									'default'     => null,
								)
							),
							'position'  => Args::schema(
								array(
									'description' => __( 'Order (for roles also their rank).', 'rooster-lms' ),
									'type'        => array( 'integer', 'null' ),
									'minimum'     => 0,
									'default'     => null,
								)
							),
							'state'     => self::state( $states, null, __( 'State: active or archived.', 'rooster-lms' ) ),
							'text_lang' => self::text_lang(),
							'lang'      => Args::lang(),
						),
					),
					array(
						'methods'             => \WP_REST_Server::DELETABLE,
						'callback'            => array( $this, 'delete' ),
						'permission_callback' => array( $this, 'can_manage' ),
						'args'                => array(
							'id'   => $id,
							'lang' => Args::lang(),
						),
					),
					'schema' => self::schema_of( 'person-vocabulary-item' ),
				)
			);
		}
	}

	public static function vocabulary( \WP_REST_Request $request ): ?Vocabulary {
		$route = (string) $request->get_route();
		if ( 1 !== preg_match( '#^/' . preg_quote( self::NAMESPACE, '#' ) . '/([a-z-]+)#', $route, $m ) ) {
			return null;
		}
		return Vocabulary::from_route( $m[1] );
	}

	public function index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$vocabulary = self::vocabulary( $request );
				if ( null === $vocabulary ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$vocabularies = Services::person_vocabularies();
				$items        = $vocabularies->all( $vocabulary, (bool) $request->get_param( 'archived' ) );
				$search       = trim( self::str( $request, 'search' ) );
				if ( '' !== $search && array() !== $items ) {
					$want  = Fold::fold( $search );
					$names = $vocabularies->names( $vocabulary, array_map( static fn( VocabItem $i ): int => $i->id, $items ), $lang );
					$items = array_values(
						array_filter(
							$items,
							static fn( VocabItem $i ): bool => str_contains( Fold::fold( $i->name ), $want ) || str_contains( Fold::fold( (string) ( $names[ $i->id ] ?? '' ) ), $want ) || str_contains( $i->slug, sanitize_title( $search ) )
						)
					);
				}
				$editor = current_user_can( PersonCaps::SITE_CAP );
				return self::no_store( array( 'items' => PersonShapes::items( $vocabulary, $items, $lang, $editor, $editor ) ) );
			}
		);
	}

	public function create( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$vocabulary = self::vocabulary( $request );
				if ( null === $vocabulary ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$vocabularies = Services::person_vocabularies();
				$before       = array_map( static fn( VocabItem $i ): int => $i->id, $vocabularies->all( $vocabulary, true ) );
				$item         = $vocabularies->create( $vocabulary, self::str( $request, 'name' ), PersonShapes::actor(), self::str( $request, 'slug' ), self::str( $request, 'text_lang' ) );
				return self::no_store( PersonShapes::items( $vocabulary, array( $item ), $lang, true, true )[0], in_array( $item->id, $before, true ) ? 200 : 201 );
			}
		);
	}

	public function update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$vocabulary = self::vocabulary( $request );
				if ( null === $vocabulary ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$id        = self::int( $request, 'id' );
				$text_lang = self::str( $request, 'text_lang' );
				$patch     = array();
				foreach ( array( 'name', 'slug', 'position', 'state' ) as $key ) {
					$value = $request->get_param( $key );
					if ( null !== $value ) {
						$patch[ $key ] = $value;
					}
				}
				$names                = $request->get_param( 'names' );
				$names                = is_array( $names ) ? $names : array();
				list( $name, $names ) = Translations::split( isset( $patch['name'] ) ? (string) $patch['name'] : null, $names );
				if ( null !== $name && Strings::writes_stored( $text_lang ) ) {
					$patch['name'] = $name;
				}
				$actor        = PersonShapes::actor();
				$vocabularies = Services::person_vocabularies();
				$item         = $vocabularies->update( $vocabulary, $id, $patch, $actor, $text_lang );
				foreach ( $names as $code => $text ) {
					$item = $vocabularies->update( $vocabulary, $id, array( 'name' => (string) $text ), $actor, (string) $code );
				}
				return self::no_store( PersonShapes::items( $vocabulary, array( $item ), $lang, true, true )[0] );
			}
		);
	}

	public function delete( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$vocabulary = self::vocabulary( $request );
				if ( null === $vocabulary ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$id = self::int( $request, 'id' );
				Services::person_vocabularies()->delete( $vocabulary, $id, PersonShapes::actor() );
				return self::no_store(
					array(
						'deleted' => true,
						'id'      => $id,
					)
				);
			}
		);
	}
}
