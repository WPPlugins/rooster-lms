<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\CategoryArchive;
use RoosterLMS\Blocks\Context;
use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Categories\Category;
use RoosterLMS\Categories\CategoryNode;
use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\Viewer;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\I18n\Words;
use RoosterLMS\Routing\Urls;

defined( 'ABSPATH' ) || exit;

final class CategoryGrid {

	public const MAX_TARGETS = 20;

	public const MAX_LEVEL = 100;

	public static function attributes( array $attributes ): array {
		$include = array();
		foreach ( isset( $attributes['include'] ) && is_array( $attributes['include'] ) ? $attributes['include'] : array() as $term ) {
			$term = is_numeric( $term ) ? (int) $term : 0;
			if ( $term > 0 && ! in_array( $term, $include, true ) && count( $include ) < 100 ) {
				$include[] = $term;
			}
		}
		return array(
			'taxonomy'         => isset( $attributes['taxonomy'] ) && 'lesson' === $attributes['taxonomy'] ? 'lesson' : 'course',
			'parentTerm'       => isset( $attributes['parentTerm'] ) ? max( 0, (int) $attributes['parentTerm'] ) : 0,
			'include'          => $include,
			'depth'            => max( 1, min( 6, isset( $attributes['depth'] ) ? (int) $attributes['depth'] : 1 ) ),
			'columns'          => max( 1, min( 6, isset( $attributes['columns'] ) ? (int) $attributes['columns'] : 3 ) ),
			'showCount'        => ! isset( $attributes['showCount'] ) || (bool) $attributes['showCount'],
			'showImage'        => ! isset( $attributes['showImage'] ) || (bool) $attributes['showImage'],
			'showDescription'  => isset( $attributes['showDescription'] ) && (bool) $attributes['showDescription'],
			'hideEmpty'        => isset( $attributes['hideEmpty'] ) && (bool) $attributes['hideEmpty'],
			'headingLevel'     => max( 2, min( 6, isset( $attributes['headingLevel'] ) ? (int) $attributes['headingLevel'] : 3 ) ),
			'singleCourseLink' => isset( $attributes['singleCourseLink'] ) && (bool) $attributes['singleCourseLink'],
			'showLessonCount'  => isset( $attributes['showLessonCount'] ) && (bool) $attributes['showLessonCount'],
			'levelTargets'     => self::level_targets( $attributes['levelTargets'] ?? array() ),
			'parentFromUrl'    => isset( $attributes['parentFromUrl'] ) && (bool) $attributes['parentFromUrl'],
			'tileStyle'        => isset( $attributes['tileStyle'] ) && in_array( $attributes['tileStyle'], array( 'spotlight', 'overlay' ), true ) ? (string) $attributes['tileStyle'] : 'card',
			'moreLabel'        => isset( $attributes['moreLabel'] ) && is_scalar( $attributes['moreLabel'] ) ? trim( sanitize_text_field( (string) $attributes['moreLabel'] ) ) : '',
		);
	}

	public static function level_targets( $raw ): array {
		$out  = array();
		$seen = array();
		foreach ( is_array( $raw ) ? $raw : array() as $row ) {
			if ( ! is_array( $row ) || count( $out ) >= self::MAX_TARGETS ) {
				continue;
			}
			$level = isset( $row['level'] ) && is_numeric( $row['level'] ) ? (int) $row['level'] : 0;
			$page  = isset( $row['pageId'] ) && is_numeric( $row['pageId'] ) ? (int) $row['pageId'] : 0;
			if ( $level < 1 || $level > self::MAX_LEVEL || $page <= 0 || isset( $seen[ $level ] ) ) {
				continue;
			}
			$seen[ $level ] = true;
			$out[]          = array(
				'level'  => $level,
				'pageId' => $page,
			);
		}
		return $out;
	}

	public static function may_count( Viewer $viewer, CategoryTaxonomy $taxonomy ): bool {
		if ( CategoryTaxonomy::LESSON === $taxonomy ) {
			return $viewer->lesson_staff;
		}
		return ! $viewer->guest_hidden;
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$attributes = self::attributes( $attributes );
		$taxonomy   = CategoryTaxonomy::from_slug( $attributes['taxonomy'] ) ?? CategoryTaxonomy::COURSE;
		$user_id    = get_current_user_id();
		if ( $user_id > 0 ) {
			Interactivity::no_page_cache();
		}
		if ( CategoryTaxonomy::COURSE === $taxonomy ) {
			CategoryArchive::prime();
		}
		$repo = Services::category_repo();
		$repo->tree( $taxonomy );
		$from_url = $attributes['parentFromUrl'] ? Context::url_category( $taxonomy ) : null;
		$parent   = null !== $from_url ? $from_url->id : Context::parent_category_id( $attributes, $block, $taxonomy );

		$tiles = $repo->children( $taxonomy, $parent );
		if ( null === $from_url && array() !== $attributes['include'] ) {
			$by_term = $repo->ids_for_terms( $attributes['include'] );
			$picked  = array();
			foreach ( $attributes['include'] as $term ) {
				if ( isset( $by_term[ $term ] ) ) {
					$picked[] = (int) $by_term[ $term ];
				}
			}
			$found = $repo->get_many( $picked );
			$tiles = array();
			foreach ( array_values( array_unique( $picked ) ) as $id ) {
				if ( isset( $found[ $id ] ) && $found[ $id ]->is_active() && $found[ $id ]->taxonomy === $taxonomy ) {
					$tiles[] = $found[ $id ];
				}
			}
		}
		$nested = array();
		$ids    = array();
		foreach ( $tiles as $tile ) {
			$ids[]               = $tile->id;
			$nested[ $tile->id ] = self::descendants( $taxonomy, $tile->id, 2, $attributes['depth'] );
			foreach ( $nested[ $tile->id ] as $entry ) {
				$ids[] = $entry[0]->id;
			}
		}
		$extra = array(
			'data-parent'   => $parent,
			'data-taxonomy' => $taxonomy->slug(),
			'style'         => '--rooster-lms-columns:' . $attributes['columns'],
		);
		if ( 'card' !== $attributes['tileStyle'] ) {
			$extra['class'] = 'is-style-' . $attributes['tileStyle'];
		}
		$wrapper = Markup::wrapper( 'category-grid', $block, $extra );
		if ( array() === $ids ) {
			return self::nothing( $wrapper );
		}

		$viewer     = Services::visibility()->viewer( max( 0, $user_id ) );
		$may_count  = self::may_count( $viewer, $taxonomy );
		$show_count = $may_count && $attributes['showCount'];
		$hide_empty = $may_count && $attributes['hideEmpty'];
		$single    = $may_count && CategoryTaxonomy::COURSE === $taxonomy && $attributes['singleCourseLink'];
		$lessons   = $may_count && CategoryTaxonomy::COURSE === $taxonomy && $attributes['showLessonCount'];
		$counts    = $show_count || $hide_empty || $single ? Services::category_counts()->for_viewer( $viewer, $taxonomy, $ids ) : array();
		$lang      = Switcher::current();
		$nodes     = Services::category_resolver()->nodes( $ids, $lang );
		$shown     = array();
		$image_ids = array();
		foreach ( $tiles as $tile ) {
			if ( ! isset( $nodes[ $tile->id ] ) || ( $hide_empty && (int) ( $counts[ $tile->id ]['subtree'] ?? 0 ) <= 0 ) ) {
				continue;
			}
			$shown[] = $tile;
			if ( $attributes['showImage'] && null !== $tile->image_id && $tile->image_id > 0 ) {
				$image_ids[] = $tile->image_id;
			}
		}
		$prime = array_merge( $image_ids, array_column( $attributes['levelTargets'], 'pageId' ) );
		if ( array() !== $prime ) {
			_prime_post_caches( array_values( array_unique( $prime ) ), false, true );
		}
		$facts   = self::facts( $viewer, $shown, $counts, $single, $lessons );
		$courses = $single ? self::course_links( $shown, $counts, $facts, $lang ) : array();
		$targets = array() === $attributes['levelTargets'] ? array() : self::target_urls( $attributes['levelTargets'], $lang );

		$view  = array(
			'attributes' => $attributes,
			'taxonomy'   => $taxonomy,
			'show_count' => $show_count,
			'hide_empty' => $hide_empty,
			'lessons'    => $lessons,
			'counts'     => $counts,
			'facts'      => $facts,
			'courses'    => $courses,
			'targets'    => $targets,
			'nodes'      => $nodes,
			'lang'       => $lang,
		);
		$items = '';
		foreach ( $shown as $tile ) {
			$items .= self::tile( $tile, $nodes[ $tile->id ], $nested[ $tile->id ], $view );
		}
		if ( '' === $items ) {
			return self::nothing( $wrapper );
		}
		return '<div ' . $wrapper . '><ul class="rooster-lms-category-grid__list">' . $items . '</ul></div>';
	}

	private static function facts( Viewer $viewer, array $tiles, array $counts, bool $single, bool $lessons ): array {
		if ( ! $single && ! $lessons ) {
			return array();
		}
		$ids = array();
		foreach ( $tiles as $tile ) {
			if ( $lessons || 1 === (int) ( $counts[ $tile->id ]['subtree'] ?? 0 ) ) {
				$ids[] = $tile->id;
			}
		}
		return array() === $ids ? array() : Services::category_counts()->subtree_courses( $viewer, $ids, $lessons );
	}

	private static function course_links( array $tiles, array $counts, array $facts, string $lang ): array {
		$one = array();
		foreach ( $tiles as $tile ) {
			if ( 1 === (int) ( $counts[ $tile->id ]['subtree'] ?? 0 ) && 1 === ( $facts[ $tile->id ]['courses'] ?? 0 ) ) {
				$one[ $tile->id ] = $facts[ $tile->id ]['course'];
			}
		}
		if ( array() === $one ) {
			return array();
		}
		Services::posts()->for_objects( ObjectType::COURSE, array_values( array_unique( $one ) ), $lang );
		$out = array();
		foreach ( $one as $tile => $course ) {
			$url = Urls::course_url( $course, $lang );
			if ( '' !== $url ) {
				$out[ $tile ] = array(
					'course' => $course,
					'url'    => $url,
				);
			}
		}
		return $out;
	}

	private static function target_urls( array $targets, string $lang ): array {
		$out = array();
		foreach ( $targets as $target ) {
			$page = self::page_in( $target['pageId'], $lang );
			if ( 'publish' !== get_post_status( $page ) ) {
				continue;
			}
			$url = get_permalink( $page );
			if ( is_string( $url ) && '' !== $url ) {
				$out[ $target['level'] ] = $url;
			}
		}
		return $out;
	}

	private static function page_in( int $page_id, string $lang ): int {
		foreach ( Providers::current()->post_translations( $page_id ) as $code => $translation ) {
			if ( (int) $translation !== $page_id && Language::normalize( (string) $code ) === $lang && 'publish' === get_post_status( (int) $translation ) ) {
				return (int) $translation;
			}
		}
		return $page_id;
	}

	private static function href( Category $category, CategoryNode $node, array $targets ): array {
		$level = $category->depth + 1;
		if ( isset( $targets[ $level ] ) ) {
			return array( add_query_arg( 'rl_cat', $category->id, $targets[ $level ] ), 'page' );
		}
		return array( $node->url, '' );
	}

	private static function descendants( CategoryTaxonomy $taxonomy, int $parent_id, int $level, int $max_level ): array {
		if ( $level > $max_level ) {
			return array();
		}
		$out = array();
		foreach ( Services::category_repo()->children( $taxonomy, $parent_id ) as $child ) {
			$out[] = array( $child, $level );
			foreach ( self::descendants( $taxonomy, $child->id, $level + 1, $max_level ) as $entry ) {
				$out[] = $entry;
			}
		}
		return $out;
	}

	private static function tile( Category $tile, CategoryNode $node, array $nested, array $view ): string {
		$attributes = $view['attributes'];
		$n          = (int) ( $view['counts'][ $tile->id ]['subtree'] ?? 0 );
		$attrs      = ' data-category="' . esc_attr( (string) $tile->id ) . '" data-depth="1"';
		if ( $view['show_count'] ) {
			$attrs .= ' data-count="' . esc_attr( (string) $n ) . '"';
		}
		$lessons = null;
		if ( $view['lessons'] ) {
			$lessons = (int) ( $view['facts'][ $tile->id ]['lessons'] ?? 0 );
			$attrs  .= ' data-lessons="' . esc_attr( (string) $lessons ) . '"';
		}
		if ( isset( $view['courses'][ $tile->id ] ) ) {
			$href   = $view['courses'][ $tile->id ]['url'];
			$attrs .= ' data-link="course"';
		} else {
			list( $href, $kind ) = self::href( $tile, $node, $view['targets'] );
			if ( '' !== $kind ) {
				$attrs .= ' data-link="' . esc_attr( $kind ) . '"';
			}
		}
		$style = Markup::category_color( $tile->color );
		if ( '' !== $style ) {
			$attrs .= ' style="' . esc_attr( $style ) . '"';
		}
		$html = '';
		if ( $attributes['showImage'] && null !== $tile->image_id ) {
			$image = Markup::category_image( $tile->image_id );
			if ( '' !== $image ) {
				$html .= '<a class="rooster-lms-category-tile__image" href="' . esc_url( $href ) . '" tabindex="-1" aria-hidden="true">' . $image . '</a>';
			}
		}
		$heading   = 'h' . (int) $attributes['headingLevel'];
		$spotlight = 'spotlight' === $attributes['tileStyle'];
		$name      = $spotlight ? '<span class="rooster-lms-category-tile__name">' . esc_html( $node->name ) . '</span>' : esc_html( $node->name );
		$html     .= '<' . $heading . ' class="rooster-lms-category-tile__title">' . Markup::category_icon( $tile->icon )
			. '<a class="rooster-lms-category-tile__link" href="' . esc_url( $href ) . '"' . Markup::lang_attr( $node->lang, $view['lang'] ) . '>' . $name . '</a></' . $heading . '>';
		$count     = $view['show_count'] ? '<p class="rooster-lms-category-tile__count">' . esc_html( Markup::count_text( $n, $view['taxonomy'] ) ) . '</p>' : '';
		if ( null !== $lessons ) {
			$count = '<div class="rooster-lms-category-tile__counts">' . $count
				. '<p class="rooster-lms-category-tile__count rooster-lms-category-tile__lessons">' . esc_html( Markup::lessons_text( $lessons ) ) . '</p></div>';
		}
		$html .= $count;
		if ( $attributes['showDescription'] && '' !== trim( $node->description ) ) {
			$html .= '<p class="rooster-lms-category-tile__description">' . esc_html( Words::whole_sentences( wp_strip_all_tags( $node->description ), 25 ) ) . '</p>';
		}
		$html .= self::nested( $nested, 2, $view );
		if ( $spotlight ) {
			$more  = '' !== $attributes['moreLabel'] ? $attributes['moreLabel'] : __( 'Learn more', 'rooster-lms' );
			$html .= '<a class="rooster-lms-category-tile__more" href="' . esc_url( $href ) . '" tabindex="-1" aria-hidden="true">'
				. '<span class="rooster-lms-category-tile__arrow"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="M7 17 17 7M9 7h8v8"/></svg></span>'
				. esc_html( $more ) . '</a>';
		}
		return '<li class="rooster-lms-category-tile' . ( 'card' !== $attributes['tileStyle'] ? ' rooster-lms-category-tile--' . $attributes['tileStyle'] : '' ) . '"' . $attrs . '>' . $html . '</li>';
	}

	private static function nested( array $entries, int $level, array $view ): string {
		$items = '';
		$count = count( $entries );
		for ( $i = 0; $i < $count; $i++ ) {
			list( $category, $at ) = $entries[ $i ];
			if ( $at !== $level ) {
				continue;
			}
			$own = array();
			for ( $j = $i + 1; $j < $count && $entries[ $j ][1] > $level; $j++ ) {
				$own[] = $entries[ $j ];
			}
			$node = $view['nodes'][ $category->id ] ?? null;
			if ( null === $node || ( $view['hide_empty'] && (int) ( $view['counts'][ $category->id ]['subtree'] ?? 0 ) <= 0 ) ) {
				continue;
			}
			list( $href, $kind ) = self::href( $category, $node, $view['targets'] );
			$items              .= '<li class="rooster-lms-category-tile__child" data-category="' . esc_attr( (string) $category->id ) . '" data-depth="' . esc_attr( (string) $level ) . '"'
				. ( '' !== $kind ? ' data-link="' . esc_attr( $kind ) . '"' : '' ) . '>'
				. '<a class="rooster-lms-category-tile__child-link" href="' . esc_url( $href ) . '"' . Markup::lang_attr( $node->lang, $view['lang'] ) . '>' . esc_html( $node->name ) . '</a>'
				. self::nested( $own, $level + 1, $view ) . '</li>';
		}
		return '' === $items ? '' : '<ul class="rooster-lms-category-tile__children">' . $items . '</ul>';
	}

	private static function nothing( string $wrapper ): string {
		if ( ! \RoosterLMS\Persons\Render\Presentation::is_editor_preview() ) {
			return '';
		}
		return '<div ' . $wrapper . '>' . Markup::notice( __( 'No categories found.', 'rooster-lms' ) ) . '</div>';
	}
}
