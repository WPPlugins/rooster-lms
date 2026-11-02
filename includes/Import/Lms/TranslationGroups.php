<?php

namespace RoosterLMS\Import\Lms;

use RoosterLMS\Data\Db;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Providers;
use RoosterLMS\Import\ImportObject;

defined( 'ABSPATH' ) || exit;

final class TranslationGroups {

	public static function default_lang(): string {
		$lang = Language::normalize( Providers::current()->default_language() );
		if ( 'none' === Providers::current()->id() ) {
			$wpml = RawReader::option( 'icl_sitepress_settings' );
			$pll  = RawReader::option( 'polylang' );
			$code = is_array( $wpml ) && is_string( $wpml['default_language'] ?? null ) ? $wpml['default_language'] : ( is_array( $pll ) && is_string( $pll['default_lang'] ?? null ) ? $pll['default_lang'] : '' );
			$code = Language::normalize( $code );
			$lang = '' !== $code ? $code : Language::site_language();
		}
		return '' !== $lang ? $lang : 'en';
	}

	public static function posts( array $source_types, string $adopted_type, string $source_lms, array $options = array() ): array {
		global $wpdb;
		if ( array() === $source_types ) {
			return array();
		}
		$excluded = RawReader::excluded_statuses( $options );
		$ids      = RawReader::ids(
			Db::col(

					'SELECT ID FROM %i WHERE post_type IN (' . implode( ',', array_fill( 0, count( $source_types ), '%s' ) ) . ') AND post_status NOT IN (' . implode( ',', array_fill( 0, count( $excluded ), '%s' ) ) . ')
					UNION SELECT p.ID FROM %i p JOIN %i m ON m.object_type = %d AND m.object_id = p.ID
					WHERE m.source_lms = %s AND m.source_type = %s AND p.post_type = %s',
					array_merge( array( $wpdb->posts ), array_values( $source_types ), $excluded, array( $wpdb->posts, Db::table( 'import_map' ), ImportObject::POST->value, $source_lms, 'post', $adopted_type ) )

			)
		);
		$default = self::default_lang();
		$types   = array_merge( array_map( static fn( string $t ): string => 'post_' . $t, array_values( $source_types ) ), array( 'post_' . $adopted_type ) );
		if ( Adopter::has_icl() ) {
			$icl = self::icl_rows( $types, $ids );
			if ( array() !== $icl ) {
				return self::build( $ids, $icl, $default, array(), 'wpml' );
			}
		}
		$pll = self::polylang( $ids, 'language', 'post_translations', '' );
		return self::build( $ids, $pll, $default, array(), array() !== $pll ? 'polylang' : '' );
	}

	public static function terms( string $taxonomy, string $adopted_taxonomy, string $source_lms ): array {
		global $wpdb;
		$rows    = Db::rows(

				'SELECT term_taxonomy_id, term_id, parent FROM %i WHERE taxonomy = %s
				UNION SELECT tt.term_taxonomy_id, tt.term_id, tt.parent FROM %i tt JOIN %i m ON m.object_type = %d AND m.object_id = tt.term_id
				WHERE m.source_lms = %s AND m.source_type = %s AND tt.taxonomy = %s',
				$wpdb->term_taxonomy,
				$taxonomy,
				$wpdb->term_taxonomy,
				Db::table( 'import_map' ),
				ImportObject::TERM->value,
				$source_lms,
				'term',
				$adopted_taxonomy

		);
		$tt_of   = array();
		$parents = array();
		foreach ( $rows as $row ) {
			$tt_of[ (int) $row['term_taxonomy_id'] ] = (int) $row['term_id'];
			$parents[ (int) $row['term_id'] ]        = (int) $row['parent'];
		}
		$terms   = RawReader::ids( array_values( $tt_of ) );
		$default = self::default_lang();
		$data    = array();
		$kind    = '';
		if ( Adopter::has_icl() ) {
			foreach ( self::icl_rows( array( 'tax_' . $taxonomy, 'tax_' . $adopted_taxonomy ), array_keys( $tt_of ) ) as $tt_id => $row ) {
				if ( isset( $tt_of[ $tt_id ] ) ) {
					$data[ $tt_of[ $tt_id ] ] = $row;
				}
			}
			$kind = array() !== $data ? 'wpml' : '';
		}
		if ( '' === $kind ) {
			$data = self::polylang( $terms, 'term_language', 'term_translations', 'pll_' );
			$kind = array() !== $data ? 'polylang' : '';
		}
		$groups = self::build( $terms, $data, $default, $parents, $kind );
		usort( $groups, static fn( Group $a, Group $b ): int => array( $a->depth, $a->home ) <=> array( $b->depth, $b->home ) );
		return $groups;
	}

	public static function icl_rows( array $element_types, array $element_ids ): array {
		$out = array();
		foreach ( array_chunk( RawReader::ids( $element_ids ), RawReader::CHUNK ) as $chunk ) {
			$rows = Db::rows(

					'SELECT element_id, trid, language_code, source_language_code FROM %i WHERE element_type IN (' . implode( ',', array_fill( 0, count( $element_types ), '%s' ) ) . ') AND element_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY translation_id',
					array_merge( array( Adopter::icl() ), array_values( $element_types ), $chunk )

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

	private static function polylang( array $ids, string $lang_tax, string $group_tax, string $slug_prefix ): array {
		global $wpdb;
		$out = array();
		if ( array() === $ids ) {
			return $out;
		}
		$default = self::default_lang();
		foreach ( array_chunk( $ids, RawReader::CHUNK ) as $chunk ) {
			$rows = Db::rows(

					'SELECT tr.object_id, tt.taxonomy, tt.term_id, t.slug FROM %i tr JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id JOIN %i t ON t.term_id = tt.term_id
					WHERE tr.object_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') AND tt.taxonomy IN (%s, %s) ORDER BY tr.object_id, tt.term_id',
					array_merge( array( $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms ), $chunk, array( $lang_tax, $group_tax ) )

			);
			foreach ( $rows as $row ) {
				$id = (int) $row['object_id'];
				$out[ $id ] ??= array(
					'trid'   => 0,
					'lang'   => '',
					'source' => '',
				);
				if ( $lang_tax === (string) $row['taxonomy'] && '' === $out[ $id ]['lang'] ) {
					$slug                 = (string) $row['slug'];
					$out[ $id ]['lang']   = '' !== $slug_prefix && str_starts_with( $slug, $slug_prefix ) ? substr( $slug, strlen( $slug_prefix ) ) : $slug;
					$lang                 = Language::normalize( $out[ $id ]['lang'] );
					$out[ $id ]['source'] = $lang === $default ? '' : $lang;
				} elseif ( $group_tax === (string) $row['taxonomy'] && 0 === $out[ $id ]['trid'] ) {
					$out[ $id ]['trid'] = (int) $row['term_id'];
				}
			}
		}
		return array_filter( $out, static fn( array $r ): bool => '' !== $r['lang'] || $r['trid'] > 0 );
	}

	private static function build( array $ids, array $rows, string $default, array $parents, string $provider ): array {
		$by_trid = array();
		$single  = array();
		foreach ( $ids as $id ) {
			$row = $rows[ $id ] ?? null;
			if ( null === $row || $row['trid'] <= 0 ) {
				$single[] = $id;
				continue;
			}
			$by_trid[ $row['trid'] ][] = $id;
		}
		$lang_of = static function ( int $id ) use ( $rows, $default ): string {
			$lang = Language::normalize( (string) ( $rows[ $id ]['lang'] ?? '' ) );
			return '' !== $lang ? $lang : $default;
		};
		$groups  = array();
		foreach ( $by_trid as $trid => $members ) {
			sort( $members );
			$home = 0;
			foreach ( $members as $id ) {
				if ( '' === $rows[ $id ]['source'] ) {
					$home = $id;
					break;
				}
			}
			$home    = $home > 0 ? $home : $members[0];
			$by_lang = array();
			$extra   = array();
			foreach ( array_merge( array( $home ), array_diff( $members, array( $home ) ) ) as $id ) {
				$lang = $lang_of( $id );
				if ( isset( $by_lang[ $lang ] ) ) {
					$extra[] = $id;
					continue;
				}
				$by_lang[ $lang ] = $id;
			}
			$groups[] = new Group( $home, $by_lang, (int) $trid, $parents[ $home ] ?? 0, self::depth( $home, $parents ), $provider );
			foreach ( $extra as $id ) {
				$groups[] = new Group( $id, array( $lang_of( $id ) => $id ), 0, $parents[ $id ] ?? 0, self::depth( $id, $parents ), $provider );
			}
		}
		foreach ( $single as $id ) {
			$groups[] = new Group( $id, array( $lang_of( $id ) => $id ), 0, $parents[ $id ] ?? 0, self::depth( $id, $parents ), $provider );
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
