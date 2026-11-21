<?php
/**
 * Plugin Name:       Rooster LMS
 * Plugin URI:        https://rooster.systems/get-rooster-lms
 * Description:       A learning management system for several autonomous organisations on one site: courses, lessons, quizzes, organisations, managers, enrolment and reports.
 * Version:           2.2.2
 * Requires at least: 7.1
 * Requires PHP:      8.1
 * Author:            Oxford Metadata
 * Author URI:        https://oxfordmetadata.co.uk/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       rooster-lms
 * Rooster Contracts: C2@2, C3@1, C5@1, C6@1, C7@1, C11@1
 * Domain Path:       /languages
 *
 * @package RoosterLMS
 */

defined( 'ABSPATH' ) || exit;

define( 'ROOSTER_LMS_VERSION', '2.2.2' );
define( 'ROOSTER_LMS_FILE', __FILE__ );
define( 'ROOSTER_LMS_DIR', plugin_dir_path( __FILE__ ) );
define( 'ROOSTER_LMS_MIN_PHP', '8.1' );
define( 'ROOSTER_LMS_MIN_WP', '7.1' ); // RX2: WordPress 7.1 is the floor (the Rooster Zero brief, item 13; owner 2026-10-21).

// WordPress refuses to activate the plugin below the header minimums. This check covers a plugin that is already
// active when the server's PHP or WordPress is downgraded: it stays loaded but inert, with a notice.
if ( version_compare( PHP_VERSION, ROOSTER_LMS_MIN_PHP, '<' ) || version_compare( get_bloginfo( 'version' ), ROOSTER_LMS_MIN_WP, '<' ) ) {
	add_action(
		'admin_notices',
		static function () {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: minimum PHP version, 2: minimum WordPress version. */
						__( 'Rooster LMS needs PHP %1$s and WordPress %2$s or later. It is not running.', 'rooster-lms' ),
						ROOSTER_LMS_MIN_PHP,
						ROOSTER_LMS_MIN_WP
					)
				)
			);
		}
	);
	return;
}

require_once ROOSTER_LMS_DIR . 'includes/Autoloader.php';
\RoosterLMS\Autoloader::register();
// Public functions for themes and add-ons (rooster_lms_current_look()).
require_once ROOSTER_LMS_DIR . 'includes/functions.php';

// Action Scheduler (bundled under vendor/, the only Composer package that ships) registers itself and picks the
// newest copy on the site at plugins_loaded 0.
if ( file_exists( ROOSTER_LMS_DIR . 'vendor/woocommerce/action-scheduler/action-scheduler.php' ) ) {
	require_once ROOSTER_LMS_DIR . 'vendor/woocommerce/action-scheduler/action-scheduler.php';
}

// The common blocks package (lib/rooster-blocks: the Elementor widget factory): notes this copy; the newest copy on the
// site loads on init, when Elementor\ElementorModule registers our blocks with it. No hook here.
if ( file_exists( ROOSTER_LMS_DIR . 'lib/rooster-blocks/rooster-blocks.php' ) ) {
	require_once ROOSTER_LMS_DIR . 'lib/rooster-blocks/rooster-blocks.php';
	rooster_blocks_register( ROOSTER_LMS_DIR . 'lib/rooster-blocks', '', plugins_url( 'lib/rooster-blocks', __FILE__ ) );
}

register_activation_hook( __FILE__, array( \RoosterLMS\Core\Installer::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \RoosterLMS\Core\Installer::class, 'deactivate' ) );

\RoosterLMS\Core\Plugin::instance()->boot();
