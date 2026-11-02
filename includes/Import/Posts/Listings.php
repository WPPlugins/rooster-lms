<?php

namespace RoosterLMS\Import\Posts;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\Ledger;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\ElementorStep;
use RoosterLMS\Persons\PersonGroup;
use RoosterLMS\Persons\Render\PersonGroups;

defined( 'ABSPATH' ) || exit;

final class Listings {

	public const TYPE = 'listing';

	private const WIDGETS = array(
		'shortcode'   => 'shortcode',
		'text-editor' => 'editor',
		'html'        => 'html',
	);

	public static function shortcode( array $committees ): string {
		return '[' . PersonGroups::SHORTCODE . ' source="committees" committees="' . implode( ',', array_map( 'intval', $committees ) ) . '" ' . PersonsPage::ACADEMY_PRESET . ']';
	}

	public static function committees(): array {
		$out = array();
		foreach ( Db::rows( 'SELECT source_key, object_id FROM %i WHERE source_lms = %s AND source_type = %s AND object_type = %d AND object_id > 0', Db::table( 'import_map' ), PersonsSource::ID, 'term', ImportObject::PERSON_GROUP->value ) as $row ) {
			$out[ (int) $row['source_key'] ] = (int) $row['object_id'];
		}
		if ( array() === $out ) {
			return array();
		}
		$groups = Services::person_repo()->groups( array_values( $out ) );
		return array_filter( $out, static fn( int $group ): bool => ( $groups[ $group ] ?? null ) instanceof PersonGroup );
	}

	public static function rewrite( string $text, array $map, int &$left = 0 ): string {
		if ( array() === $map || ! str_contains( $text, '[' ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/\[([A-Za-z0-9_-]+)(\s[^\]]*)\]/',
			static function ( array $m ) use ( $map, &$left ): string {
				if ( str_starts_with( strtolower( $m[1] ), 'rooster_lms' ) ) {
					return $m[0];
				}
				$terms = Reader::listing_terms( $m[2] );
				if ( array() === $terms ) {
					return $m[0];
				}
				$committees = array();
				foreach ( $terms as $term ) {
					if ( ! isset( $map[ $term ] ) ) {
						$known = array_intersect( $terms, array_keys( $map ) );
						$left += array() === $known ? 0 : 1;
						return $m[0];
					}
					$committees[] = $map[ $term ];
				}
				return self::shortcode( array_values( array_unique( $committees ) ) );
			},
			$text
		);
	}

	public static function posts_widget_terms( string $json ): array {
		$data = json_decode( $json, true );
		$out  = array();
		$walk = static function ( array $elements ) use ( &$walk, &$out ): void {
			foreach ( $elements as $element ) {
				if ( ! is_array( $element ) ) {
					continue;
				}
				if ( 'widget' === ( $element['elType'] ?? '' ) && 'posts' === ( $element['widgetType'] ?? '' ) ) {
					$out = array_merge( $out, self::posts_terms( is_array( $element['settings'] ?? null ) ? $element['settings'] : array() ) );
				}
				if ( is_array( $element['elements'] ?? null ) ) {
					$walk( $element['elements'] );
				}
			}
		};
		$walk( is_array( $data ) ? $data : array() );
		return array_values( array_unique( $out ) );
	}

	private static function posts_terms( array $s ): array {
		if ( ! in_array( 'terms', (array) ( $s['posts_include'] ?? array() ), true ) ) {
			return array();
		}
		return array_values( array_filter( array_map( 'intval', (array) ( $s['posts_include_term_ids'] ?? array() ) ) ) );
	}

	public static function posts_widget( array $element, array $map, int &$left ): ?array {
		$s     = is_array( $element['settings'] ?? null ) ? $element['settings'] : array();
		$terms = self::posts_terms( $s );
		if ( array() === $terms ) {
			return null;
		}
		$committees = array();
		foreach ( $terms as $term ) {
			if ( ! isset( $map[ $term ] ) ) {
				$left += array() === array_intersect( $terms, array_keys( $map ) ) ? 0 : 1;
				return null;
			}
			$committees[] = $map[ $term ];
		}
		$skin     = is_string( $s['_skin'] ?? null ) && '' !== $s['_skin'] ? $s['_skin'] : 'classic';
		$columns  = max( 1, min( 6, (int) ( $s[ $skin . '_columns' ] ?? $s['classic_columns'] ?? 3 ) ) );
		$settings = array(
			'source'          => 'committees',
			'committees'      => array_map( 'strval', array_values( array_unique( $committees ) ) ),
			'layout'          => 'carousel',
			'columns'         => $columns,
			'columnsTablet'   => min( 3, $columns ),
			'columnsPhone'    => 1,
			'cardStyle'       => 'shadow',
			'textAlign'       => 'center',
			'photoShape'      => 'square',
			'photoRatio'      => '4:5',
			'photoSize'       => 'l',
			'showSummary'     => '',
			'showHeadline'    => 'yes',
			'showCommittees'  => 'yes',
			'committeesShown' => 1,
			'committeesPlace' => 'photo',
			'detailsOnHover'  => 'yes',
		);
		foreach ( $s as $key => $value ) {
			if ( is_string( $key ) && str_starts_with( $key, '_' ) && '_skin' !== $key ) {
				$settings[ $key ] = $value;
			}
		}
		$out               = $element;
		$out['widgetType'] = 'rooster-lms-persons';
		$out['settings']   = $settings;
		$out['elements']   = array();
		return $out;
	}

	public static function rewrite_elementor( string $json, array $map, int &$left = 0 ): ?string {
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) ) {
			return null;
		}
		$changed = false;
		$walk    = static function ( array $elements ) use ( &$walk, $map, &$left, &$changed ): array {
			foreach ( $elements as $i => $element ) {
				if ( ! is_array( $element ) ) {
					continue;
				}
				if ( 'widget' === ( $element['elType'] ?? '' ) && 'posts' === ( $element['widgetType'] ?? '' ) ) {
					$persons = self::posts_widget( $element, $map, $left );
					if ( null !== $persons ) {
						$elements[ $i ] = $persons;
						$changed        = true;
					}
					continue;
				}
				$setting = self::WIDGETS[ (string) ( $element['widgetType'] ?? '' ) ] ?? null;
				if ( 'widget' === ( $element['elType'] ?? '' ) && null !== $setting && is_string( $element['settings'][ $setting ] ?? null ) ) {
					$new = self::rewrite( $element['settings'][ $setting ], $map, $left );
					if ( $new !== $element['settings'][ $setting ] ) {
						$elements[ $i ]['settings'][ $setting ] = $new;
						$changed                                = true;
					}
				}
				if ( is_array( $element['elements'] ?? null ) ) {
					$elements[ $i ]['elements'] = $walk( $element['elements'] );
				}
			}
			return $elements;
		};
		$out     = $walk( $data );
		return $changed ? (string) wp_json_encode( $out ) : null;
	}

	public static function replace(): array {
		$out = array(
			'pages' => 0,
			'mixed' => 0,
			'run'   => 0,
		);
		$run = Services::imports()->completed( PersonsSource::ID );
		$map = self::committees();
		if ( null === $run || array() === $map ) {
			return $out;
		}
		$out['run'] = $run->id;
		$posts      = array_values( array_unique( array_column( Reader::listings( array_keys( $map ) ), 'post' ) ) );
		$ledger     = new Ledger( PersonsSource::ID );
		foreach ( $posts as $post_id ) {
			$left   = 0;
			$run_id = $run->id;
			$done   = (bool) Transaction::run(
				static function () use ( $post_id, $map, $ledger, $run_id, &$left ): bool {
					$left = 0;
					return self::replace_post( (int) $post_id, $map, $ledger, $run_id, $left );
				}
			);
			clean_post_cache( (int) $post_id );
			$out['pages'] += $done ? 1 : 0;
			$out['mixed'] += $left;
		}
		return $out;
	}

	private static function replace_post( int $post_id, array $map, Ledger $ledger, int $run_id, int &$left ): bool {
		global $wpdb;
		$content = Db::value( 'SELECT post_content FROM %i WHERE ID = %d FOR UPDATE', $wpdb->posts, $post_id );
		if ( null === $content ) {
			return false;
		}
		$meta     = self::document( $post_id );
		$new_text = self::rewrite( (string) $content, $map, $left );
		$new_data = null === $meta ? null : self::rewrite_elementor( $meta['data'], $map, $left );
		if ( $new_text === (string) $content && null === $new_data ) {
			return false;
		}
		$prev = array(
			'content' => null,
			'data'    => null,
			'after'   => array(
				'content' => null,
				'data'    => null,
			),
		);
		if ( $new_text !== (string) $content ) {
			Db::query( 'UPDATE %i SET post_content = %s WHERE ID = %d', $wpdb->posts, $new_text, $post_id );
			$prev['content']          = base64_encode( (string) $content ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- keeps the original bytes exact inside the JSON undo record (not obfuscation).
			$prev['after']['content'] = sha1( $new_text );
		}
		if ( null !== $new_data && null !== $meta ) {
			self::write_document( $post_id, $meta['meta_id'], $new_data );
			$prev['data']          = base64_encode( $meta['data'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- keeps the original bytes exact inside the JSON undo record (not obfuscation).
			$prev['after']['data'] = sha1( $new_data );
		}
		$ledger->put( self::TYPE, (string) $post_id, ImportObject::PAGE, $post_id, sha1( $new_text . "\n" . ( $new_data ?? '' ) ), LedgerMode::ADOPTED, $prev, $run_id );
		return true;
	}

	public static function restore( LedgerEntry $entry, bool $force ): bool {
		$post_id = $entry->object_id;
		$prev    = is_array( $entry->prev ) ? $entry->prev : array();
		foreach ( array( 'content', 'data' ) as $field ) {
			$prev[ $field ] = is_string( $prev[ $field ] ?? null ) ? base64_decode( $prev[ $field ], true ) : null; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decodes the undo record's original bytes (not obfuscation).
			$prev[ $field ] = is_string( $prev[ $field ] ) ? $prev[ $field ] : null;
		}
		$restored = (bool) Transaction::run(
			static function () use ( $post_id, $prev, $force ): bool {
				global $wpdb;
				$content = Db::value( 'SELECT post_content FROM %i WHERE ID = %d FOR UPDATE', $wpdb->posts, $post_id );
				if ( null === $content ) {
					return true;
				}
				$meta  = self::document( $post_id );
				$after = (array) ( $prev['after'] ?? array() );
				$text  = is_string( $prev['content'] ?? null ) && (string) $content !== $prev['content'];
				$data  = is_string( $prev['data'] ?? null ) && null !== $meta && $meta['data'] !== $prev['data'];
				if ( ! $force && ( ( $text && sha1( (string) $content ) !== ( $after['content'] ?? '' ) ) || ( $data && sha1( $meta['data'] ) !== ( $after['data'] ?? '' ) ) ) ) {
					return false;
				}
				if ( $text ) {
					Db::query( 'UPDATE %i SET post_content = %s WHERE ID = %d', $wpdb->posts, (string) $prev['content'], $post_id );
				}
				if ( $data && null !== $meta ) {
					self::write_document( $post_id, $meta['meta_id'], (string) $prev['data'] );
				}
				return true;
			}
		);
		clean_post_cache( $post_id );
		return $restored;
	}

	private static function document( int $post_id ): ?array {
		global $wpdb;
		$row = Db::row( 'SELECT meta_id, meta_value FROM %i WHERE post_id = %d AND meta_key = %s ORDER BY meta_id LIMIT 1 FOR UPDATE', $wpdb->postmeta, $post_id, ElementorStep::DATA_KEY );
		return null === $row ? null : array(
			'meta_id' => (int) $row['meta_id'],
			'data'    => (string) $row['meta_value'],
		);
	}

	private static function write_document( int $post_id, int $meta_id, string $json ): void {
		global $wpdb;
		Db::query( 'UPDATE %i SET meta_value = %s WHERE meta_id = %d', $wpdb->postmeta, $json, $meta_id );
		Db::query( 'DELETE FROM %i WHERE post_id = %d AND meta_key IN (%s, %s)', $wpdb->postmeta, $post_id, ElementorStep::CACHE_KEYS[0], ElementorStep::CACHE_KEYS[1] );
		wp_cache_delete( $post_id, 'post_meta' );
	}
}
