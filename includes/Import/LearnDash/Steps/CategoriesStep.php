<?php

namespace RoosterLMS\Import\LearnDash\Steps;

use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\Taxonomies;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Fold;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnDash\LdSite;
use RoosterLMS\Import\LearnDash\LdStep;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\Lms\Adopter;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\TranslationGroups;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class CategoriesStep extends LdStep {

	public const TAXONOMY = 'ld_course_category';

	public function key(): string {
		return 'categories';
	}

	protected function source_type(): string {
		return 'cat';
	}

	protected function object_type(): ImportObject {
		return ImportObject::CATEGORY;
	}

	public static function term_items( string $taxonomy, string $adopted ): array {
		$groups = TranslationGroups::terms( $taxonomy, $adopted, LdSite::SOURCE );
		$ids    = array();
		foreach ( $groups as $group ) {
			$ids = array_merge( $ids, $group->ids() );
		}
		$names = self::names( $ids );
		$out   = array();
		foreach ( $groups as $group ) {
			$out[ $group->home ] = array(
				'members' => $group->members,
				'parent'  => $group->parent_term,
				'depth'   => $group->depth,
				'names'   => array_map( static fn( int $id ): string => (string) ( $names[ $id ] ?? '' ), $group->members ),
			);
		}
		return $out;
	}

	public static function names( array $ids ): array {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( RawReader::ids( $ids ), RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( SqlPart::of( 'SELECT term_id, name FROM %i WHERE 1 = 1', $wpdb->terms )->add( SqlPart::and_in( 'term_id', $chunk ) ) ) as $row ) {
				$out[ (int) $row['term_id'] ] = (string) $row['name'];
			}
		}
		return $out;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		return self::page_of( self::term_items( self::TAXONOMY, Taxonomies::COURSE_CATEGORY ), $after, $limit );
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		self::tree_locks( true, false );
		$id = self::adopt_group( $c, CategoryTaxonomy::COURSE, self::TAXONOMY, Taxonomies::COURSE_CATEGORY, (array) $data['members'], (int) $data['parent'] );
		if ( $id <= 0 ) {
			$this->finding( $c, 'category_not_mapped', ImportObject::TERM, (int) $key );
			return null;
		}
		return new LmsWrite( ImportObject::CATEGORY, $id );
	}

	public static function adopt_group( ImportContext $c, CategoryTaxonomy $tax, string $from, string $to, array $members, int $parent ): int {
		foreach ( Adopter::adopt_terms( array_values( $members ), $from, $to, Adopter::has_icl() ) as $term_id => $prev ) {
			$c->ledger->put( 'term', (string) $term_id, ImportObject::TERM, (int) $term_id, 'adopted', LedgerMode::ADOPTED, $prev + array( 'to' => $to ), $c->run->id );
		}
		$map  = Services::categories()->adopt_terms(
			$tax,
			array(
				array(
					'parent_term_id' => $parent,
					'terms'          => $members,
				),
			),
			$c->actor
		);
		$home = (int) ( array_values( $members )[0] ?? 0 );
		foreach ( $members as $term ) {
			if ( isset( $map[ (int) $term ] ) ) {
				return (int) $map[ (int) $term ];
			}
		}
		return (int) ( $map[ $home ] ?? 0 );
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		return null !== Services::category_repo()->get( $entry->object_id );
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		if ( $c->dry_run ) {
			return null;
		}
		self::order_siblings( $c, CategoryTaxonomy::COURSE, 'cat' );
		$posts = array();
		foreach ( $this->site( $c )->course_groups( $c->options ) as $group ) {
			$posts = array_merge( $posts, $group->ids() );
		}
		$default = (int) get_option( 'default_category' );
		$shared  = 0;
		foreach ( RawReader::post_terms( $posts, array( 'category', 'post_tag' ) ) as $terms ) {
			$shared += array() !== array_diff( $terms, array( $default ) ) ? 1 : 0;
		}
		if ( $shared > 0 ) {
			$this->finding( $c, 'wp_taxonomy_not_imported', ImportObject::COURSE, 0, array( 'count' => $shared ) );
		}
		unset( $cursor, $deadline );
		return null;
	}

	public static function order_siblings( ImportContext $c, CategoryTaxonomy $tax, string $type ): void {
		global $wpdb;
		$ours = array_map( 'intval', Db::col( 'SELECT object_id FROM %i WHERE source_lms = %s AND source_type = %s AND object_type = %d', Db::table( 'import_map' ), LdSite::SOURCE, $type, ImportObject::CATEGORY->value ) );
		if ( array() === $ours ) {
			return;
		}
		$rows = Db::rows( 'SELECT c.id, c.parent_id, MIN(t.name) AS name FROM %i c JOIN %i ct ON ct.category_id = c.id JOIN %i t ON t.term_id = ct.term_id WHERE c.taxonomy = %d AND c.state = 1 GROUP BY c.id, c.parent_id', Db::table( 'categories' ), Db::table( 'category_terms' ), $wpdb->terms, $tax->value );
		$by   = array();
		$mine = array_flip( $ours );
		foreach ( $rows as $row ) {
			$by[ (int) $row['parent_id'] ][ (int) $row['id'] ] = Fold::fold( (string) $row['name'] );
		}
		foreach ( $by as $parent => $children ) {
			$current = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE taxonomy = %d AND parent_id = %d AND state = 1 ORDER BY position, id', Db::table( 'categories' ), $tax->value, $parent ) );
			$imp     = array_values( array_filter( $current, static fn( int $id ): bool => isset( $mine[ $id ] ) ) );
			usort( $imp, static fn( int $a, int $b ): int => array( $children[ $a ] ?? '', $a ) <=> array( $children[ $b ] ?? '', $b ) );
			$order = array_merge( $imp, array_values( array_diff( $current, $imp ) ) );
			if ( $order !== $current && array() !== $imp ) {
				Services::categories()->reorder_children( $tax, (int) $parent, $order, $c->actor );
			}
		}
	}

	protected function undo_phases( ImportContext $c ): array {
		return array(
			fn( array $cur, float $deadline ): ?array => $this->walk( $c, ImportObject::CATEGORY, 'cat', $cur, $deadline, static fn( array $entries ): array => self::delete_categories( $entries ) ),
			self::term_phase( $this, $c, Taxonomies::COURSE_CATEGORY ),
		);
	}

	public static function delete_categories( array $entries ): array {
		$ids = RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
		if ( array() === $ids ) {
			return array();
		}
		Transaction::run(
			static function () use ( $ids ): void {
				global $wpdb;
				foreach ( array( 'category_terms', 'category_objects' ) as $table ) {
					Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( $table ) )->add( SqlPart::and_in( 'category_id', $ids ) ) );
				}
				Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'category_paths' ) )->add( SqlPart::and_in( 'ancestor_id', $ids ) ) );
				Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'category_paths' ) )->add( SqlPart::and_in( 'descendant_id', $ids ) ) );
				Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'categories' ) )->add( SqlPart::and_in( 'id', $ids ) ) );
				$verbs = array( Verb::CATEGORY_CREATED->value, Verb::CATEGORY_UPDATED->value, Verb::CATEGORY_MOVED->value, Verb::CATEGORY_REORDERED->value, Verb::CATEGORY_DELETED->value, Verb::CATEGORY_OBJECTS_REORDERED->value );
				Db::query( SqlPart::of( 'DELETE FROM %i WHERE course_id = 0 AND org_id = 0 AND verb IN (' . implode( ',', array_fill( 0, count( $verbs ), '%d' ) ) . ')', array_merge( array( Db::table( 'events' ) ), $verbs ) )->add( SqlPart::and_in( 'ref_id', $ids ) ) );
			}
		);
		Services::category_repo()->forget();
		return $ids;
	}

	public static function term_phase( LdStep $step, ImportContext $c, string $to ): callable {
		return static fn( array $cur, float $deadline ): ?array => $step->walk(
			$c,
			ImportObject::TERM,
			'term',
			$cur,
			$deadline,
			static function ( array $entries ) use ( $to ): array {
				$done = array();
				Transaction::run(
					static function () use ( $entries, $to, &$done ): void {
						foreach ( $entries as $e ) {
							if ( LedgerMode::ADOPTED === $e->mode && is_array( $e->prev ) && ( $e->prev['to'] ?? '' ) === $to ) {
								Adopter::restore_term( $e->object_id, $e->prev, $to );
								$done[] = $e->object_id;
							}
						}
					}
				);
				return $done;
			}
		);
	}
}
