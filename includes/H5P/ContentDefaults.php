<?php

namespace RoosterLMS\H5P;

use RoosterLMS\Data\Db;

defined( 'ABSPATH' ) || exit;

final class ContentDefaults {

	public static function fill( string $library, array $params, string $lang = '' ): array {
		$spec = self::spec( $library );
		if ( null === $spec ) {
			return $params;
		}
		$semantics = json_decode( (string) Runtime::framework()->loadLibrarySemantics( $spec[0], $spec[1], $spec[2] ), true );
		if ( ! is_array( $semantics ) ) {
			return $params;
		}
		$translation = '' !== $lang ? self::translation( $spec, $lang ) : null;
		if ( is_array( $translation ) ) {
			$semantics = self::overlay( $semantics, $translation );
		}
		$params = self::fields( $semantics, $params, $lang );
		if ( ! isset( $params['overallFeedback'] ) && self::named( $semantics, 'overallFeedback' ) ) {
			$params['overallFeedback'] = array(
				array(
					'from' => 0,
					'to'   => 100,
				),
			);
		}
		return $params;
	}

	private static function spec( string $library ): ?array {
		if ( 1 !== preg_match( '/^([A-Za-z0-9._-]+) (\d+)\.(\d+)$/', trim( $library ), $m ) ) {
			return null;
		}
		return array( $m[1], (int) $m[2], (int) $m[3] );
	}

	private static function translation( array $spec, string $lang ): ?array {
		$json = Db::value( 'SELECT hll.translation FROM %i hll JOIN %i hl ON hl.id = hll.library_id WHERE hl.name = %s AND hl.major_version = %d AND hl.minor_version = %d AND hll.language_code = %s', Db::table( 'h5p_libraries_languages' ), Db::table( 'h5p_libraries' ), $spec[0], $spec[1], $spec[2], strtolower( substr( $lang, 0, 2 ) ) );
		$data = is_string( $json ) ? json_decode( $json, true ) : null;
		return is_array( $data ) && is_array( $data['semantics'] ?? null ) ? $data['semantics'] : null;
	}

	private static function overlay( array $semantics, array $translation ): array {
		foreach ( $semantics as $i => $field ) {
			$own = $translation[ $i ] ?? null;
			if ( ! is_array( $field ) || ! is_array( $own ) ) {
				continue;
			}
			if ( array_key_exists( 'default', $own ) && is_scalar( $own['default'] ) ) {
				$semantics[ $i ]['default'] = $own['default'];
			}
			if ( is_array( $field['fields'] ?? null ) && is_array( $own['fields'] ?? null ) ) {
				$semantics[ $i ]['fields'] = self::overlay( $field['fields'], $own['fields'] );
			}
			if ( is_array( $field['field'] ?? null ) && is_array( $own['field'] ?? null ) ) {
				$semantics[ $i ]['field'] = self::overlay( array( $field['field'] ), array( $own['field'] ) )[0];
			}
		}
		return $semantics;
	}

	private static function fields( array $fields, $params, string $lang ): array {
		$params = is_array( $params ) ? $params : array();
		foreach ( $fields as $field ) {
			$name = is_array( $field ) ? (string) ( $field['name'] ?? '' ) : '';
			if ( '' === $name ) {
				continue;
			}
			$params[ $name ] = self::value( $field, $params[ $name ] ?? null, array_key_exists( $name, $params ), $lang );
			if ( null === $params[ $name ] ) {
				unset( $params[ $name ] );
			}
		}
		return $params;
	}

	private static function value( array $field, $given, bool $has, string $lang ) {
		$type = (string) ( $field['type'] ?? '' );
		if ( 'group' === $type && is_array( $field['fields'] ?? null ) ) {
			if ( 1 === count( $field['fields'] ) ) {
				return $has ? self::value( $field['fields'][0], $given, true, $lang ) : ( $field['fields'][0]['default'] ?? null );
			}
			return self::fields( $field['fields'], $given, $lang );
		}
		if ( 'list' === $type && is_array( $field['field'] ?? null ) ) {
			$item  = $field['field'];
			$items = is_array( $given ) ? array_values( $given ) : array();
			if ( ! $has ) {
				$count = max( (int) ( $field['min'] ?? 0 ), (int) ( $field['defaultNum'] ?? 0 ) );
				$items = array_fill( 0, $count, null );
				if ( 0 === $count ) {
					return null;
				}
			}
			foreach ( $items as $i => $value ) {
				$items[ $i ] = self::value( $item, $value, null !== $value, $lang );
			}
			return array_values( array_filter( $items, static fn( $v ): bool => null !== $v ) );
		}
		if ( 'library' === $type ) {
			return $has ? self::sub_content( $field, $given, $lang ) : null;
		}
		if ( $has ) {
			return $given;
		}
		return array_key_exists( 'default', $field ) ? $field['default'] : null;
	}

	private static function sub_content( array $field, $given, string $lang ) {
		if ( ! is_array( $given ) || ! is_string( $given['library'] ?? null ) ) {
			return $given;
		}
		$name    = (string) preg_replace( '/ .*$/', '', trim( $given['library'] ) );
		$library = '';
		foreach ( (array) ( $field['options'] ?? array() ) as $option ) {
			$option = is_array( $option ) ? (string) ( $option['name'] ?? '' ) : (string) $option;
			if ( str_starts_with( $option, $name . ' ' ) ) {
				$library = $option;
			}
		}
		$spec = self::spec( $library );
		$row  = null === $spec ? null : Runtime::framework()->loadLibrary( $spec[0], $spec[1], $spec[2] );
		if ( ! is_array( $row ) ) {
			return null;
		}
		$type = (string) ( $row['title'] ?? $name );
		return array(
			'library'      => $library,
			'params'       => self::fill( $library, is_array( $given['params'] ?? null ) ? $given['params'] : array(), $lang ),
			'subContentId' => is_string( $given['subContentId'] ?? null ) ? $given['subContentId'] : wp_generate_uuid4(),
			'metadata'     => array_merge(
				array(
					'contentType' => $type,
					'license'     => 'U',
					'title'       => $type,
				),
				is_array( $given['metadata'] ?? null ) ? $given['metadata'] : array()
			),
		);
	}

	private static function named( array $fields, string $name ): bool {
		foreach ( $fields as $field ) {
			if ( is_array( $field ) && ( $field['name'] ?? '' ) === $name ) {
				return true;
			}
		}
		return false;
	}
}
