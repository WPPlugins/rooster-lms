<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Core\Settings;
use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Enrolment\ChangeResult;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

abstract class Controller {

	public const NAMESPACE = 'rooster-lms/v1';

	protected const ADMIN_MARKUP = false;

	abstract public function register_routes(): void;

	protected function route( string $path, array $endpoints ): void {
		register_rest_route( 'rooster-lms/v1', $path, $endpoints );
	}

	public function logged_in( \WP_REST_Request $request ) {
		unset( $request );
		return get_current_user_id() > 0 ? true : Errors::not_logged_in();
	}

	public function catalogue_reader( \WP_REST_Request $request ): bool|\WP_Error {
		if ( get_current_user_id() > 0 || ! Settings::get( 'private_catalogue' ) ) {
			return true;
		}
		return self::is_course_listing( $request ) ? Errors::not_logged_in() : true;
	}

	protected static function is_course_listing( \WP_REST_Request $request ): bool {
		return '/' . self::NAMESPACE . '/courses' === untrailingslashit( (string) $request->get_route() );
	}

	protected function can( string $cap, ...$args ) {
		if ( get_current_user_id() <= 0 ) {
			return Errors::not_logged_in();
		}
		return current_user_can( $cap, ...$args ) ? true : Errors::forbidden();
	}

	protected function run( \WP_REST_Request $request, callable $callback ) {
		$was    = static::ADMIN_MARKUP ? \RoosterLMS\UI\Ui::admin_fragment() : null;
		$lang   = self::lang( $request );
		$locale = 'user' !== $request->get_param( '_locale' );
		try {
			$result = Switcher::with(
				$lang,
				static function () use ( $callback, $lang ) {
					try {
						return $callback( $lang );
					} catch ( DomainError $e ) {
						return Errors::domain( $e );
					} catch ( DbError $e ) {
						return Errors::db( $e );
					}
				},
				$locale
			);
		} finally {
			if ( null !== $was ) {
				\RoosterLMS\UI\Ui::admin_fragment( $was );
			}
		}
		return $result instanceof \WP_Error ? $result : rest_ensure_response( $result );
	}

	protected static function lang( \WP_REST_Request $request ): string {
		$lang = $request->get_param( 'lang' );
		$lang = is_string( $lang ) ? Language::normalize( $lang ) : '';
		return '' !== $lang ? $lang : Language::normalize( Providers::current()->current_language() );
	}

	protected static function paged( array $data, int $total, int $per_page ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data, 200 );
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) self::pages( $total, $per_page ) );
		return $response;
	}

	protected static function no_store( array $data, int $status = 200 ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data, $status );
		$response->header( 'Cache-Control', 'no-store, private, max-age=0' );
		return $response;
	}

	protected static function pages( int $total, int $per_page ): int {
		return $per_page > 0 ? (int) ceil( $total / $per_page ) : 0;
	}

	protected static function user(): int {
		return get_current_user_id();
	}

	protected static function org_actor(): Actor {
		$user = self::user();
		return OrgScope::for_user( $user )->is_site_wide() ? Actor::admin( $user ) : Actor::manager( $user );
	}

	protected static function site_actor(): Actor {
		return Actor::admin( self::user() );
	}

	protected function object_permission( bool $allowed ) {
		$user = self::user();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		if ( $allowed ) {
			return true;
		}
		$scope = OrgScope::for_user( $user );
		if ( ! $scope->is_site_wide() && array() === $scope->org_ids( MemberRole::MANAGER->value ) ) {
			return Errors::forbidden();
		}
		return Errors::not_found();
	}

	protected static function change( ChangeResult $result, array $extra = array() ) {
		if ( $result->needs_confirmation && ! $result->applied ) {
			return Errors::needs_confirmation( $result );
		}
		return new \WP_REST_Response( array_merge( $result->to_array(), $extra ), $result->run_id > 0 ? 202 : 200 );
	}

	protected static function upload( \WP_REST_Request $request, string $field, int $max_bytes, array $exts ) {
		$files = $request->get_file_params();
		$file  = is_array( $files ) ? ( $files[ $field ] ?? null ) : null;
		if ( ! is_array( $file ) || ! isset( $file['tmp_name'], $file['name'] ) || ! is_string( $file['tmp_name'] ) || ! is_string( $file['name'] ) ) {
			return new \WP_Error(
				'rest_missing_callback_param',
				/* translators: %s: parameter name. */
				sprintf( __( 'Missing parameter(s): %s', 'rooster-lms' ), $field ),
				array(
					'status' => 400,
					'params' => array( $field ),
				)
			);
		}
		$error = (int) ( $file['error'] ?? UPLOAD_ERR_OK );
		if ( UPLOAD_ERR_INI_SIZE === $error || UPLOAD_ERR_FORM_SIZE === $error ) {
			return Errors::file_rejected( 'size', 413 );
		}
		$path = $file['tmp_name'];
		if ( UPLOAD_ERR_OK !== $error || '' === $path || ! self::is_upload( $path ) ) {
			return Errors::file_rejected( 'upload' );
		}
		$size = (int) filesize( $path );
		if ( $size > $max_bytes ) {
			return Errors::file_rejected( 'size', 413 );
		}
		$name = sanitize_file_name( $file['name'] );
		$ext  = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( $size <= 0 || ! in_array( $ext, $exts, true ) ) {
			return Errors::file_rejected( 'type' );
		}
		return array(
			'path' => $path,
			'name' => $name,
			'ext'  => $ext,
			'size' => $size,
		);
	}

	private static function is_upload( string $path ): bool {
		if ( defined( 'DIR_TESTDATA' ) && DIR_TESTDATA ) {
			return is_file( $path );
		}
		return is_uploaded_file( $path );
	}

	protected function deliver( callable $write ) {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		$write( null );
		self::terminate();
		return new \WP_REST_Response( null, 200 );
	}

	private static function terminate(): void {
		exit;
	}

	protected static function int( \WP_REST_Request $request, string $name ): int {
		$value = $request->get_param( $name );
		return is_numeric( $value ) ? (int) $value : 0;
	}

	protected static function str( \WP_REST_Request $request, string $name ): string {
		$value = $request->get_param( $name );
		return is_scalar( $value ) ? (string) $value : '';
	}

	protected static function values( \WP_REST_Request $request, string $name ): array {
		$value = $request->get_param( $name );
		return is_array( $value ) ? array_values( $value ) : array();
	}
}
