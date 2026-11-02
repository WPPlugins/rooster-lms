<?php

namespace RoosterLMS\H5P;

defined( 'ABSPATH' ) || exit;

final class Loader {

	public const PLUGIN_VERSION = '1.17.10';

	public const CORE_API = array(
		'major' => 1,
		'minor' => 28,
	);

	public const CORE_FILES = array(
		'h5p.classes.php',
		'h5p-development.class.php',
		'h5p-file-storage.interface.php',
		'h5p-default-storage.class.php',
		'h5p-event-base.class.php',
		'h5p-metadata.class.php',
	);

	public const EDITOR_FILES = array(
		'h5peditor.class.php',
		'h5peditor-file.class.php',
		'h5peditor-ajax.class.php',
		'h5peditor-storage.interface.php',
		'h5peditor-ajax.interface.php',
	);

	private static ?LoaderStatus $status = null;

	private static bool $core_loaded = false;

	private static bool $editor_loaded = false;

	public static function dir( string $which = 'core' ): string {
		return ROOSTER_LMS_DIR . 'vendor/h5p/' . ( 'editor' === $which ? 'editor' : 'core' ) . '/';
	}

	public static function url( string $which = 'core' ): string {
		return plugins_url( 'vendor/h5p/' . ( 'editor' === $which ? 'editor' : 'core' ) . '/', ROOSTER_LMS_FILE );
	}

	public static function status(): LoaderStatus {
		if ( null === self::$status ) {
			if ( self::foreign_core() ) {
				self::$status = LoaderStatus::FOREIGN_CORE;
			} elseif ( ! is_readable( self::dir( 'core' ) . self::CORE_FILES[0] ) || ! is_readable( self::dir( 'editor' ) . self::EDITOR_FILES[0] ) ) {
				self::$status = LoaderStatus::MISSING_VENDOR;
			} else {
				self::$status = LoaderStatus::READY;
			}
		}
		return self::$status;
	}

	public static function foreign_core(): bool {
		if ( self::$core_loaded ) {
			return false;
		}
		return class_exists( 'H5P_Plugin', false ) || class_exists( 'H5PCore' );
	}

	public static function load_core(): bool {
		if ( self::$core_loaded ) {
			return true;
		}
		if ( LoaderStatus::READY !== self::status() ) {
			return false;
		}
		foreach ( self::CORE_FILES as $file ) {
			require_once self::dir( 'core' ) . $file;
		}
		self::$core_loaded = true;
		return true;
	}

	public static function load_editor(): bool {
		if ( ! self::load_core() ) {
			return false;
		}
		if ( ! self::$editor_loaded ) {
			foreach ( self::EDITOR_FILES as $file ) {
				require_once self::dir( 'editor' ) . $file;
			}
			self::$editor_loaded = true;
		}
		return true;
	}

	public static function core_loaded(): bool {
		return self::$core_loaded;
	}

	public static function forget(): void {
		self::$status = null;
	}
}
