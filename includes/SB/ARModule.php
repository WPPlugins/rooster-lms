<?php

namespace RoosterLMS\SB;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\Request;
use RoosterLMS\Core\Settings;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\ApparentRoot;

defined( 'ABSPATH' ) || exit;

final class ARModule {

	public const SECTION = 'rooster_lms_apparent_root';

	private const PAGE_PREFIX = 'rooster-lms';

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'admin_init', array( ApparentRoot::class, 'remember_widening' ), 1 );
		add_action( 'admin_init', array( self::class, 'settings_section' ), 20 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_media' ) );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
		add_action( 'update_option_' . Settings::OPTION, array( ApparentRoot::class, 'forget' ) );
		add_action( 'add_option_' . Settings::OPTION, array( ApparentRoot::class, 'forget' ) );
	}

	public static function settings_section(): void {
		add_settings_section( self::SECTION, __( 'Apparent root', 'rooster-lms' ), '__return_false', AdminModule::SETTINGS_SLUG );
		$fields = array(
			'apparent_root'       => array( __( 'Shown as the top', 'rooster-lms' ), 'root_field' ),
			'apparent_root_logo'  => array( __( 'Logo', 'rooster-lms' ), 'logo_field' ),
			'apparent_root_color' => array( __( 'Colour', 'rooster-lms' ), 'color_field' ),
		);
		foreach ( $fields as $key => $field ) {
			add_settings_field(
				'rooster_lms_' . $key,
				$field[0],
				array( self::class, $field[1] ),
				AdminModule::SETTINGS_SLUG,
				self::SECTION,
				array(
					'key'       => $key,
					'label_for' => 'apparent_root_logo' === $key ? '' : 'rooster-lms-' . str_replace( '_', '-', $key ),
					'help'      => array( self::class, 'help' ),
				)
			);
		}
	}

	public static function help( array $args ): array {
		$help = match ( $args['key'] ?? '' ) {
			'apparent_root' => __( 'An organisation, or a unit of one. Archived or deleted ones count as none.', 'rooster-lms' ),
			'apparent_root_logo' => __( 'The logo of the portal\'s header and of e-mails. Without one, the organisation\'s logo is used.', 'rooster-lms' ),
			'apparent_root_color' => __( 'A hex colour such as #1d4ed8. Leave empty for the organisation\'s.', 'rooster-lms' ),
			default => '',
		};
		return '' !== $help ? array( 'help' => $help ) : array();
	}

	public static function note(): string {
		return __( 'Present one organisation or unit as the top of this site, as if nothing existed above it: the portal, breadcrumbs, e-mails, certificates and the pages\' code name it instead of the organisations and units above it, and lists start from its branch. A portal page can choose its own (below this one) in its block, shortcode or widget. Administrators still see everything in wp-admin.', 'rooster-lms' );
	}

	public static function root_field(): void {
		$current = (string) Settings::get( 'apparent_root' );
		$choices = ApparentRoot::choices( Switcher::current() );
		echo '<select id="rooster-lms-apparent-root" name="' . esc_attr( Settings::OPTION ) . '[apparent_root]" class="' . esc_attr( \RoosterLMS\UI\Ui::select_class() ) . '">';
		echo '<option value="">' . esc_html__( '— The true root (none) —', 'rooster-lms' ) . '</option>';
		foreach ( $choices as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $current, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		if ( '' !== $current && ! isset( $choices[ $current ] ) ) {
			echo '<option value="' . esc_attr( $current ) . '" selected>' . esc_html( $current ) . '</option>';
		}
		echo '</select>';
	}

	public static function logo_field(): void {
		$logo    = (int) Settings::get( 'apparent_root_logo' );
		$preview = $logo > 0 ? (string) wp_get_attachment_image( $logo, 'thumbnail', false, array( 'alt' => '' ) ) : '';
		echo '<div class="rooster-lms-logo-preview" data-rooster-lms-logo-preview="rooster-lms-apparent-root-logo" data-none="' . esc_attr__( 'No logo', 'rooster-lms' ) . '">'
			. ( '' !== $preview ? wp_kses_post( $preview ) : '<span class="rooster-lms-logo-none">' . esc_html__( 'No logo', 'rooster-lms' ) . '</span>' ) . '</div>';
		printf(
			'<input type="hidden" id="rooster-lms-apparent-root-logo" name="%1$s[apparent_root_logo]" value="%2$s" /><p class="rooster-lms-logo-actions">%3$s</p>',
			esc_attr( Settings::OPTION ),
			esc_attr( $logo > 0 ? (string) $logo : '' ),
			wp_kses( \RoosterLMS\UI\Ui::media_buttons( 'rooster-lms-apparent-root-logo', $logo > 0 ), \RoosterLMS\UI\Kses::admin() )
		);
	}

	public static function color_field(): void {
		printf(
			'<input type="text" id="rooster-lms-apparent-root-color" name="%1$s[apparent_root_color]" value="%2$s" class="' . esc_attr( \RoosterLMS\UI\Ui::input_class( 'code', array( 'short' => true, 'code' => true ) ) ) . '" maxlength="7" pattern="#?[0-9a-fA-F]{3}([0-9a-fA-F]{3})?" />',
			esc_attr( Settings::OPTION ),
			esc_attr( (string) Settings::get( 'apparent_root_color' ) )
		);
	}

	public static function enqueue_media( $hook_suffix ): void {
		unset( $hook_suffix );
		if ( AdminModule::SETTINGS_SLUG === Request::page() && current_user_can( 'upload_files' ) ) {
			wp_enqueue_media();
		}
	}

	public static function notice(): void {
		$page = Request::page();
		if ( ! str_starts_with( $page, self::PAGE_PREFIX ) || AdminModule::SETTINGS_SLUG === $page || null === ApparentRoot::resolve() || ! ApparentRoot::site_admin() ) {
			return;
		}
		$node  = ApparentRoot::resolve();
		$label = 'unit' === $node['kind'] ? ApparentRoot::name( Switcher::current() ) : (string) ( \RoosterLMS\Domain\Services::org_repo()->names( array( $node['id'] ), Switcher::current() )[ $node['id'] ] ?? '' );
		if ( ApparentRoot::widened() ) {
			/* translators: %s: the name of the apparent root. */
			$text = sprintf( __( 'Lists show everything, also above the apparent root “%s”.', 'rooster-lms' ), $label );
			$link = add_query_arg( ApparentRoot::WIDEN_ARG, 'branch' );
			$cta  = __( 'Show its branch only', 'rooster-lms' );
		} else {
			/* translators: %s: the name of the apparent root. */
			$text = sprintf( __( 'Lists start at the apparent root “%s”.', 'rooster-lms' ), $label );
			$link = add_query_arg( ApparentRoot::WIDEN_ARG, 'all' );
			$cta  = __( 'Show everything', 'rooster-lms' );
		}
		echo '<div class="notice notice-info rooster-lms-ar-notice"><p>' . esc_html( $text ) . ' <a href="' . esc_url( $link ) . '">' . esc_html( $cta ) . '</a></p></div>';
	}
}
