<?php

namespace RoosterLMS\Import\MasterStudy;

use RoosterLMS\Data\Db;
use RoosterLMS\I18n\Language;
use RoosterLMS\Import\ImportObject;

defined( 'ABSPATH' ) || exit;

final class Groups {

	public static function posts( string $source_type, string $adopted_type, string $default_lang, bool $has_icl ): array {
		global $wpdb;
		$ids   = array_map(
			'intval',
			Db::col(

					"SELECT ID FROM %i WHERE post_type = %s AND post_status NOT IN ('auto-draft', 'inherit')
					UNION SELECT p.ID FROM %i p JOIN %i m ON m.object_type = %d AND m.object_id = p.ID
					WHERE m.source_lms = %s AND m.source_type = %s AND p.post_type = %s",
					$wpdb->posts,
					$source_type,
					$wpdb->posts,
					Db::table( 'import_map' ),
					ImportObject::POST->value,
					Schema::SOURCE,
					'post',
					$adopted_type

			)
		);
		$types = array( Schema::element_type( $source_type ), Schema::element_type( $adopted_type ) );
		return self::build( Reader::ids( $ids ), $has_icl ? self::icl_rows( $types, $ids ) : array(), $default_lang, array() );
	}

	public static function terms( string $adopted_taxonomy, string $default_lang, bool $has_icl ): array {
		global $wpdb;
		$rows    = Db::rows(

				'SELECT term_taxonomy_id, term_id, parent FROM %i WHERE taxonomy = %s
				UNION SELECT tt.term_taxonomy_id, tt.term_id, tt.parent FROM %i tt JOIN %i m ON m.object_type = %d AND m.object_id = tt.term_id
				WHERE m.source_lms = %s AND m.source_type = %s AND tt.taxonomy = %s',
				$wpdb->term_taxonomy,
				Schema::TAXONOMY,
				$wpdb->term_taxonomy,
				Db::table( 'import_map' ),
				ImportObject::TERM->value,
				Schema::SOURCE,
				'term',
				$adopted_taxonomy

		);
		$tt_of   = array();
		$parents = array();
		foreach ( $rows as $row ) {
			$tt_of[ (int) $row['term_taxonomy_id'] ] = (int) $row['term_id'];
			$parents[ (int) $row['term_id'] ]        = (int) $row['parent'];
		}
		$icl = array();
		if ( $has_icl ) {
			$types = array( Schema::element_type( Schema::TAXONOMY, true ), Schema::element_type( $adopted_taxonomy, true ) );
			foreach ( self::icl_rows( $types, array_keys( $tt_of ) ) as $tt_id => $row ) {
				if ( isset( $tt_of[ $tt_id ] ) ) {
					$icl[ $tt_of[ $tt_id ] ] = $row;
				}
			}
		}
		$groups = self::build( Reader::ids( array_values( $tt_of ) ), $icl, $default_lang, $parents );
		usort( $groups, static fn( Group $a, Group $b ): int => array( $a->depth, $a->home ) <=> array( $b->depth, $b->home ) );
		return $groups;
	}

	public static function icl_rows( array $element_types, array $element_ids ): array {
		$out = array();
		foreach ( array_chunk( Reader::ids( $element_ids ), Reader::CHUNK ) as $chunk ) {
			$rows = Db::rows(

					'SELECT element_id, trid, language_code, source_language_code FROM %i WHERE element_type IN (' . implode( ',', array_fill( 0, count( $element_types ), '%s' ) ) . ') AND element_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY translation_id',
					array_merge( array( Schema::table( Schema::ICL ) ), $element_types, $chunk )

			);
			foreach ( $rows as $row ) {
				$out[ (int) $row['element_id'] ] ??= array(
					'trid'   => (int) $row['trid'],
					'lang'   => (string) $row['language_code'],
					'source' => (string) ( $row['source_language_code'] ?? '' ),
				);
			}
		}
		return $out;
	}

	private static function build( array $ids, array $icl, string $default_lang, array $parents ): array {
		$by_trid = array();
		$single  = array();
		foreach ( $ids as $id ) {
			$row = $icl[ $id ] ?? null;
			if ( null === $row || $row['trid'] <= 0 ) {
				$single[] = $id;
				continue;
			}
			$by_trid[ $row['trid'] ][] = $id;
		}
		$groups = array();
		foreach ( $by_trid as $trid => $members ) {
			sort( $members );
			$home = 0;
			foreach ( $members as $id ) {
				if ( '' === $icl[ $id ]['source'] ) {
					$home = $id;
					break;
				}
			}
			$home    = $home > 0 ? $home : $members[0];
			$by_lang = array();
			$extra   = array();
			foreach ( array_merge( array( $home ), array_diff( $members, array( $home ) ) ) as $id ) {
				$lang = Language::normalize( $icl[ $id ]['lang'] );
				$lang = '' !== $lang ? $lang : $default_lang;
				if ( isset( $by_lang[ $lang ] ) ) {
					$extra[] = $id;
					continue;
				}
				$by_lang[ $lang ] = $id;
			}
			$groups[] = new Group( $home, $by_lang, (int) $trid, $parents[ $home ] ?? 0, self::depth( $home, $parents ) );
			foreach ( $extra as $id ) {
				$lang     = Language::normalize( $icl[ $id ]['lang'] );
				$groups[] = new Group( $id, array( ( '' !== $lang ? $lang : $default_lang ) => $id ), 0, $parents[ $id ] ?? 0, self::depth( $id, $parents ) );
			}
		}
		foreach ( $single as $id ) {
			$groups[] = new Group( $id, array( $default_lang => $id ), 0, $parents[ $id ] ?? 0, self::depth( $id, $parents ) );
		}
		usort( $groups, static fn( Group $a, Group $b ): int => $a->home <=> $b->home );
		return $groups;
	}

	private static function depth( int $id, array $parents ): int {
		$depth = 0;
		$seen  = array( $id => true );
		while ( ( $parents[ $id ] ?? 0 ) > 0 && $depth < 50 ) {
			$id = $parents[ $id ];
			if ( isset( $seen[ $id ] ) ) {
				break;
			}
			$seen[ $id ] = true;
			++$depth;
		}
		return $depth;
	}
}
