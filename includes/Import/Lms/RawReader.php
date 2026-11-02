<?php

namespace RoosterLMS\Import\Lms;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;

defined( 'ABSPATH' ) || exit;

final class RawReader {

	public const CHUNK = 500;

	private const ALWAYS_SKIPPED = array( 'auto-draft', 'inherit' );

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

	public static function comment_meta( array $comment_ids, array $keys ): array {
		global $wpdb;
		return self::meta( $wpdb->commentmeta, 'comment_id', 'meta_id', $comment_ids, $keys );
	}

	public static function usermeta_like( string $prefix, int $after, int $limit ): array {
		global $wpdb;
		$out = array();
		foreach ( Db::rows( 'SELECT umeta_id, user_id, meta_key, meta_value FROM %i WHERE meta_key LIKE %s AND umeta_id > %d ORDER BY umeta_id LIMIT %d', $wpdb->usermeta, $wpdb->esc_like( $prefix ) . '%', $after, max( 1, $limit ) ) as $row ) {
			$out[] = array(
				'umeta_id' => (int) $row['umeta_id'],
				'user_id'  => (int) $row['user_id'],
				'key'      => (string) $row['meta_key'],
				'value'    => self::value( (string) $row['meta_value'] ),
			);
		}
		return $out;
	}

	public static function posts( array $types, array $options, int $after, int $limit, array $columns = array( 'ID', 'post_type', 'post_status', 'post_author', 'post_parent', 'menu_order', 'post_title', 'post_date_gmt', 'post_modified_gmt' ) ): array {
		global $wpdb;
		$types = array_values( array_unique( array_map( 'strval', $types ) ) );
		if ( array() === $types ) {
			return array();
		}
		$columns  = array_values( array_unique( array_merge( array( 'ID' ), array_map( 'strval', $columns ) ) ) );
		$excluded = self::excluded_statuses( $options );
		$rows     = Db::rows(

				'SELECT ' . implode( ', ', array_fill( 0, count( $columns ), '%i' ) ) . ' FROM %i WHERE post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') AND post_status NOT IN (' . implode( ',', array_fill( 0, count( $excluded ), '%s' ) ) . ') AND ID > %d ORDER BY ID LIMIT %d',
				array_merge( $columns, array( $wpdb->posts ), $types, $excluded, array( $after, max( 1, $limit ) ) )

		);
		$out      = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['ID'] ] = $row;
		}
		return $out;
	}

	public static function post_counts( array $types, array $options ): array {
		global $wpdb;
		$types = array_values( array_unique( array_map( 'strval', $types ) ) );
		if ( array() === $types ) {
			return array();
		}
		$excluded = self::excluded_statuses( $options );
		$out      = array();
		foreach ( Db::rows( 'SELECT post_status, COUNT(*) AS n FROM %i WHERE post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') GROUP BY post_status ORDER BY post_status', array_merge( array( $wpdb->posts ), $types ) ) as $row ) {
			$status = (string) $row['post_status'];
			$key    = in_array( $status, $excluded, true ) ? 'skipped:' . $status : $status;
			$out[ $key ] = (int) $row['n'];
		}
		return $out;
	}

	public static function excluded_statuses( array $options ): array {
		$out = self::ALWAYS_SKIPPED;
		if ( empty( $options['include_trash'] ) ) {
			$out[] = 'trash';
		}
		if ( array_key_exists( 'include_drafts', $options ) && ! $options['include_drafts'] ) {
			$out[] = 'draft';
			$out[] = 'pending';
		}
		return $out;
	}

	public static function comments( array $types, array $post_ids, int $after, int $limit ): array {
		global $wpdb;
		$types = array_values( array_unique( array_map( 'strval', $types ) ) );
		if ( array() === $types ) {
			return array();
		}
		$posts = self::ids( $post_ids );
		$where = array() === $posts ? SqlPart::of( '' ) : SqlPart::of( ' AND comment_post_ID IN (' . implode( ',', array_fill( 0, count( $posts ), '%d' ) ) . ')', $posts );
		return Db::rows(
			SqlPart::of(
				'SELECT comment_ID, comment_post_ID, comment_parent, user_id, comment_approved, comment_type, comment_content, comment_date_gmt FROM %i WHERE comment_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') AND comment_ID > %d',
				array_merge( array( $wpdb->comments ), $types, array( $after ) )
			)->add( $where )->add( SqlPart::of( ' ORDER BY comment_ID LIMIT %d', max( 1, $limit ) ) )
		);
	}

	public static function terms( string $taxonomy ): array {
		global $wpdb;
		$out = array();
		foreach ( Db::rows( 'SELECT t.term_id, tt.term_taxonomy_id, tt.parent, t.name, t.slug FROM %i tt JOIN %i t ON t.term_id = tt.term_id WHERE tt.taxonomy = %s ORDER BY t.term_id', $wpdb->term_taxonomy, $wpdb->terms, $taxonomy ) as $row ) {
			$out[ (int) $row['term_id'] ] = array(
				'term_id' => (int) $row['term_id'],
				'tt_id'   => (int) $row['term_taxonomy_id'],
				'parent'  => (int) $row['parent'],
				'name'    => (string) $row['name'],
				'slug'    => (string) $row['slug'],
			);
		}
		return $out;
	}

	public static function post_terms( array $post_ids, array $taxonomies ): array {
		global $wpdb;
		$out = array();
		$ids = self::ids( $post_ids );
		if ( array() === $ids || array() === $taxonomies ) {
			return $out;
		}
		foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
			$rows = Db::rows(

					'SELECT tr.object_id, tt.term_id FROM %i tr JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') AND tt.taxonomy IN (' . implode( ',', array_fill( 0, count( $taxonomies ), '%s' ) ) . ') ORDER BY tr.object_id, tr.term_order, tt.term_id',
					array_merge( array( $wpdb->term_relationships, $wpdb->term_taxonomy ), $chunk, array_values( $taxonomies ) )

			);
			foreach ( $rows as $row ) {
				$out[ (int) $row['object_id'] ][] = (int) $row['term_id'];
			}
		}
		return $out;
	}

	public static function rows( string $table, string $pk, int $after, int $limit, array $columns = array() ): array {
		global $wpdb;
		$select = array() === $columns ? SqlPart::of( '*' ) : SqlPart::of( implode( ', ', array_fill( 0, count( $columns ), '%i' ) ), array_values( $columns ) );
		return Db::rows( SqlPart::of( 'SELECT ' )->add( $select )->add( SqlPart::of( ' FROM %i WHERE %i > %d ORDER BY %i LIMIT %d', $wpdb->prefix . $table, $pk, $after, $pk, max( 1, $limit ) ) ) );
	}

	public static function rows_in( string $table, string $column, array $ids, string $order ): array {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( self::ids( $ids ), self::CHUNK ) as $chunk ) {
			$out = array_merge( $out, Db::rows( 'SELECT * FROM %i WHERE %i IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY %i', array_merge( array( $wpdb->prefix . $table, $column ), $chunk, array( $order ) ) ) );
		}
		return $out;
	}

	public static function count( string $table ): int {
		global $wpdb;
		return self::has_table( $table ) ? (int) Db::value( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . $table ) : -1;
	}

	public static function has_table( string $table ): bool {
		global $wpdb;
		if ( null !== Db::value( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . $table ) ) ) {
			return true;
		}
		try {
			Db::value( 'SELECT 1 FROM %i LIMIT 0', $wpdb->prefix . $table );
			return true;
		} catch ( \RoosterLMS\Data\DbError $e ) {
			return false;
		}
	}

	public static function first_table( array $candidates ): string {
		foreach ( $candidates as $table ) {
			if ( self::has_table( (string) $table ) ) {
				return (string) $table;
			}
		}
		return '';
	}

	public static function has_column( string $table, string $column ): bool {
		global $wpdb;
		return self::has_table( $table ) && null !== Db::row( 'SHOW COLUMNS FROM %i LIKE %s', $wpdb->prefix . $table, $wpdb->esc_like( $column ) );
	}

	public static function engine( string $table ): string {
		global $wpdb;
		return (string) Db::value( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $wpdb->prefix . $table );
	}

	public static function value( string $value ) {
		if ( ! is_serialized( $value ) ) {
			return $value;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- reads another plugin's stored WordPress value (serialized is its format) with allowed_classes false, so no object is ever created; a broken value becomes null and is reported, not shown.
		$data = @unserialize( trim( $value ), array( 'allowed_classes' => false ) );
		if ( false === $data && 'b:0;' !== trim( $value ) ) {
			return null;
		}
		return self::object_to_array( $data );
	}

	public static function object_to_array( $data ) {
		if ( is_object( $data ) ) {
			$out = array();
			foreach ( (array) $data as $key => $value ) {
				$key = (string) $key;
				if ( "\0" === substr( $key, 0, 1 ) ) {
					$key = (string) substr( $key, (int) strpos( $key, "\0", 1 ) + 1 );
				}
				if ( '__PHP_Incomplete_Class_Name' === $key ) {
					$out['__class'] = (string) $value;
					continue;
				}
				$out[ $key ] = self::object_to_array( $value );
			}
			return $out;
		}
		if ( is_array( $data ) ) {
			foreach ( $data as $key => $value ) {
				$data[ $key ] = self::object_to_array( $value );
			}
		}
		return $data;
	}

	public static function option( string $name ) {
		global $wpdb;
		$raw = Db::value( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, $name );
		return null === $raw ? null : self::value( $raw );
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

	public static function ids( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
		sort( $ids );
		return $ids;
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
					$out[ $id ][ $key ] = self::value( (string) $row['meta_value'] );
				}
			}
		}
		return $out;
	}
}
