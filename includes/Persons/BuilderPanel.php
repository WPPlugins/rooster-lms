<?php

namespace RoosterLMS\Persons;

use RoosterLMS\Admin\Builder;
use RoosterLMS\Admin\CategoryTreePage;
use RoosterLMS\Domain\Users;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\UI\Assets;

defined( 'ABSPATH' ) || exit;

final class BuilderPanel {

	public const HANDLE = 'rooster-lms-persons-builder';

	public const BOOT_GLOBAL = 'roosterLmsPersonsBuilder';

	public const LINKS_GLOBAL = 'roosterLmsPersonsBuilderLinks';

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'admin_footer', array( self::class, 'enqueue' ), 1 );
		add_action( 'wp_footer', array( self::class, 'enqueue' ), 1 );
	}

	public static function enqueue(): void {
		if ( wp_script_is( self::HANDLE, 'enqueued' ) || ! wp_script_is( Builder::HANDLE, 'enqueued' ) || wp_script_is( Builder::HANDLE, 'done' ) ) {
			return;
		}
		$user   = get_current_user_id();
		$org_id = $user > 0 ? self::builder_org( $user ) : 0;
		if ( $user <= 0 || $org_id <= 0 ) {
			return;
		}
		$boot = self::boot( $org_id, $user );
		if ( ! $boot['canManagePersons'] || '' === self::register_script() ) {
			return;
		}
		$links = $boot['site'] ? self::admin_links() : null;
		wp_add_inline_script(
			self::HANDLE,
			'window.' . self::BOOT_GLOBAL . ' = ' . wp_json_encode( $boot, JSON_HEX_TAG | JSON_HEX_AMP ) . ';'
				. ( null !== $links ? 'window.' . self::LINKS_GLOBAL . ' = ' . wp_json_encode( $links, JSON_HEX_TAG | JSON_HEX_AMP ) . ';' : '' ),
			'before'
		);
		wp_enqueue_script( self::HANDLE );
		if ( wp_style_is( self::HANDLE, 'registered' ) ) {
			wp_enqueue_style( self::HANDLE );
		}
	}

	public static function builder_org( int $user_id = 0 ): int {
		$before = wp_scripts()->get_data( Builder::HANDLE, 'before' );
		$prefix = 'window.' . Builder::BOOT_GLOBAL . ' = ';
		foreach ( is_array( $before ) ? $before : array() as $code ) {
			if ( ! is_string( $code ) || ! str_starts_with( $code, $prefix ) ) {
				continue;
			}
			$boot = json_decode( rtrim( substr( $code, strlen( $prefix ) ), "; \n\r\t" ), true );
			if ( is_array( $boot ) && 'org' === ( $boot['mode'] ?? '' ) && is_int( $boot['orgId'] ?? null ) ) {
				if ( $user_id > 0 && isset( $boot['userId'] ) && (int) $boot['userId'] !== $user_id ) {
					return 0;
				}
				return max( 0, $boot['orgId'] );
			}
		}
		return 0;
	}

	public static function register_script(): string {
		if ( wp_script_is( self::HANDLE, 'registered' ) ) {
			return self::HANDLE;
		}
		$dir  = CategoryTreePage::build_dir();
		$root = untrailingslashit( wp_normalize_path( ROOSTER_LMS_DIR ) );
		if ( '' === $dir || ! str_starts_with( $dir . '/', $root . '/' ) || ! is_readable( $dir . '/persons-builder.js' ) || ! is_readable( $dir . '/persons-builder.asset.php' ) ) {
			return '';
		}
		$meta    = include $dir . '/persons-builder.asset.php';
		$meta    = is_array( $meta ) ? $meta : array();
		$version = is_string( $meta['version'] ?? null ) ? $meta['version'] : ROOSTER_LMS_VERSION;
		$deps    = array_values( array_unique( array_merge( array( Builder::HANDLE, 'wp-api-fetch', 'wp-element', 'wp-hooks', 'wp-i18n', 'wp-url' ), array_filter( (array) ( $meta['dependencies'] ?? array() ), 'is_string' ) ) ) );
		$url     = plugins_url( ltrim( substr( $dir, strlen( $root ) ), '/' ) . '/', ROOSTER_LMS_FILE );
		wp_register_script( self::HANDLE, $url . 'persons-builder.js', $deps, $version, array( 'in_footer' => true ) );
		wp_set_script_translations( self::HANDLE, 'rooster-lms', ROOSTER_LMS_DIR . 'languages' );
		if ( is_readable( $dir . '/persons-builder.css' ) ) {
			wp_register_style( self::HANDLE, $url . 'persons-builder.css', wp_style_is( Builder::HANDLE, 'registered' ) ? array( Builder::HANDLE ) : array( Assets::UI ), $version );
			wp_style_add_data( self::HANDLE, 'rtl', 'replace' );
		}
		return self::HANDLE;
	}

	public static function admin_links(): array {
		return array(
			'person'    => PersonsModule::admin_url(
				array(
					'tab'    => 'persons',
					'action' => 'edit',
				)
			),
			'committee' => PersonsModule::admin_url(
				array(
					'tab'    => 'committees',
					'action' => 'edit',
				)
			),
		);
	}

	public static function boot( int $org_id, int $user_id ): array {
		$site  = $user_id > 0 && Users::can( $user_id, PersonCaps::SITE_CAP );
		$scope = $user_id > 0 ? OrgScope::for_user( $user_id ) : null;
		$org   = $site || ( null !== $scope && $scope->can_manage( $org_id ) );
		$units = $org ? null : ( null === $scope ? array() : ( $scope->unit_scope( $org_id, MemberRole::MANAGER->value ) ?? array() ) );
		return array(
			'api'              => 1,
			'canManagePersons' => $org || array() !== $units,
			'orgId'            => $org_id,
			'org'              => $org,
			'units'            => null === $units ? null : array_values( array_map( 'intval', $units ) ),
			'site'             => $site,
		);
	}
}
