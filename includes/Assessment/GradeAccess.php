<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class GradeAccess {

	public const MAX_COURSES = 500;

	private array $memo = array();

	private array $orgs = array();

	private array $scopes = array();

	private ?\WeakMap $multi_orgs = null;

	public function multi_org_of( GradingScope $scope ): array {
		return null === $this->multi_orgs ? array() : ( $this->multi_orgs[ $scope ] ?? array() );
	}

	private static function multi_part( OrgScope $scope, array $orgs, array $units ): array {
		$out = array();
		foreach ( array_merge( $orgs, array_keys( $units ) ) as $org_id ) {
			if ( $scope->multi_org( (int) $org_id ) ) {
				$out[] = (int) $org_id;
			}
		}
		$out = array_values( array_unique( $out ) );
		sort( $out );
		return $out;
	}

	private static function steered_by( Attempt $a, int $org_id ): bool {
		if ( 0 === $a->org_id || $org_id === $a->org_id ) {
			return true;
		}
		global $wpdb;
		return (bool) Db::value(
			SqlPart::of( 'SELECT COUNT(*) FROM %i a WHERE a.id = %d AND ', Db::table( 'attempts' ), $a->id )->add( SteeredAttempts::predicate( 'a', (string) (int) $org_id ) )
		);
	}

	public function can_grade( int $grader_id, Attempt $a ): bool {
		if ( $grader_id <= 0 ) {
			return false;
		}
		$key = $grader_id . ':' . $a->id;
		if ( ! isset( $this->memo[ $key ] ) ) {
			$this->memo[ $key ] = $this->decide( $grader_id, $a );
		}
		return $this->memo[ $key ];
	}

	public function gradable( int $grader_id, array $attempts ): array {
		$out  = array();
		$left = array();
		$site = $grader_id > 0 && OrgScope::for_user( $grader_id )->is_site_wide();
		foreach ( $attempts as $a ) {
			$key = $grader_id . ':' . $a->id;
			if ( isset( $this->memo[ $key ] ) ) {
				$out[ $a->id ] = $this->memo[ $key ];
				continue;
			}
			if ( $grader_id <= 0 || ( ! $site && $grader_id === $a->user_id ) ) {
				$decision = false;
			} elseif ( $site || Users::can( $grader_id, 'rooster_lms_grade_course', $a->course_id ) ) {
				$decision = true;
			} else {
				$left[ $a->id ] = $a;
				continue;
			}
			$this->memo[ $key ] = $decision;
			$out[ $a->id ]      = $decision;
		}
		if ( array() === $left ) {
			return $out;
		}
		list( $orgs, $units, $multi ) = self::org_part( OrgScope::for_user( $grader_id ) );
		$condition                    = ( new GradingScope( false, $orgs, array(), $units, $multi ) )->orgs_sql( 'm' );
		$condition = $condition->is_empty() ? SqlPart::of( '' ) : $condition->add( SteeredAttempts::for_scope( 'a', 'm', self::multi_part( OrgScope::for_user( $grader_id ), $orgs, $units ) ) );
		$hits = array();
		if ( ! $condition->is_empty() ) {
			global $wpdb;
			$ids  = array_keys( $left );
			$hits = array_flip(
				array_map(
					'intval',
					Db::col(
						SqlPart::of(
							'SELECT a.id FROM %i a WHERE a.id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND EXISTS ( SELECT 1 FROM %i m JOIN %i g ON g.org_id = m.org_id AND g.user_id = m.user_id AND g.course_id = a.course_id AND g.revoked_at IS NULL WHERE m.user_id = a.user_id AND m.left_at IS NULL AND ',
							array_merge( array( Db::table( 'attempts' ) ), $ids, array( Db::table( 'org_members' ), Db::table( 'grants' ) ) )
						)->add( $condition )->add( ' )' )
					)
				)
			);
		}
		foreach ( $left as $id => $a ) {
			$this->memo[ $grader_id . ':' . $id ] = isset( $hits[ $id ] );
			$out[ $id ]                           = isset( $hits[ $id ] );
		}
		return $out;
	}

	private static function org_part( OrgScope $scope ): array {
		$units = array();
		$multi = array();
		foreach ( $scope->scoped_org_ids( OrgScope::GRADE_MASK ) as $org_id ) {
			$subtrees = $scope->unit_scope( $org_id, OrgScope::GRADE_MASK );
			if ( null !== $subtrees && array() !== $subtrees ) {
				$units[ $org_id ] = $subtrees;
				if ( $scope->multi_unit( $org_id ) ) {
					$multi[] = (int) $org_id;
				}
			}
		}
		return array( $scope->org_ids( MemberRole::MANAGER->value | MemberRole::INSTRUCTOR->value ), $units, $multi );
	}

	public function scope_for( int $user_id ): GradingScope {
		if ( isset( $this->scopes[ $user_id ] ) ) {
			return $this->scopes[ $user_id ];
		}
		if ( $user_id <= 0 ) {
			return new GradingScope( false, array(), array() );
		}
		$scope = OrgScope::for_user( $user_id );
		if ( $scope->is_site_wide() ) {
			$this->scopes[ $user_id ] = new GradingScope( true, array(), array() );
			return $this->scopes[ $user_id ];
		}
		list( $orgs, $units, $multi ) = self::org_part( $scope );
		$courses                      = Services::course_staff()->course_ids_of( $user_id );
		if ( \RoosterLMS\Core\InstructorCaps::can_without_staff( $user_id, 'edit_rooster_courses' ) ) {
			$active = Services::course_repo()->reportable_ids( self::MAX_COURSES );
			$posts  = array();
			foreach ( Services::course_repo()->get_many( $active ) as $course ) {
				$posts[ $course->id ] = $course->home_post_id;
			}
			if ( array() !== $posts ) {
				_prime_post_caches( array_values( $posts ), false, false );
			}
			foreach ( $posts as $course_id => $post_id ) {
				if ( Users::can( $user_id, 'edit_post', $post_id ) ) {
					$courses[] = $course_id;
				}
			}
		}
		$courses = array_values( array_unique( array_map( 'intval', $courses ) ) );
		sort( $courses );
		$this->scopes[ $user_id ] = new GradingScope( false, $orgs, array_slice( $courses, 0, self::MAX_COURSES ), $units, $multi );
		$m = self::multi_part( $scope, $orgs, $units );
		if ( array() !== $m ) {
			$this->multi_orgs                              = $this->multi_orgs ?? new \WeakMap();
			$this->multi_orgs[ $this->scopes[ $user_id ] ] = $m;
		}
		return $this->scopes[ $user_id ];
	}

	public function forget(): void {
		$this->memo       = array();
		$this->orgs       = array();
		$this->scopes     = array();
		$this->multi_orgs = null;
	}

	private function decide( int $grader_id, Attempt $a ): bool {
		$scope = OrgScope::for_user( $grader_id );
		if ( $scope->is_site_wide() ) {
			return true;
		}
		if ( $grader_id === $a->user_id ) {
			return false;
		}
		if ( Users::can( $grader_id, 'rooster_lms_grade_course', $a->course_id ) ) {
			return true;
		}
		foreach ( $this->granting_orgs( $a->user_id, $a->course_id ) as $org_id => $unit_id ) {
			$subtrees = $scope->unit_scope( $org_id, OrgScope::GRADE_MASK );
			if ( null !== $subtrees && array() !== $subtrees ) {
				$placed = $scope->multi_unit( $org_id ) ? Services::placement_repo()->units_of( $org_id, $a->user_id ) : array( $unit_id );
				foreach ( $placed as $unit ) {
					if ( $unit > 0 && ( $scope->roles_at( $org_id, $unit ) & OrgScope::GRADE_MASK ) !== 0 && ( ! $scope->multi_org( $org_id ) || self::steered_by( $a, $org_id ) ) ) {
						return true;
					}
				}
				continue;
			}
			if ( Users::can( $grader_id, 'rooster_lms_grade_org', $org_id ) && ( ! $scope->multi_org( $org_id ) || self::steered_by( $a, $org_id ) ) ) {
				return true;
			}
		}
		return false;
	}

	private function granting_orgs( int $user_id, int $course_id ): array {
		$key = $user_id . ':' . $course_id;
		if ( ! isset( $this->orgs[ $key ] ) ) {
			$this->orgs[ $key ] = array();
			$rows               = Db::rows(

					'SELECT DISTINCT m.org_id, COALESCE(m.location_id, 0) AS unit_id FROM %i m JOIN %i g ON g.org_id = m.org_id AND g.user_id = m.user_id AND g.course_id = %d AND g.revoked_at IS NULL WHERE m.user_id = %d AND m.left_at IS NULL ORDER BY m.org_id',
					Db::table( 'org_members' ),
					Db::table( 'grants' ),
					$course_id,
					$user_id

			);
			foreach ( $rows as $row ) {
				$this->orgs[ $key ][ (int) $row['org_id'] ] = (int) $row['unit_id'];
			}
		}
		return $this->orgs[ $key ];
	}
}
