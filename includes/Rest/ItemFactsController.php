<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Assessment\Reports\ItemFacts;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Users;

defined( 'ABSPATH' ) || exit;

final class ItemFactsController extends Controller {

	protected function route( string $path, array $endpoints ): void {
		parent::route( $path, Args::strict( $path, $endpoints ) );
	}

	public function register_routes(): void {
		$this->route(
			'/questions/(?P<id>\d+)/facts',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'facts' ),
					'permission_callback' => array( $this, 'can_edit_question' ),
					'args'                => array(
						'id' => Args::id( __( 'Question ID.', 'rooster-lms' ) ),
					),
				),
			)
		);
	}

	public function can_edit_question( \WP_REST_Request $request ) {
		$user = self::user();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		$id   = self::int( $request, 'id' );
		$post = $id > 0 ? Db::value( 'SELECT u.home_post_id FROM %i q JOIN %i u ON u.id = q.unit_id WHERE q.id = %d', Db::table( 'questions' ), Db::table( 'units' ), $id ) : null;
		if ( null === $post || (int) $post <= 0 ) {
			return Errors::not_found();
		}
		return Users::can( $user, 'edit_post', (int) $post ) ? true : Errors::forbidden();
	}

	public function facts( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response|\WP_Error {
				$facts = ( new ItemFacts() )->for_question( self::int( $request, 'id' ) );
				return null === $facts ? Errors::not_found() : self::no_store( $facts );
			}
		);
	}
}
