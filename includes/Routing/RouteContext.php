<?php

namespace RoosterLMS\Routing;

defined( 'ABSPATH' ) || exit;

final class RouteContext {

	private static int $course_id = 0;

	private static int $item_id = 0;

	private static int $unit_id = 0;

	public static function set( int $course_id, int $item_id, int $unit_id ): void {
		self::$course_id = max( 0, $course_id );
		self::$item_id   = max( 0, $item_id );
		self::$unit_id   = max( 0, $unit_id );
	}

	public static function course_id(): int {
		return self::$course_id;
	}

	public static function item_id(): int {
		return self::$item_id;
	}

	public static function unit_id(): int {
		return self::$unit_id;
	}

	public static function reset(): void {
		self::$course_id = 0;
		self::$item_id   = 0;
		self::$unit_id   = 0;
		Urls::reset();
		\RoosterLMS\Blocks\OrgContext::reset();
		\RoosterLMS\Blocks\CategoryArchive::reset();
	}
}
