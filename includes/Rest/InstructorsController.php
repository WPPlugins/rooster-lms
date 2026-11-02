<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Core\InstructorCaps;
use RoosterLMS\Orgs\ProtectedAccounts;

defined( 'ABSPATH' ) || exit;

final class InstructorsController extends Controller {

	public const MAX_ITEMS = 20;

	public function register_routes(): void {
		$this->route(
			'/courses/(?P<id>\d+)/staff-candidates',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'candidates' ),
					'permission_callback' => array( $this, 'can_manage_staff' ),
					'args'                => array(
						'id'     => Args::id( __( 'Canonical course ID.', 'rooster-lms' ) ),
						'search' => array_merge(
							Args::search(),
							array(
								'description' => __( 'The words typed (2 to 100 characters).', 'rooster-lms' ),
								'minLength'   => 2,
								'required'    => true,
							)
						),
						'lang'   => Args::lang(),
					),
				),
			)
		);
	}

	public function can_manage_staff( \WP_REST_Request $request ) {
		return $this->can( InstructorCaps::MANAGE_STAFF, self::int( $request, 'id' ) );
	}

	public function candidates( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				return self::no_store( array( 'items' => self::search( self::str( $request, 'search' ), get_current_user_id() ) ) );
			}
		);
	}

	public static function search( string $search, int $user_id ): array {
		$search = trim( $search );
		if ( '' === $search ) {
			return array();
		}
		$admin  = user_can( $user_id, 'rooster_lms_manage_orgs' );
		$emails = user_can( $user_id, 'list_users' );
		$query  = new \WP_User_Query(
			array(
				'search'         => '*' . $search . '*',
				'search_columns' => array( 'user_login', 'user_email', 'display_name' ),
				'number'         => self::MAX_ITEMS + ( $admin ? 0 : 10 ),
				'orderby'        => 'display_name',
				'order'          => 'ASC',
				'fields'         => array( 'ID', 'display_name', 'user_email' ),
				'count_total'    => false,
			)
		);
		$out    = array();
		foreach ( (array) $query->get_results() as $user ) {
			$id = (int) $user->ID;
			if ( ! $admin && ProtectedAccounts::is_protected( $id ) ) {
				continue;
			}
			$out[] = array(
				'user_id'      => $id,
				'display_name' => (string) $user->display_name,
				'email'        => $emails ? (string) $user->user_email : '',
				'avatar'       => \RoosterLMS\UI\Avatar::url( $id, 48 ),
			);
			if ( count( $out ) >= self::MAX_ITEMS ) {
				break;
			}
		}
		return $out;
	}
}
