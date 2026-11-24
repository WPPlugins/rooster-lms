<?php

namespace RoosterLMS\Account;

use RoosterLMS\Blocks\Request;
use RoosterLMS\Data\Db;

defined( 'ABSPATH' ) || exit;

final class AccountModule {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		LoginPost::register();
		PasswordReset::register();
		add_action( 'template_redirect', array( self::class, 'remember_mode' ), 5 );
		add_action( 'deleted_user', array( AnnouncementService::class, 'forget_author' ), 20, 1 );
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'exporters' ) );
		add_filter( 'site_status_tests', array( self::class, 'health_tests' ) );
	}

	public static function health_tests( $tests ) {
		if ( ! is_array( $tests ) ) {
			return $tests;
		}
		$tests['direct']['rooster_lms_account_page'] = array(
			'label' => __( 'Account page', 'rooster-lms' ),
			'test'  => array( self::class, 'health' ),
		);
		return $tests;
	}

	public static function health(): array {
		$badge = array(
			'label' => __( 'Rooster LMS', 'rooster-lms' ),
			'color' => 'blue',
		);
		if ( AccountUrls::has_page() ) {
			return array(
				'label'       => __( 'Learners have an account page', 'rooster-lms' ),
				'status'      => 'good',
				'badge'       => $badge,
				'description' => '<p>' . esc_html__( 'Every "My account" link opens the Rooster account page.', 'rooster-lms' ) . '</p>',
				'actions'     => '',
				'test'        => 'rooster_lms_account_page',
			);
		}
		return array(
			'label'       => __( 'Choose an account page for your learners', 'rooster-lms' ),
			'status'      => 'recommended',
			'badge'       => $badge,
			'description' => '<p>' . esc_html__( 'Without an account page, the "My account" links of Rooster LMS open the login page.', 'rooster-lms' ) . '</p>',
			'actions'     => '<p><a href="' . esc_url( \RoosterLMS\Admin\AdminModule::page_url( \RoosterLMS\Admin\AdminModule::SETTINGS_SLUG ) ) . '">' . esc_html__( 'Choose or create the account page', 'rooster-lms' ) . '</a></p>',
			'test'        => 'rooster_lms_account_page',
		);
	}

	public static function remember_mode(): void {
		$mode = AccountMode::tryFrom( Request::key( AccountUrls::MODE_ARG ) );
		if ( null === $mode || get_current_user_id() <= 0 ) {
			return;
		}
		AccountViewer::request_mode( $mode );
		AccountMode::remember( $mode );
	}

	public static function exporters( $exporters ) {
		if ( ! is_array( $exporters ) ) {
			return $exporters;
		}
		$exporters['rooster-lms-announcements'] = array(
			'exporter_friendly_name' => __( 'Rooster LMS: announcements', 'rooster-lms' ),
			'callback'               => array( self::class, 'export' ),
		);
		return $exporters;
	}

	public static function export( $email, $page = 1 ): array {
		$user = get_user_by( 'email', (string) $email );
		if ( ! $user instanceof \WP_User ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$page = max( 1, (int) $page );
		$rows = Db::rows( 'SELECT * FROM %i WHERE author_id = %d ORDER BY id LIMIT 100 OFFSET %d', Db::table( 'announcements' ), (int) $user->ID, ( $page - 1 ) * 100 );
		$data = array();
		foreach ( $rows as $row ) {
			$a      = Announcement::from_row( $row );
			$data[] = array(
				'group_id'    => 'rooster-lms-announcements',
				'group_label' => __( 'Rooster LMS: announcements', 'rooster-lms' ),
				'item_id'     => 'rooster-lms-announcement-' . $a->id,
				'data'        => array(
					array(
						'name'  => __( 'Title', 'rooster-lms' ),
						'value' => $a->title,
					),
					array(
						'name'  => __( 'Text', 'rooster-lms' ),
						'value' => wp_strip_all_tags( $a->body ),
					),
					array(
						'name'  => __( 'Published', 'rooster-lms' ),
						'value' => $a->published_at,
					),
				),
			);
		}
		return array(
			'data' => $data,
			'done' => count( $rows ) < 100,
		);
	}
}
