<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Content\ObjectState;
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

final class CatalogueService {

	public function add( int $org_id, array $course_ids, Actor $actor ): int {
		$course_ids = CourseRepository::ids( $course_ids );
		sort( $course_ids );
		return (int) Transaction::run(
			function () use ( $org_id, $course_ids, $actor ): int {
				global $wpdb;
				Authorize::org_write( $actor, $org_id );
				$this->lock_org( $org_id );
				if ( array() === $course_ids ) {
					return 0;
				}
				$present = array_map( 'intval', Db::col( 'SELECT course_id FROM %i WHERE org_id = %d AND course_id IN (' . implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) . ') ORDER BY course_id FOR UPDATE', array_merge( array( Db::table( 'org_catalogue' ), $org_id ), $course_ids ) ) );
				$states  = array();
				foreach ( Db::rows( 'SELECT id, state FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) . ') ORDER BY id LOCK IN SHARE MODE', array_merge( array( Db::table( 'courses' ) ), $course_ids ) ) as $row ) {
					$states[ (int) $row['id'] ] = (int) $row['state'];
				}
				foreach ( $course_ids as $id ) {
					if ( ! isset( $states[ $id ] ) ) {
						DomainError::raise( ErrorCode::NOT_FOUND, array( 'course_id' => $id ) );
					}
					if ( ObjectState::ACTIVE->value !== $states[ $id ] ) {
						DomainError::raise( ErrorCode::COURSE_NOT_ACTIVE, array( 'course_id' => $id ) );
					}
				}
				$missing = array_values( array_diff( $course_ids, $present ) );
				if ( array() === $missing ) {
					return 0;
				}
				$now    = Transaction::now();
				$values = array();
				$events = array();
				foreach ( $missing as $id ) {
					$values[] = SqlPart::of( '(%d, %d, %s, %d)', $org_id, $id, $now, $actor->user_id );
					$events[] = new Event( Verb::CATALOGUE_ADDED, $actor, 0, $id, 0, $org_id );
				}
				Db::query( SqlPart::of( 'INSERT INTO %i (org_id, course_id, added_at, added_by) VALUES ', Db::table( 'org_catalogue' ) )->add( SqlPart::join( ', ', $values ) ) );
				( new EventWriter() )->record( ...$events );
				Services::catalogue_repo()->forget();
				Services::gate()->forget();
				Services::visibility()->forget();
				Services::visibility()->bump( true );
				return count( $missing );
			}
		);
	}

	public function remove( int $org_id, array $course_ids, Actor $actor ): int {
		$course_ids = CourseRepository::ids( $course_ids );
		sort( $course_ids );
		return (int) Transaction::run(
			function () use ( $org_id, $course_ids, $actor ): int {
			Authorize::org_write( $actor, $org_id );
				$this->lock_org( $org_id );
				if ( array() === $course_ids ) {
					return 0;
				}
				$present = array_map( 'intval', Db::col( 'SELECT course_id FROM %i WHERE org_id = %d AND course_id IN (' . implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) . ') ORDER BY course_id FOR UPDATE', array_merge( array( Db::table( 'org_catalogue' ), $org_id ), $course_ids ) ) );
				if ( array() === $present ) {
					return 0;
				}
				Db::query( 'DELETE FROM %i WHERE org_id = %d AND course_id IN (' . implode( ',', array_fill( 0, count( $present ), '%d' ) ) . ')', array_merge( array( Db::table( 'org_catalogue' ), $org_id ), $present ) );
				$events = array();
				foreach ( $present as $id ) {
					$events[] = new Event( Verb::CATALOGUE_REMOVED, $actor, 0, $id, 0, $org_id );
				}
				( new EventWriter() )->record( ...$events );
				Services::catalogue_repo()->forget();
				Services::gate()->forget();
				Services::visibility()->forget();
				Services::visibility()->bump( true );
				return count( $present );
			}
		);
	}

	public function add_category( int $org_id, int $category_id, bool $subtree, Actor $actor ): int {
		Authorize::site_admin( $actor );
		$category = Services::category_repo()->get( $category_id );
		if ( null === $category || \RoosterLMS\Categories\CategoryTaxonomy::COURSE !== $category->taxonomy ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$ids = $subtree ? Services::category_repo()->subtree_ids( $category_id ) : array( $category_id );
		if ( array() === $ids ) {
			return 0;
		}
		$courses = array_map(
			'intval',
			Db::col(

					'SELECT DISTINCT co.object_id FROM %i co JOIN %i c ON c.id = co.object_id AND c.state = %d
					WHERE co.category_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND co.object_type = %d ORDER BY co.object_id /* outside-tx */',
					array_merge( array( Db::table( 'category_objects' ), Db::table( 'courses' ), ObjectState::ACTIVE->value ), $ids, array( \RoosterLMS\Content\ObjectType::COURSE->value ) )

			)
		);
		return array() === $courses ? 0 : $this->add( $org_id, $courses, $actor );
	}

	private function lock_org( int $org_id ): void {
		$org = Db::row( 'SELECT status FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'orgs' ), $org_id );
		if ( null === $org || OrgStatus::DELETED->value === (int) $org['status'] ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( OrgStatus::ACTIVE->value !== (int) $org['status'] ) {
			DomainError::raise( ErrorCode::ORG_NOT_ACTIVE );
		}
	}
}
