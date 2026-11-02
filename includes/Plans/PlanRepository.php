<?php

namespace RoosterLMS\Plans;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;

defined( 'ABSPATH' ) || exit;

final class PlanRepository {

	private array $memo = array();

	private array $courses = array();

	private array $langs = array();

	public function get( int $id ): ?Plan {
		return $this->get_many( array( $id ) )[ $id ] ?? null;
	}

	public function get_many( array $ids ): array {
		$ids  = CourseRepository::ids( $ids );
		$miss = array_values( array_filter( $ids, fn( int $id ): bool => ! array_key_exists( $id, $this->memo ) ) );
		if ( array() !== $miss ) {
			foreach ( $miss as $id ) {
				$this->memo[ $id ] = null;
			}
			foreach ( Db::rows( 'SELECT * FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ')', array_merge( array( Db::table( 'plans' ) ), $miss ) ) as $row ) {
				$plan                    = Plan::from_row( $row );
				$this->memo[ $plan->id ] = $plan;
			}
		}
		$out = array();
		foreach ( $ids as $id ) {
			if ( null !== ( $this->memo[ $id ] ?? null ) ) {
				$out[ $id ] = $this->memo[ $id ];
			}
		}
		return $out;
	}

	public function list( array $statuses = array( PlanStatus::ACTIVE ), ?PlanKind $kind = null, array $ids = array() ): array {
		global $wpdb;
		$values = array_map( static fn( PlanStatus $s ): int => $s->value, $statuses );
		if ( array() === $values ) {
			return array();
		}
		$sql = SqlPart::of( 'SELECT * FROM %i WHERE status IN (' . implode( ',', array_fill( 0, count( $values ), '%d' ) ) . ')', array_merge( array( Db::table( 'plans' ) ), $values ) );
		if ( null !== $kind ) {
			$sql = $sql->add( SqlPart::of( ' AND kind = %d', $kind->value ) );
		}
		$sql = $sql->add( SqlPart::and_in( 'id', CourseRepository::ids( $ids ) ) );
		$out  = array();
		foreach ( Db::rows( $sql->add( ' ORDER BY sort, id' ) ) as $row ) {
			$plan                    = Plan::from_row( $row );
			$this->memo[ $plan->id ] = $plan;
			$out[]                   = $plan;
		}
		return $out;
	}

	public function id_for_post( int $post_id ): int {
		return (int) Db::value( 'SELECT object_id FROM %i WHERE post_id = %d AND object_type = %d', Db::table( 'object_posts' ), $post_id, ObjectType::PLAN->value );
	}

	public function posts( array $plan_ids, string $lang = '' ): array {
		$plan_ids = CourseRepository::ids( $plan_ids );
		if ( array() === $plan_ids ) {
			return array();
		}
		$lang = '' !== $lang ? $lang : Language::site_language();
		$out = array();
		foreach ( $plan_ids as $id ) {
			$this->langs[ $id ] = array();
		}
		foreach ( Db::rows( 'SELECT object_id, post_id, lang FROM %i WHERE object_type = %d AND object_id IN (' . implode( ',', array_fill( 0, count( $plan_ids ), '%d' ) ) . ') ORDER BY object_id, post_id', array_merge( array( Db::table( 'object_posts' ), ObjectType::PLAN->value ), $plan_ids ) ) as $row ) {
			$plan = (int) $row['object_id'];
			$this->langs[ $plan ][ (string) $row['lang'] ] = true;
			if ( (string) $row['lang'] === $lang || ! isset( $out[ $plan ] ) ) {
				$out[ $plan ] = (int) $row['post_id'];
			}
		}
		foreach ( $this->get_many( $plan_ids ) as $plan ) {
			if ( ! isset( $out[ $plan->id ] ) && $plan->home_post_id > 0 ) {
				$out[ $plan->id ] = $plan->home_post_id;
			}
		}
		return $out;
	}

	public function post_languages( int $plan_id ): array {
		return array_map( 'strval', array_keys( $this->langs[ $plan_id ] ?? array() ) );
	}

	public function courses( int $plan_id ): array {
		if ( ! isset( $this->courses[ $plan_id ] ) ) {
			$out = array(
				'courses'    => array(),
				'categories' => array(),
			);
			foreach ( Db::rows( 'SELECT course_id, category_id FROM %i WHERE plan_id = %d ORDER BY course_id, category_id', Db::table( 'plan_courses' ), $plan_id ) as $row ) {
				if ( (int) $row['course_id'] > 0 ) {
					$out['courses'][] = (int) $row['course_id'];
				} elseif ( (int) $row['category_id'] > 0 ) {
					$out['categories'][] = (int) $row['category_id'];
				}
			}
			$this->courses[ $plan_id ] = $out;
		}
		return $this->courses[ $plan_id ];
	}

	public function course_ids( int $plan_id ): array {
		$plan = $this->get( $plan_id );
		if ( null === $plan ) {
			return array();
		}
		$set = $this->courses( $plan_id );
		$ids = $set['courses'];
		if ( array() !== $set['categories'] ) {
			$cats = array();
			foreach ( $set['categories'] as $category_id ) {
				$cats = array_merge( $cats, Services::category_repo()->subtree_ids( $category_id ) );
			}
			if ( array() !== $cats ) {
				$ids = array_merge(
					$ids,
					array_map(
						'intval',
						Db::col(

								'SELECT DISTINCT co.object_id FROM %i co JOIN %i c ON c.id = co.object_id AND c.state = %d WHERE co.category_id IN (' . implode( ',', array_fill( 0, count( $cats ), '%d' ) ) . ') AND co.object_type = %d ORDER BY co.object_id',
								array_merge( array( Db::table( 'category_objects' ), Db::table( 'courses' ), ObjectState::ACTIVE->value ), array_values( array_unique( $cats ) ), array( ObjectType::COURSE->value ) )

						)
					)
				);
			}
		}
		if ( PlanKind::ORGANISATION === $plan->kind && $plan->access_template_id > 0 ) {
			foreach ( Services::access_rule_repo()->all_rules( $plan->access_template_id ) as $rule ) {
				$ids[] = $rule->course_id;
			}
		}
		$ids = array_keys( Services::course_repo()->get_many( array_values( array_unique( $ids ) ) ) );
		sort( $ids );
		return $ids;
	}

	public function assignment( int $id ): ?PlanAssignment {
		$row = Db::row( 'SELECT * FROM %i WHERE id = %d', Db::table( 'plan_assignments' ), $id );
		return null === $row ? null : PlanAssignment::from_row( $row );
	}

	public function open_for_org( int $org_id ): ?PlanAssignment {
		$row = Db::row( 'SELECT * FROM %i WHERE org_id = %d AND open_slot = 1 ORDER BY id DESC LIMIT 1', Db::table( 'plan_assignments' ), $org_id );
		return null === $row ? null : PlanAssignment::from_row( $row );
	}

	public function open_for_user( int $user_id ): array {
		return array_map( array( PlanAssignment::class, 'from_row' ), Db::rows( 'SELECT * FROM %i WHERE user_id = %d AND open_slot = 1 ORDER BY id', Db::table( 'plan_assignments' ), $user_id ) );
	}

	public function history( int $org_id, int $user_id = 0 ): array {
		global $wpdb;
		$sql = $org_id > 0
			? SqlPart::of( 'SELECT * FROM %i WHERE org_id = %d ORDER BY id DESC LIMIT 100', Db::table( 'plan_assignments' ), $org_id )
			: SqlPart::of( 'SELECT * FROM %i WHERE user_id = %d AND org_id = 0 ORDER BY id DESC LIMIT 100', Db::table( 'plan_assignments' ), $user_id );
		return array_map( array( PlanAssignment::class, 'from_row' ), Db::rows( $sql ) );
	}

	public function by_source_ref( string $ref ): array {
		if ( '' === $ref ) {
			return array();
		}
		return array_map( array( PlanAssignment::class, 'from_row' ), Db::rows( 'SELECT * FROM %i WHERE source_ref = %s ORDER BY id DESC LIMIT 100', Db::table( 'plan_assignments' ), $ref ) );
	}

	public function open_counts( array $plan_ids ): array {
		$plan_ids = CourseRepository::ids( $plan_ids );
		$out      = array_fill_keys( $plan_ids, 0 );
		if ( array() === $plan_ids ) {
			return $out;
		}
		foreach ( Db::rows( 'SELECT plan_id, COUNT(*) AS n FROM %i WHERE plan_id IN (' . implode( ',', array_fill( 0, count( $plan_ids ), '%d' ) ) . ') AND open_slot = 1 GROUP BY plan_id', array_merge( array( Db::table( 'plan_assignments' ) ), $plan_ids ) ) as $row ) {
			$out[ (int) $row['plan_id'] ] = (int) $row['n'];
		}
		return $out;
	}

	public function seats_in_use( int $org_id ): int {
		return (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE org_id = %d AND left_at IS NULL AND ( roles & %d ) <> 0', Db::table( 'org_members' ), $org_id, \RoosterLMS\Orgs\MemberRole::LEARNER->value );
	}

	public function forget(): void {
		$this->memo    = array();
		$this->courses = array();
	}
}
