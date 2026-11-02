<?php

namespace RoosterLMS\H5P;

defined( 'ABSPATH' ) || exit;

final class Health {

	public const TEST = 'rooster_lms_h5p_engine';

	public function register(): void {
		add_filter( 'site_status_tests', array( $this, 'tests' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
	}

	public function tests( $tests ) {
		if ( ! is_array( $tests ) ) {
			return $tests;
		}
		$tests['direct'][ self::TEST ] = array(
			'label' => __( 'Rooster H5P engine', 'rooster-lms' ),
			'test'  => array( $this, 'run' ),
		);
		return $tests;
	}

	public function run(): array {
		$badge = array(
			'label' => __( 'Rooster LMS', 'rooster-lms' ),
			'color' => 'blue',
		);
		$out   = array(
			'label'       => '',
			'status'      => 'good',
			'badge'       => $badge,
			'description' => '',
			'actions'     => '',
			'test'        => self::TEST,
		);
		switch ( Loader::status() ) {
			case LoaderStatus::READY:
				$out['label']       = __( 'The Rooster H5P engine is ready', 'rooster-lms' );
				$out['description'] = '<p>' . esc_html(
					sprintf(
						/* translators: 1: H5P core API version (e.g. 1.28), 2: the H5P plugin version the libraries come from. */
						__( 'H5P core API %1$s (the libraries of H5P plugin %2$s, bundled with Rooster LMS). Content types are installed from the H5P Hub or from .h5p files.', 'rooster-lms' ),
						Engine::api_version(),
						Engine::version()
					)
				) . '</p>';
				$out = self::ready_details( $out );
				break;
			case LoaderStatus::FOREIGN_CORE:
				$out['label']       = __( 'The H5P plugin is active: the Rooster H5P engine is off', 'rooster-lms' );
				$out['status']      = 'critical';
				$out['description'] = '<p>' . esc_html( self::conflict_text() ) . '</p>';
				$out['actions']     = '<p><a href="' . esc_url( admin_url( 'plugins.php' ) ) . '">' . esc_html__( 'Manage plugins', 'rooster-lms' ) . '</a></p>';
				break;
			default:
				$out['label']       = __( 'The bundled H5P libraries are missing', 'rooster-lms' );
				$out['status']      = 'critical';
				$out['description'] = '<p>' . esc_html__( 'The plugin folder lacks vendor/h5p/core or vendor/h5p/editor: reinstall Rooster LMS.', 'rooster-lms' ) . '</p>';
		}
		return $out;
	}

	private static function ready_details( array $out ): array {
		$lines = array();
		if ( Runtime::files()->ready() ) {
			$lines[] = __( 'The uploads folder of the engine is writable.', 'rooster-lms' );
		} else {
			$out['status'] = 'critical';
			/* translators: %s: folder path. */
			$lines[] = sprintf( __( 'The uploads folder %s is not writable: content types and contents cannot be stored.', 'rooster-lms' ), Paths::dir() );
		}
		$hub = Engine::hub_status();
		if ( ! $hub['enabled'] ) {
			$lines[] = __( 'The H5P Hub is off (Settings → Integrations): the bundled content types and .h5p packages are available.', 'rooster-lms' );
		} elseif ( ! $hub['registered'] ) {
			if ( 'good' === $out['status'] ) {
				$out['status'] = 'recommended';
			}
			$lines[] = __( 'The H5P Hub is on, but the site is not registered yet: register under Settings → Integrations to list its content types.', 'rooster-lms' );
		} else {
			$lines[] = sprintf(
				/* translators: 1: number of content types the Hub lists, 2: number that can be updated. */
				__( 'The H5P Hub lists %1$s content types; %2$s can be updated.', 'rooster-lms' ),
				number_format_i18n( (int) $hub['types'] ),
				number_format_i18n( (int) $hub['updates'] )
			);
			$needs = count( array_filter( Libraries::hub_types(), static fn( array $type ): bool => ! empty( $type['needs_engine'] ) ) );
			if ( $needs > 0 ) {
				/* translators: %s: number of content types. */
				$lines[] = sprintf( _n( '%s content type of the Hub needs a newer Rooster LMS (a newer H5P core API).', '%s content types of the Hub need a newer Rooster LMS (a newer H5P core API).', $needs, 'rooster-lms' ), number_format_i18n( $needs ) );
			}
		}
		foreach ( $lines as $line ) {
			$out['description'] .= '<p>' . esc_html( $line ) . '</p>';
		}
		$out['actions'] = '<p><a href="' . esc_url( admin_url( 'admin.php?page=rooster-lms-settings&tab=integrations' ) ) . '">' . esc_html__( 'Open Settings → Integrations', 'rooster-lms' ) . '</a></p>';
		return $out;
	}

	public function notice(): void {
		if ( LoaderStatus::FOREIGN_CORE !== Loader::status() || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p><strong>%s</strong> %s</p></div>',
			esc_html__( 'The H5P plugin is active: the Rooster H5P engine is off.', 'rooster-lms' ),
			esc_html( self::conflict_text() )
		);
	}

	private static function conflict_text(): string {
		return __( 'Both declare the same H5P classes, so Rooster LMS leaves its engine off while the H5P plugin is active. Deactivate the H5P plugin to use the Rooster engine; its contents can be imported afterwards (Rooster LMS → Interactive content → Import).', 'rooster-lms' );
	}
}
