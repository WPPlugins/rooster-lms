<?php

namespace RoosterLMS\Import\Lms;

use RoosterLMS\Import\LearnDash\LearnDashSource;
use RoosterLMS\Import\LearnPress\LearnPressSource;
use RoosterLMS\Import\Tutor\TutorSource;

defined( 'ABSPATH' ) || exit;

final class LmsSources {

	public const SOURCES = array(
		LearnDashSource::ID  => LearnDashSource::class,
		LearnPressSource::ID => LearnPressSource::class,
		TutorSource::ID      => TutorSource::class,
	);

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_filter( 'rooster_lms_import_sources', array( self::class, 'add' ) );
	}

	public static function add( $sources ): array {
		$sources = is_array( $sources ) ? $sources : array();
		foreach ( self::SOURCES as $class ) {
			$sources[] = new $class();
		}
		return $sources;
	}
}
