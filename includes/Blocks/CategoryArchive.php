<?php

namespace RoosterLMS\Blocks;

use RoosterLMS\Blocks\Render\CategoryGrid;
use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;

defined( 'ABSPATH' ) || exit;

final class CategoryArchive {

	private const WHOLE_TREE_LIMIT = 1000;

	private const DESCENDANT_LIMIT = 500;

	private const DEPTH = 6;

	private static array $done = array();

	public static function prime(): void {
		$term_id = Context::queried_term( CategoryTaxonomy::COURSE );
		$from    = $term_id > 0 ? 0 : self::url_category_id();
		if ( $term_id <= 0 && $from <= 0 ) {
			return;
		}
		$lang = Switcher::current();
		$user = get_current_user_id();
		$key  = ( $term_id > 0 ? $term_id : 'c' . $from ) . ':' . $user . ':' . $lang;
		if ( isset( self::$done[ $key ] ) ) {
			return;
		}
		self::$done[ $key ] = true;
		$repo               = Services::category_repo();
		$tree               = $repo->tree( CategoryTaxonomy::COURSE );
		if ( array() === $tree ) {
			return;
		}
		if ( count( $tree ) <= self::WHOLE_TREE_LIMIT ) {
			$repo->terms_of( array_map( static fn( $c ): int => $c->id, $tree ) );
		}
		$category = $term_id > 0 ? $repo->for_term( $term_id ) : $repo->get( $from );
		if ( null === $category || ! $category->is_active() || CategoryTaxonomy::COURSE !== $category->taxonomy ) {
			return;
		}
		$want  = $repo->ancestor_ids_many( array( $category->id ) )[ $category->id ] ?? array( $category->id );
		$level = array( $category->id );
		$count = count( $want );
		for ( $depth = 1; $depth <= self::DEPTH && array() !== $level && $count < self::DESCENDANT_LIMIT; $depth++ ) {
			$next = array();
			foreach ( $level as $id ) {
				foreach ( $repo->children( CategoryTaxonomy::COURSE, $id ) as $child ) {
					$next[] = $child->id;
				}
			}
			$want  = array_merge( $want, $next );
			$count = count( $want );
			$level = $next;
		}
		$want = array_slice( array_values( array_unique( $want ) ), 0, self::DESCENDANT_LIMIT );
		Services::category_resolver()->nodes( $want, $lang );
		$viewer = Services::visibility()->viewer( max( 0, $user ) );
		if ( CategoryGrid::may_count( $viewer, CategoryTaxonomy::COURSE ) ) {
			Services::category_counts()->for_viewer( $viewer, CategoryTaxonomy::COURSE, $want );
		}
	}

	private static function url_category_id(): int {
		if ( ! is_singular() || is_singular( array( PostTypes::COURSE, PostTypes::LESSON, PostTypes::QUIZ ) ) ) {
			return 0;
		}
		return Request::category();
	}

	public static function reset(): void {
		self::$done = array();
	}
}
