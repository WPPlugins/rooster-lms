<?php

namespace RoosterLMS\Import\MasterStudy;

use RoosterLMS\Data\Db;

defined( 'ABSPATH' ) || exit;

final class Reader {

	public const CHUNK = 500;

	public static function post_meta( array $post_ids, array $keys ): array {
		global $wpdb;
		return self::meta( $wpdb->postmeta, 'post_id', 'meta_id', $post_ids, $keys );
	}

	public static function user_meta( array $user_ids, array $keys ): array {
		global $wpdb;
		return self::meta( $wpdb->usermeta, 'user_id', 'umeta_id', $user_ids, $keys );
	}

	public static function term_meta( array $term_ids, array $keys ): array {
		global $wpdb;
		return self::meta( $wpdb->termmeta, 'term_id', 'meta_id', $term_ids, $keys );
	}

	public static function existing_users( array $user_ids ): array {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( self::ids( $user_ids ), self::CHUNK ) as $chunk ) {
			foreach ( Db::col( 'SELECT ID FROM %i WHERE ID IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( $wpdb->users ), $chunk ) ) as $id ) {
				$out[ (int) $id ] = true;
			}
		}
		return $out;
	}

	public static function users_with( string $key, array $values ): array {
		global $wpdb;
		$values = array_values( array_unique( array_map( 'strval', $values ) ) );
		$out    = array();
		foreach ( array_chunk( $values, self::CHUNK ) as $chunk ) {
			$rows = Db::rows( 'SELECT user_id, meta_value FROM %i WHERE meta_key = %s AND meta_value IN (' . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ') ORDER BY umeta_id', array_merge( array( $wpdb->usermeta, $key ), $chunk ) );
			foreach ( $rows as $row ) {
				$out[ (int) $row['user_id'] ] ??= (string) $row['meta_value'];
			}
		}
		return $out;
	}

	public static function roles( array $user_ids ): array {
		global $wpdb;
		$out = array();
		foreach ( self::user_meta( $user_ids, array( $wpdb->get_blog_prefix() . 'capabilities' ) ) as $user_id => $meta ) {
			$caps = reset( $meta );
			if ( is_array( $caps ) ) {
				$out[ $user_id ] = array_values( array_map( 'strval', array_keys( array_filter( $caps ) ) ) );
			}
		}
		return $out;
	}

	public static function administrators(): array {
		global $wpdb;
		$key  = $wpdb->get_blog_prefix() . 'capabilities';
		$rows = Db::rows( 'SELECT m.user_id, m.meta_value FROM %i m JOIN %i u ON u.ID = m.user_id WHERE m.meta_key = %s AND m.meta_value LIKE %s ORDER BY m.user_id', $wpdb->usermeta, $wpdb->users, $key, '%' . $wpdb->esc_like( '"administrator"' ) . '%' );
		$out  = array();
		foreach ( $rows as $row ) {
			$caps = maybe_unserialize( (string) $row['meta_value'] );
			if ( is_array( $caps ) && ! empty( $caps['administrator'] ) ) {
				$out[] = (int) $row['user_id'];
			}
		}
		return array_values( array_unique( $out ) );
	}

	public static function wpml_strings( string $kind, array $keys ): array {
		$prefix = Schema::STRING_CONTEXT . ' — ' . $kind . ' — ';
		$names  = array();
		foreach ( array_unique( array_map( 'strval', $keys ) ) as $key ) {
			$names[ $prefix . $key ] = $key;
		}
		$out = array();
		foreach ( array_chunk( array_keys( $names ), self::CHUNK ) as $chunk ) {
			$rows = Db::rows(

					'SELECT s.id, s.name, s.language, s.value, t.language AS tr_lang, t.value AS tr_value FROM %i s LEFT JOIN %i t ON t.string_id = s.id AND t.status = 10
					WHERE s.context = %s AND s.name IN (' . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ') ORDER BY s.id, t.id',
					array_merge( array( Schema::table( Schema::ICL_STRINGS ), Schema::table( Schema::ICL_STRING_TR ), Schema::STRING_CONTEXT ), $chunk )

			);
			foreach ( $rows as $row ) {
				$key = $names[ (string) $row['name'] ] ?? null;
				if ( null === $key ) {
					continue;
				}
				$out[ $key ] ??= array(
					'lang'         => (string) $row['language'],
					'value'        => (string) $row['value'],
					'translations' => array(),
				);
				if ( null !== $row['tr_lang'] && null !== $row['tr_value'] && '' !== (string) $row['tr_value'] ) {
					$out[ $key ]['translations'][ (string) $row['tr_lang'] ] = (string) $row['tr_value'];
				}
			}
		}
		return $out;
	}

	public static function int( $value ): int {
		return is_scalar( $value ) && is_numeric( (string) $value ) ? max( 0, (int) $value ) : 0;
	}

	public static function str( $value ): string {
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	public static function flag( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		return is_scalar( $value ) && in_array( strtolower( trim( (string) $value ) ), array( '1', 'true', 'yes', 'on' ), true );
	}

	public static function ids( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
		sort( $ids );
		return $ids;
	}

	public static function ordered_ids( array $ids ): array {
		return array_values( array_unique( array_filter( array_map( 'intval', array_values( $ids ) ), static fn( int $id ): bool => $id > 0 ) ) );
	}

	public static function utc( $unix ): ?string {
		$t = self::int( $unix );
		return $t > 0 ? gmdate( 'Y-m-d H:i:s', $t ) : null;
	}

	private static function meta( string $table, string $column, string $pk, array $ids, array $keys ): array {
		$ids  = self::ids( $ids );
		$keys = array_values( array_unique( array_map( 'strval', $keys ) ) );
		$out  = array();
		if ( array() === $ids || array() === $keys ) {
			return $out;
		}
		foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
			$rows = Db::rows(

					'SELECT %i AS object_id, meta_key, meta_value FROM %i WHERE %i IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') AND meta_key IN (' . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ') ORDER BY %i',
					array_merge( array( $column, $table, $column ), $chunk, $keys, array( $pk ) )

			);
			foreach ( $rows as $row ) {
				$id  = (int) $row['object_id'];
				$key = (string) $row['meta_key'];
				if ( ! isset( $out[ $id ] ) || ! array_key_exists( $key, $out[ $id ] ) ) {
					$out[ $id ][ $key ] = maybe_unserialize( (string) $row['meta_value'] );
				}
			}
		}
		return $out;
	}
}
