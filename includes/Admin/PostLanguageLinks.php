<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Content\PostTypes;

defined( 'ABSPATH' ) || exit;

final class PostLanguageLinks {

	public const WPML_HANDLE = 'post-edit-languages';

	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'drop' ), 100 );
	}

	public function drop(): void {
		if ( self::applies() ) {
			wp_dequeue_script( self::WPML_HANDLE );
		}
	}

	public static function applies(): bool {
		$pagenow = (string) ( $GLOBALS['pagenow'] ?? '' );
		$page    = $GLOBALS['plugin_page'] ?? '';
		$type    = (string) ( $GLOBALS['typenow'] ?? '' );
		return 'edit.php' === $pagenow && is_string( $page ) && '' !== $page && PostTypes::COURSE === $type;
	}
}
