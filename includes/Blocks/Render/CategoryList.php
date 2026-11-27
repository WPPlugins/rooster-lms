<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\Context;
use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Categories\CategoryNode;
use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;

defined( 'ABSPATH' ) || exit;

final class CategoryList {

	private const MAX_DEPTH = 20;

	public static function attributes( array $attributes ): array {
		return array(
			'taxonomy'   => isset( $attributes['taxonomy'] ) && 'lesson' === $attributes['taxonomy'] ? 'lesson' : 'course',
			'parentTerm' => isset( $attributes['parentTerm'] ) ? max( 0, (int) $attributes['parentTerm'] ) : 0,
			'depth'      => max( 0, min( self::MAX_DEPTH, isset( $attributes['depth'] ) ? (int) $attributes['depth'] : 0 ) ),
			'showCount'  => ! isset( $attributes['showCount'] ) || (bool) $attributes['showCount'],
			'hideEmpty'  => isset( $attributes['hideEmpty'] ) && (bool) $attributes['hideEmpty'],
		);
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$attributes = self::attributes( $attributes );
		$taxonomy   = CategoryTaxonomy::from_slug( $attributes['taxonomy'] ) ?? CategoryTaxonomy::COURSE;
		$user_id    = get_current_user_id();
		if ( $user_id > 0 ) {
			Interactivity::no_page_cache();
		}
		$parent  = Context::category_id( $attributes, $block, $taxonomy, 'parentTerm', false );
		$current = Context::category_id( array(), $block, $taxonomy, 'parentTerm', true );
		$repo    = Services::category_repo();
		$repo->tree( $taxonomy );
		$entries = self::walk( $taxonomy, $parent, 1, $attributes['depth'] );
		$wrapper = Markup::wrapper(
			'category-list',
			$block,
			array(
				'data-parent'   => $parent,
				'data-taxonomy' => $taxonomy->slug(),
				'aria-label'    => CategoryTaxonomy::LESSON === $taxonomy ? __( 'Lesson categories', 'rooster-lms' ) : __( 'Course categories', 'rooster-lms' ),
			)
		);
		if ( array() === $entries ) {
			return self::nothing( $wrapper );
		}
		$ids = array();
		foreach ( $entries as $entry ) {
			$ids[] = $entry[0];
		}
		$viewer     = Services::visibility()->viewer( max( 0, $user_id ) );
		$may_count  = CategoryGrid::may_count( $viewer, $taxonomy );
		$show_count = $may_count && $attributes['showCount'];
		$hide_empty = $may_count && $attributes['hideEmpty'];
		$counts     = $show_count || $hide_empty ? Services::category_counts()->for_viewer( $viewer, $taxonomy, $ids ) : array();
		$lang       = Switcher::current();
		$nodes      = Services::category_resolver()->nodes( $ids, $lang );
		$state      = array(
			'taxonomy'   => $taxonomy,
			'lang'       => $lang,
			'nodes'      => $nodes,
			'counts'     => $counts,
			'show_count' => $show_count,
			'hide_empty' => $hide_empty,
			'current'    => $current,
		);
		$html       = self::items( $entries, 1, $state );
		if ( '' === $html ) {
			return self::nothing( $wrapper );
		}
		return '<nav ' . $wrapper . '>' . $html . '</nav>';
	}

	private static function walk( CategoryTaxonomy $taxonomy, int $parent_id, int $level, int $max_level ): array {
		if ( $max_level > 0 && $level > $max_level ) {
			return array();
		}
		$out = array();
		foreach ( Services::category_repo()->children( $taxonomy, $parent_id ) as $child ) {
			$out[] = array( $child->id, $level );
			foreach ( self::walk( $taxonomy, $child->id, $level + 1, $max_level ) as $entry ) {
				$out[] = $entry;
			}
		}
		return $out;
	}

	private static function items( array $entries, int $level, array $state ): string {
		$html  = '';
		$total = count( $entries );
		for ( $i = 0; $i < $total; $i++ ) {
			list( $id, $at ) = $entries[ $i ];
			if ( $at !== $level ) {
				continue;
			}
			$own = array();
			for ( $j = $i + 1; $j < $total && $entries[ $j ][1] > $level; $j++ ) {
				$own[] = $entries[ $j ];
			}
			$node = $state['nodes'][ $id ] ?? null;
			$n    = (int) ( $state['counts'][ $id ]['subtree'] ?? 0 );
			if ( ! $node instanceof CategoryNode || ( $state['hide_empty'] && $n <= 0 ) ) {
				continue;
			}
			$is_current = $id === $state['current'];
			$attrs      = ' data-category="' . esc_attr( (string) $id ) . '" data-depth="' . esc_attr( (string) $level ) . '"';
			if ( $state['show_count'] ) {
				$attrs .= ' data-count="' . esc_attr( (string) $n ) . '"';
			}
			$html .= '<li class="rooster-lms-category-list__item' . ( $is_current ? ' is-current' : '' ) . '"' . $attrs . '>'
				. '<a class="rooster-lms-category-list__link" href="' . esc_url( $node->url ) . '"' . ( $is_current ? ' aria-current="page"' : '' ) . Markup::lang_attr( $node->lang, (string) $state['lang'] ) . '>' . esc_html( $node->name ) . '</a>'
				. ( $state['show_count'] ? ' <span class="rooster-lms-category-list__count">' . esc_html( Markup::count_text( $n, $state['taxonomy'] ) ) . '</span>' : '' )
				. self::items( $own, $level + 1, $state )
				. '</li>';
		}
		return '' === $html ? '' : '<ul class="rooster-lms-category-list__list">' . $html . '</ul>';
	}

	private static function nothing( string $wrapper ): string {
		if ( ! \RoosterLMS\Persons\Render\Presentation::is_editor_preview() ) {
			return '';
		}
		return '<nav ' . $wrapper . '>' . Markup::notice( __( 'No categories found.', 'rooster-lms' ) ) . '</nav>';
	}
}
