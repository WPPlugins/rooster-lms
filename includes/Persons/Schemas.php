<?php

namespace RoosterLMS\Persons;

defined( 'ABSPATH' ) || exit;

final class Schemas {

	public const NAMES = array( 'person', 'person-group', 'person-link', 'person-links-set', 'person-vocabulary-item' );

	private static array $memo = array();

	public static function get( string $name ): array {
		if ( ! in_array( $name, self::NAMES, true ) ) {
			return array();
		}
		if ( ! isset( self::$memo[ $name ] ) ) {
			$schema              = wp_json_file_decode( __DIR__ . '/schemas/' . $name . '.json', array( 'associative' => true ) );
			self::$memo[ $name ] = is_array( $schema ) ? self::inline( $schema ) : array();
		}
		return self::$memo[ $name ];
	}

	private static function inline( array $schema ): array {
		foreach ( $schema as $key => $value ) {
			if ( ! is_array( $value ) ) {
				continue;
			}
			if ( isset( $value['$ref'] ) && is_string( $value['$ref'] ) && str_starts_with( $value['$ref'], 'rooster-lms-' ) ) {
				$target = self::get( substr( $value['$ref'], strlen( 'rooster-lms-' ) ) );
				unset( $target['$schema'] );
				$schema[ $key ] = $target;
				continue;
			}
			$schema[ $key ] = self::inline( $value );
		}
		return $schema;
	}
}
