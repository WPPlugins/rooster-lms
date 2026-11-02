<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Content\UnitType;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class PolicyService {

	public const INLINE_REPIN = 5000;

	private array $sealed = array();

	public function set( int $item_id, int $org_id, int $cohort_id, PolicyValues $v, int $locks, Actor $actor ): PolicyChange {
		$item = $this->authorize( $item_id, $org_id, $cohort_id, $actor );
		$level = PolicyLevel::of_row( $item_id, $org_id, $cohort_id );
		if ( null !== $level ) {
			$outside = array_values( array_diff( array_keys( $v->extra ), PolicyValues::extras_at( $level ) ) );
			if ( array() !== $outside ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason' => 'not_level_field',
						'field'  => $outside[0],
					)
				);
			}
		}
		if ( $org_id > 0 ) {
			if ( 0 !== $locks || array() !== $v->extra_locks ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason' => 'bad_value',
						'field'  => 'locks',
					)
				);
			}
			$outside = array_values( array_diff( $v->set_fields(), PolicyValues::ORG_FIELDS, array_keys( $v->extra ) ) );
			if ( array() !== $outside ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason' => 'not_org_field',
						'field'  => $outside[0],
					)
				);
			}
			$scope_rows = $item_id > 0 ? Services::policy_repo()->rows( $item_id, $org_id, $cohort_id ) : array();
			$locked     = PolicyValues::locked_fields( (int) ( $scope_rows[ PolicyLevel::PLACEMENT->value ]['locks'] ?? 0 ) );
			if ( isset( $scope_rows[ PolicyLevel::PLACEMENT->value ] ) ) {
				$locked = array_merge( $locked, $scope_rows[ PolicyLevel::PLACEMENT->value ]['values']->extra_locks );
			}
			$hit = array_values( array_intersect( $v->set_fields(), $locked ) );
			if ( array() !== $hit ) {
				DomainError::raise(
					ErrorCode::POLICY_LOCKED,
					array(
						'reason' => 'locked_field',
						'field'  => $hit[0],
					)
				);
			}
		}
		$locks = $locks & ( ( 1 << count( PolicyValues::FIELDS ) ) - 1 );
		if ( array() !== $v->extra_locks ) {
			$org_levels = array_unique( array_merge( PolicyValues::extras_at( PolicyLevel::ORG_ALL ), PolicyValues::extras_at( PolicyLevel::ORG ), PolicyValues::extras_at( PolicyLevel::COHORT_ALL ), PolicyValues::extras_at( PolicyLevel::COHORT ) ) );
			$keep       = array_values( array_intersect( $v->extra_locks, $org_levels ) );
			if ( $keep !== $v->extra_locks ) {
				$v = new PolicyValues( $v->delivery, $v->allow_back, $v->timed, $v->question_time_sec, $v->time_factor, $v->disclosure, $v->review, $v->max_attempts, $v->retake_after_pass, $v->window, $v->sealed_progress, $v->extra, $keep, $v->kept );
			}
		}
		if ( null !== $v->window && '' !== $v->window->problem() ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason' => $v->window->problem(),
					'field'  => 'window',
				)
			);
		}
		if ( null !== $item ) {
			$base = Services::policy_resolver()->merged( $item, $org_id, $cohort_id )['values'];
			self::check( $v->over( $base ) );
		} else {
			self::check( $v->over( PolicyResolver::built_in() ) );
		}
		if ( $v->is_empty() && 0 === $locks ) {
			return $this->clear( $item_id, $org_id, $cohort_id, $actor );
		}
		$json    = $v->to_json();
		$changed = (bool) Transaction::run(
			static function () use ( $item_id, $org_id, $cohort_id, $json, $locks, $actor ): bool {
				$done = Db::query( 'INSERT INTO %i (item_id, org_id, cohort_id, policy, locks, updated_by, updated_at) VALUES (%d, %d, %d, %s, %d, %d, %s) ON DUPLICATE KEY UPDATE updated_by = IF(policy = VALUES(policy) AND locks = VALUES(locks), updated_by, VALUES(updated_by)), updated_at = IF(policy = VALUES(policy) AND locks = VALUES(locks), updated_at, VALUES(updated_at)), policy = VALUES(policy), locks = VALUES(locks)', Db::table( 'assessment_policies' ), $item_id, $org_id, $cohort_id, $json, $locks, $actor->user_id, Transaction::now() );
				if ( $done <= 0 ) {
					return false;
				}
				( new EventWriter() )->record( new Event( Verb::POLICY_CHANGED, $actor, 0, 0, $item_id, $org_id, 0, null, $cohort_id ) );
				return true;
			}
		);
		if ( $changed ) {
			if ( ! PolicyRepository::any() ) {
				Settings::update( array( 'policies_in_use' => true ) );
			}
			Services::policy_repo()->put( $item_id, $org_id, $cohort_id, PolicyValues::from_json( $json ), $locks );
		}
		return $this->after( $changed, $item_id, $org_id, $cohort_id );
	}

	public function clear( int $item_id, int $org_id, int $cohort_id, Actor $actor ): PolicyChange {
		$this->authorize( $item_id, $org_id, $cohort_id, $actor );
		$changed = (bool) Transaction::run(
			static function () use ( $item_id, $org_id, $cohort_id, $actor ): bool {
			$deleted = Db::query( 'DELETE FROM %i WHERE item_id = %d AND org_id = %d AND cohort_id = %d', Db::table( 'assessment_policies' ), $item_id, $org_id, $cohort_id );
				if ( $deleted <= 0 ) {
					return false;
				}
				( new EventWriter() )->record( new Event( Verb::POLICY_CHANGED, $actor, 0, 0, $item_id, $org_id, 0, null, $cohort_id ) );
				return true;
			}
		);
		if ( $changed ) {
			Services::policy_repo()->put( $item_id, $org_id, $cohort_id, null, 0 );
		}
		return $this->after( $changed, $item_id, $org_id, $cohort_id );
	}

	public function last_sealed( int $item_id, int $org_id, int $cohort_id ): ?array {
		return $this->sealed[ $item_id . ':' . $org_id . ':' . $cohort_id ] ?? null;
	}

	public function warnings( int $item_id, int $org_id, int $cohort_id ): array {
		$item = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		if ( null === $item ) {
			return array();
		}
		$merged = Services::policy_resolver()->merged( $item, $org_id, $cohort_id )['values'];
		$eff    = Services::policy_resolver()->for_scope( $item_id, $org_id, $cohort_id );
		$out    = array();
		if ( Disclosure::AFTER_WINDOW === $merged->disclosure && Disclosure::AFTER_WINDOW !== $eff->disclosure && Services::quizzes()->settings( $item->unit_id )->mode->scores() ) {
			$out[] = 'release_falls_back';
		}
		if ( Disclosure::AFTER_WINDOW === $eff->disclosure && ! $eff->class_release ) {
			$out[] = 'per_learner_release';
		}
		if ( ReviewMode::FULL === $eff->review && ( null === $eff->max_attempts || $eff->max_attempts > 1 ) ) {
			$out[] = 'retake_reveals_keys';
		}
		if ( Disclosure::AFTER_WINDOW === $eff->disclosure && SealedProgress::IF_PASSED === $eff->sealed_progress ) {
			$out[] = 'if_passed_reveals';
			if ( null === Services::quizzes()->settings( $item->unit_id )->pass_percent ) {
				$out[] = 'set_pass_mark';
			}
		}
		return $out;
	}

	public static function check( PolicyValues $merged ): void {
		if ( null !== $merged->window && '' !== $merged->window->problem() ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason' => $merged->window->problem(),
					'field'  => 'window',
				)
			);
		}
		if ( Disclosure::AFTER_EACH_QUESTION === $merged->disclosure && Delivery::SEQUENTIAL !== $merged->delivery ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason' => 'disclosure_needs_sequential',
					'field'  => 'disclosure',
				)
			);
		}
	}

	public function can_edit( int $item_id, int $org_id, int $cohort_id, Actor $actor ): bool {
		try {
			$this->authorize( $item_id, $org_id, $cohort_id, $actor );
			return true;
		} catch ( DomainError $e ) {
			return false;
		}
	}

	public function repin( int $item_id, int $org_id, int $cohort_id ): int {
		global $wpdb;
		if ( $item_id <= 0 && $org_id <= 0 && $cohort_id <= 0 ) {
			return 0;
		}
		$where = SqlPart::of( 'status IN (%d, %d) AND release_at IS NOT NULL AND released_at IS NULL', AttemptStatus::GRADED->value, AttemptStatus::NEEDS_REVIEW->value );
		if ( $item_id > 0 ) {
			$where = $where->add( SqlPart::of( ' AND item_id = %d', $item_id ) );
		}
		if ( $org_id > 0 ) {
			$where = $where->add( SqlPart::of( ' AND org_id = %d', $org_id ) );
		}
		if ( $cohort_id > 0 ) {
			$where = $where->add( SqlPart::of( ' AND cohort_id = %d', $cohort_id ) );
		}
		Services::policy_resolver()->forget();
		Services::cohort_repo()->forget();
		$groups  = Db::rows( SqlPart::of( 'SELECT item_id, org_id, cohort_id, COUNT(*) AS n, MIN(release_at) AS next /* outside-tx */ FROM %i WHERE ', Db::table( 'attempts' ) )->add( $where )->add( ' GROUP BY item_id, org_id, cohort_id' ) );
		$changed = 0;
		$budget  = self::INLINE_REPIN;
		$count   = 0;
		$next    = null;
		$exact   = true;
		foreach ( $groups as $group ) {
			$count += (int) $group['n'];
			$scope  = Services::policy_resolver()->for_scope( (int) $group['item_id'], (int) $group['org_id'], (int) $group['cohort_id'] );
			$first  = (string) $group['next'];
			$period = SqlPart::of( '' );
			$cohort = (int) $group['cohort_id'] > 0 ? Services::cohort_repo()->get( (int) $group['cohort_id'] ) : null;
			if ( null !== $cohort && $cohort->is_programme() ) {
				$period = SqlPart::of( ' AND started_at >= %s', $cohort->starts_at );
				$exact  = false;
			}
			if ( Disclosure::AFTER_WINDOW === $scope->disclosure && $scope->class_release && null !== $scope->release_at ) {
				$changed += Db::query( SqlPart::of( 'UPDATE %i SET release_at = %s WHERE item_id = %d AND org_id = %d AND cohort_id = %d AND ', Db::table( 'attempts' ), $scope->release_at, (int) $group['item_id'], (int) $group['org_id'], (int) $group['cohort_id'] )->add( $where )->add( SqlPart::of( ' AND release_at <> %s', $scope->release_at ) )->add( $period ) );
				$first    = $scope->release_at;
			} elseif ( Disclosure::AFTER_WINDOW === $scope->disclosure && ! $scope->class_release ) {
				$exact = false;
			}
			$next = null === $next || $first < $next ? $first : $next;
			if ( Disclosure::AFTER_WINDOW !== $scope->disclosure || $scope->class_release ) {
				continue;
			}
			$attempts = Db::rows( SqlPart::of( 'SELECT id, user_id, release_at /* outside-tx */ FROM %i WHERE item_id = %d AND org_id = %d AND cohort_id = %d AND ', Db::table( 'attempts' ), (int) $group['item_id'], (int) $group['org_id'], (int) $group['cohort_id'] )->add( $where )->add( SqlPart::of( ' ORDER BY id LIMIT %d', max( 1, $budget ) ) ) );
			foreach ( $attempts as $a ) {
				--$budget;
				$learner = Services::policy_resolver()->for_learner( (int) $a['user_id'], (int) $group['item_id'] );
				if ( null !== $learner->release_at && $learner->release_at !== (string) $a['release_at'] ) {
					$changed += Db::query( 'UPDATE %i SET release_at = %s WHERE id = %d AND release_at IS NOT NULL AND released_at IS NULL', Db::table( 'attempts' ), $learner->release_at, (int) $a['id'] );
				}
			}
			if ( $budget <= 0 ) {
				break;
			}
		}
		if ( $changed > 0 ) {
			Services::attempt_repo()->forget();
		}
		$this->sealed = array();
		if ( $exact ) {
			$this->sealed[ $item_id . ':' . $org_id . ':' . $cohort_id ] = array(
				'count'           => $count,
				'next_release_at' => $next,
			);
		}
		return $changed;
	}

	private function after( bool $changed, int $item_id, int $org_id, int $cohort_id ): PolicyChange {
		$repinned = 0;
		if ( $changed ) {
			Services::policy_resolver()->forget();
			$repinned = $this->repin( $item_id, $org_id, $cohort_id );
		}
		return new PolicyChange( $changed, $repinned, $item_id > 0 ? $this->warnings( $item_id, $org_id, $cohort_id ) : array() );
	}

	private function authorize( int $item_id, int $org_id, int $cohort_id, Actor $actor ): ?\RoosterLMS\Content\Item {
		if ( $item_id < 0 || $org_id < 0 || $cohort_id < 0 || ( $item_id <= 0 && $org_id <= 0 ) || ( $org_id <= 0 && $cohort_id > 0 ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'scope' ) );
		}
		if ( $actor->is_learner() && ! $actor->is_trusted() ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$item = null;
		if ( $item_id > 0 ) {
			$item = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
			$unit = null === $item ? null : ( Services::unit_repo()->get_many( array( $item->unit_id ) )[ $item->unit_id ] ?? null );
			if ( null === $item || null === $unit || UnitType::QUIZ !== $unit->type ) {
				DomainError::raise( ErrorCode::NOT_FOUND );
			}
		}
		if ( $org_id <= 0 ) {
			if ( ! $actor->is_trusted() && ( $actor->user_id <= 0 || ! ( Users::can( $actor->user_id, 'edit_rooster_courses' ) || Users::can( $actor->user_id, 'edit_others_rooster_courses' ) ) ) ) {
				DomainError::raise( ErrorCode::FORBIDDEN );
			}
			$course = Services::course_repo()->get( $item->course_id );
			Authorize::edit_post( $actor, null === $course ? 0 : $course->home_post_id );
			return $item;
		}
		$scope = $actor->is_trusted() ? null : OrgScope::for_user( $actor->user_id );
		if ( null !== $scope && ! $scope->is_site_wide() && ! Users::can( $actor->user_id, 'rooster_lms_manage_org', $org_id ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		if ( ( null === $scope || $scope->is_site_wide() ) && null === Services::org_repo()->get( $org_id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( null !== $item && ! ( Services::catalogue_repo()->contains( $org_id, array( $item->course_id ) )[ $item->course_id ] ?? false ) ) {
			DomainError::raise( ErrorCode::NOT_IN_CATALOGUE );
		}
		if ( $cohort_id > 0 ) {
			$cohort = Services::cohort_repo()->get( $cohort_id );
			if ( null === $cohort || $cohort->org_id !== $org_id || ( null !== $item && ! $cohort->is_programme() && $cohort->course_id !== $item->course_id ) ) {
				DomainError::raise( ErrorCode::NOT_FOUND );
			}
		}
		return $item;
	}
}
