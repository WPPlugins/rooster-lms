<?php

namespace RoosterLMS\Blocks;

use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class CatalogueTree {

	public const MAX_COURSES = 2000;

	public array $categories = array();

	public array $courses = array();

	public static function of( array $course_ids, string $lang ): self {
		$tree       = new self();
		$course_ids = array_slice( \RoosterLMS\Content\CourseRepository::ids( $course_ids ), 0, self::MAX_COURSES );
		$all        = Services::category_repo()->tree( CategoryTaxonomy::COURSE );
		$nodes      = array() === $all ? array() : Services::category_resolver()->nodes( array_map( static fn( $c ): int => $c->id, $all ), $lang );
		foreach ( $all as $category ) {
			if ( isset( $nodes[ $category->id ] ) ) {
				$tree->categories[ $category->id ] = array(
					'name'   => $nodes[ $category->id ]->name,
					'parent' => $category->parent_id,
					'depth'  => $category->depth,
				);
			}
		}
		if ( array() === $course_ids ) {
			return $tree;
		}
		$filings = Services::category_repo()->filings( ObjectType::COURSE, $course_ids );
		$titles  = Services::posts()->titles( ObjectType::COURSE, $course_ids, $lang );
		foreach ( $course_ids as $id ) {
			$post_id              = (int) ( $titles[ $id ]['post_id'] ?? 0 );
			$tree->courses[ $id ] = array(
				'title'      => (string) ( $titles[ $id ]['title'] ?? '' ),
				'url'        => $post_id > 0 ? Services::posts()->permalink( $post_id ) : '',
				'categories' => array_values( array_filter( $filings[ $id ] ?? array(), static fn( int $c ): bool => isset( $tree->categories[ $c ] ) ) ),
			);
		}
		uasort( $tree->courses, static fn( array $a, array $b ): int => strnatcasecmp( $a['title'], $b['title'] ) );
		return $tree;
	}

	public function children( int $parent_id ): array {
		$out = array();
		foreach ( $this->categories as $id => $category ) {
			if ( $category['parent'] === $parent_id ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	public function courses_in( int $category ): array {
		$out = array();
		foreach ( $this->courses as $id => $course ) {
			if ( in_array( $category, $course['categories'], true ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	public function uncategorised(): array {
		$out = array();
		foreach ( $this->courses as $id => $course ) {
			if ( array() === $course['categories'] ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	public function holds_courses( int $category ): bool {
		if ( array() !== $this->courses_in( $category ) ) {
			return true;
		}
		foreach ( $this->children( $category ) as $child ) {
			if ( $this->holds_courses( $child ) ) {
				return true;
			}
		}
		return false;
	}

	public function path( int $course_id ): array {
		$first = $this->courses[ $course_id ]['categories'][0] ?? 0;
		if ( $first <= 0 ) {
			return array( '', '' );
		}
		$chain = array();
		$id    = $first;
		$steps = 0;
		while ( $id > 0 && isset( $this->categories[ $id ] ) && $steps < 50 ) {
			array_unshift( $chain, $id );
			$id = $this->categories[ $id ]['parent'];
			++$steps;
		}
		return array(
			isset( $chain[0] ) ? $this->categories[ $chain[0] ]['name'] : '',
			isset( $chain[1] ) ? $this->categories[ $chain[1] ]['name'] : '',
		);
	}
}
