<?php

namespace RoosterLMS\Enrolment;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Jobs\CallbackHandler;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Jobs\RunHandler;
use RoosterLMS\Notify\NotificationKey;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\Orgs\ProtectedAccounts;

defined( 'ABSPATH' ) || exit;

final class Programme {

	public const RUN_KIND = 'programme';

	public const INLINE_LIMIT = 200;

	private const BATCH = 100;

	private const CONFIRM_GRANTS = 50;

	private const CONFIRM_PERCENT = 20;

	private const BITS = 6;

	public function desired( int $org_id, int $user_id ): array {
		$member = Db::row( 'SELECT roles, left_at, job_role_id FROM %i WHERE org_id = %d AND user_id = %d /* outside-tx */', Db::table( 'org_members' ), $org_id, $user_id );
		$org    = Db::row( 'SELECT status, access_tpl_id FROM %i WHERE id = %d /* outside-tx */', Db::table( 'orgs' ), $org_id );
		return $this->desired_from( $org_id, $member, $org, false );
	}

	public function job_role_courses( int $org_id, int $job_role_id, int $except_audience = 0 ): array {
		$org = Db::row( 'SELECT status, access_tpl_id FROM %i WHERE id = %d /* outside-tx */', Db::table( 'orgs' ), $org_id );
		if ( null === $org ) {
			return array();
		}
		$courses = $this->matrix_courses( $org_id, (int) $org['access_tpl_id'], $job_role_id, false );
		if ( $except_audience > 0 ) {
			$audience = Db::col(

					'SELECT DISTINCT ca.course_id FROM %i ajr JOIN %i ca ON ca.audience_id = ajr.audience_id
					JOIN %i oc ON oc.org_id = %d AND oc.course_id = ca.course_id
					JOIN %i c ON c.id = ca.course_id AND c.state = %d
					WHERE ajr.job_role_id = %d AND ajr.audience_id <> %d /* outside-tx */',
					Db::table( 'audience_job_roles' ),
					Db::table( 'course_audiences' ),
					Db::table( 'org_catalogue' ),
					$org_id,
					Db::table( 'courses' ),
					ObjectState::ACTIVE->value,
					$job_role_id,
					$except_audience

			);
		} else {
			$audience = Services::audience_repo()->courses_for_job_role( $org_id, $job_role_id );
		}
		$all = array_values( array_unique( array_merge( $courses, array_map( 'intval', $audience ) ) ) );
		sort( $all );
		return $all;
	}

	public function reconcile_learner( int $org_id, int $user_id, Actor $actor, bool $notify = true ): ProgrammeDelta {
		if ( ! $actor->is_trusted() && ! $actor->is_site_admin() && ProtectedAccounts::is_protected( $user_id ) ) {
			return new ProgrammeDelta( array(), array(), false );
		}
		$delta = Transaction::run(
			function () use ( $org_id, $user_id, $actor, $notify ): ProgrammeDelta {
			Services::people()->lock( $user_id );
				$member = Db::row( 'SELECT roles, left_at, job_role_id FROM %i WHERE org_id = %d AND user_id = %d FOR UPDATE', Db::table( 'org_members' ), $org_id, $user_id );
				$org    = Db::row( 'SELECT status, access_tpl_id FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'orgs' ), $org_id );
				if ( null === $org || OrgStatus::ACTIVE->value !== (int) $org['status'] ) {
					return new ProgrammeDelta( array(), array(), false );
				}
				$desired = $this->desired_from( $org_id, $member, $org, true );
				$have    = array();
				foreach ( Db::rows( 'SELECT course_id, sources, revoked_at FROM %i WHERE org_id = %d AND user_id = %d ORDER BY course_id FOR UPDATE', Db::table( 'grants' ), $org_id, $user_id ) as $row ) {
					$have[ (int) $row['course_id'] ] = null === $row['revoked_at'] ? (int) $row['sources'] : 0;
				}
				$add    = array(
					GrantSource::MATRIX->value   => array(),
					GrantSource::AUDIENCE->value => array(),
				);
				$remove = $add;
				foreach ( array( GrantSource::MATRIX, GrantSource::AUDIENCE ) as $source ) {
					$bit = $source->value;
					foreach ( $desired as $course_id => $bits ) {
						if ( ( $bits & $bit ) !== 0 && ( ( $have[ $course_id ] ?? 0 ) & $bit ) === 0 ) {
							$add[ $bit ][] = $course_id;
						}
					}
					foreach ( $have as $course_id => $bits ) {
						if ( ( $bits & $bit ) !== 0 && ( ( $desired[ $course_id ] ?? 0 ) & $bit ) === 0 ) {
							$remove[ $bit ][] = $course_id;
						}
					}
				}
				$frozen = Services::course_repo()->archived_ids( array_keys( $have ) );
				if ( array() !== $frozen ) {
					foreach ( $remove as $bit => $courses ) {
						$remove[ $bit ] = array_values( array_filter( $courses, static fn( int $id ): bool => ! isset( $frozen[ $id ] ) ) );
					}
				}
				$added   = array();
				$removed = array();
				$grants  = Services::grants();
				Services::programme_gate()->forget( $user_id );
				Services::member_repo()->forget( $user_id );
				Services::org_repo()->forget( $org_id );
				foreach ( $add as $bit => $courses ) {
					if ( array() === $courses ) {
						continue;
					}
					foreach ( $grants->grant_many( $org_id, $user_id, $courses, GrantSource::from( $bit ), $actor ) as $course_id => $result ) {
						if ( in_array( $result->outcome, array( GrantOutcome::CREATED, GrantOutcome::REACTIVATED ), true ) ) {
							$added[] = (int) $course_id;
						}
					}
				}
				foreach ( $remove as $bit => $courses ) {
					if ( array() === $courses ) {
						continue;
					}
					foreach ( $grants->revoke_many( $org_id, $user_id, $courses, GrantSource::from( $bit ), $actor ) as $course_id => $result ) {
						if ( GrantOutcome::REVOKED === $result->outcome ) {
							$removed[] = (int) $course_id;
						}
					}
				}
				$added   = array_values( array_unique( $added ) );
				$removed = array_values( array_diff( array_unique( $removed ), $added ) );
				sort( $added );
				sort( $removed );
				Services::programme_gate()->forget( $user_id );
				$held    = array_map( 'intval', Db::col( 'SELECT course_id FROM %i WHERE org_id = %d AND user_id = %d AND revoked_at IS NULL ORDER BY course_id FOR UPDATE', Db::table( 'grants' ), $org_id, $user_id ) );
				$changed = Services::progress()->refresh_denominators( $user_id, $held, $actor );
				if ( $notify && array() !== $added ) {
					Services::notifier()->queue( NotificationKey::PROGRAMME_CHANGED, $user_id, $org_id, array( 'course_ids' => $added ), $actor );
				}
				if ( array() !== $added || array() !== $removed ) {
					Transaction::after_commit(
						static function () use ( $org_id, $user_id, $added, $removed ): void {
							do_action( 'rooster_lms_programme_changed', $org_id, $user_id, $added, $removed );
						}
					);
				}
				return new ProgrammeDelta( $added, $removed, $changed );
			}
		);
		Services::programme_gate()->forget( $user_id );
		return $delta;
	}

	public function estimate( int $org_id, array $removed_pairs, string $kind ): ChangeResult {
		$pairs = self::canonical( $removed_pairs );
		$count = 0;
		$users = 0;
		$mask  = 0xFFFF & ~self::BITS;
		foreach ( $pairs as $job_role_id => $courses ) {
			$row    = Db::row(

					'SELECT COUNT(*) AS n, COUNT(DISTINCT g.user_id) AS u FROM %i m
					JOIN %i g ON g.org_id = m.org_id AND g.user_id = m.user_id AND g.revoked_at IS NULL
					WHERE m.job_role_id = %d AND m.org_id = %d AND m.left_at IS NULL AND ( m.roles & %d ) <> 0
					AND g.course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ')
					AND ( g.sources & %d ) <> 0 AND ( g.sources & %d ) = 0 /* outside-tx */',
					array_merge( array( Db::table( 'org_members' ), Db::table( 'grants' ), $job_role_id, $org_id, MemberRole::LEARNER->value ), $courses, array( self::BITS, $mask ) )

			);
			$count += (int) ( $row['n'] ?? 0 );
			$users += (int) ( $row['u'] ?? 0 );
		}
		$total = (int) Db::value( 'SELECT COALESCE(SUM(assigned), 0) FROM %i WHERE org_id = %d /* outside-tx */', Db::table( 'org_course_stats' ), $org_id );
		$needs = $count > self::CONFIRM_GRANTS || ( $count > 0 && $count * 100 > self::CONFIRM_PERCENT * max( 1, $total ) );
		return new ChangeResult( false, $needs, $needs ? self::token( $org_id . '|' . $kind . '|' . wp_json_encode( $pairs ) . '|' . $count ) : '', $users, 0, $count );
	}

	public function estimate_many( array $by_org, string $kind ): ChangeResult {
		ksort( $by_org );
		$needs    = false;
		$learners = 0;
		$removed  = 0;
		$parts    = array();
		foreach ( $by_org as $org_id => $pairs ) {
			$one       = $this->estimate( (int) $org_id, $pairs, $kind );
			$needs     = $needs || $one->needs_confirmation;
			$learners += $one->learners;
			$removed  += $one->grants_removed;
			$parts[]   = $org_id . ':' . wp_json_encode( self::canonical( $pairs ) ) . ':' . $one->grants_removed;
		}
		return new ChangeResult( false, $needs, $needs ? self::token( $kind . '|' . implode( '|', $parts ) ) : '', $learners, 0, $removed );
	}

	public function apply( int $org_id, array $user_ids, Actor $actor ): ChangeResult {
		return $this->apply_many( array( $org_id => $user_ids ), $actor );
	}

	public function apply_many( array $by_org, Actor $actor ): ChangeResult {
		$pairs = array();
		ksort( $by_org );
		foreach ( $by_org as $org_id => $user_ids ) {
			foreach ( CourseRepository::ids( $user_ids ) as $user_id ) {
				$pairs[] = array( (int) $org_id, $user_id );
			}
		}
		if ( array() === $pairs ) {
			return ChangeResult::none();
		}
		if ( count( $pairs ) > self::INLINE_LIMIT ) {
			$run = Services::runs()->create( self::RUN_KIND, array( 'pairs' => $pairs ), $actor );
			Services::runs()->enqueue( $run->id );
			return new ChangeResult( true, false, '', count( $pairs ), 0, 0, $run->id );
		}
		$added   = 0;
		$removed = 0;
		foreach ( $pairs as $pair ) {
			$delta    = $this->reconcile_learner( $pair[0], $pair[1], $actor );
			$added   += count( $delta->added );
			$removed += count( $delta->removed );
		}
		return new ChangeResult( true, false, '', count( $pairs ), $added, $removed );
	}

	public function learners_with_roles( int $org_id, array $job_role_ids ): array {
		return Services::member_repo()->learners_with_roles( $org_id, $job_role_ids );
	}

	public function handler(): RunHandler {
		return new CallbackHandler(
			self::RUN_KIND,
			function ( Run $run, array $cursor, float $deadline ): ?array {
				$pairs = array_values( (array) ( $run->options['pairs'] ?? array() ) );
				$at    = max( 0, (int) ( $cursor['at'] ?? 0 ) );
				$end   = min( count( $pairs ), $at + self::BATCH );
				$actor = $run->actor();
				$sum   = array(
					'learners'       => 0,
					'grants_added'   => 0,
					'grants_removed' => 0,
				);
				for ( ; $at < $end; $at++ ) {
					if ( microtime( true ) >= $deadline ) {
						break;
					}
					$pair                   = (array) $pairs[ $at ];
					$delta                  = $this->reconcile_learner( (int) ( $pair[0] ?? 0 ), (int) ( $pair[1] ?? 0 ), $actor );
					$sum['learners']       += 1;
					$sum['grants_added']   += count( $delta->added );
					$sum['grants_removed'] += count( $delta->removed );
				}
				Services::runs()->add_totals( $run->id, $sum );
				return $at >= count( $pairs ) ? null : array( 'at' => $at );
			}
		);
	}

	private function desired_from( int $org_id, ?array $member, ?array $org, bool $lock ): array {
		if ( null === $member || null === $org || null !== $member['left_at'] || 0 === ( (int) $member['roles'] & MemberRole::LEARNER->value )
			|| OrgStatus::ACTIVE->value !== (int) $org['status'] ) {
			return array();
		}
		$job_role_id = (int) $member['job_role_id'];
		if ( $job_role_id <= 0 ) {
			return array();
		}
		$out = array();
		foreach ( $this->matrix_courses( $org_id, (int) $org['access_tpl_id'], $job_role_id, $lock ) as $course_id ) {
			$out[ $course_id ] = GrantSource::MATRIX->value;
		}
		foreach ( Services::audience_repo()->courses_for_job_role( $org_id, $job_role_id, $lock ) as $course_id ) {
			$out[ $course_id ] = ( $out[ $course_id ] ?? 0 ) | GrantSource::AUDIENCE->value;
		}
		ksort( $out );
		return $out;
	}

	private function matrix_courses( int $org_id, int $template_id, int $job_role_id, bool $lock ): array {
		if ( $template_id <= 0 || $job_role_id <= 0 ) {
			return array();
		}
		global $wpdb;
		$sql = SqlPart::of(
			'SELECT DISTINCT r.course_id FROM %i r
			JOIN %i oc ON oc.org_id = %d AND oc.course_id = r.course_id
			JOIN %i c ON c.id = r.course_id AND c.state = %d
			WHERE r.template_id = %d AND r.job_role_id = %d ORDER BY r.course_id /* outside-tx */',
			Db::table( 'access_rules' ),
			Db::table( 'org_catalogue' ),
			$org_id,
			Db::table( 'courses' ),
			ObjectState::ACTIVE->value,
			$template_id,
			$job_role_id
		);
		return array_map( 'intval', Db::col( $sql->add( ( $lock ? ' LOCK IN SHARE MODE' : '' ) ) ) );
	}

	private static function canonical( array $pairs ): array {
		$out = array();
		foreach ( $pairs as $job_role_id => $courses ) {
			$courses = CourseRepository::ids( (array) $courses );
			sort( $courses );
			if ( (int) $job_role_id > 0 && array() !== $courses ) {
				$out[ (int) $job_role_id ] = $courses;
			}
		}
		ksort( $out );
		return $out;
	}

	private static function token( string $data ): string {
		return substr( hash_hmac( 'sha256', 'rooster_lms_confirm|' . $data, wp_salt( 'nonce' ) ), 0, 32 );
	}
}
