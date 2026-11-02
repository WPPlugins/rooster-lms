<?php

namespace RoosterLMS\Import\MasterStudy;

use RoosterLMS\Domain\Actor;

defined( 'ABSPATH' ) || exit;

final class ProBridge {

	private const SERVICES = 'RoosterLMSPro\\Domain\\Services';

	private const IMPORTER = 'RoosterLMSPro\\Packages\\PackageImporter';

	private const OPTIONS = 'RoosterLMSPro\\Packages\\ImportOptions';

	private const VERSION_SOURCE = 'RoosterLMSPro\\Packages\\VersionSource';

	private const STORE = 'RoosterLMSPro\\Packages\\PackageStore';

	private const SOURCE_KEY_MAX = 191;

	private static $fake = null;

	public static function fake( ?callable $fake ): void {
		self::$fake = $fake;
	}

	public static function available(): bool {
		if ( null !== self::$fake ) {
			return true;
		}
		return class_exists( self::SERVICES ) && interface_exists( self::IMPORTER ) && class_exists( self::OPTIONS ) && enum_exists( self::VERSION_SOURCE );
	}

	public static function source_key( string $rel ): string {
		$key = 'masterstudy:scorm:' . $rel;
		return strlen( $key ) <= self::SOURCE_KEY_MAX ? $key : 'masterstudy:scorm:' . sha1( $rel );
	}

	public static function import_folder( string $dir, string $rel, string $title, int $run_id, Actor $actor, int $package_id = 0 ): array {
		if ( null !== self::$fake ) {
			return ( self::$fake )( 'import_folder', array( $dir, $rel, $title, $run_id, $actor, $package_id ) );
		}
		$services = self::SERVICES;
		return self::result( $services::importer()->import_folder( $dir, self::options( $rel, $title, $run_id, $package_id ), $actor ) );
	}

	public static function import_zip( string $zip, string $rel, string $title, int $run_id, Actor $actor, int $package_id = 0 ): array {
		if ( null !== self::$fake ) {
			return ( self::$fake )( 'import_zip', array( $zip, $rel, $title, $run_id, $actor, $package_id ) );
		}
		$services = self::SERVICES;
		$ceiling  = static fn(): int => PHP_INT_MAX;
		add_filter( 'rooster_lms_pro_upload_max_bytes', $ceiling, PHP_INT_MAX );
		try {
			return self::result( $services::importer()->import_upload( $zip, self::options( $rel, $title, $run_id, $package_id ), $actor ) );
		} finally {
			remove_filter( 'rooster_lms_pro_upload_max_bytes', $ceiling, PHP_INT_MAX );
		}
	}

	private static function options( string $rel, string $title, int $run_id, int $package_id ): object {
		$options = self::OPTIONS;
		$source  = self::VERSION_SOURCE;
		return new $options( max( 0, $package_id ), $title, self::source_key( $rel ), $source::IMPORT_MASTERSTUDY, 'run:' . $run_id );
	}

	private static function result( object $result ): array {
		$problems = array();
		if ( isset( $result->report->problems ) && is_array( $result->report->problems ) ) {
			foreach ( $result->report->problems as $problem ) {
				$code       = is_object( $problem ) && isset( $problem->code ) ? $problem->code : null;
				$problems[] = $code instanceof \UnitEnum ? strtolower( $code->name ) : 'problem';
			}
		}
		return array(
			'outcome'    => strtolower( $result->outcome->name ),
			'package_id' => (int) $result->package_id,
			'version_id' => (int) $result->version_id,
			'problems'   => array_values( array_unique( $problems ) ),
		);
	}

	public static function bind( int $unit_id, string $lang, int $package_id, Actor $actor ): int {
		if ( null !== self::$fake ) {
			return (int) ( self::$fake )( 'bind', array( $unit_id, $lang, $package_id, $actor ) );
		}
		$services = self::SERVICES;
		return (int) $services::units()->bind( $unit_id, $lang, $package_id, null, $actor )->id;
	}

	public static function lessons( int $package_id, string $lang = '' ): ?array {
		if ( null !== self::$fake ) {
			$out = ( self::$fake )( 'lessons', array( $package_id, $lang ) );
			return is_array( $out ) ? $out : null;
		}
		$services = self::SERVICES;
		if ( ! self::available() || ! method_exists( $services::units(), 'lessons' ) ) {
			return null;
		}
		$out = $services::units()->lessons( $package_id, $lang );
		return is_array( $out ) ? $out : null;
	}

	public static function lessons_of_dir( string $dir, string $lang = '' ): ?array {
		if ( null !== self::$fake ) {
			$out = ( self::$fake )( 'lessons_of_dir', array( $dir, $lang ) );
			return is_array( $out ) ? $out : null;
		}
		$services = self::SERVICES;
		if ( ! self::available() || ! method_exists( $services::units(), 'lessons_of_dir' ) ) {
			return null;
		}
		$out = $services::units()->lessons_of_dir( $dir, $lang );
		return is_array( $out ) ? $out : null;
	}

	public static function has_lessons(): bool {
		if ( null !== self::$fake ) {
			return true;
		}
		$services = self::SERVICES;
		return self::available() && method_exists( $services::units(), 'bind_lesson' );
	}

	public static function bind_lesson( int $unit_id, string $lang, int $package_id, string $key, int $lead, int $flags, Actor $actor ): int {
		if ( null !== self::$fake ) {
			return (int) ( self::$fake )( 'bind_lesson', array( $unit_id, $lang, $package_id, $key, $lead, $flags, $actor ) );
		}
		$services = self::SERVICES;
		return (int) $services::units()->bind_lesson( $unit_id, $lang, $package_id, $key, $lead, $flags, $actor )->id;
	}

	public static function lesson_keys( array $unit_ids ): array {
		if ( null !== self::$fake ) {
			return (array) ( self::$fake )( 'lesson_keys', array( $unit_ids ) );
		}
		$out = array();
		if ( ! self::has_lessons() ) {
			return $out;
		}
		$services = self::SERVICES;
		foreach ( Reader::ids( $unit_ids ) as $unit_id ) {
			foreach ( (array) $services::bindings()->of_unit( $unit_id ) as $binding ) {
				$key = (string) ( $binding->lesson_key ?? '' );
				if ( '' !== $key ) {
					$out[ $unit_id ][] = $key;
				}
			}
		}
		return $out;
	}

	public static function bindings_of( array $unit_ids ): array {
		$out = array();
		if ( null !== self::$fake ) {
			return (array) ( self::$fake )( 'bindings_of', array( $unit_ids ) );
		}
		if ( ! self::available() ) {
			return $out;
		}
		$services = self::SERVICES;
		foreach ( Reader::ids( $unit_ids ) as $unit_id ) {
			$out[ $unit_id ] = count( (array) $services::bindings()->of_unit( $unit_id ) );
		}
		return $out;
	}

	public static function launch_check( int $item_id, string $lang ): array {
		$out = array(
			'binding'    => false,
			'launchable' => false,
			'readable'   => false,
		);
		if ( null !== self::$fake ) {
			return (array) ( self::$fake )( 'launch_check', array( $item_id, $lang ) ) + $out;
		}
		if ( ! self::available() ) {
			return $out;
		}
		$services = self::SERVICES;
		$store    = self::STORE;
		$resolved = $services::units()->package_for_item( $item_id, $lang );
		if ( ! is_array( $resolved ) ) {
			return $out;
		}
		$out['binding'] = true;
		$sco            = $services::packages()->first_launchable( (int) $resolved['version']->id );
		if ( null === $sco ) {
			return $out;
		}
		$out['launchable'] = true;
		$href              = (string) strtok( (string) $sco->launch_href, '?#' );
		$file              = trailingslashit( (string) $store::version_dir( $resolved['version'] ) ) . ltrim( rawurldecode( $href ), '/' );
		$out['readable']   = '' !== $href && is_readable( $file );
		return $out;
	}
}
