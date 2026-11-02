<?php

namespace RoosterLMS\Faq\Rest;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Faq\Faq;
use RoosterLMS\Faq\FaqGroup;
use RoosterLMS\Faq\FaqLinks;
use RoosterLMS\Faq\FaqService;
use RoosterLMS\Faq\FaqTarget;
use RoosterLMS\Rest\Args;
use RoosterLMS\Rest\Controller;
use RoosterLMS\Rest\Errors;

defined( 'ABSPATH' ) || exit;

final class FaqController extends Controller {

	protected function route( string $path, array $endpoints ): void {
		parent::route( $path, Args::strict( $path, $endpoints ) );
	}

	public function register_routes(): void {
		$id       = Args::id( __( 'ID.', 'rooster-lms' ) );
		$lang     = Args::lang();
		$question = Args::schema(
			array(
				'description' => __( 'Question.', 'rooster-lms' ),
				'type'        => 'string',
				'maxLength'   => FaqService::QUESTION_MAX,
			)
		);
		$answer   = array(
			'description'       => __( 'Answer (HTML).', 'rooster-lms' ),
			'type'              => 'string',
			'maxLength'         => FaqService::ANSWER_MAX,
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => array( Args::class, 'raw_string' ),
		);
		$state    = Args::schema(
			array(
				'description' => __( 'State.', 'rooster-lms' ),
				'type'        => 'string',
				'enum'        => array( 'published', 'draft', 'archived' ),
			)
		);
		$group    = Args::schema(
			array(
				'description' => __( 'FAQ group (0 = none).', 'rooster-lms' ),
				'type'        => 'integer',
				'minimum'     => 0,
			)
		);
		$this->route(
			'/faq-groups',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'groups' ),
					'permission_callback' => array( $this, 'can_read_library' ),
					'args'                => array(
						'archived' => Args::boolean( __( 'Include archived groups.', 'rooster-lms' ), false ),
						'lang'     => $lang,
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_group' ),
					'permission_callback' => array( $this, 'can_edit_all' ),
					'args'                => array(
						'name'      => Args::name( true ),
						'parent_id' => Args::optional_id( __( 'Parent group (0 = top).', 'rooster-lms' ) ),
						'slug'      => Args::slug(),
						'lang'      => $lang,
					),
				),
			)
		);
		$this->route(
			'/faq-groups/order',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'order_groups' ),
					'permission_callback' => array( $this, 'can_edit_all' ),
					'args'                => array(
						'parent_id' => Args::optional_id( __( 'Parent group (0 = top).', 'rooster-lms' ) ),
						'ids'       => Args::ordered_ids( __( 'Groups in the new order.', 'rooster-lms' ), 500 ),
						'lang'      => $lang,
					),
				),
			)
		);
		$this->route(
			'/faq-groups/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update_group' ),
					'permission_callback' => array( $this, 'can_edit_all' ),
					'args'                => array(
						'id'        => $id,
						'name'      => Args::name( false ),
						'parent_id' => $group,
						'slug'      => Args::schema(
							array(
								'description' => __( 'Slug (a-z, 0-9, hyphens).', 'rooster-lms' ),
								'type'        => 'string',
								'maxLength'   => 190,
								'pattern'     => '^[a-z0-9_-]*$',
							)
						),
						'archived'  => Args::schema(
							array(
								'description' => __( 'Archive (true) or restore (false).', 'rooster-lms' ),
								'type'        => 'boolean',
							)
						),
						'lang'      => $lang,
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_group' ),
					'permission_callback' => array( $this, 'can_edit_all' ),
					'args'                => array(
						'id'   => $id,
						'lang' => $lang,
					),
				),
			)
		);
		$this->route(
			'/faqs',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'faqs' ),
					'permission_callback' => array( $this, 'can_read_library' ),
					'args'                => array(
						'group'  => Args::optional_id( __( 'FAQ group (0 = the FAQs without a group).', 'rooster-lms' ) ),
						'state'  => Args::schema(
							array(
								'description' => __( 'State filter (empty = all).', 'rooster-lms' ),
								'type'        => 'string',
								'enum'        => array( '', 'published', 'draft', 'archived' ),
								'default'     => '',
							)
						),
						'search' => Args::search(),
						'lang'   => $lang,
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'can_read_library' ),
					'args'                => array(
						'question' => array_merge( $question, array( 'required' => true ) ),
						'answer'   => array_merge( $answer, array( 'default' => '' ) ),
						'group_id' => array_merge( $group, array( 'default' => 0 ) ),
						'state'    => array_merge( $state, array( 'default' => 'published' ) ),
						'lang'     => $lang,
					),
				),
			)
		);
		$this->route(
			'/faqs/order',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'order' ),
					'permission_callback' => array( $this, 'can_edit_all' ),
					'args'                => array(
						'group_id' => Args::optional_id( __( 'FAQ group (0 = none).', 'rooster-lms' ) ),
						'ids'      => Args::ordered_ids( __( 'FAQs in the new order.', 'rooster-lms' ), 500 ),
						'lang'     => $lang,
					),
				),
			)
		);
		$this->route(
			'/faqs/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can_read_library' ),
					'args'                => array(
						'id'   => $id,
						'lang' => $lang,
					),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_read_library' ),
					'args'                => array(
						'id'       => $id,
						'question' => $question,
						'answer'   => $answer,
						'group_id' => $group,
						'state'    => $state,
						'lang'     => $lang,
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete' ),
					'permission_callback' => array( $this, 'can_read_library' ),
					'args'                => array(
						'id'   => $id,
						'lang' => $lang,
					),
				),
			)
		);
		$this->route(
			'/faq-links/uses',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'uses' ),
					'permission_callback' => array( $this, 'can_read_library' ),
					'args'                => array(
						'kind' => Args::choice( array( 'faq', 'group' ), 'faq', __( 'What is linked: one FAQ or a group.', 'rooster-lms' ) ),
						'id'   => $id,
						'lang' => $lang,
					),
				),
			)
		);
		$this->route(
			'/faq-links/(?P<target>[a-z_]+)/(?P<target_id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'target' ),
					'permission_callback' => array( $this, 'catalogue_reader' ),
					'args'                => array(
						'target'    => Args::choice( FaqTarget::slugs(), 'course', __( 'Target type.', 'rooster-lms' ) ),
						'target_id' => Args::optional_id( __( 'Target (0 for the site).', 'rooster-lms' ) ),
						'lang'      => $lang,
					),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'set_links' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'target'    => Args::choice( FaqTarget::slugs(), 'course', __( 'Target type.', 'rooster-lms' ) ),
						'target_id' => Args::optional_id( __( 'Target (0 for the site).', 'rooster-lms' ) ),
						'links'     => Args::schema(
							array(
								'description' => __( 'The links in order: {kind: faq|group, id}.', 'rooster-lms' ),
								'type'        => 'array',
								'maxItems'    => FaqLinks::MAX_LINKS,
								'items'       => array(
									'type'       => 'object',
									'properties' => array(
										'kind' => array(
											'type' => 'string',
											'enum' => array( 'faq', 'group' ),
										),
										'id'   => array(
											'type'    => 'integer',
											'minimum' => 1,
										),
									),
									'required'   => array( 'kind', 'id' ),
								),
								'required'    => true,
							)
						),
						'lang'      => $lang,
					),
				),
			)
		);
	}

	public function can_read_library( \WP_REST_Request $request ) {
		unset( $request );
		if ( self::user() <= 0 ) {
			return Errors::not_logged_in();
		}
		return FaqService::can_write( self::user() ) ? true : Errors::forbidden();
	}

	public function can_edit_all( \WP_REST_Request $request ) {
		unset( $request );
		return $this->can( FaqService::CAP_EDIT_ALL );
	}

	public function groups( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ) {
				$tree  = Services::faqs()->tree( (bool) $request->get_param( 'archived' ) );
				$names = Services::faqs()->group_names( array_map( static fn( array $n ): FaqGroup => $n['group'], $tree ), $lang );
				return array(
					'items' => array_map( fn( array $n ): array => $this->group_shape( $n['group'], $names[ $n['group']->id ] ?? $n['group']->name, $n['depth'] ), $tree ),
				);
			}
		);
	}

	public function create_group( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ) {
				$group = Services::faqs()->create_group( self::str( $request, 'name' ), self::int( $request, 'parent_id' ), Actor::admin( self::user() ), self::str( $request, 'slug' ), $lang );
				return new \WP_REST_Response( $this->group_shape( $group, $group->name, 0 ), 201 );
			}
		);
	}

	public function update_group( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ) {
				$id = self::int( $request, 'id' );
				if ( null === Services::faqs()->group( $id ) ) {
					return Errors::not_found();
				}
				$state = null;
				if ( $request->has_param( 'archived' ) ) {
					$state = (bool) $request->get_param( 'archived' ) ? FaqGroup::ARCHIVED : FaqGroup::ACTIVE;
				}
				$group = Services::faqs()->update_group(
					$id,
					$request->has_param( 'name' ) ? self::str( $request, 'name' ) : null,
					$request->has_param( 'parent_id' ) ? self::int( $request, 'parent_id' ) : null,
					Actor::admin( self::user() ),
					$lang,
					$request->has_param( 'slug' ) ? self::str( $request, 'slug' ) : null,
					$state
				);
				$names = Services::faqs()->group_names( array( $group ), $lang );
				return $this->group_shape( $group, $names[ $group->id ] ?? $group->name, 0 );
			}
		);
	}

	public function delete_group( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$id = self::int( $request, 'id' );
				if ( null === Services::faqs()->group( $id ) ) {
					return Errors::not_found();
				}
				return array(
					'deleted' => true,
					'moved'   => Services::faqs()->delete_group( $id, Actor::admin( self::user() ) ),
				);
			}
		);
	}

	public function order_groups( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				Services::faqs()->reorder_groups( self::int( $request, 'parent_id' ), array_map( 'intval', self::values( $request, 'ids' ) ), Actor::admin( self::user() ) );
				return array( 'ok' => true );
			}
		);
	}

	public function faqs( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ) {
				$term  = self::str( $request, 'search' );
				$list  = '' !== $term
					? Services::faqs()->search( $term )
					: Services::faqs()->in_group( self::int( $request, 'group' ), (int) Faq::state_of( self::str( $request, 'state' ) ) );
				$texts = Services::faqs()->texts( $list, $lang );
				return array( 'items' => array_map( fn( Faq $f ): array => $this->faq_shape( $f, $texts[ $f->id ] ?? null ), $list ) );
			}
		);
	}

	public function create( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ) {
				$faq = Services::faqs()->create(
					self::str( $request, 'question' ),
					self::str( $request, 'answer' ),
					self::int( $request, 'group_id' ),
					Actor::admin( self::user() ),
					$lang,
					Faq::state_of( self::str( $request, 'state' ) ) ?? Faq::PUBLISHED
				);
				return new \WP_REST_Response( $this->faq_shape( $faq, null ), 201 );
			}
		);
	}

	public function show( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ) {
				$faq = Services::faqs()->get( self::int( $request, 'id' ) );
				if ( null === $faq ) {
					return Errors::not_found();
				}
				return $this->faq_shape( $faq, Services::faqs()->texts( array( $faq ), $lang )[ $faq->id ] ?? null );
			}
		);
	}

	public function update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ) {
				$id = self::int( $request, 'id' );
				if ( null === Services::faqs()->get( $id ) ) {
					return Errors::not_found();
				}
				$faq = Services::faqs()->update(
					$id,
					$request->has_param( 'question' ) ? self::str( $request, 'question' ) : null,
					$request->has_param( 'answer' ) ? self::str( $request, 'answer' ) : null,
					$request->has_param( 'group_id' ) ? self::int( $request, 'group_id' ) : null,
					$request->has_param( 'state' ) ? Faq::state_of( self::str( $request, 'state' ) ) : null,
					Actor::admin( self::user() ),
					$lang
				);
				return $this->faq_shape( $faq, Services::faqs()->texts( array( $faq ), $lang )[ $faq->id ] ?? null );
			}
		);
	}

	public function delete( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$id = self::int( $request, 'id' );
				if ( null === Services::faqs()->get( $id ) ) {
					return Errors::not_found();
				}
				return array( 'deleted' => Services::faqs()->delete( $id, Actor::admin( self::user() ) ) );
			}
		);
	}

	public function order( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				Services::faqs()->reorder_faqs( self::int( $request, 'group_id' ), array_map( 'intval', self::values( $request, 'ids' ) ), Actor::admin( self::user() ) );
				return array( 'ok' => true );
			}
		);
	}

	public function target( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ) {
				$target = FaqTarget::from_slug( self::str( $request, 'target' ) );
				$id     = self::int( $request, 'target_id' );
				$user   = self::user();
				if ( null === $target || ! FaqLinks::can_read( $target, $id, $user ) ) {
					return Errors::not_found();
				}
				$list  = Services::faq_links()->resolve( $target, $id );
				$texts = Services::faqs()->texts( $list, $lang );
				$out   = array(
					'target'    => $target->slug(),
					'target_id' => FaqTarget::SITE === $target ? 0 : $id,
					'items'     => array_map(
						static fn( Faq $f ): array => array(
							'id'       => $f->id,
							'group_id' => $f->group_id,
							'question' => $texts[ $f->id ]['question'] ?? $f->question,
							'answer'   => $texts[ $f->id ]['answer'] ?? $f->answer,
						),
						$list
					),
				);
				if ( FaqLinks::can_link( $target, $id, $user ) ) {
					$out['links'] = array_map(
						static fn( array $l ): array => array(
							'kind' => FaqLinks::KIND_GROUP === $l['kind'] ? 'group' : 'faq',
							'id'   => $l['ref_id'],
						),
						Services::faq_links()->links( $target, $id )
					);
				}
				return $out;
			}
		);
	}

	public function set_links( \WP_REST_Request $request ) {
		$target = FaqTarget::from_slug( self::str( $request, 'target' ) );
		$id     = self::int( $request, 'target_id' );
		$user   = self::user();
		if ( null === $target || ! FaqLinks::exists( $target, $id ) ) {
			return Errors::not_found();
		}
		if ( ! FaqLinks::can_link( $target, $id, $user ) ) {
			return FaqLinks::can_read( $target, $id, $user ) ? Errors::forbidden() : Errors::not_found();
		}
		$result = $this->run(
			$request,
			static function () use ( $request, $target, $id, $user ) {
				Services::faq_links()->set( $target, $id, self::values( $request, 'links' ), Actor::admin( $user ) );
				return array( 'ok' => true );
			}
		);
		return $result instanceof \WP_Error ? $result : $this->target( $request );
	}

	public function uses( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$kind = 'group' === self::str( $request, 'kind' ) ? FaqLinks::KIND_GROUP : FaqLinks::KIND_FAQ;
				return array( 'items' => Services::faq_links()->where_used( $kind, self::int( $request, 'id' ) ) );
			}
		);
	}

	private function group_shape( FaqGroup $g, string $name, int $depth ): array {
		return array(
			'id'        => $g->id,
			'parent_id' => $g->parent_id,
			'slug'      => $g->slug,
			'name'      => $name,
			'position'  => $g->position,
			'archived'  => ! $g->is_active(),
			'depth'     => $depth,
		);
	}

	private function faq_shape( Faq $f, ?array $texts ): array {
		return array(
			'id'       => $f->id,
			'group_id' => $f->group_id,
			'question' => $texts['question'] ?? $f->question,
			'answer'   => $texts['answer'] ?? $f->answer,
			'position' => $f->position,
			'state'    => Faq::state_slug( $f->state ),
			'mine'     => $f->created_by > 0 && $f->created_by === self::user(),
			'editable' => FaqService::can_edit( $f, self::user() ),
		);
	}
}
