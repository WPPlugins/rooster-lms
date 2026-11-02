<?php

namespace RoosterLMS\Import\LearnPress\Steps;

use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\PrereqRule;
use RoosterLMS\Content\Prerequisite;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnPress\Maps;
use RoosterLMS\Import\LearnPress\Reader;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\Lms\LmsWrite;

defined( 'ABSPATH' ) || exit;

final class PrerequisitesStep extends LpStep {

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
		$groups = Reader::groups( Reader::COURSE, PostTypes::COURSE, $this->opts( $c ) );
		$ids    = array();
		foreach ( $groups as $group ) {
			$ids = array_merge( $ids, $group->ids() );
		}
		$meta = Reader::meta_all( $ids, array( '_lp_course_prerequisite' ) );
		$out  = array();
		foreach ( self::page( $groups, $after, PHP_INT_MAX ) as $home => $group ) {
			$required = array();
			foreach ( $group->ids() as $id ) {
				$required = array_merge( $required, Reader::id_list( $meta[ $id ]['_lp_course_prerequisite'] ?? array() ) );
			}
			$required = array_values( array_diff( array_unique( $required ), $group->ids() ) );
			if ( array() !== $required ) {
				sort( $required );
				$out[ $home ] = array( 'required' => $required );
				if ( count( $out ) >= $limit ) {
					break;
				}
			}
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$course_entry = $this->entry( $c, 'course', $key );
		if ( null === $course_entry || null === Services::course_repo()->get( $course_entry->object_id ) ) {
			$this->finding( $c, 'course_not_imported', ImportObject::POST, (int) $key );
			return null;
		}
		$course  = $course_entry->object_id;
		$map     = Maps::courses( (array) $data['required'] );
		$current = Services::prerequisite_repo()->for_courses( array( $course ) )[ $course ] ?? array();
		$want    = array();
		foreach ( (array) $data['required'] as $post ) {
			$required = $map[ (int) $post ] ?? 0;
			if ( $required <= 0 || $required === $course ) {
				$this->finding( $c, 'prerequisite_not_imported', ImportObject::COURSE, $course, array( 'post' => (int) $post ) );
				continue;
			}
			$want[ $required ] = new Prerequisite( $course, $required, PrereqRule::COMPLETED, 100 );
		}
		foreach ( $current as $p ) {
			$want[ $p->requires_course_id ] ??= $p;
		}
		$prev = null !== $entry && is_array( $entry->prev ) ? $entry->prev : array(
			'set' => array_map(
				static fn( Prerequisite $p ): array => array( $p->requires_course_id, $p->rule->value, $p->min_percent ),
				$current
			),
		);
		Services::prerequisites()->set( $course, array_values( $want ), $c->actor );
		Services::prerequisite_repo()->forget();
		return new LmsWrite( ImportObject::PREREQUISITE, $course, LedgerMode::ADOPTED, $prev );
	}

	protected function unwrite( ImportContext $c, array $entries ): array {
		$done = array();
		foreach ( $entries as $entry ) {
			if ( null !== Services::course_repo()->get( $entry->object_id ) ) {
				$set = array();
				foreach ( (array) ( $entry->prev['set'] ?? array() ) as $p ) {
					$set[] = new Prerequisite( $entry->object_id, (int) $p[0], PrereqRule::tryFrom( (int) $p[1] ) ?? PrereqRule::COMPLETED, (int) $p[2] );
				}
				try {
					Services::prerequisites()->set( $entry->object_id, $set, $c->actor );
				} catch ( DomainError $e ) {
					unset( $e );
				}
			}
			$done[] = $entry->object_id;
		}
		Services::prerequisite_repo()->forget();
		return $done;
	}
}
