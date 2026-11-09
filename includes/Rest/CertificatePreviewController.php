<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Certificates\CertificateDesign;
use RoosterLMS\Certificates\ImageRules;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class CertificatePreviewController extends Controller {

	public const CONTENT_MAX = 500000;

	public function register_routes(): void {
		$this->route(
			'/certificate-templates/(?P<id>\d+)/preview',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'preview' ),
					'permission_callback' => array( $this, 'can_preview' ),
					'args'                => array(
						'id'      => array(
							'description'       => __( 'The certificate template.', 'rooster-lms' ),
							'type'              => 'integer',
							'minimum'           => 1,
							'required'          => true,
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'rest_sanitize_request_arg',
						),
						'content' => array(
							'description'       => __( 'The template\'s content as the editor holds it.', 'rooster-lms' ),
							'type'              => 'string',
							'maxLength'         => self::CONTENT_MAX,
							'default'           => '',
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'rest_sanitize_request_arg',
						),
						'design'  => array(
							'description'       => __( 'The page design as the panel holds it (version 2; every value is bounded before use).', 'rooster-lms' ),
							'type'              => 'object',
							'default'           => array(),
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'rest_sanitize_request_arg',
						),
						'lang'    => Args::lang(),
					),
				),
			)
		);
	}

	public function can_preview( \WP_REST_Request $request ) {
		if ( self::user() <= 0 ) {
			return Errors::not_logged_in();
		}
		$id = (int) $request->get_param( 'id' );
		return PostTypes::CERTIFICATE_TPL === get_post_type( $id ) && current_user_can( 'edit_post', $id ) ? true : Errors::forbidden();
	}

	public function preview( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): array {
				$content = (string) $request->get_param( 'content' );
				if ( ! current_user_can( 'unfiltered_html' ) ) {
					$content = wp_kses_post( $content );
				}
				$raw      = $request->get_param( 'design' );
				$raw      = is_array( $raw ) ? $raw : array();
				$raw['v'] = CertificateDesign::VERSION;
				$design   = CertificateDesign::from( $raw );
				return array(
					'html'   => Services::certificate_renderer()->preview_html( $content, $design, $lang ),
					'checks' => self::checks( $design ),
				);
			}
		);
	}

	public static function checks( CertificateDesign $design ): array {
		$out = array(
			'background' => null,
			'elements'   => array(),
		);
		if ( ! class_exists( ImageRules::class ) ) {
			return $out;
		}
		if ( $design->bg_image > 0 ) {
			$out['background'] = ImageRules::check_background( $design->bg_image, $design->paper, $design->orientation, $design->bg_fit );
		}
		foreach ( $design->elements as $element ) {
			if ( 'image' === $element['source'] && (int) $element['image'] > 0 ) {
				$out['elements'][ (string) $element['id'] ] = ImageRules::check( (int) $element['image'], (float) $element['w'], 'element' );
			}
		}
		return $out;
	}
}
