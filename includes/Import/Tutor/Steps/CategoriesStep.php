<?php

namespace RoosterLMS\Import\Tutor\Steps;

use RoosterLMS\Categories\CategoryAttributes;
use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\Taxonomies;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Fold;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\Group;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\ReadOnlyGuard;
use RoosterLMS\Import\Lms\TranslationGroups;
use RoosterLMS\Import\Tutor\Schema;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class CategoriesStep extends TutorStep {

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
		$out = array();
		foreach ( TranslationGroups::terms( Schema::CATEGORY, Taxonomies::COURSE_CATEGORY, Schema::SOURCE ) as $i => $group ) {
			$out[ sprintf( '%06d', $i + 1 ) ] = $group;
		}
		return $out;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		unset( $c );
		$page = array();
		foreach ( self::groups() as $pos => $group ) {
			if ( (string) $pos > $after ) {
				$page[ $pos ] = $group;
			}
			if ( count( $page ) >= $limit ) {
				break;
			}
		}
		$ids = array();
		foreach ( $page as $group ) {
			$ids = array_merge( $ids, $group->ids() );
		}
		$names = array();
		foreach ( array( Schema::CATEGORY, Taxonomies::COURSE_CATEGORY ) as $tax ) {
			foreach ( RawReader::terms( $tax ) as $id => $term ) {
				$names[ $id ] = $term['name'];
			}
		}
		$meta = RawReader::term_meta( $ids, array( 'thumbnail_id' ) );
		$out  = array();
		foreach ( $page as $pos => $group ) {
			$image = 0;
			foreach ( array_merge( array( $group->home ), $group->ids() ) as $id ) {
				$image = $image > 0 ? $image : RawReader::int( $meta[ $id ]['thumbnail_id'] ?? 0 );
			}
			$out[ $pos ] = array(
				'home'    => $group->home,
				'members' => $group->members,
				'parent'  => $group->parent_term,
				'name'    => (string) ( $names[ $group->home ] ?? '' ),
				'image'   => $image,
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		unset( $c, $key, $data, $entry );
		return null;
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		return ReadOnlyGuard::run(
			$this->source->signals()->table_prefixes,
			function () use ( $c, $after, $limit, $deadline ): ?string {
				$items = $this->read( $c, $after, $limit );
				if ( array() === $items ) {
					return null;
				}
				$sum  = array();
				$last = null;
				Services::categories()->bulk(
					function () use ( $c, $items, $deadline, &$sum, &$last ): void {
						foreach ( $items as $pos => $item ) {
							if ( null !== $last && ! self::in_time( $deadline ) ) {
								break;
							}
							$outcome         = $this->one_group( $c, (int) $item['home'], $item );
							$sum[ $outcome ] = ( $sum[ $outcome ] ?? 0 ) + 1;
							$last            = (string) $pos;
						}
					}
				);
				$this->totals( $c, $sum );
				return null === $last || ( (string) array_key_last( $items ) === $last && count( $items ) < $limit ) ? null : $last;
			}
		);
	}

	private function one_group( ImportContext $c, int $home, array $item ): string {
		$key   = (string) $home;
		$sum   = self::checksum( $item );
		$entry = $c->ledger->get_many( 'category', array( $key ) )[ $key ] ?? null;
		if ( null !== $entry && $entry->checksum === $sum && null !== Services::category_repo()->get( $entry->object_id ) ) {
			return 'unchanged';
		}
		Transaction::run(
			function () use ( $c, $item ): void {
				$this->adopt_terms( $c, array_values( $item['members'] ), Schema::CATEGORY, Taxonomies::COURSE_CATEGORY );
			}
		);
		try {
			$map = Services::categories()->adopt_terms(
				CategoryTaxonomy::COURSE,
				array(
					array(
						'parent_term_id' => (int) $item['parent'],
						'terms'          => $item['members'],
					),
				),
				$c->actor
			);
		} catch ( \RoosterLMS\Domain\DomainError $e ) {
			$this->finding( $c, 'category_not_mapped', ImportObject::TERM, $home, array( 'code' => $e->error->value ) );
			return 'failed';
		}
		$category = (int) ( $map[ $home ] ?? 0 );
		if ( $category <= 0 ) {
			$this->finding( $c, 'category_not_mapped', ImportObject::TERM, $home );
			return 'skipped';
		}
		$image = (int) $item['image'];
		if ( $image > 0 ) {
			if ( wp_attachment_is_image( $image ) ) {
				Services::categories()->set_attributes( $category, CategoryAttributes::patch( array( 'image_id' => $image ) ), $c->actor );
			} else {
				$this->finding( $c, 'category_image_missing', ImportObject::CATEGORY, $category, array( 'attachment' => $image ) );
			}
		}
		Transaction::run(
			function () use ( $c, $key, $category, $sum ): void {
				$this->put( $c, 'category', $key, ImportObject::CATEGORY, $category, $sum );
			}
		);
		return null === $entry ? 'created' : 'updated';
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		if ( $c->dry_run ) {
			return null;
		}
		$names = array();
		foreach ( RawReader::terms( Taxonomies::COURSE_CATEGORY ) as $id => $term ) {
			$names[ $id ] = $term['name'];
		}
		$parents = array();
		foreach ( self::groups() as $group ) {
			$category = (int) ( $c->ledger->get_many( 'category', array( (string) $group->home ) )[ (string) $group->home ]->object_id ?? 0 );
			if ( $category <= 0 ) {
				continue;
			}
			$parent                          = (int) Db::value( 'SELECT parent_id FROM %i WHERE id = %d', Db::table( 'categories' ), $category );
			$parents[ $parent ][ $category ] = Fold::fold( (string) ( $names[ $group->home ] ?? '' ) );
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
			uksort( $children, static fn( int $a, int $b ): int => array( $children[ $a ], $a ) <=> array( $children[ $b ], $b ) );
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

	protected function undo_plan(): array {
		return array(
			array(
				'category',
				static function ( ImportContext $c, array $entries ): void {
				$ids = self::object_ids( $entries );
					if ( array() === $ids ) {
						return;
					}
					Db::query( 'DELETE FROM %i WHERE category_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'category_terms' ) ), $ids ) );
					Db::query( 'DELETE FROM %i WHERE category_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'category_objects' ) ), $ids ) );
					Db::query( 'DELETE FROM %i WHERE ancestor_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') OR descendant_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'category_paths' ) ), $ids, $ids ) );
					Db::query( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'categories' ) ), $ids ) );
					$verbs = array( Verb::CATEGORY_CREATED->value, Verb::CATEGORY_UPDATED->value, Verb::CATEGORY_MOVED->value, Verb::CATEGORY_REORDERED->value, Verb::CATEGORY_DELETED->value, Verb::CATEGORY_OBJECTS_REORDERED->value );
					Db::query( 'DELETE FROM %i WHERE course_id = 0 AND org_id = 0 AND verb IN (' . implode( ',', array_fill( 0, count( $verbs ), '%d' ) ) . ') AND ref_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'events' ) ), $verbs, $ids ) );
					unset( $c );
					Services::category_repo()->forget();
				},
			),
			$this->restore_terms_phase( Taxonomies::COURSE_CATEGORY ),
		);
	}
}
