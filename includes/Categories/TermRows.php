<?php

namespace RoosterLMS\Categories;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Data\Db;

defined( 'ABSPATH' ) || exit;

final class TermRows {

	public static function terms( array $term_ids ): array {
		$term_ids = CourseRepository::ids( $term_ids );
		if ( array() === $term_ids ) {
			return array();
		}
		global $wpdb;
		$rows  = Db::rows(

				'SELECT t.term_id, t.name, t.slug, t.term_group, tt.term_taxonomy_id, tt.taxonomy, tt.description, tt.parent, tt.count
				FROM %i t JOIN %i tt ON tt.term_id = t.term_id
				WHERE t.term_id IN (' . implode( ',', array_fill( 0, count( $term_ids ), '%d' ) ) . ')
				ORDER BY t.term_id, tt.term_taxonomy_id',
				array_merge( array( $wpdb->terms, $wpdb->term_taxonomy ), $term_ids )

		);
		$ours  = array( CategoryTaxonomy::COURSE->taxonomy(), CategoryTaxonomy::LESSON->taxonomy() );
		$out   = array();
		$cache = array();
		foreach ( $rows as $row ) {
			$id = (int) $row['term_id'];
			if ( isset( $out[ $id ] ) && in_array( $out[ $id ]['taxonomy'], $ours, true ) ) {
				continue;
			}
			$out[ $id ]             = array(
				'term_id'     => $id,
				'tt_id'       => (int) $row['term_taxonomy_id'],
				'taxonomy'    => (string) $row['taxonomy'],
				'name'        => (string) $row['name'],
				'slug'        => (string) $row['slug'],
				'description' => (string) $row['description'],
				'parent'      => (int) $row['parent'],
			);
			$term                   = new \stdClass();
			$term->term_id          = $id;
			$term->name             = (string) $row['name'];
			$term->slug             = (string) $row['slug'];
			$term->term_group       = (int) $row['term_group'];
			$term->term_taxonomy_id = (int) $row['term_taxonomy_id'];
			$term->taxonomy         = (string) $row['taxonomy'];
			$term->description      = (string) $row['description'];
			$term->parent           = (int) $row['parent'];
			$term->count            = (int) $row['count'];
			$term->filter           = 'raw';
			$cache[ $id ]           = $term;
		}
		if ( array() !== $cache ) {
			$fresh = array();
			foreach ( wp_cache_get_multiple( array_keys( $cache ), 'terms' ) as $id => $cached ) {
				if ( false === $cached && isset( $cache[ $id ] ) ) {
					$fresh[] = $cache[ $id ];
				}
			}
			if ( array() !== $fresh ) {
				update_term_cache( $fresh );
			}
		}
		return $out;
	}

	public static function by_tt( int $tt_id ): ?array {
		global $wpdb;
		$row = Db::row( 'SELECT term_id, parent, taxonomy FROM %i WHERE term_taxonomy_id = %d', $wpdb->term_taxonomy, $tt_id );
		return null === $row ? null : array(
			'term_id'  => (int) $row['term_id'],
			'parent'   => (int) $row['parent'],
			'taxonomy' => (string) $row['taxonomy'],
		);
	}

	public static function object_terms( int $post_id, string $taxonomy ): array {
		return self::object_terms_many( array( $post_id ), $taxonomy )[ $post_id ] ?? array();
	}

	public static function object_terms_many( array $post_ids, string $taxonomy ): array {
		$post_ids = CourseRepository::ids( $post_ids );
		if ( array() === $post_ids ) {
			return array();
		}
		global $wpdb;
		$out  = array_fill_keys( $post_ids, array() );
		$rows = Db::rows(

				'SELECT tr.object_id, tt.term_id FROM %i tr JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				WHERE tr.object_id IN (' . implode( ',', array_fill( 0, count( $post_ids ), '%d' ) ) . ') AND tt.taxonomy = %s
				ORDER BY tr.object_id, tt.term_id',
				array_merge( array( $wpdb->term_relationships, $wpdb->term_taxonomy ), $post_ids, array( $taxonomy ) )

		);
		foreach ( $rows as $row ) {
			$out[ (int) $row['object_id'] ][] = (int) $row['term_id'];
		}
		return $out;
	}

	public static function taxonomy_terms( string $taxonomy, int $after, int $limit ): array {
		global $wpdb;
		$out = array();
		foreach ( Db::rows( 'SELECT term_id, parent FROM %i WHERE taxonomy = %s AND term_id > %d ORDER BY term_id LIMIT %d', $wpdb->term_taxonomy, $taxonomy, $after, max( 1, $limit ) ) as $row ) {
			$out[] = array(
				'term_id' => (int) $row['term_id'],
				'parent'  => (int) $row['parent'],
			);
		}
		return $out;
	}
}
