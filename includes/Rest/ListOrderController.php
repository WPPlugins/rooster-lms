<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Admin\ListOrder;

defined( 'ABSPATH' ) || exit;

final class ListOrderController extends Controller {

	public function register_routes(): void {
		$this->route(
			'/admin/list-order',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'save' ),
					'permission_callback' => array( $this, 'can_save' ),
					'args'                => array(
						'post_type' => array(
							'description'       => __( 'The listed post type.', 'rooster-lms' ),
							'type'              => 'string',
							'enum'              => ListOrder::post_types(),
							'required'          => true,
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'rest_sanitize_request_arg',
						),
						'ids'       => array(
							'description'       => __( 'The page\'s posts in their new order.', 'rooster-lms' ),
							'type'              => 'array',
							'items'             => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'minItems'          => 1,
							'maxItems'          => 1000,
							'required'          => true,
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'rest_sanitize_request_arg',
						),
						'lang'      => Args::lang(),
					),
				),
			)
		);
	}

	public function can_save( \WP_REST_Request $request ) {
		if ( self::user() <= 0 ) {
			return Errors::not_logged_in();
		}
		$type = get_post_type_object( (string) $request->get_param( 'post_type' ) );
		return null !== $type && current_user_can( $type->cap->edit_posts ) ? true : Errors::forbidden();
	}

	public function save( \WP_REST_Request $request ) {
		$type   = (string) $request->get_param( 'post_type' );
		$ids    = array_values( array_unique( array_map( 'intval', (array) $request->get_param( 'ids' ) ) ) );
		$orders = array();
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post instanceof \WP_Post || $type !== $post->post_type || ! current_user_can( 'edit_post', $id ) ) {
				return Errors::forbidden();
			}
			$orders[] = (int) $post->menu_order;
		}
		return new \WP_REST_Response( array( 'changed' => ListOrder::apply( $ids, $orders ) ), 200 );
	}
}
