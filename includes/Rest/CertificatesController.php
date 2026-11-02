<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Certificates\Certificate;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class CertificatesController extends Controller {

	public function register_routes(): void {
		$this->route(
			'/certificates/verify',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'verify' ),
					'permission_callback' => array( $this, 'can_verify' ),
					'args'                => array(
						'code' => Args::certificate_code(),
						'lang' => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/me/certificates',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'mine' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'after'    => Args::optional_id( __( 'Cursor: the last certificate ID of the previous page (0 = first page).', 'rooster-lms' ) ),
						'per_page' => Args::page_size( 50, 50 ),
						'lang'     => Args::lang(),
					),
				),
			)
		);
	}

	public function can_verify( \WP_REST_Request $request ): bool {
		return '' !== self::str( $request, 'code' );
	}

	public function verify( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response|\WP_Error {
				$certificate = Services::certificate_repo()->by_code( self::str( $request, 'code' ) );
				if ( null === $certificate ) {
					return Errors::not_found();
				}
				$verification = Services::certificate_renderer()->verification( $certificate, $lang );
				return self::no_store(
					array(
						'code'   => (string) $verification['code'],
						'status' => (string) $verification['status'],
						'kind'   => (int) $verification['kind'],
						'fields' => (object) $verification['fields'],
					)
				);
			}
		);
	}

	public function mine( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$limit        = self::int( $request, 'per_page' );
				$certificates = Services::certificate_repo()->for_user( self::user(), self::int( $request, 'after' ), $limit + 1 );
				$more         = count( $certificates ) > $limit;
				$certificates = array_slice( $certificates, 0, $limit );
				$titles       = Reads::titles( array_map( static fn( Certificate $c ): int => $c->course_id, $certificates ), array(), $lang );
				$renderer     = Services::certificate_renderer();
				$renderer->prime_sources( $certificates );
				$items        = array();
				foreach ( $certificates as $certificate ) {
					$course  = (string) ( $titles['courses'][ $certificate->course_id ] ?? '' );
					$items[] = Presenter::certificate( $certificate, $course, $renderer->print_url( $certificate ), $certificate->is_attendance() ? $renderer->event_title( $certificate, $lang ) : $course );
				}
				$last = end( $certificates );
				return self::no_store(
					array(
						'items' => $items,
						'next'  => $more && $last instanceof Certificate ? $last->id : null,
					)
				);
			}
		);
	}
}
