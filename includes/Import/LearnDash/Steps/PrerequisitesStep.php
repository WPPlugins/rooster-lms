<?php

namespace RoosterLMS\Import\LearnDash\Steps;

use RoosterLMS\Content\Prerequisite;
use RoosterLMS\Content\PrereqRule;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnDash\LdSite;
use RoosterLMS\Import\LearnDash\LdStep;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;

defined( 'ABSPATH' ) || exit;

final class PrerequisitesStep extends LdStep {

	public function key(): string {
		return 'prerequisites';
	}

	protected function source_type(): string {
		return 'prereq';
	}

	protected function object_type(): ImportObject {
		return ImportObject::PREREQUISITE;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$site  = $this->site( $c );
		$homes = array();
		foreach ( $site->course_groups( $c->options ) as $group ) {
			if ( $group->home > self::after_id( $after ) ) {
				$homes[] = $group->home;
			}
		}
		$out = array();
		foreach ( $site->course_settings( $homes ) as $home => $s ) {
			$list    = $s['course_prerequisite'] ?? array();
			$enabled = $s['course_prerequisite_enabled'] ?? null;
			$list    = RawReader::ids( is_array( $list ) ? $list : array() );
			if ( array() === $list || ( null !== $enabled && ! LdSite::on( $enabled ) ) ) {
				continue;
			}
			$out[ $home ] = array(
				'requires' => array_values( array_diff( $list, array( (int) $home ) ) ),
				'compare'  => strtoupper( RawReader::str( $s['course_prerequisite_compare'] ?? 'ANY' ) ),
			);
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$map    = $this->site( $c )->course_map( $c->options );
		$course = (int) ( $map[ (int) $key ] ?? 0 );
		if ( $course <= 0 ) {
			$this->finding( $c, 'course_not_imported', ImportObject::POST, (int) $key );
			return null;
		}
		$want = array();
		foreach ( (array) $data['requires'] as $post ) {
			$required = (int) ( $map[ (int) $post ] ?? 0 );
			if ( $required > 0 && $required !== $course ) {
				$want[ $required ] = new Prerequisite( $course, $required, PrereqRule::COMPLETED, 100 );
			} else {
				$this->finding( $c, 'prerequisite_not_imported', ImportObject::COURSE, $course, array( 'post' => (int) $post ) );
			}
		}
		if ( count( $want ) > 1 && 'ALL' !== $data['compare'] ) {
			$this->finding( $c, 'prerequisite_any_as_all', ImportObject::COURSE, $course, array( 'count' => count( $want ) ) );
		}
		try {
			Services::prerequisites()->set( $course, array_values( $want ), $c->actor );
		} catch ( DomainError $e ) {
			$this->finding( $c, 'prerequisite_refused', ImportObject::COURSE, $course, array( 'code' => $e->error->value ) );
			return null;
		}
		return new LmsWrite( ImportObject::PREREQUISITE, $course );
	}

	protected function unwrite( ImportContext $c, array $entries ): array {
		global $wpdb;
		$ids = RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
		if ( array() !== $ids ) {
			Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'course_prereqs' ) )->add( SqlPart::and_in( 'course_id', $ids ) ) );
			Db::query( SqlPart::of( 'UPDATE %i SET prereq_count = 0 WHERE 1 = 1', Db::table( 'courses' ) )->add( SqlPart::and_in( 'id', $ids ) ) );
			Services::prerequisite_repo()->forget();
			Services::course_repo()->forget( $ids );
			Services::gate()->forget();
		}
		return $ids;
	}
}
