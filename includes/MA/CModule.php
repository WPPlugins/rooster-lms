<?php

namespace RoosterLMS\MA;

use RoosterLMS\CourseInfo\CourseFiles;
use RoosterLMS\CourseInfo\PageTemplates;
use RoosterLMS\CourseInfo\Premoderation;
use RoosterLMS\Faq\FaqLinks;

defined( 'ABSPATH' ) || exit;

final class CModule {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		Premoderation::register();
		PageTemplates::register();
		add_action( 'rooster_lms_object_deleted', array( FaqLinks::class, 'object_deleted' ), 10, 2 );
		add_action( 'rooster_lms_org_deleting', array( FaqLinks::class, 'org_deleting' ), 10, 2 );
		add_action( 'delete_attachment', array( CourseFiles::class, 'attachment_deleted' ), 10, 1 );
	}
}
