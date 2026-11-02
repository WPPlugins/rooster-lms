<?php

namespace RoosterLMS\Admin\Home;

use RoosterLMS\Account\RoosterAccount;

defined( 'ABSPATH' ) || exit;

final class Addons {

	public const SLUGS = array(
		'lms-pro' => Registry::PRO,
		'lti'     => Registry::LTI,
	);

	public const ACCOUNT_PATH = '/my-account/';

	private static ?string $plugin_dir = null;

	public static function use_plugin_dir( ?string $dir ): void {
		self::$plugin_dir = $dir;
	}

	public static function basename( string $slug ): string {
		$dir = self::SLUGS[ $slug ] ?? '';
		return '' === $dir ? '' : $dir . '/' . $dir . '.php';
	}

	public static function installed( string $slug ): bool {
		$basename = self::basename( $slug );
		if ( '' === $basename ) {
			return false;
		}
		return null !== self::$plugin_dir ? file_exists( self::$plugin_dir . '/' . $basename ) : \RoosterLMS\Core\PluginFiles::installed( $basename );
	}

	public static function activate_url( string $slug ): string {
		$basename = self::basename( $slug );
		if ( '' === $basename || ! current_user_can( 'activate_plugin', $basename ) ) {
			return '';
		}
		return wp_nonce_url( admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( $basename ) ), 'activate-plugin_' . $basename );
	}

	public static function downloads_url(): string {
		return StatusRows::offer()['downloads_url'];
	}

	public static function default_downloads_url(): string {
		return RoosterAccount::hub_url() . self::ACCOUNT_PATH;
	}

	public static function upload_url(): string {
		if ( ! current_user_can( 'upload_plugins' ) ) {
			return '';
		}
		return is_multisite() ? network_admin_url( 'plugin-install.php?tab=upload' ) : admin_url( 'plugin-install.php?tab=upload' );
	}
}
