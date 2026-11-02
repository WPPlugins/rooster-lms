<?php

namespace RoosterLMS\Categories;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Providers;

defined( 'ABSPATH' ) || exit;

final class CategoryAudit {

	public const COUNTS_KEPT = 200;

	public function expected( int $category_id ): array {
		$category = Services::category_repo()->get( $category_id );
		if ( null === $category ) {
			return array(
				'direct'  => 0,
				'subtree' => 0,
			);
		}
		return CategoryCounts::expected_many( $category->taxonomy, array( $category_id ) )[ $category_id ];
	}

	public function drift( CategoryTaxonomy $taxonomy ): array {
		return array_column( $this->count_mismatches( $taxonomy ), 'id' );
	}

	public function count_mismatches( CategoryTaxonomy $taxonomy ): array {
		$rows = $this->rows( $taxonomy );
		$ids  = array();
		foreach ( $rows as $row ) {
			if ( CategoryState::ACTIVE->value === (int) $row['state'] ) {
				$ids[] = (int) $row['id'];
			}
		}
		$out = array();
		foreach ( array_chunk( $ids, CategoryCounts::CHUNK ) as $chunk ) {
			$expected = CategoryCounts::expected_many( $taxonomy, $chunk );
			foreach ( $chunk as $id ) {
				$direct  = (int) $rows[ $id ]['direct_count'];
				$subtree = (int) $rows[ $id ]['subtree_count'];
				if ( $direct !== $expected[ $id ]['direct'] || $subtree !== $expected[ $id ]['subtree'] ) {
					$out[] = array(
						'id'               => $id,
						'direct'           => $direct,
						'subtree'          => $subtree,
						'expected_direct'  => $expected[ $id ]['direct'],
						'expected_subtree' => $expected[ $id ]['subtree'],
					);
				}
			}
		}
		return $out;
	}

	public function check_counts( CategoryTaxonomy $taxonomy ): array {
		$found  = $this->count_mismatches( $taxonomy );
		$result = array(
			'total' => count( $found ),
			'rows'  => array_slice( $found, 0, self::COUNTS_KEPT ),
		);
		$now    = Clock::now();
		self::store_run( self::counts_kind( $taxonomy ), $result, $now );
		return $result + array( 'checked_at' => $now );
	}

	public function stored_counts_check( CategoryTaxonomy $taxonomy ): ?array {
		$row = Db::row( 'SELECT totals_json, finished_at FROM %i WHERE kind = %s ORDER BY id DESC LIMIT 1', Db::table( 'runs' ), self::counts_kind( $taxonomy ) );
		if ( null === $row || null === $row['finished_at'] ) {
			return null;
		}
		$data = json_decode( (string) $row['totals_json'], true );
		$data = is_array( $data ) ? $data : array();
		$rows = array();
		foreach ( is_array( $data['rows'] ?? null ) ? $data['rows'] : array() as $one ) {
			if ( ! is_array( $one ) || (int) ( $one['id'] ?? 0 ) <= 0 ) {
				continue;
			}
			$rows[] = array(
				'id'               => (int) $one['id'],
				'direct'           => max( 0, (int) ( $one['direct'] ?? 0 ) ),
				'subtree'          => max( 0, (int) ( $one['subtree'] ?? 0 ) ),
				'expected_direct'  => max( 0, (int) ( $one['expected_direct'] ?? 0 ) ),
				'expected_subtree' => max( 0, (int) ( $one['expected_subtree'] ?? 0 ) ),
			);
		}
		return array(
			'total'      => max( count( $rows ), (int) ( $data['total'] ?? 0 ) ),
			'rows'       => $rows,
			'checked_at' => (string) $row['finished_at'],
		);
	}

	public static function counts_kind( CategoryTaxonomy $taxonomy ): string {
		return 'categories_counts:' . $taxonomy->value;
	}

	public function paths_problems( CategoryTaxonomy $taxonomy ): array {
		$rows   = $this->rows( $taxonomy );
		$active = array();
		foreach ( $rows as $id => $row ) {
			if ( CategoryState::ACTIVE->value === (int) $row['state'] ) {
				$active[ $id ] = $row;
			}
		}
		$out = array();
		if ( array() === $rows ) {
			return $out;
		}
		$ids   = array_keys( $rows );
		$paths = array();
		foreach ( array_chunk( $ids, 1000 ) as $chunk ) {
			$found = Db::rows(

					'SELECT ancestor_id, descendant_id, depth FROM %i WHERE descendant_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') OR ancestor_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')',
					array_merge( array( Db::table( 'category_paths' ) ), $chunk, $chunk )

			);
			foreach ( $found as $row ) {
				$paths[ $row['ancestor_id'] . ':' . $row['descendant_id'] ] = (int) $row['depth'];
			}
		}
		foreach ( $paths as $key => $depth ) {
			list( $a, $d ) = array_map( 'intval', explode( ':', $key ) );
			if ( ! isset( $active[ $a ] ) || ! isset( $active[ $d ] ) ) {
				$out[] = 'closure row touches a non-active category: ' . $a . '->' . $d;
			}
			unset( $depth );
		}
		$expected = array();
		foreach ( $active as $id => $row ) {
			$chain = array( $id );
			$at    = (int) $row['parent_id'];
			$seen  = array( $id => true );
			while ( $at > 0 ) {
				if ( ! isset( $active[ $at ] ) || isset( $seen[ $at ] ) ) {
					$out[] = 'parent chain broken at ' . $id;
					break;
				}
				$seen[ $at ] = true;
				$chain[]     = $at;
				$at          = (int) $active[ $at ]['parent_id'];
			}
			if ( count( $chain ) - 1 !== (int) $row['depth'] ) {
				$out[] = 'depth of ' . $id;
			}
			foreach ( $chain as $k => $ancestor ) {
				$expected[ $ancestor . ':' . $id ] = $k;
			}
		}
		foreach ( $expected as $key => $depth ) {
			if ( ! array_key_exists( $key, $paths ) ) {
				$out[] = 'missing closure row ' . str_replace( ':', '->', $key );
			} elseif ( $paths[ $key ] !== $depth ) {
				$out[] = 'closure depth ' . str_replace( ':', '->', $key );
			}
		}
		foreach ( array_keys( $paths ) as $key ) {
			list( $a, $d ) = array_map( 'intval', explode( ':', $key ) );
			if ( isset( $active[ $a ], $active[ $d ] ) && ! isset( $expected[ $key ] ) ) {
				$out[] = 'extra closure row ' . $a . '->' . $d;
			}
		}
		$children = array();
		foreach ( $active as $id => $row ) {
			$children[ (int) $row['parent_id'] ][] = $row;
		}
		foreach ( $children as $parent => $list ) {
			usort( $list, static fn( array $a, array $b ): int => array( (int) $a['position'], (int) $a['id'] ) <=> array( (int) $b['position'], (int) $b['id'] ) );
			foreach ( $list as $i => $row ) {
				if ( (int) $row['position'] !== $i + 1 ) {
					$out[] = 'positions under ' . $parent;
					break;
				}
			}
			$children[ $parent ] = $list;
		}
		$rank  = 0;
		$stack = array_reverse( $children[0] ?? array() );
		while ( array() !== $stack ) {
			$row = array_pop( $stack );
			++$rank;
			if ( (int) $row['tree_rank'] !== $rank ) {
				$out[] = 'tree_rank of ' . $row['id'];
			}
			foreach ( array_reverse( $children[ (int) $row['id'] ] ?? array() ) as $child ) {
				$stack[] = $child;
			}
		}
		foreach ( $rows as $id => $row ) {
			if ( CategoryState::DELETED->value === (int) $row['state'] && 0 !== (int) $row['tree_rank'] ) {
				$out[] = 'deleted category with a rank: ' . $id;
			}
		}
		return array_values( array_unique( $out ) );
	}

	public function mapping_problems( CategoryTaxonomy $taxonomy ): array {
		global $wpdb;
		$tax      = $taxonomy->taxonomy();
		$unmapped = array_map(
			'intval',
			Db::col(

					'SELECT tt.term_id FROM %i tt LEFT JOIN %i ct ON ct.term_id = tt.term_id WHERE tt.taxonomy = %s AND ct.term_id IS NULL ORDER BY tt.term_id',
					$wpdb->term_taxonomy,
					Db::table( 'category_terms' ),
					$tax

			)
		);
		$orphans  = array_map(
			'intval',
			Db::col(

					'SELECT ct.term_id FROM %i ct JOIN %i c ON c.id = ct.category_id AND c.taxonomy = %d
					LEFT JOIN %i tt ON tt.term_id = ct.term_id AND tt.taxonomy = %s WHERE tt.term_id IS NULL ORDER BY ct.term_id',
					Db::table( 'category_terms' ),
					Db::table( 'categories' ),
					$taxonomy->value,
					$wpdb->term_taxonomy,
					$tax

			)
		);
		$type     = $taxonomy->object_type();
		$table    = ObjectType::COURSE === $type ? Db::table( 'courses' ) : Db::table( 'units' );
		$filings  = array_map(
			'intval',
			Db::col(

					'SELECT DISTINCT co.object_id FROM %i co JOIN %i c ON c.id = co.category_id AND c.taxonomy = %d
					LEFT JOIN %i o ON o.id = co.object_id
					WHERE co.object_type = %d AND ( o.id IS NULL OR NOT EXISTS ( SELECT 1 FROM %i op WHERE op.object_type = co.object_type AND op.object_id = co.object_id ) )
					ORDER BY co.object_id',
					Db::table( 'category_objects' ),
					Db::table( 'categories' ),
					$taxonomy->value,
					$table,
					$type->value,
					Db::table( 'object_posts' )

			)
		);
		$parents  = array();
		foreach ( Db::rows( 'SELECT term_id, parent FROM %i WHERE taxonomy = %s', $wpdb->term_taxonomy, $tax ) as $row ) {
			$parents[ (int) $row['term_id'] ] = (int) $row['parent'];
		}
		$bad = array();
		foreach ( $parents as $term_id => $parent ) {
			if ( 0 === $parent ) {
				continue;
			}
			if ( ! isset( $parents[ $parent ] ) ) {
				$bad[] = $term_id;
				continue;
			}
			$seen = array( $term_id => true );
			$at   = $parent;
			while ( $at > 0 && isset( $parents[ $at ] ) ) {
				if ( isset( $seen[ $at ] ) ) {
					$bad[] = $term_id;
					break;
				}
				$seen[ $at ] = true;
				$at          = $parents[ $at ];
			}
		}
		sort( $bad );
		return array(
			'unmapped_terms' => $unmapped,
			'orphan_rows'    => $orphans,
			'orphan_filings' => $filings,
			'bad_parents'    => array_values( array_unique( $bad ) ),
		);
	}

	public function mirror_problems( CategoryTaxonomy $taxonomy ): array {
		global $wpdb;
		$tax   = $taxonomy->taxonomy();
		$cats  = $this->rows( $taxonomy );
		$terms = array();
		$lang  = array();
		foreach ( Db::rows(

				'SELECT ct.category_id, ct.lang, ct.term_id FROM %i ct JOIN %i c ON c.id = ct.category_id AND c.taxonomy = %d AND c.state = 1',
				Db::table( 'category_terms' ),
				Db::table( 'categories' ),
				$taxonomy->value

		) as $row ) {
			$terms[ (int) $row['category_id'] ][ (string) $row['lang'] ] = (int) $row['term_id'];
			$lang[ (int) $row['term_id'] ]                               = (int) $row['category_id'];
		}
		$raw = array();
		foreach ( Db::rows( 'SELECT term_id, parent FROM %i WHERE taxonomy = %s', $wpdb->term_taxonomy, $tax ) as $row ) {
			$raw[ (int) $row['term_id'] ] = (int) $row['parent'];
		}
		$term_parents = array();
		foreach ( $terms as $category_id => $by_lang ) {
			foreach ( $by_lang as $code => $term_id ) {
				$parent = 0;
				$at     = (int) ( $cats[ $category_id ]['parent_id'] ?? 0 );
				$guard  = 0;
				while ( $at > 0 && $guard < 10000 ) {
					++$guard;
					if ( isset( $terms[ $at ][ $code ] ) ) {
						$parent = $terms[ $at ][ $code ];
						break;
					}
					$at = (int) ( $cats[ $at ]['parent_id'] ?? 0 );
				}
				if ( ( $raw[ $term_id ] ?? 0 ) !== $parent ) {
					$term_parents[] = $term_id;
				}
			}
		}
		$type  = $taxonomy->object_type();
		$posts = array();
		foreach ( Db::rows(

				'SELECT op.post_id, op.object_id, op.lang FROM %i op JOIN %i p ON p.ID = op.post_id
				WHERE op.object_type = %d AND p.post_type IN (' . implode( ',', array_fill( 0, count( $taxonomy->post_types() ), '%s' ) ) . ')',
				array_merge( array( Db::table( 'object_posts' ), $wpdb->posts, $type->value ), $taxonomy->post_types() )

		) as $row ) {
			$posts[ (int) $row['post_id'] ] = array( (int) $row['object_id'], (string) $row['lang'] );
		}
		$post_terms = array();
		if ( array() !== $posts ) {
			$filings = array();
			$objects = array_values( array_unique( array_map( static fn( array $p ): int => $p[0], $posts ) ) );
			foreach ( array_chunk( $objects, 1000 ) as $chunk ) {
				foreach ( Db::rows(

						'SELECT object_id, category_id FROM %i WHERE object_type = %d AND object_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')',
						array_merge( array( Db::table( 'category_objects' ), $type->value ), $chunk )

				) as $row ) {
					$filings[ (int) $row['object_id'] ][] = (int) $row['category_id'];
				}
			}
			foreach ( array_chunk( array_keys( $posts ), 1000 ) as $chunk ) {
				$current = TermRows::object_terms_many( $chunk, $tax );
				foreach ( $chunk as $post_id ) {
					list( $object_id, $code ) = $posts[ $post_id ];
					$have                     = $current[ $post_id ] ?? array();
					$want                     = array();
					foreach ( $filings[ $object_id ] ?? array() as $category_id ) {
						if ( isset( $terms[ $category_id ][ $code ] ) ) {
							$want[] = $terms[ $category_id ][ $code ];
						} else {
							foreach ( $have as $term_id ) {
								if ( ( $lang[ $term_id ] ?? 0 ) === $category_id ) {
									$want[] = $term_id;
								}
							}
						}
					}
					foreach ( $have as $term_id ) {
						if ( ! isset( $lang[ $term_id ] ) ) {
							$want[] = $term_id;
						}
					}
					$want = array_values( array_unique( $want ) );
					sort( $want );
					if ( $want !== $have ) {
						$post_terms[] = $post_id;
					}
				}
			}
		}
		TermRows::terms( array_keys( $lang ) );
		$split    = array();
		$provider = Providers::current();
		foreach ( $lang as $term_id => $category_id ) {
			foreach ( $provider->term_translations( $term_id ) as $other ) {
				$other_category = $lang[ (int) $other ] ?? 0;
				if ( $other_category > 0 && $other_category !== $category_id ) {
					$split[] = $category_id;
					$split[] = $other_category;
				}
			}
		}
		$split = array_values( array_unique( $split ) );
		sort( $split );
		sort( $term_parents );
		sort( $post_terms );
		return array(
			'term_parents' => $term_parents,
			'post_terms'   => $post_terms,
			'split_groups' => $split,
		);
	}

	public function check_mirrors( CategoryTaxonomy $taxonomy ): array {
		$problems = $this->mirror_problems( $taxonomy );
		$counts   = array(
			'term_parents' => count( $problems['term_parents'] ),
			'post_terms'   => count( $problems['post_terms'] ),
			'split_groups' => count( $problems['split_groups'] ),
		);
		$now      = Clock::now();
		self::store_run( self::check_kind( $taxonomy ), $counts, $now );
		return $counts + array( 'checked_at' => $now );
	}

	private static function store_run( string $kind, array $totals, string $now ): void {
		Transaction::run(
			static function () use ( $kind, $totals, $now ): void {
			$row = Db::row( 'SELECT id FROM %i WHERE kind = %s ORDER BY id DESC LIMIT 1 FOR UPDATE', Db::table( 'runs' ), $kind );
				if ( null === $row ) {
					Db::query( 'INSERT INTO %i (kind, status, totals_json, actor_id, started_at, finished_at) VALUES (%s, 3, %s, %d, %s, %s)', Db::table( 'runs' ), $kind, wp_json_encode( $totals ), get_current_user_id(), $now, $now );
					return;
				}
				Db::query( 'UPDATE %i SET status = 3, totals_json = %s, actor_id = %d, started_at = %s, finished_at = %s WHERE id = %d', Db::table( 'runs' ), wp_json_encode( $totals ), get_current_user_id(), $now, $now, (int) $row['id'] );
			}
		);
	}

	public function stored_check( CategoryTaxonomy $taxonomy ): ?array {
		$row = Db::row( 'SELECT totals_json, finished_at FROM %i WHERE kind = %s ORDER BY id DESC LIMIT 1', Db::table( 'runs' ), self::check_kind( $taxonomy ) );
		if ( null === $row || null === $row['finished_at'] ) {
			return null;
		}
		$data = json_decode( (string) $row['totals_json'], true );
		$data = is_array( $data ) ? $data : array();
		return array(
			'term_parents' => max( 0, (int) ( $data['term_parents'] ?? 0 ) ),
			'post_terms'   => max( 0, (int) ( $data['post_terms'] ?? 0 ) ),
			'split_groups' => max( 0, (int) ( $data['split_groups'] ?? 0 ) ),
			'checked_at'   => (string) $row['finished_at'],
		);
	}

	public static function check_kind( CategoryTaxonomy $taxonomy ): string {
		return 'categories_check:' . $taxonomy->value;
	}

	public function unlisted_courses(): array {
		global $wpdb;
		$ids = array_map(
			'intval',
			Db::col(

					'SELECT DISTINCT c.id FROM %i c
					JOIN %i co ON co.object_type = %d AND co.object_id = c.id
					JOIN %i cat ON cat.id = co.category_id AND cat.state = 1
					WHERE c.state = %d AND NOT EXISTS (
						SELECT 1 FROM %i op JOIN %i p ON p.ID = op.post_id AND p.post_status = %s
						WHERE op.object_type = %d AND op.object_id = c.id
					) ORDER BY c.id',
					Db::table( 'courses' ),
					Db::table( 'category_objects' ),
					ObjectType::COURSE->value,
					Db::table( 'categories' ),
					\RoosterLMS\Content\ObjectState::ACTIVE->value,
					Db::table( 'object_posts' ),
					$wpdb->posts,
					'publish',
					ObjectType::COURSE->value

			)
		);
		return $ids;
	}

	private function rows( CategoryTaxonomy $taxonomy ): array {
		$out = array();
		foreach ( Db::rows( 'SELECT * FROM %i WHERE taxonomy = %d ORDER BY id', Db::table( 'categories' ), $taxonomy->value ) as $row ) {
			$out[ (int) $row['id'] ] = $row;
		}
		return $out;
	}
}
