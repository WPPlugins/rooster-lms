<?php

namespace RoosterLMS\Categories;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;

defined( 'ABSPATH' ) || exit;

final class CategoryRepository {

	private array $categories = array();

	private array $term_map = array();

	private array $terms = array();

	private array $ancestors = array();

	private array $trees = array();

	private array $viewer_counts = array();

	public function get( int $category_id ): ?Category {
		return $this->get_many( array( $category_id ) )[ $category_id ] ?? null;
	}

	public function get_many( array $ids ): array {
		$ids  = CourseRepository::ids( $ids );
		$miss = array_values( array_diff( $ids, array_keys( $this->categories ) ) );
		if ( array() !== $miss ) {
			foreach ( $miss as $id ) {
				$this->categories[ $id ] = null;
			}
			$rows = Db::rows(

					'SELECT * FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ')',
					array_merge( array( Db::table( 'categories' ) ), $miss )

			);
			foreach ( $rows as $row ) {
				$this->remember( Category::from_row( $row ) );
			}
		}
		$out = array();
		foreach ( $ids as $id ) {
			if ( null !== $this->categories[ $id ] ) {
				$out[ $id ] = $this->categories[ $id ];
			}
		}
		return $out;
	}

	public function for_term( int $term_id ): ?Category {
		if ( $term_id <= 0 ) {
			return null;
		}
		if ( ! isset( $this->term_map[ $term_id ] ) ) {
			$row = Db::row( 'SELECT c.* FROM %i ct JOIN %i c ON c.id = ct.category_id WHERE ct.term_id = %d', Db::table( 'category_terms' ), Db::table( 'categories' ), $term_id );
			if ( null === $row ) {
				$this->term_map[ $term_id ] = 0;
				return null;
			}
			$category                   = Category::from_row( $row );
			$this->term_map[ $term_id ] = $category->id;
			if ( ! isset( $this->categories[ $category->id ] ) ) {
				$this->remember( $category );
			}
		}
		return 0 === $this->term_map[ $term_id ] ? null : $this->get( $this->term_map[ $term_id ] );
	}

	public function ids_for_terms( array $term_ids ): array {
		$term_ids = CourseRepository::ids( $term_ids );
		$miss     = array_values( array_diff( $term_ids, array_keys( $this->term_map ) ) );
		if ( array() !== $miss ) {
			foreach ( $miss as $id ) {
				$this->term_map[ $id ] = 0;
			}
			$rows = Db::rows(

					'SELECT term_id, category_id FROM %i WHERE term_id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ')',
					array_merge( array( Db::table( 'category_terms' ) ), $miss )

			);
			foreach ( $rows as $row ) {
				$this->term_map[ (int) $row['term_id'] ] = (int) $row['category_id'];
			}
		}
		$out = array();
		foreach ( $term_ids as $id ) {
			if ( $this->term_map[ $id ] > 0 ) {
				$out[ $id ] = $this->term_map[ $id ];
			}
		}
		return $out;
	}

	public function terms_of( array $ids ): array {
		$ids  = CourseRepository::ids( $ids );
		$miss = array_values( array_diff( $ids, array_keys( $this->terms ) ) );
		if ( array() !== $miss ) {
			foreach ( $miss as $id ) {
				$this->terms[ $id ] = array();
			}
			$rows = Db::rows(

					'SELECT category_id, lang, term_id FROM %i WHERE category_id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ') ORDER BY category_id, lang',
					array_merge( array( Db::table( 'category_terms' ) ), $miss )

			);
			foreach ( $rows as $row ) {
				$this->terms[ (int) $row['category_id'] ][ (string) $row['lang'] ] = (int) $row['term_id'];
				$this->term_map[ (int) $row['term_id'] ]                           = (int) $row['category_id'];
			}
		}
		$out = array();
		foreach ( $ids as $id ) {
			$out[ $id ] = $this->terms[ $id ];
		}
		return $out;
	}

	public function tree( CategoryTaxonomy $taxonomy ): array {
		$this->load_tree( $taxonomy );
		$out = array();
		foreach ( $this->trees[ $taxonomy->value ]['order'] as $id ) {
			$out[] = $this->categories[ $id ];
		}
		return $out;
	}

	public function children( CategoryTaxonomy $taxonomy, int $parent_id ): array {
		if ( ! isset( $this->trees[ $taxonomy->value ] ) ) {
			$out = array();
			foreach ( Db::rows( 'SELECT * FROM %i WHERE taxonomy = %d AND parent_id = %d AND state = 1 ORDER BY position, id', Db::table( 'categories' ), $taxonomy->value, $parent_id ) as $row ) {
				$category = Category::from_row( $row );
				$this->remember( $category );
				$out[] = $category;
			}
			return $out;
		}
		$out = array();
		foreach ( $this->trees[ $taxonomy->value ]['children'][ $parent_id ] ?? array() as $id ) {
			$out[] = $this->categories[ $id ];
		}
		return $out;
	}

	public function ancestors( int $category_id, bool $include_self = true ): array {
		$ids = $this->ancestor_ids_many( array( $category_id ) )[ $category_id ] ?? array();
		if ( ! $include_self ) {
			array_pop( $ids );
		}
		$out = array();
		foreach ( $this->get_many( $ids ) as $category ) {
			$out[] = $category;
		}
		return $out;
	}

	public function ancestor_ids_many( array $ids ): array {
		$ids  = CourseRepository::ids( $ids );
		$miss = array();
		foreach ( $ids as $id ) {
			if ( isset( $this->ancestors[ $id ] ) ) {
				continue;
			}
			$category = $this->categories[ $id ] ?? null;
			if ( null !== $category && $category->is_active() && isset( $this->trees[ $category->taxonomy->value ] ) ) {
				$chain = array();
				$at    = $category;
				$seen  = array();
				while ( null !== $at && ! isset( $seen[ $at->id ] ) ) {
					$seen[ $at->id ] = true;
					array_unshift( $chain, $at->id );
					$at = $at->parent_id > 0 ? ( $this->categories[ $at->parent_id ] ?? null ) : null;
				}
				$this->ancestors[ $id ] = $chain;
				continue;
			}
			$miss[] = $id;
		}
		if ( array() !== $miss ) {
			foreach ( $miss as $id ) {
				$this->ancestors[ $id ] = array();
			}
			$rows = Db::rows(

					'SELECT p.descendant_id AS rl_descendant, c.* FROM %i p JOIN %i c ON c.id = p.ancestor_id
					WHERE p.descendant_id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ')
					ORDER BY p.descendant_id, p.depth DESC',
					array_merge( array( Db::table( 'category_paths' ), Db::table( 'categories' ) ), $miss )

			);
			foreach ( $rows as $row ) {
				$descendant = (int) $row['rl_descendant'];
				unset( $row['rl_descendant'] );
				$category = Category::from_row( $row );
				if ( ! isset( $this->categories[ $category->id ] ) ) {
					$this->remember( $category );
				}
				$this->ancestors[ $descendant ][] = $category->id;
			}
			foreach ( $miss as $id ) {
				$chain = $this->ancestors[ $id ];
				foreach ( $chain as $i => $ancestor ) {
					if ( ! isset( $this->ancestors[ $ancestor ] ) ) {
						$this->ancestors[ $ancestor ] = array_slice( $chain, 0, $i + 1 );
					}
				}
			}
		}
		$out = array();
		foreach ( $ids as $id ) {
			$out[ $id ] = $this->ancestors[ $id ];
		}
		return $out;
	}

	public function remember_ancestors( int $category_id, array $chain ): void {
		$ids = array();
		foreach ( $chain as $category ) {
			if ( ! isset( $this->categories[ $category->id ] ) ) {
				$this->remember( $category );
			}
			$ids[] = $category->id;
			$this->ancestors[ $category->id ] = $ids;
		}
		$this->ancestors[ $category_id ] = $ids;
	}

	public function subtree_ids( int $category_id, ?int $max_depth = null ): array {
		global $wpdb;
		$sql = SqlPart::of(
			'SELECT p.descendant_id FROM %i p JOIN %i c ON c.id = p.descendant_id AND c.state = 1 WHERE p.ancestor_id = %d',
			Db::table( 'category_paths' ),
			Db::table( 'categories' ),
			$category_id
		);
		if ( null !== $max_depth ) {
			$sql = $sql->add( SqlPart::of( ' AND p.depth <= %d', max( 0, $max_depth ) ) );
		}
		return array_map( 'intval', Db::col( $sql->add( ' ORDER BY c.tree_rank, c.id' ) ) );
	}

	public function filings( ObjectType $type, array $object_ids ): array {
		$object_ids = CourseRepository::ids( $object_ids );
		if ( array() === $object_ids ) {
			return array();
		}
		$out  = array_fill_keys( $object_ids, array() );
		$rows = Db::rows(

				'SELECT co.object_id, co.category_id FROM %i co JOIN %i c ON c.id = co.category_id AND c.state = 1
				WHERE co.object_type = %d AND co.object_id IN (' . implode( ',', array_fill( 0, count( $object_ids ), '%d' ) ) . ')
				ORDER BY co.object_id, c.tree_rank, c.id',
				array_merge( array( Db::table( 'category_objects' ), Db::table( 'categories' ), $type->value ), $object_ids )

		);
		foreach ( $rows as $row ) {
			$out[ (int) $row['object_id'] ][] = (int) $row['category_id'];
		}
		return $out;
	}

	public function objects_in( int $category_id, ObjectType $type ): array {
		$rows = Db::rows(

				'SELECT co.object_id, co.position FROM %i co
				WHERE co.category_id = %d AND co.object_type = %d
				AND EXISTS ( SELECT 1 FROM %i op WHERE op.object_type = co.object_type AND op.object_id = co.object_id )
				ORDER BY co.position = 0, co.position, co.object_id DESC',
				Db::table( 'category_objects' ),
				$category_id,
				$type->value,
				Db::table( 'object_posts' )

		);
		return self::object_rows( $rows );
	}

	public function objects_page( int $category_id, ObjectType $type, int $per_page, string $after = '' ): array {
		global $wpdb;
		$per_page = max( 1, min( 200, $per_page ) );
		$where    = SqlPart::of(
			'co.category_id = %d AND co.object_type = %d AND EXISTS ( SELECT 1 FROM %i op WHERE op.object_type = co.object_type AND op.object_id = co.object_id )',
			$category_id,
			$type->value,
			Db::table( 'object_posts' )
		);
		$keyset = SqlPart::of( '' );
		if ( 1 === preg_match( '/^(\d+):(\d+)$/', $after, $m ) ) {
			$position = (int) $m[1];
			$object   = (int) $m[2];
			$keyset   = $position > 0
				? SqlPart::of( ' AND ( co.position = 0 OR co.position > %d OR ( co.position = %d AND co.object_id < %d ) )', $position, $position, $object )
				: SqlPart::of( ' AND co.position = 0 AND co.object_id < %d', $object );
		}
		$table = Db::table( 'category_objects' );
		$page  = SqlPart::of( 'SELECT co.object_id, co.position FROM %i co WHERE ', $table )->add( $where )->add( $keyset )->add( SqlPart::of( ' ORDER BY co.position = 0, co.position, co.object_id DESC LIMIT %d', $per_page + 1 ) );
		if ( $keyset->is_empty() ) {
			$rows  = Db::rows( SqlPart::of( 'SELECT t.total, x.object_id, x.position FROM ( SELECT COUNT(*) AS total FROM %i co WHERE ', $table )->add( $where )->add( ' ) t LEFT JOIN ( ' )->add( $page )->add( ' ) x ON 1 = 1' ) );
			$total = (int) ( $rows[0]['total'] ?? 0 );
		} else {
			$rows  = Db::rows( $page );
			$total = null;
		}
		$items = self::object_rows(
			array_values(
				array_filter( $rows, static fn( array $row ): bool => null !== $row['object_id'] )
			)
		);
		usort(
			$items,
			static fn( array $a, array $b ): int => array( 0 === $a['position'] ? 1 : 0, $a['position'], -$a['object_id'] ) <=> array( 0 === $b['position'] ? 1 : 0, $b['position'], -$b['object_id'] )
		);
		$next = '';
		if ( count( $items ) > $per_page ) {
			$items = array_slice( $items, 0, $per_page );
			$last  = end( $items );
			$next  = $last['position'] . ':' . $last['object_id'];
		}
		return array(
			'items' => $items,
			'next'  => $next,
			'total' => $total,
		);
	}

	public function tree_page( CategoryTaxonomy $taxonomy, int $parent_id, int $depth, int $limit, int $after_rank = 0 ): array {
		$this->load_tree( $taxonomy );
		$tree  = $this->trees[ $taxonomy->value ];
		$base  = -1;
		$scope = null;
		if ( $parent_id > 0 ) {
			$parent = $this->categories[ $parent_id ] ?? null;
			if ( null === $parent || ! $parent->is_active() || $parent->taxonomy !== $taxonomy || ! in_array( $parent_id, $tree['order'], true ) ) {
				return array(
					'items'     => array(),
					'total'     => 0,
					'next_rank' => 0,
				);
			}
			$base  = $parent->depth;
			$scope = array_flip( $this->descendants_in_tree( $taxonomy, $parent_id ) );
		}
		$matching = array();
		foreach ( $tree['order'] as $index => $id ) {
			$category = $this->categories[ $id ];
			if ( null !== $scope && ! isset( $scope[ $id ] ) ) {
				continue;
			}
			if ( $depth > 0 && $category->depth - $base > $depth ) {
				continue;
			}
			$matching[] = array( $index + 1, $category );
		}
		$items = array();
		$next  = 0;
		foreach ( $matching as $entry ) {
			if ( $entry[0] <= $after_rank ) {
				continue;
			}
			if ( count( $items ) >= max( 1, $limit ) ) {
				$next = (int) end( $items )[0];
				break;
			}
			$items[] = $entry;
		}
		return array(
			'items'     => array_map( static fn( array $entry ): Category => $entry[1], $items ),
			'total'     => count( $matching ),
			'next_rank' => $next,
		);
	}

	public function forget(): void {
		$this->categories    = array();
		$this->term_map      = array();
		$this->terms         = array();
		$this->ancestors     = array();
		$this->trees         = array();
		$this->viewer_counts = array();
	}

	public function remembered_counts( string $scope, array $ids ): array {
		$out = array();
		foreach ( $ids as $id ) {
			if ( isset( $this->viewer_counts[ $scope ] ) && array_key_exists( (int) $id, $this->viewer_counts[ $scope ] ) ) {
				$out[ (int) $id ] = $this->viewer_counts[ $scope ][ (int) $id ];
			}
		}
		return $out;
	}

	public function remember_counts( string $scope, array $counts ): void {
		foreach ( $counts as $id => $value ) {
			$this->viewer_counts[ $scope ][ (int) $id ] = $value;
		}
	}

	private function descendants_in_tree( CategoryTaxonomy $taxonomy, int $id ): array {
		$out   = array();
		$stack = array_reverse( $this->trees[ $taxonomy->value ]['children'][ $id ] ?? array() );
		while ( array() !== $stack ) {
			$at    = array_pop( $stack );
			$out[] = $at;
			foreach ( array_reverse( $this->trees[ $taxonomy->value ]['children'][ $at ] ?? array() ) as $child ) {
				$stack[] = $child;
			}
		}
		return $out;
	}

	private function load_tree( CategoryTaxonomy $taxonomy ): void {
		if ( isset( $this->trees[ $taxonomy->value ] ) ) {
			return;
		}
		$children = array();
		$known    = array();
		foreach ( Db::rows( 'SELECT * FROM %i WHERE taxonomy = %d AND state = 1 ORDER BY tree_rank, id', Db::table( 'categories' ), $taxonomy->value ) as $row ) {
			$category = Category::from_row( $row );
			$this->remember( $category );
			$known[ $category->id ]             = $category;
			$children[ $category->parent_id ][] = $category;
		}
		$by_parent = array();
		foreach ( $children as $parent => $list ) {
			usort( $list, static fn( Category $a, Category $b ): int => array( $a->position, $a->id ) <=> array( $b->position, $b->id ) );
			$by_parent[ $parent ] = array_map( static fn( Category $c ): int => $c->id, $list );
		}
		$roots = $by_parent[0] ?? array();
		foreach ( $by_parent as $parent => $list ) {
			if ( 0 !== $parent && ! isset( $known[ $parent ] ) ) {
				$roots = array_merge( $roots, $list );
			}
		}
		$order = array();
		$seen  = array();
		$stack = array_reverse( $roots );
		while ( array() !== $stack ) {
			$id = array_pop( $stack );
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$order[]     = $id;
			foreach ( array_reverse( $by_parent[ $id ] ?? array() ) as $child ) {
				$stack[] = $child;
			}
		}
		$this->trees[ $taxonomy->value ] = array(
			'order'    => $order,
			'children' => $by_parent,
		);
	}

	private function remember( Category $category ): void {
		$this->categories[ $category->id ] = $category;
	}

	private static function object_rows( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'object_id' => (int) $row['object_id'],
				'position'  => (int) $row['position'],
			);
		}
		return $out;
	}
}
