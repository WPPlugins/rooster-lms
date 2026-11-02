<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Content\CatalogueQuery;
use RoosterLMS\Content\CatalogueRow;
use RoosterLMS\Domain\Services;
use RoosterLMS\Progress\ProgressSnapshot;

defined( 'ABSPATH' ) || exit;

final class CoursesController extends Controller {

	public const ORDERBY = array( 'newest', 'title', 'category', 'popularity', 'arranged' );

	public function register_routes(): void {
		$this->route(
			'/courses',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_list' ),
					'args'                => array(
						'category'      => Args::optional_id( __( 'Canonical course category (0 = all courses).', 'rooster-lms' ) ),
						'subcategories' => Args::boolean( __( 'Whether courses of the subcategories are included.', 'rooster-lms' ), true ),
						'orderby'       => Args::choice( self::ORDERBY, 'category', __( 'Sort order. Default: the category\'s course order with a category, else newest first.', 'rooster-lms' ) ),
						'facets'        => Args::boolean( __( 'Whether the subcategory facets are included.', 'rooster-lms' ), false ),
						'enrolled'      => Args::boolean( __( 'Only the courses the user is enrolled in (needs a login).', 'rooster-lms' ), false ),
						'page'          => Args::page(),
						'per_page'      => Args::page_size( 12, 48 ),
						'lang'          => Args::lang(),
					),
				),
			)
		);
	}

	public function can_list( \WP_REST_Request $request ): bool|\WP_Error {
		$allowed = $this->catalogue_reader( $request );
		if ( true !== $allowed ) {
			return $allowed;
		}
		if ( self::user() <= 0 && true === rest_sanitize_boolean( $request->get_param( 'enrolled' ) ) ) {
			return Errors::not_logged_in();
		}
		return true;
	}

	public function index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$user     = self::user();
				$per_page = self::int( $request, 'per_page' );
				$page     = Services::course_catalogue()->page(
					$user,
					new CatalogueQuery(
						self::int( $request, 'page' ),
						$per_page,
						self::str( $request, 'orderby' ),
						(bool) $request->get_param( 'enrolled' ),
						$lang,
						self::int( $request, 'category' ),
						(bool) $request->get_param( 'subcategories' ),
						(bool) $request->get_param( 'facets' )
					)
				);
				$enrolled = array();
				foreach ( $page->rows as $row ) {
					if ( null !== $row->enrolment_status ) {
						$enrolled[] = $row->course_id;
					}
				}
				$progress = array() === $enrolled ? array() : Services::progress_repo()->for_user( $user, $enrolled );
				$scoped = array() === $enrolled ? array() : Services::progress_repo()->scoped()->for_learner( $user, $enrolled );
				$items  = array_map(
					static fn( CatalogueRow $row ): array => Presenter::catalogue_row(
						$row,
						null === $row->enrolment_status ? null : ( $progress[ $row->course_id ] ?? ProgressSnapshot::empty( $user, $row->course_id ) ),
						$scoped[ $row->course_id ] ?? null
					),
					$page->rows
				);
				return self::paged(
					array(
						'items'  => $items,
						'total'  => $page->total,
						'pages'  => $page->pages,
						'facets' => array_map( array( Presenter::class, 'facet' ), $page->facets ),
						'order'  => $page->order,
					),
					$page->total,
					$per_page
				);
			}
		);
	}
}
