<?php

namespace RoosterLMS\Live\Lesson;

use RoosterLMS\Live\RecordingStore;

defined( 'ABSPATH' ) || exit;

final class ProtectedHealth {

	public const TEST = 'rooster_lms_protected_files';

	public function register(): void {
		add_filter( 'site_status_tests', array( $this, 'tests' ) );
	}

	public function tests( $tests ) {
		if ( ! is_array( $tests ) ) {
			return $tests;
		}
		$tests['direct'][ self::TEST ] = array(
			'label' => __( 'Protected lesson files', 'rooster-lms' ),
			'test'  => array( $this, 'run' ),
		);
		return $tests;
	}

	public function run( string $server = '' ): array {
		if ( '' === $server ) {
			$server = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['SERVER_SOFTWARE'] ) ) : '';
		}
		$badge = array(
			'label' => __( 'Rooster LMS', 'rooster-lms' ),
			'color' => 'blue',
		);
		$ok    = RecordingStore::ensure();
		$rule  = '<p>' . esc_html__( 'Add this rule to the site\'s nginx configuration (inside its server block), then reload nginx:', 'rooster-lms' ) . '</p><pre><code>' . esc_html( RecordingStore::nginx_rule() ) . '</code></pre>';
		if ( ! $ok ) {
			$badge['color'] = 'red';
			return array(
				'label'       => __( 'The protected folder for lesson files cannot be created', 'rooster-lms' ),
				'status'      => 'critical',
				'badge'       => $badge,
				'description' => '<p>' . esc_html__( 'Rooster LMS keeps recordings and lesson materials in uploads/rooster-lms-protected, which the web server must not serve. The folder or its rules file could not be written: check the permissions of the uploads folder.', 'rooster-lms' ) . '</p>',
				'actions'     => '',
				'test'        => self::TEST,
			);
		}
		$apache = 1 === preg_match( '/apache|litespeed/i', $server );
		if ( $apache ) {
			return array(
				'label'       => __( 'Lesson recordings and materials are protected', 'rooster-lms' ),
				'status'      => 'good',
				'badge'       => $badge,
				'description' => '<p>' . esc_html__( 'The protected folder denies direct access (.htaccess); files are served only to learners with access, through Rooster LMS.', 'rooster-lms' ) . '</p>',
				'actions'     => '',
				'test'        => self::TEST,
			);
		}
		$badge['color'] = 'orange';
		return array(
			'label'       => __( 'Protect lesson recordings and materials on nginx', 'rooster-lms' ),
			'status'      => 'recommended',
			'badge'       => $badge,
			'description' => '<p>' . esc_html__( 'This server does not read .htaccess files, so the protected folder of recordings and lesson materials may be reachable by its address.', 'rooster-lms' ) . '</p>' . $rule,
			'actions'     => '',
			'test'        => self::TEST,
		);
	}
}
