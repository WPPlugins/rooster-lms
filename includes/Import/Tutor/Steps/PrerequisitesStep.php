<?php

namespace RoosterLMS\Import\Tutor\Steps;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PrereqRule;
use RoosterLMS\Content\Prerequisite;
use RoosterLMS\Content\PrerequisiteService;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Tutor\Reader;
use RoosterLMS\Import\Tutor\Schema;
use RoosterLMS\Ledger\EventSource;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class PrerequisitesStep extends TutorStep {

	public function key(): string {
		return 'prerequisites';
	}

	protected function source_type(): string {
		return 'prerequisites';
	}

	protected function object_type(): ImportObject {
		return ImportObject::PREREQUISITE;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$groups = Reader::course_groups( $c->options );
		$ids    = array();
		foreach ( $groups as $group ) {
			$ids = array_merge( $ids, $group->ids() );
		}
		$meta = RawReader::post_meta( $ids, array( Schema::M_PREREQUISITES ) );
		$out  = array();
		foreach ( $groups as $group ) {
			if ( $group->home <= self::after_id( $after ) ) {
				continue;
			}
			$posts = array();
			foreach ( $group->ids() as $id ) {
				$raw = $meta[ $id ][ Schema::M_PREREQUISITES ] ?? array();
				foreach ( is_array( $raw ) ? $raw : ( is_numeric( $raw ) ? array( $raw ) : array() ) as $post ) {
					if ( RawReader::int( $post ) > 0 && ! in_array( RawReader::int( $post ), $group->ids(), true ) ) {
						$posts[] = RawReader::int( $post );
					}
				}
			}
			if ( array() === $posts ) {
				continue;
			}
			$out[ $group->home ] = array( 'posts' => RawReader::ids( $posts ) );
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$course = (int) ( Reader::objects( ObjectType::COURSE, array( (int) $key ) )[ (int) $key ] ?? 0 );
		if ( $course <= 0 ) {
			return null;
		}
		$map      = Reader::objects( ObjectType::COURSE, (array) $data['posts'] );
		$required = array();
		foreach ( (array) $data['posts'] as $post ) {
			if ( isset( $map[ $post ] ) ) {
				$required[] = $map[ $post ];
			} else {
				$this->finding( $c, 'prerequisite_unmapped', ImportObject::COURSE, $course, array( 'post' => $post ) );
			}
		}
		$required = array_slice( array_values( array_unique( array_diff( $required, array( $course ) ) ) ), 0, PrerequisiteService::MAX );
		if ( array() === $required ) {
			return null;
		}
		$prev = $entry?->prev;
		if ( null === $prev ) {
			$prev = array( 'set' => array() );
			foreach ( Db::rows( 'SELECT requires_course_id, rule, min_percent FROM %i WHERE course_id = %d ORDER BY requires_course_id', Db::table( 'course_prereqs' ), $course ) as $row ) {
				$prev['set'][] = array( (int) $row['requires_course_id'], (int) $row['rule'], (int) $row['min_percent'] );
			}
		}
		Services::prerequisites()->set( $course, array_map( static fn( int $id ): Prerequisite => new Prerequisite( $course, $id, PrereqRule::COMPLETED, 100 ), $required ), $c->actor );
		return new LmsWrite( ImportObject::PREREQUISITE, $course, LedgerMode::ADOPTED, $prev );
	}

	protected function unwrite( ImportContext $c, array $entries ): array {
		global $wpdb;
		$since = (string) ( $c->run->started_at ?? '1970-01-01 00:00:00' );
		foreach ( $entries as $entry ) {
			$course = $entry->object_id;
			Db::query( 'DELETE FROM %i WHERE course_id = %d', Db::table( 'course_prereqs' ), $course );
			$values = array();
			foreach ( (array) ( $entry->prev['set'] ?? array() ) as $row ) {
				if ( is_array( $row ) && (int) ( $row[0] ?? 0 ) > 0 ) {
					$values[] = SqlPart::of( '(%d, %d, %d, %d, %s)', $course, (int) $row[0], (int) ( $row[1] ?? 1 ), (int) ( $row[2] ?? 100 ), \RoosterLMS\Data\Transaction::now() );
				}
			}
			if ( array() !== $values ) {
				Db::query( SqlPart::of( 'INSERT IGNORE INTO %i (course_id, requires_course_id, rule, min_percent, created_at) VALUES ', Db::table( 'course_prereqs' ) )->add( SqlPart::join( ', ', $values ) ) );
			}
			Db::query( 'UPDATE %i SET prereq_count = %d WHERE id = %d', Db::table( 'courses' ), count( $values ), $course );
			Db::query( 'DELETE FROM %i WHERE course_id = %d AND verb = %d AND source = %d AND recorded_at >= %s', Db::table( 'events' ), $course, Verb::PREREQUISITES_CHANGED->value, EventSource::IMPORT->value, $since );
		}
		Services::course_repo()->forget();
		Services::prerequisite_repo()->forget();
		Services::gate()->forget();
		return self::object_ids( $entries );
	}
}
