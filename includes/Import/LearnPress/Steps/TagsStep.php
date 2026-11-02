<?php

namespace RoosterLMS\Import\LearnPress\Steps;

use RoosterLMS\Content\Taxonomies;
use RoosterLMS\Data\Db;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnPress\Reader;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\Lms\Adopter;
use RoosterLMS\Import\Lms\Group;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\TranslationGroups;

defined( 'ABSPATH' ) || exit;

final class TagsStep extends LpStep {

	public function key(): string {
		return 'tags';
	}

	protected function source_type(): string {
		return 'tag';
	}

	protected function object_type(): ImportObject {
		return ImportObject::TERM;
	}

	public static function groups(): array {
		global $wpdb;
		$used = array_flip(
			array_map(
				'intval',
				Db::col( 'SELECT DISTINCT tt.term_id FROM %i tr JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id JOIN %i p ON p.ID = tr.object_id WHERE tt.taxonomy = %s AND p.post_type = %s', $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->posts, Reader::TAG, Reader::COURSE )
			)
		);
		$adopted = array_flip( array_map( 'intval', Db::col( 'SELECT tt.term_id FROM %i tt JOIN %i m ON m.object_id = tt.term_id AND m.source_lms = %s AND m.source_type = %s WHERE tt.taxonomy = %s', $wpdb->term_taxonomy, Db::table( 'import_map' ), Reader::SOURCE, 'term', Taxonomies::COURSE_TAG ) ) );
		$out     = array();
		foreach ( TranslationGroups::terms( Reader::TAG, Taxonomies::COURSE_TAG, Reader::SOURCE ) as $group ) {
			foreach ( $group->ids() as $id ) {
				if ( isset( $used[ $id ] ) || isset( $adopted[ $id ] ) ) {
					$out[] = $group;
					break;
				}
			}
		}
		usort( $out, static fn( Group $a, Group $b ): int => $a->home <=> $b->home );
		return $out;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$out = array();
		foreach ( self::page( self::groups(), $after, $limit ) as $home => $group ) {
			$out[ $home ] = array( 'members' => $group->members );
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		foreach ( Adopter::adopt_terms( array_map( 'intval', array_values( (array) $data['members'] ) ), Reader::TAG, Taxonomies::COURSE_TAG, Adopter::has_icl() ) as $term_id => $prev ) {
			$this->put( $c, 'term', (string) $term_id, ImportObject::TERM, (int) $term_id, 'adopted', LedgerMode::ADOPTED, $prev );
		}
		return new LmsWrite( ImportObject::TERM, (int) $key );
	}

	protected function undo_plan(): array {
		return array(
			array( 'term', ImportObject::TERM, static fn( ImportContext $c, array $entries ): array => CategoriesStep::restore_terms( $entries, Reader::TAG, Taxonomies::COURSE_TAG ) ),
			array( 'tag', ImportObject::TERM, static fn( ImportContext $c, array $entries ): array => array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) ),
		);
	}
}
