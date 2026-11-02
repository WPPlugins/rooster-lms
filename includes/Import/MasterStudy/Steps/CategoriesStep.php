<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Categories\CategoryAttributes;
use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\Taxonomies;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Fold;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\Adopter;
use RoosterLMS\Import\MasterStudy\GreekEntities;
use RoosterLMS\Import\MasterStudy\Group;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\StepCount;
use RoosterLMS\Ledger\EventSource;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class CategoriesStep extends BaseStep {

	public function key(): string {
		return 'categories';
	}

	private static function rows( array $term_ids ): array {
		global $wpdb;
		$out      = array();
		$term_ids = Reader::ids( $term_ids );
		if ( array() === $term_ids ) {
			return $out;
		}
		$has_order = null !== Db::value( 'SHOW COLUMNS FROM %i LIKE %s', $wpdb->terms, 'term_order' );
		foreach ( array_chunk( $term_ids, Reader::CHUNK ) as $chunk ) {
			$rows = Db::rows( SqlPart::of( ( $has_order ? 'SELECT term_id, name, term_order' : 'SELECT term_id, name, 0 AS term_order' ) )->add( SqlPart::of( ' FROM %i WHERE term_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( $wpdb->terms ), $chunk ) ) ) );
			foreach ( $rows as $row ) {
				$out[ (int) $row['term_id'] ] = array(
					'name'  => (string) $row['name'],
					'order' => (int) $row['term_order'],
				);
			}
		}
		return $out;
	}

	private static function describe( Group $group, array $rows, array $meta ): array {
		$names = array();
		foreach ( $group->members as $lang => $id ) {
			$names[ $lang ] = GreekEntities::decode( $rows[ $id ]['name'] ?? '' );
		}
		$m = array();
		foreach ( array( Schema::TERM_IMAGE, Schema::TERM_ICON, Schema::TERM_COLOR, Schema::TERM_ORDER ) as $key ) {
			$value = $meta[ $group->home ][ $key ] ?? null;
			foreach ( $group->ids() as $id ) {
				if ( null === $value || '' === $value ) {
					$value = $meta[ $id ][ $key ] ?? null;
				}
			}
			$m[ $key ] = is_scalar( $value ) ? (string) $value : '';
		}
		return array(
			'members' => $group->members,
			'names'   => $names,
			'parent'  => $group->parent_term,
			'meta'    => $m,
			'order'   => $rows[ $group->home ]['order'] ?? 0,
		);
	}

	public function count( ImportContext $c ): StepCount {
		$groups  = $this->site->terms();
		$ids     = array();
		$entries = $this->entries( 'category', array_map( static fn( Group $g ): string => (string) $g->home, $groups ) );
		foreach ( $groups as $group ) {
			$ids = array_merge( $ids, $group->ids() );
		}
		$rows = self::rows( $ids );
		$meta = Reader::term_meta( $ids, array( Schema::TERM_IMAGE, Schema::TERM_ICON, Schema::TERM_COLOR, Schema::TERM_ORDER ) );
		$out  = array(
			'create'    => 0,
			'update'    => 0,
			'unchanged' => 0,
			'terms'     => count( $ids ),
			'decoded'   => 0,
		);
		foreach ( $rows as $row ) {
			$out['decoded'] += GreekEntities::affects( $row['name'] ) ? 1 : 0;
		}
		foreach ( $groups as $group ) {
			$entry = $entries[ (string) $group->home ] ?? null;
			++$out[ null === $entry ? 'create' : ( self::checksum( self::describe( $group, $rows, $meta ) ) === $entry->checksum ? 'unchanged' : 'update' ) ];
		}
		return new StepCount( count( $groups ), $out );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		$groups = $this->site->terms();
		$start  = '' === $after ? 0 : (int) $after + 1;
		$slice  = array_slice( $groups, $start, max( 1, $limit ), true );
		if ( array() === $slice ) {
			return null;
		}
		$ids = array();
		foreach ( $slice as $group ) {
			$ids = array_merge( $ids, $group->ids() );
		}
		$rows = self::rows( $ids );
		$meta = Reader::term_meta( $ids, array( Schema::TERM_IMAGE, Schema::TERM_ICON, Schema::TERM_COLOR, Schema::TERM_ORDER ) );
		$sum  = array();
		$last = null;
		Services::categories()->bulk(
			function () use ( $c, $slice, $rows, $meta, $deadline, &$sum, &$last ): void {
				foreach ( $slice as $index => $group ) {
					if ( null !== $last && ! self::in_time( $deadline ) ) {
						break;
					}
					$outcome         = $this->one( $c, $group, self::describe( $group, $rows, $meta ) );
					$sum[ $outcome ] = ( $sum[ $outcome ] ?? 0 ) + 1;
					$last            = (int) $index;
				}
			}
		);
		$this->totals( $c, $sum );
		if ( null === $last || $last + 1 >= count( $groups ) ) {
			return null;
		}
		return (string) $last;
	}

	private function one( ImportContext $c, Group $group, array $item ): string {
		$sum   = self::checksum( $item );
		$key   = (string) $group->home;
		$entry = $this->entry( 'category', $key );
		if ( null !== $entry && $entry->checksum === $sum && null !== Services::category_repo()->get( $entry->object_id ) ) {
			return 'unchanged';
		}
		Transaction::run(
			function () use ( $c, $group ): void {
				$prev = Adopter::adopt_terms( $group->ids(), Schema::TAXONOMY, Taxonomies::COURSE_CATEGORY, $this->site->has_icl() );
				foreach ( $prev as $term_id => $values ) {
					$c->ledger->put( 'term', (string) $term_id, ImportObject::TERM, $term_id, self::checksum( $values ), LedgerMode::ADOPTED, $values, $c->run->id );
				}
			}
		);
		$map         = Services::categories()->adopt_terms(
			CategoryTaxonomy::COURSE,
			array(
				array(
					'parent_term_id' => $group->parent_term,
					'terms'          => $group->members,
				),
			),
			$c->actor
		);
		$category_id = (int) ( $map[ $group->home ] ?? 0 );
		if ( $category_id <= 0 ) {
			$this->finding( $c, 'category_not_mapped', ImportObject::TERM, $group->home );
			return 'skipped';
		}
		$this->attributes( $c, $category_id, (array) $item['meta'] );
		Transaction::run(
			static function () use ( $c, $key, $category_id, $sum ): void {
				$c->ledger->put( 'category', $key, ImportObject::CATEGORY, $category_id, $sum, LedgerMode::COPIED, null, $c->run->id );
			}
		);
		return null === $entry ? 'created' : 'updated';
	}

	private function attributes( ImportContext $c, int $category_id, array $meta ): void {
		$patch = array();
		$image = trim( $meta[ Schema::TERM_IMAGE ] ?? '' );
		if ( '' !== $image ) {
			$id = ctype_digit( $image ) ? (int) $image : (int) attachment_url_to_postid( $image );
			if ( $id > 0 && wp_attachment_is_image( $id ) ) {
				$patch['image_id'] = $id;
			} else {
				$this->finding( $c, 'category_image_missing', ImportObject::CATEGORY, $category_id );
			}
		}
		$icon = strtolower( trim( $meta[ Schema::TERM_ICON ] ?? '' ) );
		if ( '' !== $icon ) {
			if ( 1 === preg_match( '/^[a-z0-9-]{1,64}$/', $icon ) ) {
				$patch['icon'] = $icon;
			} else {
				$this->finding( $c, 'category_icon_skipped', ImportObject::CATEGORY, $category_id );
			}
		}
		$color = strtolower( trim( $meta[ Schema::TERM_COLOR ] ?? '' ) );
		if ( '' !== $color ) {
			if ( 1 === preg_match( '/^#[0-9a-f]{6}$/', $color ) ) {
				$patch['color'] = $color;
			} else {
				$this->finding( $c, 'category_color_skipped', ImportObject::CATEGORY, $category_id );
			}
		}
		if ( array() !== $patch ) {
			Services::categories()->set_attributes( $category_id, CategoryAttributes::patch( $patch ), $c->actor );
		}
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		if ( $c->dry_run ) {
			return null;
		}
		$groups = $this->site->terms();
		$ids    = array();
		foreach ( $groups as $group ) {
			$ids = array_merge( $ids, $group->ids() );
		}
		$rows    = self::rows( $ids );
		$meta    = Reader::term_meta( $ids, array( Schema::TERM_ORDER ) );
		$cats    = $this->entries( 'category', array_map( static fn( Group $g ): string => (string) $g->home, $groups ) );
		$parents = array();
		foreach ( $groups as $group ) {
			$entry = $cats[ (string) $group->home ] ?? null;
			if ( null === $entry ) {
				continue;
			}
			$parent = (int) Db::value( 'SELECT parent_id FROM %i WHERE id = %d', Db::table( 'categories' ), $entry->object_id );
			$grid   = $meta[ $group->home ][ Schema::TERM_ORDER ] ?? null;
			$name   = (string) ( $rows[ $group->home ]['name'] ?? '' );

			$parents[ $parent ][ $entry->object_id ] = array(
				'grid'  => is_scalar( $grid ) && '' !== (string) $grid ? (int) $grid : null,
				'order' => (int) ( $rows[ $group->home ]['order'] ?? 0 ),
				'name'  => Fold::fold( GreekEntities::decode( $name ) ),
			);
		}
		ksort( $parents );
		$done = (array) ( $cursor['done'] ?? array() );
		foreach ( $parents as $parent => $children ) {
			if ( in_array( $parent, $done, true ) ) {
				continue;
			}
			if ( ! self::in_time( $deadline ) && array() !== $done ) {
				return array( 'done' => $done );
			}
			$use_grid  = array() !== array_filter( $children, static fn( array $x ): bool => null !== $x['grid'] );
			$use_order = array() !== array_filter( $children, static fn( array $x ): bool => 0 !== $x['order'] );
			uksort(
				$children,
				static function ( int $a, int $b ) use ( $children, $use_grid, $use_order ): int {
					$x = $children[ $a ];
					$y = $children[ $b ];
					if ( $use_grid ) {
						$cmp = ( $x['grid'] ?? PHP_INT_MAX ) <=> ( $y['grid'] ?? PHP_INT_MAX );
					} elseif ( $use_order ) {
						$cmp = $x['order'] <=> $y['order'];
					} else {
						$cmp = 0;
					}
					return 0 !== $cmp ? $cmp : ( array( $x['name'], $a ) <=> array( $y['name'], $b ) );
				}
			);
			$current = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE taxonomy = %d AND parent_id = %d AND state = 1 ORDER BY position, id', Db::table( 'categories' ), CategoryTaxonomy::COURSE->value, $parent ) );
			$order   = array_values( array_intersect( array_keys( $children ), $current ) );
			$order   = array_merge( $order, array_values( array_diff( $current, $order ) ) );
			if ( $order !== $current ) {
				Services::categories()->reorder_children( CategoryTaxonomy::COURSE, $parent, $order, $c->actor );
			}
			$done[] = $parent;
		}
		return null;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return self::phases(
			$cursor,
			array(
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::CATEGORY,
					$cur,
					$deadline,
					static function ( array $entries ) use ( $c ): array {
						$ids   = Reader::ids( array_map( static fn( $e ): int => $e->object_id, $entries ) );
						$since = (string) ( $c->run->started_at ?? '1970-01-01 00:00:00' );
						Transaction::run(
							static function () use ( $ids, $since ): void {
						Db::query( 'DELETE FROM %i WHERE category_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'category_terms' ) ), $ids ) );
								Db::query( 'DELETE FROM %i WHERE category_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'category_objects' ) ), $ids ) );
								Db::query( 'DELETE FROM %i WHERE ancestor_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') OR descendant_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'category_paths' ) ), $ids, $ids ) );
								Db::query( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'categories' ) ), $ids ) );
								Db::query( 'DELETE FROM %i WHERE course_id = 0 AND org_id = 0 AND verb IN (%d, %d, %d, %d, %d, %d) AND ref_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'events' ), Verb::CATEGORY_CREATED->value, Verb::CATEGORY_UPDATED->value, Verb::CATEGORY_MOVED->value, Verb::CATEGORY_REORDERED->value, Verb::CATEGORY_DELETED->value, Verb::CATEGORY_OBJECTS_REORDERED->value ), $ids ) );
								Db::query( 'DELETE FROM %i WHERE course_id = 0 AND org_id = 0 AND ref_id = 0 AND source = %d AND verb = %d AND recorded_at >= %s', Db::table( 'events' ), EventSource::IMPORT->value, Verb::CATEGORY_REORDERED->value, $since );
							}
						);
						Services::category_repo()->forget();
						return $ids;
					},
					200
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::TERM,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						$ids = array();
						Transaction::run(
							static function () use ( $entries, &$ids ): void {
								foreach ( $entries as $entry ) {
									if ( LedgerMode::ADOPTED === $entry->mode && is_array( $entry->prev ) ) {
										Adopter::restore_term( $entry->object_id, $entry->prev, Taxonomies::COURSE_CATEGORY );
									}
									$ids[] = $entry->object_id;
								}
							}
						);
						return $ids;
					},
					200
				),
			)
		);
	}
}
