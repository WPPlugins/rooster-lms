<?php

namespace RoosterLMS\Admin\MA;

use RoosterLMS\Admin\AdminModule;

defined( 'ABSPATH' ) || exit;

final class MasModule {

	public const PAGES = array(
		FaqPage::SLUG         => FaqPage::class,
		LookupsPage::SLUG     => LookupsPage::class,
		CommunityPage::SLUG   => CommunityPage::class,
		PointsPage::SLUG      => PointsPage::class,
		GradeScalesPage::SLUG => GradeScalesPage::class,
		BanksPage::SLUG       => BanksPage::class,
		GradebookPage::SLUG   => GradebookPage::class,
	);

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ), 20 );
		foreach ( AssignmentsTab::ACTIONS as $action => $method ) {
			add_action( 'admin_post_' . $action, array( AssignmentsTab::class, $method ) );
		}
	}

	public static function enqueue( $hook_suffix ): void {
		$hook_suffix = is_string( $hook_suffix ) ? $hook_suffix : '';
		$ours        = AdminModule::is_page( $hook_suffix, AdminModule::GRADING_SLUG );
		foreach ( array_keys( self::PAGES ) as $slug ) {
			$ours = $ours || AdminModule::is_page( $hook_suffix, $slug );
		}
		if ( ! $ours ) {
			return;
		}
		Screen::enqueue();
		if ( AdminModule::is_page( $hook_suffix, FaqPage::SLUG ) ) {
			wp_enqueue_editor();
			wp_enqueue_style( 'editor-buttons' );
		}
	}
}
