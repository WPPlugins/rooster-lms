<?php

namespace RoosterLMS\CourseBuilder;

defined( 'ABSPATH' ) || exit;

final class CbModule {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		Lessons\CurriculumData::register();
		Settings\SettingsModule::register();
		Portal\Teaching::register();
		if ( is_admin() ) {
			( new BuilderPage() )->register();
			ContentFrame::register();
		}
	}
}
