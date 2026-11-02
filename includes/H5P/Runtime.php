<?php

namespace RoosterLMS\H5P;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;

defined( 'ABSPATH' ) || exit;

final class Runtime {

	private static ?Framework $framework = null;

	private static ?Files $files = null;

	private static ?EngineCore $core = null;

	public static function ensure(): void {
		if ( ! Loader::load_core() ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason' => 'engine_unavailable',
					'engine' => Loader::status()->value,
				)
			);
		}
	}

	public static function framework(): Framework {
		self::ensure();
		if ( null === self::$framework ) {
			self::$framework = new Framework();
		}
		return self::$framework;
	}

	public static function files(): Files {
		self::ensure();
		if ( null === self::$files ) {
			self::$files = new Files();
		}
		return self::$files;
	}

	public static function core(): EngineCore {
		self::ensure();
		if ( null === self::$core ) {
			self::$core = new EngineCore( self::framework(), self::files(), Paths::url(), 'en', false );
		}
		return self::$core;
	}

	public static function validator(): \H5PValidator {
		return new \H5PValidator( self::framework(), self::core() );
	}

	public static function storage(): \H5PStorage {
		return new \H5PStorage( self::framework(), self::core() );
	}

	public static function reset(): void {
		self::$framework = null;
		self::$files     = null;
		self::$core      = null;
	}
}
