<?php

namespace RoosterLMS\Import\LearnDash\Steps;

use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\Taxonomies;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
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

defined( 'ABSPATH' ) || exit;

final class TagsStep extends LdStep {

	public const COURSE_TAG      = 'ld_course_tag';
	public const LESSON_CATEGORY = 'ld_lesson_category';
	public const TOPIC_CATEGORY  = 'ld_topic_category';
	public const QUESTION_CAT    = 'ld_question_category';

	public const REPORTED = array( 'ld_lesson_tag', 'ld_topic_tag', 'ld_quiz_category', 'ld_quiz_tag' );

	public function key(): string {
		return 'tags';
	}

	protected function source_type(): string {
		return 'tag';
	}

	protected function object_type(): ImportObject {
		return ImportObject::TERM;
	}

	private function items( ImportContext $c ): array {
		$out = array();
		foreach ( TranslationGroups::terms( self::COURSE_TAG, Taxonomies::COURSE_TAG, LdSite::SOURCE ) as $group ) {
			$out[ 'ctag:' . $group->home ] = array( 'members' => $group->members );
		}
		foreach ( array(
			'lcat' => self::LESSON_CATEGORY,
			'tcat' => self::TOPIC_CATEGORY,
		) as $prefix => $taxonomy ) {
			$items = CategoriesStep::term_items( $taxonomy, Taxonomies::LESSON_CATEGORY );
			$prev  = self::entries( $c, 'term', array_keys( $items ) );
			foreach ( $items as $home => $item ) {
				$from = $prev[ (string) $home ]->prev['taxonomy'] ?? $taxonomy;
				if ( $from === $taxonomy ) {
					$out[ $prefix . ':' . $home ] = $item + array( 'taxonomy' => $taxonomy );
				}
			}
		}
		foreach ( RawReader::terms( self::QUESTION_CAT ) as $term ) {
			$out[ 'qcat:' . $term['term_id'] ] = array(
				'name' => $term['name'],
				'slug' => $term['slug'],
			);
		}
		$table = $this->site( $c )->pro( 'category' );
		if ( '' !== $table ) {
			foreach ( RawReader::rows( $table, 'category_id', 0, 10000 ) as $row ) {
				$name                                       = trim( (string) ( $row['category_name'] ?? '' ) );
				$out[ 'qpro:' . (int) $row['category_id'] ] = array(
					'name' => $name,
					'slug' => sanitize_title( $name ),
				);
			}
		}
		return $out;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		return self::page_of( $this->items( $c ), $after, $limit );
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		[ $kind, $id ] = explode( ':', $key, 2 );
		self::tree_locks( false, in_array( $kind, array( 'lcat', 'tcat' ), true ) );
		switch ( $kind ) {
			case 'ctag':
				foreach ( Adopter::adopt_terms( array_values( (array) $data['members'] ), self::COURSE_TAG, Taxonomies::COURSE_TAG, Adopter::has_icl() ) as $term_id => $prev ) {
					$c->ledger->put( 'term', (string) $term_id, ImportObject::TERM, (int) $term_id, 'adopted', LedgerMode::ADOPTED, $prev + array( 'to' => Taxonomies::COURSE_TAG ), $c->run->id );
				}
				return new LmsWrite( ImportObject::TERM, (int) $id );
			case 'lcat':
			case 'tcat':
				$category = CategoriesStep::adopt_group( $c, CategoryTaxonomy::LESSON, (string) $data['taxonomy'], Taxonomies::LESSON_CATEGORY, (array) $data['members'], (int) $data['parent'] );
				if ( $category <= 0 ) {
					$this->finding( $c, 'category_not_mapped', ImportObject::TERM, (int) $id );
					return null;
				}
				return new LmsWrite( ImportObject::CATEGORY, $category );
			default:
				return $this->question_category( $c, (string) $data['name'], (string) $data['slug'], $entry );
		}
	}

	private function question_category( ImportContext $c, string $name, string $slug, ?LedgerEntry $entry ): ?LmsWrite {
		$cats = Services::question_categories();
		$have = null !== $entry ? $cats->get( $entry->object_id ) : null;
		if ( null !== $have ) {
			if ( LedgerMode::COPIED === $entry->mode && '' !== $name && $have['name'] !== $name ) {
				$cats->rename( (int) $have['id'], $name, $c->actor );
			}
			return new LmsWrite( ImportObject::QUESTION_CATEGORY, (int) $have['id'], $entry->mode );
		}
		$slug  = '' !== $slug ? sanitize_title( $slug ) : sanitize_title( $name );
		$found = '' !== $slug ? $cats->by_slug( $slug ) : null;
		if ( null !== $found ) {
			return new LmsWrite( ImportObject::QUESTION_CATEGORY, (int) $found['id'], LedgerMode::ADOPTED );
		}
		$made = $cats->create( '' !== $name ? $name : $slug, $c->actor, $slug );
		return new LmsWrite( ImportObject::QUESTION_CATEGORY, (int) $made['id'] );
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		return match ( $entry->object_type ) {
			ImportObject::CATEGORY => null !== Services::category_repo()->get( $entry->object_id ),
			ImportObject::QUESTION_CATEGORY => null !== Services::question_categories()->get( $entry->object_id ),
			default => true,
		};
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		unset( $cursor, $deadline );
		if ( $c->dry_run ) {
			return null;
		}
		CategoriesStep::order_siblings( $c, CategoryTaxonomy::LESSON, 'tag' );
		global $wpdb;
		foreach ( self::REPORTED as $index => $taxonomy ) {
			$n = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE taxonomy = %s', $wpdb->term_taxonomy, $taxonomy );
			if ( $n > 0 ) {
				$this->finding( $c, 'terms_not_imported', ImportObject::TERM, $index + 1, array( 'count' => $n ) );
			}
		}
		return null;
	}

	protected function undo_phases( ImportContext $c ): array {
		return array(
			fn( array $cur, float $deadline ): ?array => $this->walk( $c, ImportObject::CATEGORY, 'tag', $cur, $deadline, static fn( array $entries ): array => CategoriesStep::delete_categories( $entries ) ),
			fn( array $cur, float $deadline ): ?array => $this->walk(
				$c,
				ImportObject::QUESTION_CATEGORY,
				'tag',
				$cur,
				$deadline,
				static function ( array $entries ): array {
					$mine = array();
					foreach ( $entries as $e ) {
						if ( LedgerMode::COPIED === $e->mode ) {
							$mine[] = $e->object_id;
						}
					}
					if ( array() !== $mine ) {
						Transaction::run(
							static function () use ( $mine ): void {
								global $wpdb;
								Db::query( SqlPart::of( 'UPDATE %i SET category_id = NULL WHERE 1 = 1', Db::table( 'questions' ) )->add( SqlPart::and_in( 'category_id', $mine ) ) );
								Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'question_categories' ) )->add( SqlPart::and_in( 'id', $mine ) ) );
							}
						);
						Services::question_categories()->forget();
					}
					return array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries );
				}
			),
			fn( array $cur, float $deadline ): ?array => $this->walk( $c, ImportObject::TERM, 'tag', $cur, $deadline, static fn( array $entries ): array => array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) ),
			CategoriesStep::term_phase( $this, $c, Taxonomies::COURSE_TAG ),
			CategoriesStep::term_phase( $this, $c, Taxonomies::LESSON_CATEGORY ),
		);
	}
}
