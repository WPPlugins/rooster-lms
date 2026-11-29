<?php

namespace RoosterLMS\H5P;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Jobs\Runs;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- local files the engine owns (the uploads folder's temp and editor folders).

final class Cron {

	public const HOOK = 'rooster_lms_h5p_daily';

	public const INTERVAL = DAY_IN_SECONDS;

	public const MAX_AGE = DAY_IN_SECONDS;

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( self::HOOK, array( self::class, 'run' ) );
	}

	public static function install(): void {
		if ( ! did_action( 'action_scheduler_init' ) ) {
			if ( false === has_action( 'action_scheduler_init', array( self::class, 'install' ) ) ) {
				add_action( 'action_scheduler_init', array( self::class, 'install' ) );
			}
			return;
		}
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( self::HOOK, array(), Runs::GROUP ) ) {
			as_schedule_recurring_action( time() + 2 * HOUR_IN_SECONDS, self::INTERVAL, self::HOOK, array(), Runs::GROUP, true );
		}
	}

	public static function uninstall(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, array(), Runs::GROUP );
		}
	}

	public static function run(): array {
		$out = array(
			'temp_files' => 0,
			'hub'        => null,
			'bundled'    => null,
			'errors'     => array(),
		);
		try {
			$out['temp_files'] = self::sweep_temp_files() + Bundle::prune() + Stage::prune();
		} catch ( \Throwable $e ) {
			$out['errors'][] = 'temp_files: ' . $e->getMessage();
		}
		if ( ! Engine::available() ) {
			return $out;
		}
		try {
			$out['bundled'] = Libraries::install_bundled( Actor::job() );
		} catch ( \Throwable $e ) {
			$out['errors'][] = 'bundled: ' . $e->getMessage();
		}
		return $out;
	}

	public static function sweep_temp_files( ?int $now = null ): int {
		$now   = $now ?? time();
		$limit = $now - self::MAX_AGE;
		$count = 0;
		$older = gmdate( 'Y-m-d H:i:s', $limit );
		foreach ( Db::col( 'SELECT path FROM %i WHERE created_at < %s', Db::table( 'h5p_tmpfiles' ), $older ) as $path ) {
			$path = (string) $path;
			if ( '' !== $path && is_file( $path ) && str_starts_with( str_replace( '\\', '/', $path ), Paths::dir() ) && wp_delete_file( $path ) ) {
				++$count;
			}
		}
		Db::query( 'DELETE FROM %i WHERE created_at < %s', Db::table( 'h5p_tmpfiles' ), $older );
		$editor = Paths::dir( 'editor' );
		if ( is_dir( $editor ) ) {
			foreach ( (array) glob( $editor . '/*' ) as $dir ) {
				if ( ! is_dir( $dir ) ) {
					continue;
				}
				foreach ( (array) glob( $dir . '/*' ) as $file ) {
					if ( is_file( $file ) && filemtime( $file ) < $limit && wp_delete_file( $file ) ) {
						++$count;
					}
				}
			}
		}
		$temp = Paths::dir( 'temp' );
		if ( is_dir( $temp ) ) {
			foreach ( (array) glob( $temp . '/*' ) as $entry ) {
				if ( filemtime( $entry ) >= $limit ) {
					continue;
				}
				if ( is_dir( $entry ) ) {
					self::remove_tree( $entry );
					++$count;
				} elseif ( is_file( $entry ) && wp_delete_file( $entry ) ) {
					++$count;
				}
			}
		}
		if ( $count > 0 ) {
			delete_transient( 'dirsize_cache' );
		}
		return $count;
	}

	private static function remove_tree( string $dir ): void {
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $file ) {
			if ( $file->isDir() ) {
				\RoosterLMS\Core\Files::remove_dir( $file->getPathname() );
			} else {
				wp_delete_file( $file->getPathname() );
			}
		}
		\RoosterLMS\Core\Files::remove_dir( $dir );
	}
}
