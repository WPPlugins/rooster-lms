<?php

namespace RoosterLMS\Import\Tutor\Steps;

use RoosterLMS\Content\Taxonomies;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\TranslationGroups;
use RoosterLMS\Import\Tutor\Schema;

defined( 'ABSPATH' ) || exit;

final class TagsStep extends TutorStep {

	public function key(): string {
		return 'tags';
	}

	protected function source_type(): string {
		return 'tag';
	}

	protected function object_type(): ImportObject {
		return ImportObject::TERM;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		unset( $c );
		$out = array();
		$all = TranslationGroups::terms( Schema::TAG, Taxonomies::COURSE_TAG, Schema::SOURCE );
		usort( $all, static fn( $a, $b ): int => $a->home <=> $b->home );
		foreach ( $all as $group ) {
			if ( $group->home > self::after_id( $after ) ) {
				$out[ $group->home ] = array( 'members' => $group->members );
			}
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		unset( $entry );
		$this->adopt_terms( $c, array_values( (array) $data['members'] ), Schema::TAG, Taxonomies::COURSE_TAG );
		return new LmsWrite( ImportObject::TERM, (int) $key );
	}

	protected function undo_plan(): array {
		return array(
			array( 'tag', static function (): void {} ),
			$this->restore_terms_phase( Taxonomies::COURSE_TAG ),
		);
	}
}
