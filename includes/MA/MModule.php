<?php

namespace RoosterLMS\MA;

defined( 'ABSPATH' ) || exit;

final class MModule {

	public function register(): void {
		if ( false !== has_filter( 'rooster_lms_user_data_tables', array( \RoosterLMS\Media\Lifecycle::class, 'registry' ) ) ) {
			return;
		}
		add_action( 'before_delete_post', array( \RoosterLMS\Media\Lifecycle::class, 'before_delete' ), 10, 2 );
		add_action( 'deleted_post', array( \RoosterLMS\Media\Lifecycle::class, 'deleted' ), 20, 1 );
		add_filter( 'rooster_lms_user_data_tables', array( \RoosterLMS\Media\Lifecycle::class, 'registry' ) );
		add_filter( 'rooster_lms_item_completion_veto', array( \RoosterLMS\Media\MediaProgressService::class, 'veto' ), 10, 5 );
	}
}
