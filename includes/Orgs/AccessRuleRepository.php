<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Data\Db;

defined( 'ABSPATH' ) || exit;

final class AccessRuleRepository {

	private array $templates = array();

	public function rules_page( int $template_id, int $after_course = 0, int $limit = 50 ): array {
		$courses = array_map(
			'intval',
			Db::col( 'SELECT DISTINCT course_id FROM %i WHERE template_id = %d AND course_id > %d ORDER BY course_id LIMIT %d', Db::table( 'access_rules' ), $template_id, max( 0, $after_course ), max( 1, min( 50, $limit ) ) )
		);
		$out     = array_fill_keys( $courses, array() );
		if ( array() === $courses ) {
			return $out;
		}
		$rows = Db::rows(

				'SELECT job_role_id, course_id, item_id FROM %i WHERE template_id = %d AND course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ') ORDER BY course_id, job_role_id, item_id',
				array_merge( array( Db::table( 'access_rules' ), $template_id ), $courses )

		);
		foreach ( $rows as $row ) {
			$out[ (int) $row['course_id'] ][] = new AccessRule( (int) $row['job_role_id'], (int) $row['course_id'], (int) $row['item_id'] );
		}
		return $out;
	}

	public function for_job_role( int $template_id, int $job_role_id ): array {
		$out  = array();
		$rows = Db::rows( 'SELECT course_id, item_id FROM %i WHERE template_id = %d AND job_role_id = %d ORDER BY course_id, item_id', Db::table( 'access_rules' ), $template_id, $job_role_id );
		foreach ( $rows as $row ) {
			$out[ (int) $row['course_id'] ][] = (int) $row['item_id'];
		}
		return $out;
	}

	public function all_rules( int $template_id ): array {
		$out = array();
		foreach ( Db::rows( 'SELECT job_role_id, course_id, item_id FROM %i WHERE template_id = %d ORDER BY job_role_id, course_id, item_id', Db::table( 'access_rules' ), $template_id ) as $row ) {
			$out[] = new AccessRule( (int) $row['job_role_id'], (int) $row['course_id'], (int) $row['item_id'] );
		}
		return $out;
	}

	public function templates( int $org_id ): array {
		$out = array();
		foreach ( Db::rows( 'SELECT * FROM %i WHERE org_id = %d ORDER BY name, id', Db::table( 'access_templates' ), max( 0, $org_id ) ) as $row ) {
			$template                         = AccessTemplate::from_row( $row );
			$this->templates[ $template->id ] = $template;
			$out[]                            = $template;
		}
		return $out;
	}

	public function template( int $template_id ): ?AccessTemplate {
		if ( ! array_key_exists( $template_id, $this->templates ) ) {
			$row                             = $template_id > 0 ? Db::row( 'SELECT * FROM %i WHERE id = %d', Db::table( 'access_templates' ), $template_id ) : null;
			$this->templates[ $template_id ] = null === $row ? null : AccessTemplate::from_row( $row );
		}
		return $this->templates[ $template_id ];
	}

	public function courses_of_roles( int $template_id, array $job_role_ids ): array {
		$job_role_ids = CourseRepository::ids( $job_role_ids );
		$out          = array_fill_keys( $job_role_ids, array() );
		if ( array() === $job_role_ids ) {
			return $out;
		}
		$rows = Db::rows(

				'SELECT DISTINCT job_role_id, course_id FROM %i WHERE template_id = %d AND job_role_id IN (' . implode( ',', array_fill( 0, count( $job_role_ids ), '%d' ) ) . ') ORDER BY job_role_id, course_id',
				array_merge( array( Db::table( 'access_rules' ), $template_id ), $job_role_ids )

		);
		foreach ( $rows as $row ) {
			$out[ (int) $row['job_role_id'] ][] = (int) $row['course_id'];
		}
		return $out;
	}

	public function forget(): void {
		$this->templates = array();
	}
}
