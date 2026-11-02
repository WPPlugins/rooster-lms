<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Admin\Home\HomePage;
use RoosterLMS\Admin\Home\Personas;
use RoosterLMS\Admin\Home\Prefs;
use RoosterLMS\Admin\Questions\QuestionsPage;
use RoosterLMS\Admin\Home\Registry;
use RoosterLMS\CourseBuilder\EditorPreference;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\InterfaceLanguage;
use RoosterLMS\Orgs\Builder\Access;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\OrgStatus;

defined( 'ABSPATH' ) || exit;

final class UiPrefsController extends Controller {

	public const MAX_PINS = 24;

	public const BUILDER_ORGS = 20;

	public function register_routes(): void {
		$key = array(
			'description'       => __( 'The preference.', 'rooster-lms' ),
			'type'              => 'string',
			'enum'              => Prefs::KEYS,
			'required'          => true,
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => 'rest_sanitize_request_arg',
		);
		$this->route(
			'/admin/ui-prefs',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'save' ),
					'permission_callback' => array( $this, 'can_save' ),
					'args'                => array(
						'key'   => $key,
						'value' => array(
							'description'       => __( 'The new value: pinned item IDs, the columns of section keys, persona keys, (key builder) {dismissed: [organisation IDs], density}, (key editor) designer or block, (key ui_language) profile or switcher, or (key hints) the dismissed hint IDs.', 'rooster-lms' ),
							'type'              => array( 'string', 'array', 'object' ),
							'maxItems'          => 64,
							'maxLength'         => 32,
							'required'          => true,
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'rest_sanitize_request_arg',
						),
						'lang'  => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'reset' ),
					'permission_callback' => array( $this, 'can_save' ),
					'args'                => array(
						'key'  => $key,
						'lang' => Args::lang(),
					),
				),
			)
		);
	}

	public function can_save( \WP_REST_Request $request ) {
		if ( self::user() <= 0 ) {
			return Errors::not_logged_in();
		}
		if ( Prefs::EDITOR === $request->get_param( 'key' ) ) {
			return EditorPreference::may_choose( self::user() ) ? true : Errors::forbidden();
		}
		if ( Prefs::UI_LANGUAGE === $request->get_param( 'key' ) ) {
			return InterfaceLanguage::available() ? true : Errors::forbidden();
		}
		if ( Prefs::PORTAL_WIDTH === $request->get_param( 'key' ) ) {
			return true;
		}
		if ( in_array( $request->get_param( 'key' ), array( Prefs::BUILDER, Prefs::BUILDER_PANE ), true ) ) {
			$scope = OrgScope::for_user( self::user() );
			return $scope->is_site_wide() || array() !== $scope->scoped_org_ids( OrgScope::MANAGE_MASK ) || self::builds_pending( $request->get_param( 'value' ) ) ? true : Errors::forbidden();
		}
		return HomePage::exists() ? true : Errors::forbidden();
	}

	private static function builds_pending( $value ): bool {
		$ids = is_array( $value ) && isset( $value['dismissed'] ) && is_array( $value['dismissed'] ) ? $value['dismissed'] : array();
		foreach ( array_slice( array_unique( array_filter( array_map( 'absint', $ids ) ) ), -self::BUILDER_ORGS ) as $org_id ) {
			$org = Services::org_repo()->get( $org_id );
			if ( null !== $org && OrgStatus::PENDING === $org->status && Access::pending_builder( $org, self::user() ) ) {
				return true;
			}
		}
		return false;
	}

	public function save( \WP_REST_Request $request ) {
		$key   = (string) $request->get_param( 'key' );
		$value = self::clean( $key, $request->get_param( 'value' ) );
		if ( null === $value ) {
			return new \WP_Error( 'rest_invalid_param', __( 'That value does not fit this preference.', 'rooster-lms' ), array( 'status' => 400 ) );
		}
		if ( ! Prefs::set( self::user(), $key, $value ) ) {
			return new \WP_Error( 'rest_invalid_param', __( 'That value does not fit this preference.', 'rooster-lms' ), array( 'status' => 400 ) );
		}
		return new \WP_REST_Response(
			array(
				'key'   => $key,
				'value' => $value,
			),
			200
		);
	}

	public function reset( \WP_REST_Request $request ): \WP_REST_Response {
		$key = (string) $request->get_param( 'key' );
		Prefs::delete( self::user(), $key );
		return new \WP_REST_Response(
			array(
				'key'   => $key,
				'value' => null,
			),
			200
		);
	}

	public static function clean( string $key, $value ): array|string|null {
		if ( Prefs::EDITOR === $key ) {
			return is_string( $value ) && in_array( $value, EditorPreference::CHOICES, true ) ? $value : null;
		}
		if ( Prefs::UI_LANGUAGE === $key ) {
			return is_string( $value ) && in_array( $value, InterfaceLanguage::CHOICES, true ) ? $value : null;
		}
		if ( Prefs::QUESTIONS_VIEW === $key ) {
			return is_string( $value ) && in_array( $value, QuestionsPage::VIEWS, true ) ? $value : null;
		}
		if ( ! is_array( $value ) ) {
			return null;
		}
		if ( Prefs::BUILDER === $key ) {
			return self::clean_builder( $value );
		}
		if ( Prefs::FIELD_SIZES === $key ) {
			return self::clean_sizes( $value );
		}
		if ( Prefs::OUTLINE === $key ) {
			return self::clean_dock( $value, array( 'tab', 'left', 'right', 'floating' ) );
		}
		if ( Prefs::BUILDER_PANE === $key ) {
			return self::clean_dock( $value, array( 'left', 'right', 'floating' ) );
		}
		if ( Prefs::PORTAL_WIDTH === $key ) {
			return \RoosterLMS\UI\PortalWidth::clean( $value );
		}
		if ( ! array_is_list( $value ) ) {
			return null;
		}
		if ( Prefs::HINTS === $key ) {
			$clean = array_values( array_intersect( Prefs::HINT_IDS, array_map( 'strval', $value ) ) );
			return count( $clean ) === count( array_unique( array_map( 'strval', $value ) ) ) ? $clean : null;
		}
		return null;
	}

	private static function clean_sizes( array $value ): ?array {
		if ( count( $value ) > Prefs::FIELD_SIZES_MAX ) {
			return null;
		}
		$out = array();
		foreach ( $value as $name => $px ) {
			if ( ! is_string( $name ) || 1 !== preg_match( '/^[a-z0-9_.-]{1,40}$/', $name ) || ! is_numeric( $px ) || (int) $px < 60 || (int) $px > 2000 ) {
				return null;
			}
			$out[ $name ] = (int) $px;
		}
		return $out;
	}

	private static function clean_dock( array $value, array $modes ): ?array {
		$ranges = array(
			'x' => array( 0, 10000 ),
			'y' => array( 0, 10000 ),
			'w' => array( 240, 2000 ),
			'h' => array( 120, 4000 ),
		);
		if ( array() !== array_diff( array_keys( $value ), array( 'mode', 'x', 'y', 'w', 'h', 'folded' ) ) ) {
			return null;
		}
		if ( ! in_array( $value['mode'] ?? null, $modes, true ) ) {
			return null;
		}
		$out = array( 'mode' => (string) $value['mode'] );
		foreach ( $ranges as $name => list( $min, $max ) ) {
			if ( ! array_key_exists( $name, $value ) || null === $value[ $name ] ) {
				continue;
			}
			if ( ! is_numeric( $value[ $name ] ) || (int) $value[ $name ] < $min || (int) $value[ $name ] > $max ) {
				return null;
			}
			$out[ $name ] = (int) $value[ $name ];
		}
		if ( array_key_exists( 'folded', $value ) ) {
			if ( ! is_bool( $value['folded'] ) ) {
				return null;
			}
			$out['folded'] = $value['folded'];
		}
		return $out;
	}

	private static function clean_builder( array $value ): ?array {
		if ( array() !== array_diff( array_keys( $value ), array( 'dismissed', 'density' ) ) ) {
			return null;
		}
		$out = array();
		if ( array_key_exists( 'dismissed', $value ) ) {
			if ( ! is_array( $value['dismissed'] ) ) {
				return null;
			}
			$ids = array();
			foreach ( $value['dismissed'] as $id ) {
				if ( ! is_numeric( $id ) || (int) $id <= 0 ) {
					return null;
				}
				$ids[ (int) $id ] = (int) $id;
			}
			$out['dismissed'] = array_slice( array_values( $ids ), -self::BUILDER_ORGS );
		}
		if ( array_key_exists( 'density', $value ) ) {
			if ( ! in_array( $value['density'], array( 'comfortable', 'compact' ), true ) ) {
				return null;
			}
			$out['density'] = $value['density'];
		}
		return $out;
	}
}
