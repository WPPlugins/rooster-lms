<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Categories\Category;
use RoosterLMS\Categories\CategoryAttributes;
use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Categories\CourseOrder;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class CategoriesController extends Controller {

	public const MANAGE_CAP = 'manage_rooster_lms_categories';

	public const MAX_SET = 5000;

	public const MAX_TREE = 5000;

	public function register_routes(): void {
		$id = Args::id( __( 'Canonical category ID.', 'rooster-lms' ) );
		$this->route(
			'/categories',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_read' ),
					'args'                => array(
						'taxonomy'   => Args::taxonomy(),
						'parent'     => Args::integer( __( 'Parent category (0 = the roots).', 'rooster-lms' ), 0, null, 0 ),
						'depth'      => Args::optional_integer( __( 'Levels below the parent (0 = unlimited). Default: 1 in the view context, 0 in the edit context.', 'rooster-lms' ), 0, 20 ),
						'context'    => Args::choice( array( 'view', 'edit' ), 'view', __( 'Scope of the request.', 'rooster-lms' ) ),
						'per_page'   => Args::page_size( 100, 500 ),
						'after_rank' => Args::integer( __( 'Keyset cursor: the next_rank of the previous page (0 = start).', 'rooster-lms' ), 0, null, 0 ),
						'lang'       => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/categories/order',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'order_children' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'taxonomy'  => Args::taxonomy(),
						'parent_id' => Args::integer( __( 'Parent category (0 = the roots).', 'rooster-lms' ), 0, null, null ),
						'ids'       => Args::ordered_ids( __( 'Every child of the parent exactly once, in the new order.', 'rooster-lms' ), self::MAX_SET ),
						'lang'      => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/categories/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'id'           => $id,
						'image_id'     => Args::optional_integer( __( 'Image attachment (0 = none).', 'rooster-lms' ), 0 ),
						'icon'         => Args::icon(),
						'color'        => Args::color(),
						'course_order' => Args::course_order(),
						'lang'         => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/categories/(?P<id>\d+)/position',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'move' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'id'        => $id,
						'parent_id' => Args::integer( __( 'New parent category (0 = root).', 'rooster-lms' ), 0, null, null ),
						'position'  => Args::integer( __( '1-based position among the new siblings (0 = last).', 'rooster-lms' ), 0, null, 0 ),
						'lang'      => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/categories/(?P<id>\d+)/objects',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'objects' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'id'       => $id,
						'per_page' => Args::page_size( 100, 200 ),
						'after'    => Args::cursor(),
						'lang'     => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/categories/(?P<id>\d+)/objects/order',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'order_objects' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'id'   => $id,
						'ids'  => Args::ordered_ids( __( 'Every object filed directly in the category exactly once, in the new order.', 'rooster-lms' ), self::MAX_SET ),
						'lang' => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/categories/(?P<id>\d+)/objects/(?P<object_id>\d+)/position',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'move_object' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'id'        => $id,
						'object_id' => Args::id( __( 'Canonical course or unit ID filed directly in the category.', 'rooster-lms' ) ),
						'position'  => Args::integer( __( '1-based position in the manual order (0 = last).', 'rooster-lms' ), 0, null, null ),
						'lang'      => Args::lang(),
					),
				),
			)
		);
	}

	public function can_read( \WP_REST_Request $request ): bool|\WP_Error {
		if ( 'edit' === self::str( $request, 'context' ) ) {
			return $this->can_manage( $request );
		}
		return $this->catalogue_reader( $request );
	}

	public function can_manage( \WP_REST_Request $request ): bool|\WP_Error {
		unset( $request );
		return $this->can( self::MANAGE_CAP );
	}

	public function index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ): \WP_REST_Response {
				$taxonomy = CategoryTaxonomy::from_slug( self::str( $request, 'taxonomy' ) ) ?? CategoryTaxonomy::COURSE;
				$edit     = 'edit' === self::str( $request, 'context' );
				$depth    = $request->has_param( 'depth' ) ? self::int( $request, 'depth' ) : ( $edit ? 0 : 1 );
				$limit    = $edit ? self::MAX_TREE : self::int( $request, 'per_page' );
				$page     = Services::category_repo()->tree_page(
					$taxonomy,
					self::int( $request, 'parent' ),
					$depth,
					$limit,
					$edit ? 0 : self::int( $request, 'after_rank' )
				);
				$items    = $this->present( $page['items'], $taxonomy, $lang, $edit );
				return self::paged(
					array(
						'items'     => $items,
						'next_rank' => (int) $page['next_rank'],
					),
					(int) $page['total'],
					$limit
				);
			}
		);
	}

	public function update( \WP_REST_Request $request ) {
		$changes = array();
		if ( $request->has_param( 'image_id' ) ) {
			$image               = self::int( $request, 'image_id' );
			$changes['image_id'] = $image > 0 ? $image : null;
		}
		foreach ( array( 'icon', 'color' ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$changes[ $key ] = self::str( $request, $key );
			}
		}
		if ( $request->has_param( 'course_order' ) ) {
			$order = CourseOrder::from_slug( self::str( $request, 'course_order' ) );
			if ( null !== $order ) {
				$changes['course_order'] = $order;
			}
		}
		if ( array() === $changes ) {
			return new \WP_Error(
				'rest_missing_callback_param',
				/* translators: %s: list of parameter names. */
				sprintf( __( 'Missing parameter(s): %s', 'rooster-lms' ), 'image_id, icon, color, course_order' ),
				array(
					'status' => 400,
					'params' => array( 'image_id', 'icon', 'color', 'course_order' ),
				)
			);
		}
		return $this->run(
			$request,
			function ( string $lang ) use ( $request, $changes ): array {
				$category = Services::categories()->set_attributes(
					self::int( $request, 'id' ),
					CategoryAttributes::patch( $changes ),
					Actor::admin( self::user() )
				);
				return array( 'category' => $this->present_one( $category, $lang ) );
			}
		);
	}

	public function move( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ): array {
				$category = Services::categories()->move(
					self::int( $request, 'id' ),
					self::int( $request, 'parent_id' ),
					self::int( $request, 'position' ),
					Actor::admin( self::user() )
				);
				return array( 'category' => $this->present_one( $category, $lang ) );
			}
		);
	}

	public function order_children( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$taxonomy = CategoryTaxonomy::from_slug( self::str( $request, 'taxonomy' ) ) ?? CategoryTaxonomy::COURSE;
				$parent   = self::int( $request, 'parent_id' );
				Services::categories()->reorder_children( $taxonomy, $parent, self::id_list( $request ), Actor::admin( self::user() ) );
				$children = Services::category_repo()->children( $taxonomy, $parent );
				return array( 'ids' => array_map( static fn( Category $child ): int => $child->id, $children ) );
			}
		);
	}

	public function objects( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$category = self::active_category( self::int( $request, 'id' ) );
				if ( null === $category ) {
					return Errors::not_found();
				}
				$type     = $category->taxonomy->object_type();
				$per_page = self::int( $request, 'per_page' );
				$page     = Services::category_repo()->objects_page( $category->id, $type, $per_page, self::str( $request, 'after' ) );
				$ids      = array_map( static fn( array $item ): int => (int) $item['object_id'], $page['items'] );
				$titles   = Services::posts()->titles( $type, $ids, $lang );
				$objects  = ObjectType::COURSE === $type ? Services::course_repo()->get_many( $ids ) : Services::unit_repo()->get_many( $ids );
				$items    = array();
				foreach ( $page['items'] as $item ) {
					$object_id = (int) $item['object_id'];
					$object    = $objects[ $object_id ] ?? null;
					$row       = array(
						'object_id' => $object_id,
						'title'     => (string) ( $titles[ $object_id ]['title'] ?? '' ),
						'position'  => (int) $item['position'],
						'state'     => null === $object ? null : $object->state->slug(),
					);
					if ( ObjectType::COURSE === $type ) {
						$row['visibility'] = $object instanceof \RoosterLMS\Content\Course ? $object->visibility->slug() : null;
					}
					$items[] = $row;
				}
				$body = array(
					'course_order' => $category->course_order->slug(),
					'object_type'  => $category->taxonomy->slug(),
					'items'        => $items,
					'next'         => (string) $page['next'],
				);
				return null === $page['total'] ? new \WP_REST_Response( $body, 200 ) : self::paged( $body, (int) $page['total'], $per_page );
			}
		);
	}

	public function order_objects( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$id = self::int( $request, 'id' );
				Services::categories()->reorder_objects( $id, self::id_list( $request ), Actor::admin( self::user() ) );
				return array( 'ids' => self::object_ids( $id ) );
			}
		);
	}

	public function move_object( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$id     = self::int( $request, 'id' );
				$object = self::int( $request, 'object_id' );
				Services::categories()->move_object( $id, $object, self::int( $request, 'position' ), Actor::admin( self::user() ) );
				$category = self::active_category( $id );
				$position = 0;
				if ( null !== $category ) {
					foreach ( Services::category_repo()->objects_in( $id, $category->taxonomy->object_type() ) as $row ) {
						if ( (int) $row['object_id'] === $object ) {
							$position = (int) $row['position'];
							break;
						}
					}
				}
				return array(
					'object_id' => $object,
					'position'  => $position,
				);
			}
		);
	}

	private function present( array $categories, CategoryTaxonomy $taxonomy, string $lang, bool $edit ): array {
		if ( array() === $categories ) {
			return array();
		}
		$ids    = array_map( static fn( Category $category ): int => $category->id, $categories );
		$nodes  = Services::category_resolver()->nodes( $ids, $lang );
		$images = array();
		foreach ( $categories as $category ) {
			if ( null !== $category->image_id && $category->image_id > 0 ) {
				$images[] = $category->image_id;
			}
		}
		if ( array() !== $images ) {
			_prime_post_caches( array_values( array_unique( $images ) ), false, true );
		}
		$counts = $edit ? null : $this->view_counts( $taxonomy, $ids );
		$terms  = $edit ? Services::category_repo()->terms_of( $ids ) : array();
		$out    = array();
		foreach ( $categories as $category ) {
			$node = $nodes[ $category->id ] ?? null;
			if ( null === $node ) {
				continue;
			}
			$shown = $edit
				? array(
					'direct'  => $category->direct_count,
					'subtree' => $category->subtree_count,
				)
				: ( null === $counts ? null : ( $counts[ $category->id ] ?? array(
					'direct'  => 0,
					'subtree' => 0,
				) ) );
			$extra = null;
			if ( $edit ) {
				$link  = get_edit_term_link( $node->term_id, $taxonomy->taxonomy() );
				$extra = array(
					'terms'    => array_map( 'intval', $terms[ $category->id ] ?? array() ),
					'edit_url' => is_string( $link ) ? $link : '',
				);
			}
			$out[] = Presenter::category( $node, Presenter::image( $category->image_id ), $shown, $extra );
		}
		return $out;
	}

	private function present_one( Category $category, string $lang ): ?array {
		return $this->present( array( $category ), $category->taxonomy, $lang, true )[0] ?? null;
	}

	private function view_counts( CategoryTaxonomy $taxonomy, array $ids ): ?array {
		if ( CategoryTaxonomy::LESSON === $taxonomy && ! current_user_can( 'edit_others_rooster_lessons' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster post-type capability (Core\Capabilities).
			return null;
		}
		$viewer = Services::visibility()->viewer( self::user() );
		if ( $viewer->guest_hidden ) {
			return null;
		}
		return Services::category_counts()->for_viewer( $viewer, $taxonomy, $ids );
	}

	private static function active_category( int $id ): ?Category {
		$category = $id > 0 ? Services::category_repo()->get( $id ) : null;
		return null !== $category && $category->is_active() ? $category : null;
	}

	private static function object_ids( int $id ): array {
		Services::category_repo()->forget();
		$category = self::active_category( $id );
		if ( null === $category ) {
			return array();
		}
		return array_map( static fn( array $row ): int => (int) $row['object_id'], Services::category_repo()->objects_in( $id, $category->taxonomy->object_type() ) );
	}

	private static function id_list( \WP_REST_Request $request ): array {
		return array_map( 'intval', self::values( $request, 'ids' ) );
	}
}
