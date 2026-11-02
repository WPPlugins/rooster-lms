<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class JobRoleRepository {

	private ?array $registry = null;

	private array $org_sets = array();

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

	public function all( bool $archived = false ): array {
		$out = array();
		foreach ( $this->load() as $role ) {
			if ( $archived || $role->is_active() ) {
				$out[] = $role;
			}
		}
		return $out;
	}

	public function for_org( int $org_id ): array {
		$all = $this->load();
		$out = array();
		foreach ( $this->org_ids( $org_id ) as $id ) {
			if ( isset( $all[ $id ] ) && $all[ $id ]->is_active() ) {
				$out[] = $all[ $id ];
			}
		}
		return $out;
	}

	public function org_ids( int $org_id ): array {
		if ( ! isset( $this->org_sets[ $org_id ] ) ) {
			$ids   = array_map( 'intval', Db::col( 'SELECT job_role_id FROM %i WHERE org_id = %d', Db::table( 'org_job_roles' ), $org_id ) );
			$order = array_flip( array_keys( $this->load() ) );
			usort( $ids, static fn( int $a, int $b ): int => array( $order[ $a ] ?? PHP_INT_MAX, $a ) <=> array( $order[ $b ] ?? PHP_INT_MAX, $b ) );
			$this->org_sets[ $org_id ] = $ids;
		}
		return $this->org_sets[ $org_id ];
	}

	public function find_by_slug( string $slug ): ?JobRole {
		foreach ( $this->load() as $role ) {
			if ( $role->slug === $slug ) {
				return $role;
			}
		}
		return null;
	}

	public function names( array $ids, string $lang = '' ): array {
		$out = array();
		foreach ( $this->get_many( $ids ) as $id => $role ) {
			$out[ $id ] = $role->name;
		}
		return '' === $lang ? $out : Services::strings()->translate_many( TextObject::JOB_ROLE, $out, $lang );
	}

	public function forget(): void {
		$this->registry = null;
		$this->org_sets = array();
	}

	private function load(): array {
		if ( null === $this->registry ) {
			$this->registry = array();
			foreach ( Db::rows( 'SELECT * FROM %i ORDER BY position, id', Db::table( 'job_roles' ) ) as $row ) {
				$role                        = JobRole::from_row( $row );
				$this->registry[ $role->id ] = $role;
			}
		}
		return $this->registry;
	}
}
