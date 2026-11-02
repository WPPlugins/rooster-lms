<?php

namespace RoosterLMS\Content;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class PrerequisiteService {

	public const MAX = 50;

	public function set( int $course_id, array $prereqs, Actor $actor ): bool {
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		Authorize::edit_post( $actor, $course->home_post_id );
		$want = array();
		foreach ( $prereqs as $p ) {
			if ( ! $p instanceof Prerequisite ) {
				DomainError::raise( ErrorCode::INVALID );
			}
			if ( $p->requires_course_id === $course_id ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'self' ) );
			}
			$min                            = PrereqRule::PERCENT === $p->rule ? max( 1, min( 100, $p->min_percent ) ) : 100;
			$want[ $p->requires_course_id ] = new Prerequisite( $course_id, $p->requires_course_id, $p->rule, $min );
		}
		if ( count( $want ) > self::MAX ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'too_many' ) );
		}
		$known = Services::course_repo()->get_many( array_keys( $want ) );
		foreach ( array_keys( $want ) as $required ) {
			if ( ! isset( $known[ $required ] ) ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason'    => 'not_found',
						'course_id' => $required,
					)
				);
			}
		}
		ksort( $want );
		$changed = (bool) Transaction::run(
			function () use ( $course_id, $want, $actor ): bool {
				global $wpdb;
				if ( null === Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'courses' ), $course_id ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$have = array();
				foreach ( Db::rows( 'SELECT course_id, requires_course_id, rule, min_percent FROM %i WHERE course_id = %d ORDER BY requires_course_id FOR UPDATE', Db::table( 'course_prereqs' ), $course_id ) as $row ) {
					$p                              = Prerequisite::from_row( $row );
					$have[ $p->requires_course_id ] = $p;
				}
				$same = count( $have ) === count( $want );
				foreach ( $want as $required => $p ) {
					$old  = $have[ $required ] ?? null;
					$same = $same && null !== $old && $old->rule === $p->rule && $old->min_percent === $p->min_percent;
				}
				if ( $same ) {
					return false;
				}
				$this->assert_no_cycle( $course_id, array_keys( $want ) );
				$now = Transaction::now();
				foreach ( array_diff( array_keys( $have ), array_keys( $want ) ) as $gone ) {
					Db::query( 'DELETE FROM %i WHERE course_id = %d AND requires_course_id = %d', Db::table( 'course_prereqs' ), $course_id, (int) $gone );
				}
				$values = array();
				foreach ( $want as $required => $p ) {
					$old = $have[ $required ] ?? null;
					if ( null !== $old && $old->rule === $p->rule && $old->min_percent === $p->min_percent ) {
						continue;
					}
					$values[] = SqlPart::of( '(%d, %d, %d, %d, %s)', $course_id, $required, $p->rule->value, $p->min_percent, $now );
				}
				if ( array() !== $values ) {
					Db::query(
						SqlPart::of( 'INSERT INTO %i (course_id, requires_course_id, rule, min_percent, created_at) VALUES ', Db::table( 'course_prereqs' ) )->add( SqlPart::join( ', ', $values )->add( ' ON DUPLICATE KEY UPDATE rule = VALUES(rule), min_percent = VALUES(min_percent)' ) )
					);
				}
				Db::query( 'UPDATE %i SET prereq_count = %d, updated_at = %s WHERE id = %d', Db::table( 'courses' ), count( $want ), $now, $course_id );
				( new EventWriter() )->record( new Event( Verb::PREREQUISITES_CHANGED, $actor, 0, $course_id, 0, 0, 0, (float) count( $want ) ) );
				return true;
			}
		);
		if ( $changed ) {
			Services::course_repo()->forget( array( $course_id ) );
			Services::prerequisite_repo()->forget();
			Services::gate()->forget();
		}
		return $changed;
	}

	private function assert_no_cycle( int $course_id, array $required ): void {
		$seen    = array();
		$queue   = array_values( $required );
		$visited = 0;
		while ( array() !== $queue && $visited < 2000 ) {
			$batch = array();
			foreach ( $queue as $id ) {
				if ( $id === $course_id ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'cycle' ) );
				}
				if ( ! isset( $seen[ $id ] ) ) {
					$seen[ $id ] = true;
					$batch[]     = $id;
					++$visited;
				}
			}
			if ( array() === $batch ) {
				break;
			}
			$queue = array_map(
				'intval',
				Db::col(

						'SELECT requires_course_id FROM %i WHERE course_id IN (' . implode( ',', array_fill( 0, count( $batch ), '%d' ) ) . ') ORDER BY course_id, requires_course_id LOCK IN SHARE MODE',
						array_merge( array( Db::table( 'course_prereqs' ) ), $batch )

				)
			);
		}
	}
}
