<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class AudienceRepository {

	private ?array $audiences = null;

	public function all( bool $include_archived = true ): array {
		$all = array_values( $this->load() );
		return $include_archived ? $all : array_values( array_filter( $all, static fn( Audience $a ): bool => $a->is_active() ) );
	}

	public function get_many( array $ids ): array {
		$all = $this->load();
		$out = array();
		foreach ( CourseRepository::ids( $ids ) as $id ) {
			if ( isset( $all[ $id ] ) ) {
				$out[ $id ] = $all[ $id ];
			}
		}
		return $out;
	}

	public function names( array $ids, string $lang = '' ): array {
		$out = array();
		foreach ( $this->get_many( $ids ) as $id => $audience ) {
			$out[ $id ] = $audience->name;
		}
		return '' === $lang ? $out : Services::strings()->translate_many( TextObject::AUDIENCE, $out, $lang );
	}

	public function for_courses( array $course_ids ): array {
		$course_ids = CourseRepository::ids( $course_ids );
		$out        = array_fill_keys( $course_ids, array() );
		if ( array() === $course_ids ) {
			return $out;
		}
		$rows = Db::rows(

				'SELECT course_id, audience_id FROM %i WHERE course_id IN (' . implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) . ') ORDER BY course_id, audience_id',
				array_merge( array( Db::table( 'course_audiences' ) ), $course_ids )

		);
		foreach ( $rows as $row ) {
			$out[ (int) $row['course_id'] ][] = (int) $row['audience_id'];
		}
		return $out;
	}

	public function courses_for_job_role( int $org_id, int $job_role_id, bool $lock = false ): array {
		if ( $org_id <= 0 || $job_role_id <= 0 ) {
			return array();
		}
		global $wpdb;
		$sql = SqlPart::of(
			'SELECT DISTINCT ca.course_id FROM %i ajr
			JOIN %i ca ON ca.audience_id = ajr.audience_id
			JOIN %i oc ON oc.org_id = %d AND oc.course_id = ca.course_id
			JOIN %i c ON c.id = ca.course_id AND c.state = %d
			WHERE ajr.job_role_id = %d ORDER BY ca.course_id',
			Db::table( 'audience_job_roles' ),
			Db::table( 'course_audiences' ),
			Db::table( 'org_catalogue' ),
			$org_id,
			Db::table( 'courses' ),
			ObjectState::ACTIVE->value,
			$job_role_id
		);
		return array_map( 'intval', Db::col( $sql->add( ( $lock ? ' LOCK IN SHARE MODE' : '' ) ) ) );
	}

	public function forget(): void {
		$this->audiences = null;
	}

	private function load(): array {
		if ( null !== $this->audiences ) {
			return $this->audiences;
		}
		$roles = array();
		foreach ( Db::rows( 'SELECT audience_id, job_role_id FROM %i ORDER BY audience_id, job_role_id', Db::table( 'audience_job_roles' ) ) as $row ) {
			$roles[ (int) $row['audience_id'] ][] = (int) $row['job_role_id'];
		}
		$this->audiences = array();
		foreach ( Db::rows( 'SELECT * FROM %i ORDER BY position, id', Db::table( 'audiences' ) ) as $row ) {
			$id                     = (int) $row['id'];
			$this->audiences[ $id ] = new Audience( $id, (string) $row['slug'], (string) $row['name'], (int) $row['position'], $roles[ $id ] ?? array(), (int) ( $row['state'] ?? Audience::ACTIVE ) );
		}
		return $this->audiences;
	}
}
