<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\StepCount;

defined( 'ABSPATH' ) || exit;

final class PagesStep extends BaseStep {

	public const SOURCE_TYPE = 'page_content';

	public const SHORTCODE   = 'stm_category_grid';
	public const GRID_OPTION = 'stm_category_grid_settings';

	public const MAX_PAGES = 200;

	public function key(): string {
		return 'masterstudy_pages';
	}

	public static function courses_page(): int {
		$ms   = get_option( Schema::OPT_MS_SETTINGS, array() );
		$page = is_array( $ms ) && is_numeric( $ms['courses_page'] ?? null ) ? (int) $ms['courses_page'] : 0;
		return $page > 0 && 'page' === get_post_type( $page ) && 'trash' !== get_post_status( $page ) ? $page : 0;
	}

	public static function pages( string $source = '' ): array {
		global $wpdb;
		$ids = array_map(
			'intval',
			Db::col( "SELECT ID FROM %i WHERE post_type NOT IN ('revision', 'attachment', 'nav_menu_item') AND post_status NOT IN ('auto-draft', 'inherit', 'trash') AND post_content LIKE %s ORDER BY ID LIMIT %d", $wpdb->posts, '%' . $wpdb->esc_like( '[' . self::SHORTCODE ) . '%', self::MAX_PAGES )
		);
		if ( '' !== $source ) {
			$ids = array_merge( $ids, array_map( 'intval', Db::col( 'SELECT object_id FROM %i WHERE source_lms = %s AND source_type = %s AND object_type = %d ORDER BY object_id LIMIT %d', Db::table( 'import_map' ), $source, self::SOURCE_TYPE, ImportObject::PAGE_CONTENT->value, self::MAX_PAGES ) ) );
		}
		$out  = array_fill_keys( $ids, false );
		$page = self::courses_page();
		if ( $page > 0 ) {
			$out[ $page ] = true;
		}
		ksort( $out );
		return $out;
	}

	public function count( ImportContext $c ): StepCount {
		$grids = 0;
		$pages = 0;
		foreach ( self::pages( $c->ledger->source() ) as $page => $courses ) {
			$content = (string) get_post_field( 'post_content', $page, 'raw' );
			$found   = 0;
			$pages  += self::convert( $content, $courses, $found ) !== $content ? 1 : 0;
			$grids  += $found;
		}
		return new StepCount(
			$pages,
			array(
				'pages' => $pages,
				'grids' => $grids,
			)
		);
	}

	public static function empty_content( string $content ): bool {
		$text = preg_replace( '/<!--.*?-->/s', '', $content );
		$text = trim( wp_strip_all_tags( (string) $text ) );
		return '' === $text && ! str_contains( $content, '<img' ) && ! str_contains( $content, '[' );
	}

	public static function convert( string $content, bool $courses, int &$grids = 0 ): string {
		$grids    = 0;
		$settings = get_option( self::GRID_OPTION, array() );
		$settings = is_array( $settings ) ? $settings : array();
		$regex    = get_shortcode_regex( array( self::SHORTCODE ) );
		$replace  = static function ( array $m ) use ( $settings, &$grids ): string {
			if ( '[' === $m[1] && ']' === $m[6] ) {
				return $m[0];
			}
			++$grids;
			$atts = shortcode_parse_atts( $m[3] );
			return self::block( 'rooster-lms/category-grid', self::grid_attributes( is_array( $atts ) ? $atts : array(), $settings ) );
		};
		$out = (string) preg_replace_callback(
			'/<!--\s*wp:shortcode\s*-->\s*(\[' . self::SHORTCODE . '\b[^\]]*\])\s*<!--\s*\/wp:shortcode\s*-->/',
			static fn( array $b ): string => (string) preg_replace_callback( '/' . $regex . '/s', $replace, $b[1] ),
			$content
		);
		$out = (string) preg_replace_callback( '/' . $regex . '/s', $replace, $out );
		if ( $courses && self::empty_content( $out ) ) {
			$out = self::block( 'rooster-lms/course-grid', self::archive_attributes() );
		}
		return $out;
	}

	private static function block( string $name, array $attributes ): string {
		return '<!-- wp:' . $name . ( array() !== $attributes ? ' ' . (string) wp_json_encode( $attributes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : '' ) . ' /-->';
	}

	public static function grid_attributes( array $atts, array $settings ): array {
		$yes  = static fn( $value ): bool => 'yes' === strtolower( trim( (string) $value ) );
		$out  = array(
			'columns'          => max( 1, min( 6, (int) ( $atts['columns'] ?? $settings['default_columns'] ?? 4 ) ) ),
			'showDescription'  => $yes( $atts['show_desc'] ?? $settings['show_desc'] ?? 'yes' ),
			'showCount'        => $yes( $atts['show_count'] ?? $settings['show_count'] ?? 'no' ),
			'singleCourseLink' => 'disabled' !== (string) ( $settings['single_course_redirect'] ?? 'disabled' ),
			'tileStyle'        => 'overlay',
		);
		$term = self::term( (string) ( $atts['category'] ?? '' ) );
		if ( $term > 0 ) {
			$out['parentTerm'] = $term;
		} else {
			$out['parentFromUrl'] = true;
		}
		$targets = array();
		foreach ( is_array( $settings['level_targets'] ?? null ) ? $settings['level_targets'] : array() as $level => $page ) {
			$page = is_numeric( $page ) ? (int) $page : 0;
			if ( (int) $level > 0 && $page > 0 && 'page' === get_post_type( $page ) ) {
				$targets[] = array(
					'level'  => (int) $level,
					'pageId' => $page,
				);
			}
		}
		if ( array() !== $targets ) {
			$out['levelTargets'] = $targets;
		}
		$class = sanitize_html_class( (string) ( $atts['class'] ?? '' ) );
		if ( '' !== $class ) {
			$out['className'] = $class;
		}
		return $out;
	}

	public static function archive_attributes(): array {
		$ms  = get_option( Schema::OPT_MS_SETTINGS, array() );
		$ms  = is_array( $ms ) ? $ms : array();
		$out = array(
			'perPage'    => max( 1, min( 48, (int) ( $ms['courses_per_page'] ?? 12 ) ) ),
			'columns'    => max( 1, min( 6, (int) ( $ms['courses_per_row'] ?? 3 ) ) ),
			'showSearch' => true,
			'showSort'   => true,
		);
		if ( ! empty( $ms['enable_courses_filter'] ) ) {
			$out['showFilters']   = true;
			$out['filtersLayout'] = 'side';
		}
		return $out;
	}

	private static function term( string $value ): int {
		$value = trim( $value );
		if ( '' === $value ) {
			return 0;
		}
		$taxonomy = CategoryTaxonomy::COURSE->taxonomy();
		$term     = is_numeric( $value ) ? get_term( (int) $value, $taxonomy ) : get_term_by( 'slug', sanitize_title( $value ), $taxonomy );
		if ( ! $term instanceof \WP_Term ) {
			$term = get_term_by( 'name', $value, $taxonomy );
		}
		return $term instanceof \WP_Term ? (int) $term->term_id : 0;
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		unset( $after, $limit, $deadline );
		if ( $c->dry_run ) {
			return null;
		}
		$sum = array();
		foreach ( self::pages( $c->ledger->source() ) as $page => $courses ) {
			$outcome         = (string) Transaction::run(
				function () use ( $c, $page, $courses, &$sum ): string {
					global $wpdb;
					$current = (string) Db::value( 'SELECT post_content FROM %i WHERE ID = %d FOR UPDATE', $wpdb->posts, $page );
					$entry   = $this->entry( self::SOURCE_TYPE, (string) $page );
					$prev    = null !== $entry && is_array( $entry->prev ) ? $entry->prev : null;
					$grids   = 0;
					if ( null !== $prev && is_string( $prev['content'] ?? null ) ) {
						if ( sha1( $current ) !== (string) ( $prev['after'] ?? '' ) ) {
							return 'edited';
						}
						$new = self::convert( $prev['content'], $courses, $grids );
						if ( $new === $current ) {
							return 'unchanged';
						}
						$original = $prev['content'];
						$outcome  = 'upgraded';
					} else {
						$new = self::convert( $current, $courses, $grids );
						if ( $new === $current ) {
							return 'unchanged';
						}
						$original = $current;
						$outcome  = 'converted';
					}
					Db::query( 'UPDATE %i SET post_content = %s WHERE ID = %d', $wpdb->posts, $new, $page );
					$c->ledger->put(
						self::SOURCE_TYPE,
						(string) $page,
						ImportObject::PAGE_CONTENT,
						$page,
						sha1( $original ),
						LedgerMode::ADOPTED,
						array(
							'content' => $original,
							'after'   => sha1( $new ),
						),
						$c->run->id
					);
					$sum['grids'] = ( $sum['grids'] ?? 0 ) + $grids;
					if ( $courses && 0 === $grids ) {
						$sum['courses_page'] = 1;
					}
					return $outcome;
				}
			);
			$sum[ $outcome ] = ( $sum[ $outcome ] ?? 0 ) + 1;
			clean_post_cache( $page );
		}
		$this->totals( $c, $sum );
		return null;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		$force = ! empty( $c->options['undo_force'] );
		return $this->walk(
			$c,
			ImportObject::PAGE_CONTENT,
			$cursor,
			$deadline,
			static function ( array $entries ) use ( $c, $force ): array {
				global $wpdb;
				$done = array();
				foreach ( $entries as $entry ) {
					if ( self::SOURCE_TYPE !== $entry->source_type || ! is_array( $entry->prev ) || ! is_string( $entry->prev['content'] ?? null ) ) {
						continue;
					}
					$current = (string) get_post_field( 'post_content', $entry->object_id, 'raw' );
					if ( ! $force && sha1( $current ) !== (string) ( $entry->prev['after'] ?? '' ) && $current !== $entry->prev['content'] ) {
						$c->findings->add( $c->run->id, 'page_content_edited', ImportObject::PAGE_CONTENT, $entry->object_id, array( 'post' => $entry->object_id ) );
						continue;
					}
					Db::query( 'UPDATE %i SET post_content = %s WHERE ID = %d', $wpdb->posts, $entry->prev['content'], $entry->object_id );
					clean_post_cache( $entry->object_id );
					$done[] = $entry->object_id;
				}
				return $done;
			}
		);
	}
}
