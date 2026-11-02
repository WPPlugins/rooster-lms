<?php

namespace RoosterLMS\Categories;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\Switcher;

defined( 'ABSPATH' ) || exit;

final class CategoryResolver {

	private array $nodes = array();

	private array $urls = array();

	private array $term_info = array();

	private array $primary = array();

	public function nodes( array $category_ids, string $lang = '' ): array {
		$category_ids = CourseRepository::ids( $category_ids );
		$lang         = '' !== $lang ? $lang : Switcher::current();
		$miss         = array();
		foreach ( $category_ids as $id ) {
			if ( ! array_key_exists( $id . ':' . $lang, $this->nodes ) ) {
				$miss[] = $id;
			}
		}
		if ( array() !== $miss ) {
			$this->load( $miss, $lang );
		}
		$out = array();
		foreach ( $category_ids as $id ) {
			$node = $this->nodes[ $id . ':' . $lang ] ?? null;
			if ( null !== $node ) {
				$out[ $id ] = $node;
			}
		}
		return $out;
	}

	public function trail( int $category_id, string $lang = '' ): array {
		$ids   = Services::category_repo()->ancestor_ids_many( array( $category_id ) )[ $category_id ] ?? array();
		$nodes = $this->nodes( $ids, $lang );
		$out   = array();
		foreach ( $ids as $id ) {
			if ( isset( $nodes[ $id ] ) ) {
				$out[] = $nodes[ $id ];
			}
		}
		return $out;
	}

	public function trail_for_object( ObjectType $type, int $object_id, string $lang = '' ): array {
		if ( $object_id <= 0 ) {
			return array();
		}
		$key = $type->value . ':' . $object_id;
		if ( isset( $this->primary[ $key ] ) ) {
			return 0 === $this->primary[ $key ] ? array() : $this->trail( $this->primary[ $key ], $lang );
		}
		$rows = Db::rows(

				'SELECT c.* FROM %i p JOIN %i c ON c.id = p.ancestor_id
				WHERE p.descendant_id = (
					SELECT co.category_id FROM %i co JOIN %i k ON k.id = co.category_id AND k.state = 1
					WHERE co.object_type = %d AND co.object_id = %d
					ORDER BY k.depth DESC, k.tree_rank, k.id LIMIT 1
				)
				ORDER BY p.depth DESC',
				Db::table( 'category_paths' ),
				Db::table( 'categories' ),
				Db::table( 'category_objects' ),
				Db::table( 'categories' ),
				$type->value,
				$object_id

		);
		if ( array() === $rows ) {
			$this->primary[ $key ] = 0;
			return array();
		}
		$chain                 = array_map( static fn( array $row ): Category => Category::from_row( $row ), $rows );
		$self                  = end( $chain );
		$this->primary[ $key ] = $self->id;
		Services::category_repo()->remember_ancestors( $self->id, $chain );
		return $this->trail( $self->id, $lang );
	}

	public function term_url( int $term_id ): string {
		if ( isset( $this->urls[ $term_id ] ) ) {
			return $this->urls[ $term_id ];
		}
		$info = $this->term_info[ $term_id ] ?? null;
		if ( null === $info ) {
			$row = TermRows::terms( array( $term_id ) )[ $term_id ] ?? null;
			if ( null === $row ) {
				$this->urls[ $term_id ] = '';
				return '';
			}
			$info = array(
				'taxonomy' => $row['taxonomy'],
				'lang'     => Providers::current()->term_language( $term_id ),
			);
		}
		if ( ! taxonomy_exists( $info['taxonomy'] ) ) {
			$this->urls[ $term_id ] = '';
			return '';
		}
		$link                   = Switcher::with(
			$info['lang'],
			static fn() => get_term_link( $term_id, $info['taxonomy'] )
		);
		$this->urls[ $term_id ] = is_string( $link ) ? $link : '';
		return $this->urls[ $term_id ];
	}

	public function forget(): void {
		$this->nodes     = array();
		$this->urls      = array();
		$this->term_info = array();
		$this->primary   = array();
	}

	private function load( array $ids, string $lang ): void {
		$repo       = Services::category_repo();
		$categories = $repo->get_many( $ids );
		$ancestors  = $repo->ancestor_ids_many( array_keys( $categories ) );
		$all        = $ids;
		foreach ( $ancestors as $chain ) {
			$all = array_merge( $all, $chain );
		}
		$all     = array_values( array_unique( $all ) );
		$terms   = $repo->terms_of( $all );
		$default = Providers::current()->default_language();
		$chosen  = array();
		$prime   = array();
		foreach ( $ids as $id ) {
			$category = $categories[ $id ] ?? null;
			$by_lang  = $terms[ $id ] ?? array();
			if ( null === $category || ! $category->is_active() || array() === $by_lang ) {
				$this->nodes[ $id . ':' . $lang ] = null;
				continue;
			}
			$term          = $by_lang[ $lang ] ?? $by_lang[ $default ] ?? min( $by_lang );
			$chosen[ $id ] = array( $term, (string) array_search( $term, $by_lang, true ) );
			$prime[]       = $term;
		}
		foreach ( $all as $id ) {
			if ( ! in_array( $id, $ids, true ) ) {
				foreach ( $terms[ $id ] ?? array() as $term ) {
					$prime[] = $term;
				}
			}
		}
		$rows = TermRows::terms( $prime );
		foreach ( $terms as $by_lang ) {
			foreach ( $by_lang as $term_lang => $term ) {
				if ( isset( $rows[ $term ] ) ) {
					$this->term_info[ $term ] = array(
						'taxonomy' => $rows[ $term ]['taxonomy'],
						'lang'     => (string) $term_lang,
					);
				}
			}
		}
		foreach ( $chosen as $id => $pick ) {
			$row = $rows[ $pick[0] ] ?? null;
			if ( null === $row ) {
				$this->nodes[ $id . ':' . $lang ] = null;
				continue;
			}
			$this->nodes[ $id . ':' . $lang ] = new CategoryNode(
				$categories[ $id ],
				$pick[0],
				$pick[1],
				wp_specialchars_decode( $row['name'], ENT_QUOTES ),
				$row['slug'],
				$row['description'],
				$this->term_url( $pick[0] )
			);
		}
	}
}
