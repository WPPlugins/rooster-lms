<?php

namespace RoosterLMS\Import\LearnPress\Steps;

use RoosterLMS\Categories\CategoryAttributes;
use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\Taxonomies;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Lock;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Fold;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnPress\Reader;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\Lms\Adopter;
use RoosterLMS\Import\Lms\Group;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\TranslationGroups;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class CategoriesStep extends LpStep {

	public const IMAGE_KEYS = array( '_lp_course_category_thumbnail', 'thumbnail_id' );

	public function key(): string {
		return 'categories';
	}

	protected function source_type(): string {
		return 'category';
	}

	protected function object_type(): ImportObject {
		return ImportObject::CATEGORY;
	}

	private static function groups(): array {
		return TranslationGroups::terms( Reader::CATEGORY, Taxonomies::COURSE_CATEGORY, Reader::SOURCE );
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$groups = self::groups();
		$start  = 0;
		if ( '' !== $after ) {
			foreach ( $groups as $i => $group ) {
				if ( (string) $group->home === $after ) {
					$start = $i + 1;
					break;
				}
			}
		}
		$page = array_slice( $groups, $start, $limit );
		$ids  = array();
		foreach ( $page as $group ) {
			$ids = array_merge( $ids, $group->ids() );
		}
		$names = array();
		foreach ( array( Reader::CATEGORY, Taxonomies::COURSE_CATEGORY ) as $tax ) {
			foreach ( RawReader::terms( $tax ) as $id => $term ) {
				$names[ $id ] = $term['name'];
			}
		}
		$meta = RawReader::term_meta( $ids, self::IMAGE_KEYS );
		$out  = array();
		foreach ( $page as $group ) {
			$image = 0;
			foreach ( array_merge( array( $group->home ), $group->ids() ) as $id ) {
				foreach ( self::IMAGE_KEYS as $key ) {
					$image = $image > 0 ? $image : RawReader::int( $meta[ $id ][ $key ] ?? 0 );
				}
			}
			$out[ (string) $group->home ] = array(
				'members' => $group->members,
				'parent'  => $group->parent_term,
				'names'   => array_map( static fn( int $id ): string => (string) ( $names[ $id ] ?? '' ), $group->members ),
				'image'   => $image,
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		Lock::exclusive( CategoryTaxonomy::COURSE->lock_name() );
		$terms = array_map( 'intval', array_values( (array) $data['members'] ) );
		foreach ( Adopter::adopt_terms( $terms, Reader::CATEGORY, Taxonomies::COURSE_CATEGORY, Adopter::has_icl() ) as $term_id => $prev ) {
			$this->put( $c, 'term', (string) $term_id, ImportObject::TERM, (int) $term_id, 'adopted', LedgerMode::ADOPTED, $prev );
		}
		$map = Services::categories()->adopt_terms(
			CategoryTaxonomy::COURSE,
			array(
				array(
					'parent_term_id' => (int) $data['parent'],
					'terms'          => (array) $data['members'],
				),
			),
			$c->actor
		);
		$category = (int) ( $map[ (int) $key ] ?? 0 );
		if ( $category <= 0 ) {
			$this->finding( $c, 'category_not_mapped', ImportObject::TERM, (int) $key );
			return null;
		}
		$image = (int) $data['image'];
		if ( $image > 0 ) {
			if ( wp_attachment_is_image( $image ) ) {
				Services::categories()->set_attributes( $category, CategoryAttributes::patch( array( 'image_id' => $image ) ), $c->actor );
			} else {
				$this->finding( $c, 'category_image_missing', ImportObject::CATEGORY, $category );
			}
		}
		return new LmsWrite( ImportObject::CATEGORY, $category );
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		return null !== Services::category_repo()->get( $entry->object_id );
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		if ( $c->dry_run ) {
			return null;
		}
		$groups  = self::groups();
		$entries = $c->ledger->get_many( 'category', array_map( static fn( Group $g ): string => (string) $g->home, $groups ) );
		$names   = RawReader::terms( Taxonomies::COURSE_CATEGORY );
		$parents = array();
		foreach ( $groups as $group ) {
			$entry = $entries[ (string) $group->home ] ?? null;
			if ( null === $entry ) {
				continue;
			}
			$parent                                  = (int) Db::value( 'SELECT parent_id FROM %i WHERE id = %d', Db::table( 'categories' ), $entry->object_id );
			$parents[ $parent ][ $entry->object_id ] = Fold::fold( (string) ( $names[ $group->home ]['name'] ?? '' ) );
		}
		ksort( $parents );
		foreach ( $parents as $parent => $children ) {
			uksort( $children, static fn( int $a, int $b ): int => array( $children[ $a ], $a ) <=> array( $children[ $b ], $b ) );
			$current = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE taxonomy = %d AND parent_id = %d AND state = 1 ORDER BY position, id', Db::table( 'categories' ), CategoryTaxonomy::COURSE->value, $parent ) );
			$order   = array_values( array_intersect( array_keys( $children ), $current ) );
			$order   = array_merge( $order, array_values( array_diff( $current, $order ) ) );
			if ( $order !== $current ) {
				Services::categories()->reorder_children( CategoryTaxonomy::COURSE, $parent, $order, $c->actor );
			}
		}
		unset( $cursor, $deadline );
		return null;
	}

	protected function undo_plan(): array {
		return array(
			array( 'category', ImportObject::CATEGORY, array( self::class, 'delete_categories' ) ),
			array( 'term', ImportObject::TERM, static fn( ImportContext $c, array $entries ): array => self::restore_terms( $entries, Reader::CATEGORY, Taxonomies::COURSE_CATEGORY ) ),
		);
	}

	public static function delete_categories( ImportContext $c, array $entries ): array {
		unset( $c );
		$ids = RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
		if ( array() === $ids ) {
			return array();
		}
		Db::query( 'DELETE FROM %i WHERE category_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'category_terms' ) ), $ids ) );
		Db::query( 'DELETE FROM %i WHERE category_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'category_objects' ) ), $ids ) );
		Db::query( 'DELETE FROM %i WHERE ancestor_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') OR descendant_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'category_paths' ) ), $ids, $ids ) );
		Db::query( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'categories' ) ), $ids ) );
		Db::query( 'DELETE FROM %i WHERE course_id = 0 AND org_id = 0 AND verb IN (%d, %d, %d, %d, %d, %d) AND ref_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'events' ), Verb::CATEGORY_CREATED->value, Verb::CATEGORY_UPDATED->value, Verb::CATEGORY_MOVED->value, Verb::CATEGORY_REORDERED->value, Verb::CATEGORY_DELETED->value, Verb::CATEGORY_OBJECTS_REORDERED->value ), $ids ) );
		Services::category_repo()->forget();
		return $ids;
	}

	public static function restore_terms( array $entries, string $from, string $to ): array {
		$done = array();
		foreach ( $entries as $entry ) {
			if ( LedgerMode::ADOPTED !== $entry->mode || ! is_array( $entry->prev ) || ( $entry->prev['taxonomy'] ?? '' ) !== $from ) {
				continue;
			}
			Adopter::restore_term( $entry->object_id, $entry->prev, $to );
			$done[] = $entry->object_id;
		}
		return $done;
	}
}
