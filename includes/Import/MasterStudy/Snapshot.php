<?php

namespace RoosterLMS\Import\MasterStudy;

use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\Taxonomies;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;

defined( 'ABSPATH' ) || exit;

final class Snapshot {

	private const PAGE = 1000;

	private static function post_types(): array {
		return array( Schema::COURSE, Schema::LESSON, Schema::QUIZ, PostTypes::COURSE, PostTypes::LESSON, PostTypes::QUIZ );
	}

	public static function take(): array {
		global $wpdb;
		$types = self::post_types();
		$posts = self::rows( 'SELECT * FROM %i WHERE post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') AND ID > %d ORDER BY ID LIMIT %d', array_merge( array( $wpdb->posts ), $types ), 'ID' );
		$ids   = array_map( 'intval', array_keys( $posts ) );
		$taxes = array( Schema::TAXONOMY, Taxonomies::COURSE_CATEGORY );
		$tt    = self::rows( 'SELECT * FROM %i WHERE taxonomy IN (%s, %s) AND term_taxonomy_id > %d ORDER BY term_taxonomy_id LIMIT %d', array( $wpdb->term_taxonomy, $taxes[0], $taxes[1] ), 'term_taxonomy_id' );
		$terms = array();
		$rels  = array();
		$t_ids = array();
		foreach ( Db::rows( 'SELECT term_id FROM %i WHERE taxonomy IN (%s, %s)', $wpdb->term_taxonomy, $taxes[0], $taxes[1] ) as $row ) {
			$t_ids[] = (int) $row['term_id'];
		}
		foreach ( array_chunk( Reader::ids( $t_ids ), Reader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( 'SELECT * FROM %i WHERE term_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( $wpdb->terms ), $chunk ) ) as $row ) {
				$terms[ (string) $row['term_id'] ] = self::hash( $row );
			}
		}
		foreach ( array_chunk( $ids, Reader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( 'SELECT * FROM %i WHERE object_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( $wpdb->term_relationships ), $chunk ) ) as $row ) {
				$rels[ $row['object_id'] . ':' . $row['term_taxonomy_id'] ] = self::hash( $row );
			}
		}
		ksort( $rels );
		$icl = array();
		if ( Schema::exists( Schema::ICL ) ) {
			$etypes = array();
			foreach ( $types as $type ) {
				$etypes[] = Schema::element_type( $type );
			}
			foreach ( $taxes as $tax ) {
				$etypes[] = Schema::element_type( $tax, true );
			}
			$icl = self::rows( 'SELECT * FROM %i WHERE element_type IN (' . implode( ',', array_fill( 0, count( $etypes ), '%s' ) ) . ') AND translation_id > %d ORDER BY translation_id LIMIT %d', array_merge( array( Schema::table( Schema::ICL ) ), $etypes ), 'translation_id' );
		}
		$options = array();
		foreach ( array( Settings::OPTION, Schema::OPT_SPECIALTIES, Schema::OPT_AUDIENCES, Schema::OPT_PORTAL_PAGE, Schema::OPT_MS_SETTINGS ) as $name ) {
			$value            = Db::value( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name );
			$options[ $name ] = null === $value ? 'missing' : hash( 'sha256', $value );
		}
		return array(
			'posts'              => $posts,
			'icl_translations'   => $icl,
			'term_taxonomy'      => $tt,
			'terms'              => $terms,
			'term_relationships' => $rels,
			'options'            => $options,
		);
	}

	public static function compare( array $a, array $b ): array {
		$out = array();
		foreach ( array_unique( array_merge( array_keys( $a ), array_keys( $b ) ) ) as $section ) {
			$x       = (array) ( $a[ $section ] ?? array() );
			$y       = (array) ( $b[ $section ] ?? array() );
			$changed = array();
			foreach ( array_intersect_key( $x, $y ) as $key => $hash ) {
				if ( $hash !== $y[ $key ] ) {
					$changed[] = (string) $key;
				}
			}
			$diff = array(
				'added'   => array_map( 'strval', array_keys( array_diff_key( $y, $x ) ) ),
				'removed' => array_map( 'strval', array_keys( array_diff_key( $x, $y ) ) ),
				'changed' => $changed,
			);
			if ( array() !== $diff['added'] || array() !== $diff['removed'] || array() !== $diff['changed'] ) {
				$out[ (string) $section ] = $diff;
			}
		}
		return $out;
	}

	private static function rows( string $sql, array $args, string $key ): array {
		$out   = array();
		$after = 0;
		do {
			$rows = Db::rows( $sql, array_merge( $args, array( $after, self::PAGE ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the callers pass constant SQL with placeholders; every value is a replacement.
			foreach ( $rows as $row ) {
				$out[ (string) $row[ $key ] ] = self::hash( $row );
				$after                        = (int) $row[ $key ];
			}
			$full = self::PAGE === count( $rows );
		} while ( $full );
		return $out;
	}

	private static function hash( array $row ): string {
		$parts = array();
		foreach ( $row as $value ) {
			$parts[] = null === $value ? "\0" : (string) $value;
		}
		return hash( 'sha256', implode( "\x1F", $parts ) );
	}
}
