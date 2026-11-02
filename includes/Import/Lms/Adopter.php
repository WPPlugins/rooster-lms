<?php

namespace RoosterLMS\Import\Lms;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;

defined( 'ABSPATH' ) || exit;

final class Adopter {

	public static function adopt_posts( array $post_ids, string $new_type, array $taxonomies, bool $has_icl ): array {
		global $wpdb;
		$post_ids = RawReader::ids( $post_ids );
		if ( array() === $post_ids ) {
			return array();
		}
		$rows = Db::rows( 'SELECT ID, post_type FROM %i WHERE ID IN (' . implode( ',', array_fill( 0, count( $post_ids ), '%d' ) ) . ') ORDER BY ID FOR UPDATE', array_merge( array( $wpdb->posts ), $post_ids ) );
		$todo = array();
		foreach ( $rows as $row ) {
			if ( (string) $row['post_type'] !== $new_type ) {
				$todo[ (int) $row['ID'] ] = $row;
			}
		}
		if ( array() === $todo ) {
			return array();
		}
		$icl  = $has_icl ? self::post_icl( array_keys( $todo ) ) : array();
		$rels = self::relationships( array_keys( $todo ), $taxonomies );
		$out  = array();
		foreach ( $todo as $id => $row ) {
			$prev = array(
				'post_type'    => (string) $row['post_type'],
				'element_type' => $icl[ $id ] ?? null,
				'rel'          => $rels[ $id ] ?? array(),
			);
			Db::query( 'UPDATE %i SET post_type = %s WHERE ID = %d', $wpdb->posts, $new_type, $id );
			if ( null !== $prev['element_type'] ) {
				Db::query( 'UPDATE %i SET element_type = %s WHERE element_type = %s AND element_id = %d', self::icl(), 'post_' . $new_type, $prev['element_type'], $id );
			}
			clean_post_cache( $id );
			$out[ $id ] = $prev;
		}
		return $out;
	}

	public static function restore_post( int $post_id, array $prev, string $new_type, array $taxonomies ): void {
		global $wpdb;
		$type = (string) ( $prev['post_type'] ?? '' );
		if ( $post_id <= 0 || '' === $type ) {
			return;
		}
		$set = array( SqlPart::of( 'post_type = %s', $type ) );
		foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $column ) {
			if ( isset( $prev[ $column ] ) && is_string( $prev[ $column ] ) ) {
				$set[] = SqlPart::of( '%i = %s', $column, $prev[ $column ] );
			}
		}
		Db::query( SqlPart::of( 'UPDATE %i SET ', $wpdb->posts )->add( SqlPart::join( ', ', $set ) )->add( SqlPart::of( ' WHERE ID = %d', $post_id ) ) );
		if ( isset( $prev['element_type'] ) && is_string( $prev['element_type'] ) && '' !== $prev['element_type'] ) {
			Db::query( 'UPDATE %i SET element_type = %s WHERE element_type = %s AND element_id = %d', self::icl(), $prev['element_type'], 'post_' . $new_type, $post_id );
		}
		self::restore_relationships( $post_id, (array) ( $prev['rel'] ?? array() ), $taxonomies );
		clean_post_cache( $post_id );
	}

	public static function adopt_terms( array $term_ids, string $from, string $to, bool $has_icl ): array {
		global $wpdb;
		$term_ids = RawReader::ids( $term_ids );
		if ( array() === $term_ids ) {
			return array();
		}
		$rows = Db::rows(

				'SELECT tt.term_taxonomy_id, tt.term_id, tt.taxonomy, tt.parent, tt.count, t.term_id AS t_id FROM %i tt JOIN %i t ON t.term_id = tt.term_id
				WHERE tt.taxonomy = %s AND tt.term_id IN (' . implode( ',', array_fill( 0, count( $term_ids ), '%d' ) ) . ') ORDER BY tt.term_id FOR UPDATE',
				array_merge( array( $wpdb->term_taxonomy, $wpdb->terms, $from ), $term_ids )

		);
		$out  = array();
		foreach ( $rows as $row ) {
			$term = (int) $row['term_id'];
			$tt   = (int) $row['term_taxonomy_id'];
			$type = null;
			if ( $has_icl ) {
				$type = Db::value( 'SELECT element_type FROM %i WHERE element_type = %s AND element_id = %d LIMIT 1', self::icl(), 'tax_' . $from, $tt );
			}
			$prev = array(
				'taxonomy'     => (string) $row['taxonomy'],
				'parent'       => (int) $row['parent'],
				'count'        => (int) $row['count'],
				'tt'           => $tt,
				'element_type' => $type,
			);
			Db::query( 'UPDATE %i SET taxonomy = %s WHERE term_taxonomy_id = %d', $wpdb->term_taxonomy, $to, $tt );
			if ( null !== $type ) {
				Db::query( 'UPDATE %i SET element_type = %s WHERE element_type = %s AND element_id = %d', self::icl(), 'tax_' . $to, $type, $tt );
			}
			$out[ $term ] = $prev;
		}
		if ( array() !== $out ) {
			clean_term_cache( array_keys( $out ), $from );
			clean_term_cache( array_keys( $out ), $to );
		}
		return $out;
	}

	public static function restore_term( int $term_id, array $prev, string $to ): void {
		global $wpdb;
		$tt  = (int) ( $prev['tt'] ?? 0 );
		$tax = (string) ( $prev['taxonomy'] ?? '' );
		if ( $term_id <= 0 || $tt <= 0 || '' === $tax ) {
			return;
		}
		Db::query( 'UPDATE %i SET taxonomy = %s, parent = %d, count = %d WHERE term_taxonomy_id = %d', $wpdb->term_taxonomy, $tax, (int) ( $prev['parent'] ?? 0 ), (int) ( $prev['count'] ?? 0 ), $tt );
		if ( isset( $prev['name'] ) && is_string( $prev['name'] ) ) {
			Db::query( 'UPDATE %i SET name = %s WHERE term_id = %d', $wpdb->terms, $prev['name'], $term_id );
		}
		if ( isset( $prev['element_type'] ) && is_string( $prev['element_type'] ) && '' !== $prev['element_type'] ) {
			Db::query( 'UPDATE %i SET element_type = %s WHERE element_type = %s AND element_id = %d', self::icl(), $prev['element_type'], 'tax_' . $to, $tt );
		}
		clean_term_cache( array( $term_id ), $tax );
		clean_term_cache( array( $term_id ), $to );
	}

	public static function relationships( array $post_ids, array $taxonomies ): array {
		global $wpdb;
		$post_ids = RawReader::ids( $post_ids );
		$out      = array();
		if ( array() === $post_ids || array() === $taxonomies ) {
			return $out;
		}
		$rows = Db::rows(

				'SELECT tr.object_id, tr.term_taxonomy_id, tr.term_order FROM %i tr JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				WHERE tr.object_id IN (' . implode( ',', array_fill( 0, count( $post_ids ), '%d' ) ) . ') AND tt.taxonomy IN (' . implode( ',', array_fill( 0, count( $taxonomies ), '%s' ) ) . ')
				ORDER BY tr.object_id, tr.term_taxonomy_id',
				array_merge( array( $wpdb->term_relationships, $wpdb->term_taxonomy ), $post_ids, array_values( $taxonomies ) )

		);
		foreach ( $rows as $row ) {
			$out[ (int) $row['object_id'] ][] = array( (int) $row['term_taxonomy_id'], (int) $row['term_order'] );
		}
		return $out;
	}

	private static function restore_relationships( int $post_id, array $rel, array $taxonomies ): void {
		global $wpdb;
		if ( array() === $taxonomies ) {
			return;
		}
		Db::query(

				'DELETE FROM %i WHERE object_id = %d AND term_taxonomy_id IN (SELECT term_taxonomy_id FROM %i WHERE taxonomy IN (' . implode( ',', array_fill( 0, count( $taxonomies ), '%s' ) ) . '))',
				array_merge( array( $wpdb->term_relationships, $post_id, $wpdb->term_taxonomy ), array_values( $taxonomies ) )

		);
		$values = array();
		foreach ( $rel as $pair ) {
			if ( is_array( $pair ) && isset( $pair[0] ) && (int) $pair[0] > 0 ) {
				$values[] = SqlPart::of( '(%d, %d, %d)', $post_id, (int) $pair[0], (int) ( $pair[1] ?? 0 ) );
			}
		}
		if ( array() !== $values ) {
			Db::query( SqlPart::of( 'INSERT IGNORE INTO %i (object_id, term_taxonomy_id, term_order) VALUES ', $wpdb->term_relationships )->add( SqlPart::join( ', ', $values ) ) );
		}
	}

	private static function post_icl( array $post_ids ): array {
		global $wpdb;
		$out  = array();
		$rows = Db::rows( 'SELECT element_id, element_type FROM %i WHERE element_type LIKE %s AND element_id IN (' . implode( ',', array_fill( 0, count( $post_ids ), '%d' ) ) . ') ORDER BY translation_id', array_merge( array( self::icl(), $wpdb->esc_like( 'post_' ) . '%' ), $post_ids ) );
		foreach ( $rows as $row ) {
			$out[ (int) $row['element_id'] ] ??= (string) $row['element_type'];
		}
		return $out;
	}

	public static function icl(): string {
		global $wpdb;
		return $wpdb->prefix . 'icl_translations';
	}

	public static function has_icl(): bool {
		return RawReader::has_table( 'icl_translations' );
	}
}
