<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Content\Item;
use RoosterLMS\Content\UnlockRule;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\Cohort;
use RoosterLMS\Orgs\CohortKind;

defined( 'ABSPATH' ) || exit;

final class PolicyResolver {

	private array $memo = array();

	private array $scopes = array();

	public static function built_in(): PolicyValues {
		return new PolicyValues( Delivery::ALL, false, true, null, 100, Disclosure::AFTER_ATTEMPT, ReviewMode::ANSWERS, 0, false, new AssessmentWindow(), SealedProgress::CONTINUE, array_filter( PolicyValues::extra_defaults(), static fn( $v ): bool => null !== $v ) );
	}

	public function for_learner( int $user_id, int $item_id ): EffectivePolicy {
		$key = $user_id . ':' . $item_id;
		if ( isset( $this->memo[ $key ] ) ) {
			return $this->memo[ $key ];
		}
		$item = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		if ( null === $item || $user_id <= 0 ) {
			return $this->for_scope( $item_id, 0, 0 );
		}
		$org_id = 0;
		foreach ( Services::member_repo()->current_for_users( array( $user_id ) )[ $user_id ] ?? array() as $membership ) {
			$org_id = $membership->org_id;
			break;
		}
		if ( count( Services::member_repo()->memberships_of( $user_id ) ) > 1 ) {
			$org_id = Services::steering()->org_for( $user_id, $item->course_id );
		}
		global $wpdb;
		$policies = PolicyRepository::any();
		if ( $policies ) {
			$sql = SqlPart::of(
				'SELECT g.org_id AS g_org, g.cohort_id AS g_cohort, c.id AS c_id, c.org_id AS c_org, c.course_id AS c_course, c.name AS c_name, c.starts_at AS c_starts, c.ends_at AS c_ends, c.state AS c_state, c.kind AS c_kind, c.unit_id AS c_unit, c.programme_id AS c_programme, pp.time_factor, p.item_id AS p_item, p.org_id AS p_org, p.cohort_id AS p_cohort, p.policy, p.locks FROM (SELECT 1 AS one) x LEFT JOIN %i g ON g.user_id = %d AND g.course_id = %d AND g.org_id IN (0, %d) AND g.revoked_at IS NULL LEFT JOIN %i c ON c.id = g.cohort_id AND c.state = %d AND ( c.course_id = %d OR c.kind = %d ) LEFT JOIN %i pp ON pp.user_id = %d LEFT JOIN %i p ON p.item_id IN (0, %d) AND p.org_id IN (0, g.org_id) AND p.cohort_id IN (0, c.id) AND NOT (p.item_id = 0 AND p.org_id = 0) ORDER BY g.org_id DESC',
				array( Db::table( 'grants' ), $user_id, $item->course_id, $org_id, Db::table( 'cohorts' ), Cohort::ACTIVE, $item->course_id, CohortKind::PROGRAMME->value, Db::table( 'people' ), $user_id, Db::table( 'assessment_policies' ), $item_id )
			);
		} else {
			$sql = SqlPart::of(
				'SELECT g.org_id AS g_org, g.cohort_id AS g_cohort, c.id AS c_id, c.org_id AS c_org, c.course_id AS c_course, c.name AS c_name, c.starts_at AS c_starts, c.ends_at AS c_ends, c.state AS c_state, c.kind AS c_kind, c.unit_id AS c_unit, c.programme_id AS c_programme, pp.time_factor FROM (SELECT 1 AS one) x LEFT JOIN %i g ON g.user_id = %d AND g.course_id = %d AND g.org_id IN (0, %d) AND g.revoked_at IS NULL LEFT JOIN %i c ON c.id = g.cohort_id AND c.state = %d AND ( c.course_id = %d OR c.kind = %d ) LEFT JOIN %i pp ON pp.user_id = %d ORDER BY g.org_id DESC',
				array( Db::table( 'grants' ), $user_id, $item->course_id, $org_id, Db::table( 'cohorts' ), Cohort::ACTIVE, $item->course_id, CohortKind::PROGRAMME->value, Db::table( 'people' ), $user_id )
			);
		}
		$rows   = Db::rows( $sql );
		$top    = null;
		$cohort = null;
		$factor = 100;
		$found  = array();
		foreach ( $rows as $row ) {
			$g_org = null === $row['g_org'] ? -1 : (int) $row['g_org'];
			if ( null === $top ) {
				$top    = $g_org;
				$factor = null === $row['time_factor'] ? 100 : (int) $row['time_factor'];
				if ( null !== $row['c_id'] ) {
					$cohort = new Cohort( (int) $row['c_id'], (int) $row['c_org'], (int) $row['c_course'], (string) $row['c_name'], (string) $row['c_starts'], (string) $row['c_ends'], (int) $row['c_state'], (int) $row['c_kind'], (int) $row['c_unit'], (int) $row['c_programme'] );
					Services::cohort_repo()->prime( $cohort );
				}
			}
			if ( $g_org !== $top ) {
				break;
			}
			if ( $policies && null !== ( $row['p_item'] ?? null ) ) {
				$found[] = array(
					'item_id'   => $row['p_item'],
					'org_id'    => $row['p_org'],
					'cohort_id' => $row['p_cohort'],
					'policy'    => $row['policy'],
					'locks'     => $row['locks'],
				);
			}
		}
		$scope_org    = null === $top || $top < 0 ? 0 : $top;
		$scope_cohort = null === $cohort ? 0 : $cohort->id;
		if ( $policies ) {
			Services::policy_repo()->prime( $item_id, $scope_org, $scope_cohort, $found );
		}
		$policy             = $this->build( $item, $scope_org, $cohort, $factor, $user_id );
		$this->memo[ $key ] = $policy;
		return $policy;
	}

	public function for_scope( int $item_id, int $org_id, int $cohort_id ): EffectivePolicy {
		$org_id    = max( 0, $org_id );
		$cohort_id = $org_id > 0 ? max( 0, $cohort_id ) : 0;
		$key       = $item_id . ':' . $org_id . ':' . $cohort_id;
		if ( isset( $this->scopes[ $key ] ) ) {
			return $this->scopes[ $key ];
		}
		$item   = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		$cohort = $cohort_id > 0 ? Services::cohort_repo()->get( $cohort_id ) : null;
		if ( null !== $cohort && $cohort->org_id !== $org_id ) {
			$cohort = null;
		}
		$policy               = $this->build( $item, $org_id, $cohort, 100, 0 );
		$this->scopes[ $key ] = $policy;
		return $policy;
	}

	public function merged( ?Item $item, int $org_id, int $cohort_id ): array {
		$values  = self::built_in();
		$sources = array_fill_keys( array_merge( PolicyValues::FIELDS, array_keys( PolicyValues::extra_fields() ) ), PolicyLevel::BUILT_IN );
		$apply   = static function ( PolicyValues $level_values, PolicyLevel $level ) use ( &$values, &$sources ): void {
			$level_values = $level_values->at_level( $level );
			foreach ( $level_values->set_fields() as $field ) {
				$sources[ $field ] = $level;
			}
			$values = $level_values->over( $values );
		};
		$locked  = array();
		if ( null !== $item ) {
			$apply( Services::quizzes()->settings( $item->unit_id )->quiz_level(), PolicyLevel::QUIZ );
			$rows = Services::policy_repo()->rows( $item->id, $org_id, $cohort_id );
			if ( isset( $rows[ PolicyLevel::PLACEMENT->value ] ) ) {
				$placement = $rows[ PolicyLevel::PLACEMENT->value ]['values'];
				$apply( $placement, PolicyLevel::PLACEMENT );
				$locked = array_merge( PolicyValues::locked_fields( $rows[ PolicyLevel::PLACEMENT->value ]['locks'] ), array_values( array_intersect( $placement->extra_locks, array_keys( PolicyValues::extra_fields() ) ) ) );
			}
			$allowed = array_values( array_diff( array_merge( PolicyValues::ORG_FIELDS, array_keys( PolicyValues::extra_fields() ) ), $locked ) );
			foreach ( array( PolicyLevel::ORG_ALL, PolicyLevel::ORG, PolicyLevel::COHORT_ALL, PolicyLevel::COHORT ) as $level ) {
				if ( isset( $rows[ $level->value ] ) ) {
					$apply( $rows[ $level->value ]['values']->only( $allowed ), $level );
				}
			}
		}
		$extra = array();
		foreach ( array_keys( PolicyValues::extra_fields() ) as $key ) {
			$extra[ $key ] = $values->extra[ $key ] ?? null;
		}
		return array(
			'values'  => $values,
			'sources' => $sources,
			'locks'   => $locked,
			'extra'   => $extra,
		);
	}

	public function resolved( int $user_id, int $item_id ): ?EffectivePolicy {
		return $this->memo[ $user_id . ':' . $item_id ] ?? null;
	}

	public function forget(): void {
		$this->memo   = array();
		$this->scopes = array();
	}

	private function build( ?Item $item, int $org_id, ?Cohort $cohort, int $person_factor, int $user_id ): EffectivePolicy {
		$merged = $this->merged( $item, $org_id, null === $cohort ? 0 : $cohort->id );
		$v      = $merged['values'];
		$mode   = null === $item ? QuizMode::GRADED : Services::quizzes()->settings( $item->unit_id )->mode;
		$policy = null === $v->time_factor ? 100 : $v->time_factor;
		if ( 0 === $person_factor || 0 === $policy ) {
			$factor = 0;
		} elseif ( 100 !== $person_factor ) {
			$factor = $person_factor;
		} else {
			$factor = $policy;
		}
		$delivery   = $v->delivery ?? Delivery::ALL;
		$disclosure = $v->disclosure ?? Disclosure::AFTER_ATTEMPT;
		$timed      = false !== $v->timed;
		if ( ! $mode->scores() ) {
			$timed      = false;
			$disclosure = Disclosure::AFTER_ATTEMPT;
		}
		if ( Disclosure::AFTER_EACH_QUESTION === $disclosure && Delivery::SEQUENTIAL !== $delivery ) {
			$disclosure = Disclosure::AFTER_ATTEMPT;
		}
		$window = $v->window ?? new AssessmentWindow();
		$anchor = null;
		if ( WindowKind::RELATIVE === $window->kind && null !== $item ) {
			$anchor = WindowAnchor::COHORT_START === $window->anchor
				? $cohort?->starts_at
				: ( $user_id > 0 ? $this->anchor_at( $user_id, $item, $window->anchor ?? WindowAnchor::CHAPTER_AVAILABLE, $cohort ) : null );
		}
		$span    = $window->resolve( $anchor );
		$release = null;
		$class   = true;
		if ( Disclosure::AFTER_WINDOW === $disclosure ) {
			if ( null !== $cohort ) {
				$release = $cohort->ends_at;
			} elseif ( WindowKind::DATES === $window->kind && null !== $span['closes'] ) {
				$release = $span['closes'];
			} elseif ( WindowKind::RELATIVE === $window->kind ) {
				$release = $span['closes'];
				$class   = false;
			} else {
				$disclosure = Disclosure::AFTER_ATTEMPT;
			}
		}
		$max = null === $v->max_attempts || 0 === $v->max_attempts ? null : $v->max_attempts;
		$back_locked = true === $v->allow_back && null !== $item && array() !== Services::banks()->adaptive( $item->unit_id );
		return new EffectivePolicy(
			$delivery,
			true === $v->allow_back && ! $back_locked,
			$timed,
			$v->question_time_sec,
			$factor,
			$disclosure,
			$v->review ?? ReviewMode::ANSWERS,
			$max,
			true === $v->retake_after_pass,
			$window,
			$v->sealed_progress ?? SealedProgress::CONTINUE,
			$org_id,
			null === $cohort ? 0 : $cohort->id,
			$span['opens'],
			$span['closes'],
			$release,
			$class,
			$merged['sources'],
			$merged['locks'],
			$merged['extra'] ?? array(),
			$back_locked
		);
	}

	private function anchor_at( int $user_id, Item $item, WindowAnchor $anchor, ?Cohort $cohort ): ?string {
		$enrolment = Services::enrolment_repo()->for_user( $user_id, array( $item->course_id ) )[ $item->course_id ] ?? null;
		if ( null === $enrolment ) {
			return null;
		}
		if ( WindowAnchor::ENROLMENT === $anchor ) {
			return $enrolment->enrolled_at;
		}
		$target = $item;
		if ( WindowAnchor::CHAPTER_AVAILABLE === $anchor ) {
			$hidden = Services::programme_gate()->hidden_items( $user_id, $item->course_id );
			foreach ( Services::curriculum_repo()->outline( $item->course_id )->items as $candidate ) {
				if ( $candidate->section_id === $item->section_id && $candidate->is_required && ! in_array( $candidate->id, $hidden, true ) ) {
					$target = $candidate;
					break;
				}
			}
		}
		return $this->available_at( $user_id, $target, null === $cohort ? $enrolment->enrolled_at : $cohort->starts_at, $enrolment->enrolled_at, $enrolment->cycle );
	}

	private function available_at( int $user_id, Item $item, string $start, string $enrolled_at, int $cycle ): ?string {
		$at    = $start;
		$opens = $item->rules->opens_at( $enrolled_at );
		if ( null !== $opens && $opens > $at ) {
			$at = $opens;
		}
		$course = Services::course_repo()->get( $item->course_id );
		if ( ( null !== $course && $course->sequential ) || UnlockRule::AFTER_PREVIOUS === $item->rules->unlock ) {
			$previous = Services::gate()->previous_item( $user_id, $item );
			if ( null !== $previous ) {
				$done = Services::progress_repo()->item_completed_at( $user_id, $item->course_id, $cycle )[ $previous ] ?? null;
				if ( null === $done ) {
					return null;
				}
				if ( $done > $at ) {
					$at = $done;
				}
			}
		}
		return $at;
	}
}
