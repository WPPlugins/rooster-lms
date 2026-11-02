<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class OrgCatalogueController extends Controller {

	public function register_routes(): void {
		$this->route(
			'/orgs/(?P<org>\d+)/catalogue',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_read' ),
					'args'                => array(
						'org'  => Args::id( __( 'Organisation ID.', 'rooster-lms' ) ),
						'lang' => Args::lang(),
					),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_add_category' ),
					'args'                => array(
						'org'     => Args::id( __( 'Organisation ID.', 'rooster-lms' ) ),
						'add'     => self::ids( __( 'Courses to add (canonical IDs).', 'rooster-lms' ) ),
						'remove'  => self::ids( __( 'Courses to remove (canonical IDs).', 'rooster-lms' ) ),
						'dry_run' => Args::boolean( __( 'Only count what would change (the removal dialog).', 'rooster-lms' ), false ),
						'lang'    => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/orgs/(?P<org>\d+)/catalogue/categories',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'add_category' ),
					'permission_callback' => array( $this, 'can_add_category' ),
					'args'                => array(
						'org'         => Args::id( __( 'Organisation ID.', 'rooster-lms' ) ),
						'category_id' => Args::id( __( 'Canonical course category ID.', 'rooster-lms' ) ),
						'subtree'     => Args::boolean( __( 'Include the courses of its subcategories.', 'rooster-lms' ), true ),
						'lang'        => Args::lang(),
					),
				),
			)
		);
	}

	private static function ids( string $description ): array {
		return Args::schema(
			array(
				'description' => $description,
				'type'        => 'array',
				'items'       => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'maxItems'    => 2000,
				'default'     => array(),
			)
		);
	}

	public function update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$org_id = self::int( $request, 'org' );
				$add    = array_values( array_unique( array_map( 'intval', self::values( $request, 'add' ) ) ) );
				$remove = array_values( array_diff( array_unique( array_map( 'intval', self::values( $request, 'remove' ) ) ), $add ) );
				if ( null === Services::org_repo()->get( $org_id ) ) {
					return Errors::not_found();
				}
				if ( true === $request->get_param( 'dry_run' ) ) {
					$present = Services::catalogue_repo()->contains( $org_id, array_merge( $add, $remove ) );
					$gone    = array_values( array_filter( $remove, static fn( int $id ): bool => ! empty( $present[ $id ] ) ) );
					return self::no_store(
						array(
							'add'      => count( array_filter( $add, static fn( int $id ): bool => empty( $present[ $id ] ) ) ),
							'remove'   => count( $gone ),
							'learners' => self::learners_with( $org_id, $gone ),
						)
					);
				}
				$actor = self::site_actor();
				return self::no_store(
					array(
						'added'   => array() === $add ? 0 : Services::catalogue()->add( $org_id, $add, $actor ),
						'removed' => array() === $remove ? 0 : Services::catalogue()->remove( $org_id, $remove, $actor ),
					)
				);
			}
		);
	}

	private static function learners_with( int $org_id, array $course_ids ): int {
		if ( array() === $course_ids ) {
			return 0;
		}
		global $wpdb;
		return (int) \RoosterLMS\Data\Db::value(
			SqlPart::of(
				'SELECT COUNT(DISTINCT user_id) FROM %i WHERE org_id = %d AND revoked_at IS NULL AND course_id IN (' . implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) . ')',
				array_merge( array( \RoosterLMS\Data\Db::table( 'grants' ), $org_id ), $course_ids )
			)
		);
	}

	public function can_add_category( \WP_REST_Request $request ) {
		unset( $request );
		return $this->can( 'rooster_lms_manage_orgs' );
	}

	public function add_category( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				return array(
					'added' => Services::catalogue()->add_category(
						self::int( $request, 'org' ),
						self::int( $request, 'category_id' ),
						(bool) $request->get_param( 'subtree' ),
						self::site_actor()
					),
				);
			}
		);
	}

	public function can_read( \WP_REST_Request $request ) {
		$org = self::int( $request, 'org' );
		if ( true === $this->can( 'rooster_lms_manage_org', $org ) ) {
			return true;
		}
		return $this->can( 'rooster_lms_view_org_reports', $org );
	}

	public function index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): array {
				$ids   = Services::catalogue_repo()->course_ids( OrgScope::for_user( self::user() ), self::int( $request, 'org' ) );
				$posts = array() === $ids ? array() : Services::posts()->for_objects( ObjectType::COURSE, $ids, $lang, false );
				$items = array();
				foreach ( $ids as $course_id ) {
					$post_id = $posts[ $course_id ] ?? 0;
					$items[] = array(
						'course_id' => $course_id,
						/* translators: %d: course ID. */
						'title'     => $post_id > 0 ? Services::posts()->title( $post_id ) : sprintf( __( 'Unavailable course #%d', 'rooster-lms' ), $course_id ),
						'url'       => $post_id > 0 ? Services::posts()->permalink( $post_id ) : '',
					);
				}
				return array( 'items' => $items );
			}
		);
	}
}
