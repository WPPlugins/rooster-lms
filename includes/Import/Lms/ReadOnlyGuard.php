<?php

namespace RoosterLMS\Import\Lms;

defined( 'ABSPATH' ) || exit;

final class ReadOnlyGuard {

	private static array $stack = array();

	public static function run( array $prefixes, callable $work ) {
		global $wpdb;
		$full = array();
		foreach ( $prefixes as $prefix ) {
			if ( '' !== (string) $prefix ) {
				$full[] = strtolower( $wpdb->prefix . $prefix );
			}
		}
		if ( array() === $full ) {
			return $work();
		}
		if ( array() === self::$stack ) {
			add_filter( 'query', array( self::class, 'check' ), PHP_INT_MAX );
		}
		self::$stack[] = $full;
		try {
			return $work();
		} finally {
			array_pop( self::$stack );
			if ( array() === self::$stack ) {
				remove_filter( 'query', array( self::class, 'check' ), PHP_INT_MAX );
			}
		}
	}

	public static function check( $query ) {
		if ( ! is_string( $query ) || array() === self::$stack ) {
			return $query;
		}
		$target = self::target( $query );
		if ( '' === $target ) {
			return $query;
		}
		foreach ( self::$stack as $level ) {
			foreach ( $level as $prefix ) {
				if ( str_starts_with( $target, $prefix ) ) {
					throw new SourceWriteError( 'source_write: ' . esc_html( $target ) );
				}
			}
		}
		return $query;
	}

	public static function target( string $sql ): string {
		$pattern = '/^\s*(?:INSERT(?:\s+(?:LOW_PRIORITY|DELAYED|HIGH_PRIORITY|IGNORE))*\s+(?:INTO\s+)?|REPLACE(?:\s+(?:LOW_PRIORITY|DELAYED))*\s+(?:INTO\s+)?|UPDATE(?:\s+(?:LOW_PRIORITY|IGNORE))*\s+|DELETE(?:\s+(?:LOW_PRIORITY|QUICK|IGNORE))*\s+FROM\s+|ALTER\s+(?:IGNORE\s+)?TABLE\s+|DROP\s+(?:TEMPORARY\s+)?TABLE\s+(?:IF\s+EXISTS\s+)?|TRUNCATE\s+(?:TABLE\s+)?|CREATE\s+(?:TEMPORARY\s+)?TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?|RENAME\s+TABLE\s+)`?([A-Za-z0-9_$]+)`?/i';
		return 1 === preg_match( $pattern, $sql, $m ) ? strtolower( $m[1] ) : '';
	}
}
