<?php

namespace RoosterLMS\Progress;

use RoosterLMS\Assessment\AttemptStatus;
use RoosterLMS\Assessment\QuizResult;
use RoosterLMS\Content\CompletionRule;
use RoosterLMS\Content\Course;
use RoosterLMS\Content\Item;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\AccessReason;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\Enrolment\GrantSource;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Stats;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class ProgressService {

	public const JOB_HOOK = 'rooster_lms/recompute_course';

	public const JOB_GROUP = 'rooster-lms';

	private static array $deferred = array();

	public function complete_item( int $user_id, int $item_id, Actor $actor, CompletedBy $by = CompletedBy::LEARNER, ?string $done_at = null ): ItemCompletion {
		if ( ( $actor->is_learner() && $actor->user_id !== $user_id ) || ( ! $actor->is_learner() && ! $actor->is_trusted() && ! $actor->is_site_admin() ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$item = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		if ( null === $item ) {
			DomainError::raise( ErrorCode::NOT_FOUND, array( 'reason' => AccessReason::ITEM_NOT_FOUND->value ) );
		}
		Services::unit_repo()->get_many( array( $item->unit_id ) );
		$course    = Services::course_repo()->get( $item->course_id );
		$enrolment = Services::enrolment_repo()->for_user( $user_id, array( $item->course_id ) )[ $item->course_id ] ?? null;
		$decision = match ( true ) {
			CompletedBy::LEARNER === $by || CompletedBy::NONE === $by => Services::gate()->can_complete_item( $user_id, $item_id ),
			CompletedBy::ADMIN === $by && $actor->is_site_admin() => Services::gate()->can_complete_by_staff( $user_id, $item_id ),
			default => Services::gate()->can_complete_earlier( $user_id, $item_id, $done_at ),
		};
		$content = ! $decision->allowed && AccessReason::CONTENT_CONTROLLED === $decision->reason;
		if ( $content && ! self::may_complete_content( $by, $actor ) ) {
			self::refuse( AccessReason::CONTENT_CONTROLLED );
		}
		if ( ( ! $decision->allowed && ! $content ) || null === $course || null === $enrolment ) {
			self::refuse( $decision->allowed || $content ? AccessReason::NOT_ENROLLED : $decision->reason );
		}
		$veto = self::veto( $user_id, $item_id, $actor, $by );
		if ( null !== $veto ) {
			DomainError::raise(
				ErrorCode::FORBIDDEN,
				array(
					'reason' => 'vetoed',
					'veto'   => $veto,
				)
			);
		}
		$cycle = $enrolment->cycle;
		$earlier = $actor->is_trusted() && CompletedBy::LEARNER !== $by && CompletedBy::NONE !== $by ? $done_at : null;
		return Transaction::run(
			function () use ( $user_id, $item, $course, $cycle, $actor, $by, $earlier ): ItemCompletion {
			$now       = Transaction::now();
				$at        = null !== $earlier && $earlier < $now ? $earlier : $now;
				$course_id = $course->id;
				Services::people()->lock( $user_id );
				list( $orgs, $counted ) = self::active_grants( $user_id, $course_id );
				if ( array() === $orgs ) {
					self::refuse( AccessReason::NOT_ENROLLED );
				}
				$progress = $this->lock_progress( $user_id, $course_id, $cycle, $now );
				$new = Db::query( 'INSERT IGNORE INTO %i (user_id, item_id, cycle, course_id, status, started_at, completed_at, completed_by, updated_at) VALUES (%d, %d, %d, %d, %d, %s, %s, %d, %s)', Db::table( 'item_progress' ), $user_id, $item->id, $cycle, $course_id, ProgressStatus::COMPLETED->value, $at, $at, $by->value, $now ) > 0;
				if ( ! $new ) {
					$ip = Db::row( 'SELECT status FROM %i WHERE user_id = %d AND item_id = %d AND cycle = %d FOR UPDATE', Db::table( 'item_progress' ), $user_id, $item->id, $cycle );
					if ( null !== $ip && ProgressStatus::COMPLETED->value === (int) $ip['status'] ) {
						return new ItemCompletion( false, $item->id, $course_id, ProgressSnapshot::from_row( $progress ), false );
					}
					Db::query( 'UPDATE %i SET status = %d, completed_at = %s, completed_by = %d, started_at = COALESCE(started_at, %s), updated_at = %s WHERE user_id = %d AND item_id = %d AND cycle = %d', Db::table( 'item_progress' ), ProgressStatus::COMPLETED->value, $at, $by->value, $at, $now, $user_id, $item->id, $cycle );
				}
				$item_id = $item->id;
				self::queue_item_completed( $user_id, $item_id, $course_id, $cycle, $actor );
				$after         = $this->apply( $user_id, $course, $cycle, $progress, $orgs, $counted, $actor, $now, true, array( new Event( Verb::ITEM_DONE, $actor, $user_id, $course_id, $item->id, 0, $cycle, null, 0, $at === $now ? null : $at ) ) );
				$completed_now = ProgressStatus::COMPLETED === $after->status && ProgressStatus::COMPLETED->value !== (int) $progress['status'];
				return new ItemCompletion( true, $item->id, $course_id, $after, $completed_now );
			}
		);
	}

	public function uncomplete_item( int $user_id, int $item_id, Actor $actor ): bool {
		if ( ! $actor->is_trusted() && ! $actor->is_site_admin() ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$item = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		if ( null === $item ) {
			DomainError::raise( ErrorCode::NOT_FOUND, array( 'reason' => AccessReason::ITEM_NOT_FOUND->value ) );
		}
		$course    = Services::course_repo()->get( $item->course_id );
		$enrolment = Services::enrolment_repo()->for_user( $user_id, array( $item->course_id ) )[ $item->course_id ] ?? null;
		if ( null === $course || null === $enrolment ) {
			self::refuse( AccessReason::NOT_ENROLLED );
		}
		$cycle = $enrolment->cycle;
		$done  = Transaction::run(
			function () use ( $user_id, $item, $course, $cycle, $actor ): bool {
				$now = Transaction::now();
				Services::people()->lock( $user_id );
				list( $orgs, $counted ) = self::active_grants( $user_id, $course->id );
				if ( array() === $orgs ) {
					self::refuse( AccessReason::NOT_ENROLLED );
				}
				$progress = $this->lock_progress( $user_id, $course->id, $cycle, $now );
				$changed  = Db::query( 'UPDATE %i SET status = %d, completed_at = NULL, completed_by = %d, updated_at = %s WHERE user_id = %d AND item_id = %d AND cycle = %d AND status = %d', Db::table( 'item_progress' ), ProgressStatus::IN_PROGRESS->value, CompletedBy::NONE->value, $now, $user_id, $item->id, $cycle, ProgressStatus::COMPLETED->value ) > 0;
				if ( ! $changed ) {
					return false;
				}
				$this->apply( $user_id, $course, $cycle, $progress, $orgs, $counted, $actor, $now, false, array() );
				$item_id   = $item->id;
				$course_id = $course->id;
				Transaction::after_commit(
					static function () use ( $user_id, $item_id, $course_id, $cycle ): void {
						do_action( 'rooster_lms_item_uncompleted', $user_id, $item_id, $course_id, $cycle );
					}
				);
				return true;
			}
		);
		Services::gate()->forget();
		return $done;
	}

	public function recompute_learner( int $user_id, int $course_id, Actor $actor ): ProgressSnapshot {
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course || array() === Services::enrolment_repo()->for_user( $user_id, array( $course_id ) ) ) {
			return ProgressSnapshot::empty( $user_id, $course_id );
		}
		return Transaction::run(
			function () use ( $user_id, $course, $actor ): ProgressSnapshot {
			$now = Transaction::now();
				Services::people()->lock( $user_id );
				$enrolment = Db::row( 'SELECT id, status, cycle FROM %i WHERE user_id = %d AND course_id = %d FOR UPDATE', Db::table( 'enrolments' ), $user_id, $course->id );
				if ( null === $enrolment ) {
					return ProgressSnapshot::empty( $user_id, $course->id );
				}
				$cycle                  = (int) $enrolment['cycle'];
				list( $orgs, $counted ) = self::active_grants( $user_id, $course->id );
				$progress               = $this->lock_progress( $user_id, $course->id, $cycle, $now );
				$active                 = EnrolmentStatus::ACTIVE->value === (int) $enrolment['status'];
				return $this->apply( $user_id, $course, $cycle, $progress, $orgs, $active && $counted, $actor, $now, false, array() );
			}
		);
	}

	public function refresh_locked( int $user_id, int $course_id, int $cycle, Actor $actor ): ProgressSnapshot {
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course ) {
			return ProgressSnapshot::empty( $user_id, $course_id );
		}
		$now      = Transaction::now();
		$progress = $this->lock_progress( $user_id, $course_id, $cycle, $now );
		return $this->apply( $user_id, $course, $cycle, $progress, array(), false, $actor, $now, false, array() );
	}

	public function record_item_result( int $user_id, int $item_id, ?float $score, int $seconds, Actor $actor, bool $new_attempt = true ): bool {
		if ( ( $actor->is_learner() && $actor->user_id !== $user_id ) || ( ! $actor->is_learner() && ! $actor->is_trusted() && ! $actor->is_site_admin() ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$item = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		if ( null === $item || $user_id <= 0 ) {
			DomainError::raise( ErrorCode::NOT_FOUND, array( 'reason' => AccessReason::ITEM_NOT_FOUND->value ) );
		}
		$course = Services::course_repo()->get( $item->course_id );
		if ( null === $course ) {
			return false;
		}
		if ( $course->is_archived() && $actor->is_learner() ) {
			return false;
		}
		$score   = null === $score ? null : max( 0.0, min( 100.0, $score ) );
		$seconds = $new_attempt ? max( 0, min( DAY_IN_SECONDS, $seconds ) ) : 0;
		return (bool) Transaction::run(
			fn(): bool => $this->result_locked( $user_id, $item, $course, null, $score, $seconds, $actor, $new_attempt, null, array() )['recorded']
		);
	}

	public function quiz_result_locked( int $user_id, int $item_id, int $cycle, ?float $score, int $seconds, Actor $actor, bool $new_attempt, bool $complete, array $events, int $set_flags = 0, int $clear_flags = 0, ?string $started_at = null ): array {
		$item   = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		$course = null === $item ? null : Services::course_repo()->get( $item->course_id );
		if ( null === $item || null === $course ) {
			if ( array() !== $events ) {
				( new EventWriter() )->record( ...$events );
			}
			return array(
				'recorded' => false,
				'item'     => false,
				'course'   => false,
			);
		}
		$by = null;
		if ( $complete ) {
			$decision = null === $started_at && $new_attempt
				? Services::gate()->can_complete_item( $user_id, $item_id )
				: Services::gate()->can_complete_earlier( $user_id, $item_id, $started_at );
			$allowed  = $decision->allowed || AccessReason::CONTENT_CONTROLLED === $decision->reason;
			$by       = $allowed && null === self::veto( $user_id, $item_id, $actor, CompletedBy::CONTENT ) ? CompletedBy::CONTENT : null;
		}
		$score   = null === $score ? null : max( 0.0, min( 100.0, $score ) );
		$seconds = $new_attempt ? max( 0, min( DAY_IN_SECONDS, $seconds ) ) : 0;
		return $this->result_locked( $user_id, $item, $course, $cycle, $score, $seconds, $actor, $new_attempt, $by, $events, $set_flags, $clear_flags );
	}

	private function result_locked( int $user_id, Item $item, Course $course, ?int $expect_cycle, ?float $score, int $seconds, Actor $actor, bool $new_attempt, ?CompletedBy $complete_by, array $events, int $set_flags = 0, int $clear_flags = 0 ): array {
		$none = array(
			'recorded' => false,
			'item'     => false,
			'course'   => false,
		);
		$now  = Transaction::now();
		Services::people()->lock( $user_id );
		$enrolment = Db::row( 'SELECT status, cycle FROM %i WHERE user_id = %d AND course_id = %d FOR UPDATE', Db::table( 'enrolments' ), $user_id, $course->id );
		$orgs      = array();
		$counted   = true;
		$active    = null !== $enrolment && EnrolmentStatus::ACTIVE->value === (int) $enrolment['status'] && ( null === $expect_cycle || $expect_cycle === (int) $enrolment['cycle'] );
		if ( $active && null === $complete_by && null === $score && $new_attempt && 0 !== $set_flags ) {
			$sealed = $this->sealed_locked( $user_id, $item, $course, (int) $enrolment['cycle'], $seconds, $actor, $events, $set_flags, $clear_flags, $now );
			if ( null !== $sealed ) {
				return $sealed;
			}
		}
		if ( $active ) {
			list( $orgs, $counted ) = self::active_grants( $user_id, $course->id );
		}
		if ( array() === $orgs ) {
			if ( array() !== $events ) {
				( new EventWriter() )->record( ...$events );
			}
			return $none;
		}
		$cycle    = (int) $enrolment['cycle'];
		$tries    = $new_attempt ? 1 : 0;
		$progress = $this->lock_progress( $user_id, $course->id, $cycle, $now );
		$flags = 0 !== $set_flags || 0 !== $clear_flags;
		$complete = null !== $complete_by;
		$status   = $complete ? ProgressStatus::COMPLETED->value : ProgressStatus::IN_PROGRESS->value;
		$sql      = 'INSERT IGNORE INTO %i (user_id, item_id, cycle, course_id, status' . ( null === $score ? '' : ', score' ) . ', attempts, time_spent_sec, started_at' . ( $complete ? ', completed_at, completed_by' : '' ) . ( $flags ? ', flags' : '' ) . ', updated_at) VALUES (%d, %d, %d, %d, %d' . ( null === $score ? '' : ', %f' ) . ', %d, %d, %s' . ( $complete ? ', %s, %d' : '' ) . ( $flags ? ', ' . (int) ( $set_flags & 255 ) : '' ) . ', %s)';
		$args     = array( Db::table( 'item_progress' ), $user_id, $item->id, $cycle, $course->id, $status );
		if ( null !== $score ) {
			$args[] = $score;
		}
		array_push( $args, $tries, $seconds, $now );
		if ( $complete ) {
			array_push( $args, $now, $complete_by->value );
		}
		$args[] = $now;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- the INSERT and the UPDATE are $sql: constant fragments with placeholders; every value is a replacement.
		if ( 0 === Db::query( $sql, $args ) ) {
			$ip       = Db::row( 'SELECT status FROM %i WHERE user_id = %d AND item_id = %d AND cycle = %d FOR UPDATE', Db::table( 'item_progress' ), $user_id, $item->id, $cycle );
			$complete = null !== $complete_by && ( null === $ip || ProgressStatus::COMPLETED->value !== (int) $ip['status'] );
			$status   = $complete ? ProgressStatus::COMPLETED->value : max( ProgressStatus::IN_PROGRESS->value, null === $ip ? 0 : (int) $ip['status'] );
			$sql      = 'UPDATE %i SET status = %d' . ( null === $score ? '' : ', score = %f' ) . ', attempts = attempts + %d, time_spent_sec = time_spent_sec + %d, started_at = COALESCE(started_at, %s)' . ( $complete ? ', completed_at = %s, completed_by = %d' : '' ) . ( $flags ? ', flags = (flags & ' . (int) ( ~$clear_flags & 255 ) . ') | ' . (int) ( $set_flags & 255 ) : '' ) . ', updated_at = %s WHERE user_id = %d AND item_id = %d AND cycle = %d';
			$args     = array( Db::table( 'item_progress' ), $status );
			if ( null !== $score ) {
				$args[] = $score;
			}
			array_push( $args, $tries, $seconds, $now );
			if ( $complete ) {
				array_push( $args, $now, $complete_by->value );
			}
			array_push( $args, $now, $user_id, $item->id, $cycle );
			Db::query( $sql, $args );
		}
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		if ( $seconds > 0 ) {
			Db::query( 'UPDATE %i SET time_spent_sec = time_spent_sec + %d WHERE user_id = %d AND course_id = %d AND cycle = %d', Db::table( 'progress' ), $seconds, $user_id, $course->id, $cycle );
		}
		$events[] = new Event( Verb::ITEM_RESULT, $actor, $user_id, $course->id, $item->id, 0, $cycle, $score );
		if ( $complete ) {
			$events[]  = new Event( Verb::ITEM_DONE, $actor, $user_id, $course->id, $item->id, 0, $cycle );
			$item_id   = $item->id;
			$course_id = $course->id;
			self::queue_item_completed( $user_id, $item_id, $course_id, $cycle, $actor );
		}
		if ( $new_attempt || $complete ) {
			$after = $this->apply( $user_id, $course, $cycle, $progress, $orgs, $counted, $actor, $now, true, $events );
		} else {
			( new EventWriter() )->record( ...$events );
			$after = $this->apply( $user_id, $course, $cycle, $progress, $orgs, $counted, $actor, $now, false, array() );
		}
		return array(
			'recorded' => true,
			'item'     => $complete,
			'course'   => ProgressStatus::COMPLETED === $after->status && ProgressStatus::COMPLETED->value !== (int) $progress['status'],
		);
	}

	private function sealed_locked( int $user_id, Item $item, Course $course, int $cycle, int $seconds, Actor $actor, array $events, int $set_flags, int $clear_flags, string $now ): ?array {
		$progress = Db::row( 'SELECT status FROM %i WHERE user_id = %d AND course_id = %d AND cycle = %d FOR UPDATE', Db::table( 'progress' ), $user_id, $course->id, $cycle );
		if ( null === $progress || ProgressStatus::IN_PROGRESS->value !== (int) $progress['status'] ) {
			return null;
		}
		$keep = ~$clear_flags & 255;
		Db::query( 'INSERT INTO %i (user_id, item_id, cycle, course_id, status, attempts, time_spent_sec, started_at, flags, updated_at) VALUES (%d, %d, %d, %d, %d, 1, %d, %s, %d, %s) ON DUPLICATE KEY UPDATE status = GREATEST(status, VALUES(status)), attempts = attempts + 1, time_spent_sec = time_spent_sec + VALUES(time_spent_sec), started_at = COALESCE(started_at, VALUES(started_at)), flags = (flags & %d) | VALUES(flags), updated_at = VALUES(updated_at)', Db::table( 'item_progress' ), $user_id, $item->id, $cycle, $course->id, ProgressStatus::IN_PROGRESS->value, $seconds, $now, $set_flags & 255, $now, $keep );
		Db::query( 'UPDATE %i SET time_spent_sec = time_spent_sec + %d, last_activity_at = %s, updated_at = %s WHERE user_id = %d AND course_id = %d AND cycle = %d', Db::table( 'progress' ), $seconds, $now, $now, $user_id, $course->id, $cycle );
		$events[] = new Event( Verb::ITEM_RESULT, $actor, $user_id, $course->id, $item->id, 0, $cycle, null );
		( new EventWriter() )->record( ...$events );
		Services::progress_repo()->forget( $user_id );
		Services::gate()->forget();
		return array(
			'recorded' => true,
			'item'     => false,
			'course'   => false,
		);
	}

	private static function queue_item_completed( int $user_id, int $item_id, int $course_id, int $cycle, Actor $actor ): void {
		Transaction::after_commit(
			static function () use ( $user_id, $item_id, $course_id, $cycle, $actor ): void {
				do_action( 'rooster_lms_item_completed', $user_id, $item_id, $course_id, $cycle, $actor->user_id );
			}
		);
	}

	private static function veto( int $user_id, int $item_id, Actor $actor, CompletedBy $by ): ?string {
		$veto = apply_filters( 'rooster_lms_item_completion_veto', null, $user_id, $item_id, $actor, $by );
		return is_string( $veto ) && '' !== $veto ? sanitize_key( $veto ) : null;
	}

	public function start_new_cycle( int $user_id, int $course_id, Actor $actor, int $offering_id = 0, int $opener_org = -1 ): int {
		if ( $user_id <= 0 || null === Services::course_repo()->get( $course_id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( Services::course_repo()->get( $course_id )->is_archived() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => AccessReason::COURSE_ARCHIVED->value ) );
		}
		if ( ! $actor->is_trusted() && ! $actor->is_site_admin() ) {
			$allowed = false;
			if ( ! $actor->is_learner() && $actor->user_id > 0 ) {
				foreach ( Services::grant_repo()->active_for( $user_id, $course_id ) as $grant ) {
					if ( $opener_org > 0 && $grant->org_id !== $opener_org ) {
						continue;
					}
					if ( $grant->org_id > 0 && \RoosterLMS\Domain\Users::can( $actor->user_id, 'rooster_lms_assign_org_member', $grant->org_id, $user_id ) ) {
						$allowed = true;
						break;
					}
				}
			}
			if ( ! $allowed ) {
				DomainError::raise( ErrorCode::FORBIDDEN );
			}
		}
		$org_id = 0;
		if ( $offering_id > 0 ) {
			Services::offering_repo()->forget();
			$offering = Services::offering_repo()->get( $offering_id );
			if ( null === $offering ) {
				DomainError::raise( ErrorCode::NOT_FOUND );
			}
			if ( $opener_org >= 0 && $opener_org !== $offering->org_id ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'offering_org' ) );
			}
			\RoosterLMS\Domain\Authorize::org_write( $actor, $offering->org_id );
			$org_id     = $offering->org_id;
			$opener_org = $offering->org_id;
		}
		$opened = Transaction::run(
			function () use ( $user_id, $course_id, $actor, $offering_id, $org_id, $opener_org ): array {
				if ( $offering_id > 0 ) {
					Services::people()->lock( $user_id );
					\RoosterLMS\Orgs\OfferingService::assert_member( $org_id, $user_id );
				}
				return $this->open_cycle_locked( $user_id, $course_id, $actor, $offering_id, 0, $opener_org );
			}
		);
		Services::enrolment_repo()->forget( $user_id );
		Services::progress_repo()->forget( $user_id );
		Services::prerequisite_repo()->forget( $user_id );
		Services::offering_repo()->forget_states( $user_id );
		Services::gate()->forget();
		return (int) $opened['cycle'];
	}

	public function open_cycle_locked( int $user_id, int $course_id, Actor $actor, int $offering_id = 0, int $run_id = 0, int $opener_org = -1 ): array {
		$now = Transaction::now();
		Services::people()->lock( $user_id );
		$enrolment = Db::row( 'SELECT id, status, cycle FROM %i WHERE user_id = %d AND course_id = %d FOR UPDATE', Db::table( 'enrolments' ), $user_id, $course_id );
		if ( null === $enrolment || EnrolmentStatus::ACTIVE->value !== (int) $enrolment['status'] ) {
			DomainError::raise( ErrorCode::NOT_ENROLLED, array( 'reason' => AccessReason::NOT_ENROLLED->value ) );
		}
		$old                    = (int) $enrolment['cycle'];
		$new                    = $old + 1;
		list( $orgs, $counted ) = self::active_grants( $user_id, $course_id );
		$prev_row = Db::row( 'SELECT status, steer_org_id FROM %i WHERE user_id = %d AND course_id = %d AND cycle = %d FOR UPDATE', Db::table( 'progress' ), $user_id, $course_id, $old );
		$prev     = null === $prev_row ? null : $prev_row['status'];
		$was      = null === $prev ? ProgressStatus::NOT_STARTED->value : (int) $prev;
		if ( $offering_id > 0 && $opener_org < 0 ) {
			$opener_org = (int) ( Services::offering_repo()->get( $offering_id )?->org_id ?? -1 );
		}
		$old_pin = null === $prev_row || null === $prev_row['steer_org_id'] ? null : (int) $prev_row['steer_org_id'];
		self::assert_steering_locked( $user_id, $course_id, $old, $actor, $opener_org, $orgs, ProgressStatus::COMPLETED->value !== $was || null === $prev_row );
		if ( $opener_org >= 0 ) {
			$pin = $opener_org;
		} else {
			$pin = null !== $old_pin && in_array( $old_pin, $orgs, true ) ? $old_pin : null;
		}
		Db::query( 'UPDATE %i SET cycle = %d, updated_at = %s WHERE id = %d', Db::table( 'enrolments' ), $new, $now, (int) $enrolment['id'] );
		$exists = Db::value( 'SELECT status FROM %i WHERE user_id = %d AND course_id = %d AND cycle = %d FOR UPDATE', Db::table( 'progress' ), $user_id, $course_id, $new );
		if ( null === $exists ) {
			$total = self::required_totals( $user_id, array( $course_id ), null === $pin ? array() : array( $course_id => $pin ) )[ $course_id ] ?? 0;
			if ( null === $pin ) {
				Db::query( 'INSERT INTO %i (user_id, course_id, cycle, status, items_total, updated_at, steer_org_id) VALUES (%d, %d, %d, 0, %d, %s, NULL)', Db::table( 'progress' ), $user_id, $course_id, $new, $total, $now );
			} else {
				Db::query( 'INSERT INTO %i (user_id, course_id, cycle, status, items_total, updated_at, steer_org_id) VALUES (%d, %d, %d, 0, %d, %s, %d)', Db::table( 'progress' ), $user_id, $course_id, $new, $total, $now, $pin );
			}
			$is = ProgressStatus::NOT_STARTED->value;
		} else {
			$is = (int) $exists;
		}
		$oe_id = 0;
		if ( $offering_id > 0 ) {
			$offering = Db::row( 'SELECT org_id, course_id, state FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'offerings' ), $offering_id );
			if ( null === $offering ) {
				DomainError::raise( ErrorCode::NOT_FOUND );
			}
			if ( \RoosterLMS\Orgs\Offering::OPEN !== (int) $offering['state'] ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'offering_closed' ) );
			}
			if ( (int) $offering['course_id'] !== $course_id ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'offering_course' ) );
			}
			if ( null !== Db::row( 'SELECT id FROM %i WHERE offering_id = %d AND user_id = %d FOR UPDATE', Db::table( 'offering_enrolments' ), $offering_id, $user_id ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'offering_enrolled' ) );
			}
			Db::query( 'INSERT INTO %i (offering_id, user_id, course_id, cycle, status, joined_at, added_by, run_id) VALUES (%d, %d, %d, %d, %d, %s, %d, %d)', Db::table( 'offering_enrolments' ), $offering_id, $user_id, $course_id, $new, \RoosterLMS\Orgs\OfferingEnrolment::ACTIVE, $now, max( 0, $actor->user_id ), max( 0, $run_id ) );
			$oe_id = Db::insert_id();
			( new EventWriter() )->record( new Event( Verb::OFFERING_ENROLLED, $actor, $user_id, $course_id, 0, (int) $offering['org_id'], $new, 1.0, $oe_id ) );
			\RoosterLMS\Orgs\OfferingService::enrolment_changed( $oe_id, $offering_id, $user_id, $course_id, $new, 1 );
		}
		if ( $was !== $is ) {
			$from  = Stats::bucket( $was, -1 );
			$to    = Stats::bucket( $is, 1 );
			$stats = new Stats();
			if ( $counted ) {
				$stats->course( $course_id, 0, $from[1] + $to[1], $from[2] + $to[2] );
			}
			$stats->org( $orgs, $course_id, 0, $from[0] + $to[0], $from[1] + $to[1], $from[2] + $to[2], $user_id );
		}
		( new EventWriter() )->record( new Event( Verb::RESET, $actor, $user_id, $course_id, 0, 0, $new, (float) $old, (int) $enrolment['id'] ) );
		Transaction::after_commit(
			static function () use ( $user_id, $course_id, $new, $actor, $offering_id ): void {
				do_action( 'rooster_lms_cycle_opened', $user_id, $course_id, $new, $actor->user_id, $offering_id );
			}
		);
		return array(
			'cycle'                 => $new,
			'offering_enrolment_id' => $oe_id,
		);
	}

	public function import_progress( int $user_id, int $course_id, ImportedProgress $p, Actor $actor ): ProgressSnapshot {
		if ( ! $actor->is_import() ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course || $user_id <= 0 ) {
			return ProgressSnapshot::empty( $user_id, $course_id );
		}
		return Transaction::run(
			function () use ( $user_id, $course, $p, $actor ): ProgressSnapshot {
			$now = Transaction::now();
				Services::people()->lock( $user_id );
				$enrolment = Db::row( 'SELECT status, cycle FROM %i WHERE user_id = %d AND course_id = %d FOR UPDATE', Db::table( 'enrolments' ), $user_id, $course->id );
				if ( null === $enrolment ) {
					return ProgressSnapshot::empty( $user_id, $course->id );
				}
				$cycle                  = (int) $enrolment['cycle'];
				list( $orgs, $counted ) = self::active_grants( $user_id, $course->id );
				$active                 = EnrolmentStatus::ACTIVE->value === (int) $enrolment['status'] && $counted;
				$progress               = $this->lock_progress( $user_id, $course->id, $cycle, $now );
				$events                 = array();
				$items = array();
				foreach ( $p->items as $item_id => $completed_at ) {
					if ( (int) $item_id > 0 && is_string( $completed_at ) && '' !== $completed_at ) {
						$items[ (int) $item_id ] = $completed_at;
					}
				}
				if ( array() !== $items ) {
					$valid = array_map(
						'intval',
						Db::col( 'SELECT id FROM %i WHERE course_id = %d AND id IN (' . implode( ',', array_fill( 0, count( $items ), '%d' ) ) . ') ORDER BY id LOCK IN SHARE MODE', array_merge( array( Db::table( 'items' ), $course->id ), array_keys( $items ) ) )
					);
					$have  = array();
					foreach ( Db::rows( 'SELECT item_id, status, completed_at FROM %i WHERE user_id = %d AND course_id = %d AND cycle = %d FOR UPDATE', Db::table( 'item_progress' ), $user_id, $course->id, $cycle ) as $row ) {
						$have[ (int) $row['item_id'] ] = $row;
					}
					foreach ( $valid as $item_id ) {
						$at  = $items[ $item_id ];
						$old = $have[ $item_id ] ?? null;
						if ( null === $old ) {
							Db::query( 'INSERT INTO %i (user_id, item_id, cycle, course_id, status, started_at, completed_at, completed_by, updated_at) VALUES (%d, %d, %d, %d, %d, %s, %s, %d, %s)', Db::table( 'item_progress' ), $user_id, $item_id, $cycle, $course->id, ProgressStatus::COMPLETED->value, $at, $at, CompletedBy::IMPORT->value, $now );
						} elseif ( ProgressStatus::COMPLETED->value !== (int) $old['status'] || ( null !== $old['completed_at'] && $at < (string) $old['completed_at'] ) ) {
							$keep = ProgressStatus::COMPLETED->value === (int) $old['status'] && null !== $old['completed_at'] ? min( $at, (string) $old['completed_at'] ) : $at;
							Db::query( 'UPDATE %i SET status = %d, completed_at = %s, completed_by = %d, started_at = COALESCE(started_at, %s), updated_at = %s WHERE user_id = %d AND item_id = %d AND cycle = %d', Db::table( 'item_progress' ), ProgressStatus::COMPLETED->value, $keep, CompletedBy::IMPORT->value, $keep, $now, $user_id, $item_id, $cycle );
						} else {
							continue;
						}
						$events[] = new Event( Verb::ITEM_DONE, $actor, $user_id, $course->id, $item_id, 0, $cycle, null, $actor->ref_id, $at );
					}
				}
				$in_progress = array();
				foreach ( $p->started as $item_id => $started_at ) {
					if ( (int) $item_id > 0 && is_string( $started_at ) && '' !== $started_at && ! isset( $items[ (int) $item_id ] ) ) {
						$in_progress[ (int) $item_id ] = $started_at;
					}
				}
				if ( array() !== $in_progress ) {
					$valid = array_map(
						'intval',
						Db::col( 'SELECT id FROM %i WHERE course_id = %d AND id IN (' . implode( ',', array_fill( 0, count( $in_progress ), '%d' ) ) . ') ORDER BY id LOCK IN SHARE MODE', array_merge( array( Db::table( 'items' ), $course->id ), array_keys( $in_progress ) ) )
					);
					foreach ( $valid as $item_id ) {
						Db::query( 'INSERT INTO %i (user_id, item_id, cycle, course_id, status, started_at, updated_at) VALUES (%d, %d, %d, %d, %d, %s, %s) ON DUPLICATE KEY UPDATE updated_at = updated_at', Db::table( 'item_progress' ), $user_id, $item_id, $cycle, $course->id, ProgressStatus::IN_PROGRESS->value, $in_progress[ $item_id ], $now );
					}
				}
				$hidden  = Services::programme_gate()->hidden_items( $user_id, $course->id );
				$counts  = $this->counts_locked( $user_id, $course->id, $cycle, $hidden );
				$engine  = ( new CompletionEngine() )->evaluate( $course, $counts['done'], $counts['total'], ProgressStatus::tryFrom( (int) $progress['status'] ) ?? ProgressStatus::NOT_STARTED, null !== $progress['started_at'] || null !== $p->started_at );
				$status  = max( $engine['status']->value, $p->status->value, (int) $progress['status'] );
				$percent = max( $engine['percent'], max( 0, min( 100, $p->percent ) ), ProgressStatus::COMPLETED->value === $status ? 100 : 0 );
				$started = self::earliest( null === $progress['started_at'] ? null : (string) $progress['started_at'], $p->started_at );
				if ( null === $started && $status > ProgressStatus::NOT_STARTED->value ) {
					$started = $p->completed_at;
				}
				$flags     = (int) ( $progress['flags'] ?? 0 ) | $p->flags | ProgressFlag::IMPORTED->value;
				$completed = null === $progress['completed_at'] ? null : (string) $progress['completed_at'];
				if ( ProgressStatus::COMPLETED->value === $status && null === $completed ) {
					$completed = $p->completed_at;
					if ( null === $completed ) {
						$flags |= ProgressFlag::DATE_UNKNOWN->value;
					}
				}
				$previous = (int) $progress['status'];
				$sql      = 'UPDATE %i SET items_done = %d, items_total = %d, percent = %d, status = %d, flags = %d, updated_at = %s'
					. ( null !== $started ? ', started_at = %s' : '' )
					. ( null !== $completed ? ', completed_at = %s' : '' )
					. ' WHERE user_id = %d AND course_id = %d AND cycle = %d';
				$args     = array( Db::table( 'progress' ), $counts['done'], $counts['total'], $percent, $status, $flags, $now );
				foreach ( array( $started, $completed ) as $value ) {
					if ( null !== $value ) {
						$args[] = $value;
					}
				}
				array_push( $args, $user_id, $course->id, $cycle );
				Db::query( $sql, $args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the query is built above from constant SQL and placeholders only; every value is a replacement.
				if ( null === $progress['started_at'] && null !== $started ) {
					$events[] = new Event( Verb::STARTED, $actor, $user_id, $course->id, 0, 0, $cycle, null, $actor->ref_id, $started );
				}
				if ( ProgressStatus::COMPLETED->value === $status && ProgressStatus::COMPLETED->value !== $previous ) {
					$events[] = new Event( Verb::COMPLETED, $actor, $user_id, $course->id, 0, 0, $cycle, (float) $percent, $actor->ref_id, $completed );
				}
				( new EventWriter() )->record( ...$events );
				if ( $active && $status !== $previous ) {
					$old   = Stats::bucket( $previous, -1 );
					$new   = Stats::bucket( $status, 1 );
					$stats = new Stats();
					$stats->course( $course->id, 0, $old[1] + $new[1], $old[2] + $new[2] );
					$stats->org( $orgs, $course->id, 0, $old[0] + $new[0], $old[1] + $new[1], $old[2] + $new[2], $user_id );
				}
				Services::progress_repo()->forget( $user_id );
				Services::prerequisite_repo()->forget( $user_id );
				Services::gate()->forget();
				return new ProgressSnapshot( $user_id, $course->id, $cycle, ProgressStatus::from( $status ), $percent, $counts['done'], $counts['total'], $started, $completed, null === $progress['last_activity_at'] ? null : (string) $progress['last_activity_at'] );
			}
		);
	}

	public function refresh_denominators( int $user_id, array $course_ids, Actor $actor ): bool {
		$course_ids = \RoosterLMS\Content\CourseRepository::ids( $course_ids );
		if ( array() === $course_ids ) {
			return false;
		}
		$stored = array();
		foreach ( Db::rows(

				'SELECT p.course_id, p.items_total FROM %i e JOIN %i p ON p.user_id = e.user_id AND p.course_id = e.course_id AND p.cycle = e.cycle
				WHERE e.user_id = %d AND e.course_id IN (' . implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) . ') FOR UPDATE',
				array_merge( array( Db::table( 'enrolments' ), Db::table( 'progress' ), $user_id ), $course_ids )

		) as $row ) {
			$stored[ (int) $row['course_id'] ] = (int) $row['items_total'];
		}
		if ( array() === $stored ) {
			return false;
		}
		$changed  = false;
		$expected = self::required_totals( $user_id, array_keys( $stored ) );
		foreach ( $stored as $course_id => $total ) {
			if ( ( $expected[ $course_id ] ?? 0 ) !== $total ) {
				$this->recompute_learner( $user_id, $course_id, $actor );
				$changed = true;
			}
		}
		return $changed;
	}

	public static function required_totals( int $user_id, array $course_ids, array $steer = array() ): array {
		$course_ids = \RoosterLMS\Content\CourseRepository::ids( $course_ids );
		if ( array() === $course_ids ) {
			return array();
		}
		global $wpdb;
		$hidden = array();
		foreach ( Services::programme_gate()->hidden_items_many( $user_id, $course_ids, $steer ) as $items ) {
			$hidden = array_merge( $hidden, $items );
		}
		$out  = array_fill_keys( $course_ids, 0 );
		$rows = Db::rows(
			SqlPart::of( 'SELECT i.course_id, COUNT(*) AS n' )->add( SqlPart::of( ' FROM %i i JOIN %i u ON u.id = i.unit_id AND u.state = %d WHERE i.course_id IN (' . implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) . ') AND i.state = 1 AND i.is_required = 1', array_merge( array( Db::table( 'items' ), Db::table( 'units' ), ObjectState::ACTIVE->value ), $course_ids ) ) )->add( array() === $hidden ? SqlPart::of( '' ) : SqlPart::of( ' AND i.id NOT IN (' . implode( ',', array_fill( 0, count( $hidden ), '%d' ) ) . ')', $hidden ) )->add( ' GROUP BY i.course_id LOCK IN SHARE MODE' )
		);
		foreach ( $rows as $row ) {
			$out[ (int) $row['course_id'] ] = (int) $row['n'];
		}
		return $out;
	}

	public function recompute_course_batch( int $course_id, int $status = 1, int $after_id = 0, int $limit = 200 ): ?array {
		$limit = max( 1, $limit );
		$rows  = Db::rows( 'SELECT id, user_id FROM %i WHERE course_id = %d AND status = %d AND id > %d ORDER BY id LIMIT %d /* outside-tx */', Db::table( 'enrolments' ), $course_id, $status, $after_id, $limit );
		foreach ( $rows as $row ) {
			$this->recompute_learner( (int) $row['user_id'], $course_id, Actor::job() );
		}
		if ( count( $rows ) === $limit ) {
			return array(
				'status'   => $status,
				'after_id' => (int) $rows[ $limit - 1 ]['id'],
			);
		}
		return $status >= EnrolmentStatus::PENDING->value ? null : array(
			'status'   => $status + 1,
			'after_id' => 0,
		);
	}

	public function schedule_recompute( int $course_id ): void {
		if ( $course_id <= 0 ) {
			return;
		}
		Transaction::run(
			static function () use ( $course_id ): void {
			$kind = self::kind( $course_id );
				$row  = Db::row( 'SELECT id, status, cursor_json FROM %i WHERE kind = %s ORDER BY id DESC LIMIT 1 FOR UPDATE', Db::table( 'runs' ), $kind );
				if ( null === $row ) {
					$cursor = array(
						'gen'      => 1,
						'job_gen'  => 0,
						'status'   => 1,
						'after_id' => 0,
					);
					Db::query( 'INSERT INTO %i (kind, status, cursor_json, actor_id) VALUES (%s, 1, %s, 0)', Db::table( 'runs' ), $kind, wp_json_encode( $cursor ) );
					$enqueue = true;
				} else {
					$cursor        = self::cursor( (string) $row['cursor_json'] );
					$cursor['gen'] = $cursor['gen'] + 1;
					$enqueue       = 3 === (int) $row['status'];
					if ( $enqueue ) {
						$cursor['status']   = 1;
						$cursor['after_id'] = 0;
						Db::query( 'UPDATE %i SET status = 1, cursor_json = %s, started_at = NULL, finished_at = NULL WHERE id = %d', Db::table( 'runs' ), wp_json_encode( $cursor ), (int) $row['id'] );
					} else {
						Db::query( 'UPDATE %i SET cursor_json = %s WHERE id = %d', Db::table( 'runs' ), wp_json_encode( $cursor ), (int) $row['id'] );
					}
				}
				Transaction::after_commit(
					static function () use ( $course_id, $enqueue ): void {
						if ( $enqueue ) {
							self::enqueue( $course_id );
						} else {
							self::ensure_queued( $course_id );
						}
					}
				);
			}
		);
	}

	public static function enqueue( int $course_id ): void {
		if ( ! did_action( 'action_scheduler_init' ) ) {
			if ( array() === self::$deferred ) {
				add_action( 'action_scheduler_init', array( self::class, 'enqueue_deferred' ) );
			}
			self::$deferred[] = $course_id;
			return;
		}
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::JOB_HOOK, array( $course_id ), self::JOB_GROUP, false );
		}
	}

	public static function ensure_queued( int $course_id ): void {
		if ( ! did_action( 'action_scheduler_init' ) ) {
			self::enqueue( $course_id );
			return;
		}
		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::JOB_HOOK, array( $course_id ), self::JOB_GROUP ) ) {
			self::enqueue( $course_id );
		}
	}

	public static function enqueue_deferred(): void {
		$courses        = array_values( array_unique( self::$deferred ) );
		self::$deferred = array();
		foreach ( $courses as $course_id ) {
			self::ensure_queued( $course_id );
		}
	}

	public static function deferred(): array {
		return self::$deferred;
	}

	public static function kind( int $course_id ): string {
		return 'recompute:' . $course_id;
	}

	public static function cursor( string $json ): array {
		$data = json_decode( $json, true );
		$data = is_array( $data ) ? $data : array();
		return array(
			'gen'      => (int) ( $data['gen'] ?? 1 ),
			'job_gen'  => (int) ( $data['job_gen'] ?? 0 ),
			'status'   => max( 1, (int) ( $data['status'] ?? 1 ) ),
			'after_id' => max( 0, (int) ( $data['after_id'] ?? 0 ) ),
			'fails'    => max( 0, (int) ( $data['fails'] ?? 0 ) ),
		);
	}

	private function apply( int $user_id, Course $course, int $cycle, array $progress, array $orgs, bool $active, Actor $actor, string $now, bool $activity, array $events ): ProgressSnapshot {
		$counts   = $this->counts_locked( $user_id, $course->id, $cycle, Services::programme_gate()->hidden_items( $user_id, $course->id ) );
		$total    = $counts['total'];
		$done     = $counts['done'];
		$previous = ProgressStatus::tryFrom( (int) $progress['status'] ) ?? ProgressStatus::NOT_STARTED;
		$started  = $activity || null !== $progress['started_at'];
		$final    = CompletionRule::FINAL_QUIZ === $course->completion_rule ? $this->final_quiz( $user_id, $course->id, $cycle ) : null;
		$result   = ( new CompletionEngine() )->evaluate( $course, $done, $total, $previous, $started, null === $final ? null : $final['passed'] );
		$status   = $result['status'];
		$percent  = $result['percent'];
		if ( ( (int) ( $progress['flags'] ?? 0 ) & ProgressFlag::IMPORTED->value ) !== 0 ) {
			$percent = max( $percent, (int) $progress['percent'] );
		}

		$started_now   = null === $progress['started_at'] && ProgressStatus::NOT_STARTED !== $status;
		$completed_now = ProgressStatus::COMPLETED === $status && ProgressStatus::COMPLETED !== $previous;
		$same          = $done === (int) $progress['items_done'] && $total === (int) $progress['items_total']
			&& $percent === (int) $progress['percent'] && $status === $previous;
		$quiz_result = null === $final ? null : $final['result'];
		$quiz_score  = null === $final ? null : $final['score'];
		if ( null !== $final ) {
			$same = $same && (int) ( $progress['result'] ?? 0 ) === $quiz_result
				&& ( null === $progress['score'] ? null : round( (float) $progress['score'], 2 ) ) === ( null === $quiz_score ? null : round( $quiz_score, 2 ) );
		}
		if ( $same && ! $activity ) {
			return ProgressSnapshot::from_row( $progress );
		}
		$started_at   = null !== $progress['started_at'] ? (string) $progress['started_at'] : ( $started_now ? $now : null );
		$completed_at = null !== $progress['completed_at'] ? (string) $progress['completed_at'] : ( ProgressStatus::COMPLETED === $status ? $now : null );
		$last         = $activity ? $now : ( null === $progress['last_activity_at'] ? null : (string) $progress['last_activity_at'] );
		$expires      = null;
		if ( $completed_now && null !== $course->validity_days ) {
			$expires = gmdate( 'Y-m-d H:i:s', (int) strtotime( $completed_at . ' UTC' ) + $course->validity_days * DAY_IN_SECONDS );
		}
		$sql  = 'UPDATE %i SET items_done = %d, items_total = %d, percent = %d, status = %d, updated_at = %s'
			. ( null !== $quiz_result ? ', result = %d' : '' )
			. ( null !== $final ? ( null === $quiz_score ? ', score = NULL' : ', score = %f' ) : '' )
			. ( null !== $started_at ? ', started_at = %s' : '' )
			. ( null !== $completed_at ? ', completed_at = %s' : '' )
			. ( null !== $last ? ', last_activity_at = %s' : '' )
			. ( null !== $expires ? ', expires_at = %s' : '' )
			. ' WHERE user_id = %d AND course_id = %d AND cycle = %d';
		$args = array( Db::table( 'progress' ), $done, $total, $percent, $status->value, $now );
		if ( null !== $quiz_result ) {
			$args[] = $quiz_result;
		}
		if ( null !== $final && null !== $quiz_score ) {
			$args[] = $quiz_score;
		}
		foreach ( array( $started_at, $completed_at, $last, $expires ) as $value ) {
			if ( null !== $value ) {
				$args[] = $value;
			}
		}
		array_push( $args, $user_id, $course->id, $cycle );
		Db::query( $sql, $args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the query is built above from constant SQL and placeholders only; every value is a replacement.

		if ( $started_now ) {
			$events[] = new Event( Verb::STARTED, $actor, $user_id, $course->id, 0, 0, $cycle );
		}
		if ( $completed_now ) {
			$events[] = new Event( Verb::COMPLETED, $actor, $user_id, $course->id, 0, 0, $cycle, (float) $percent );
			$course_id = $course->id;
			Transaction::after_commit(
				static function () use ( $user_id, $course_id, $cycle ): void {
					do_action( 'rooster_lms_course_completed', $user_id, $course_id, $cycle );
				}
			);
		}
		( new EventWriter() )->record( ...$events );

		if ( $active && $status !== $previous ) {
			$old   = Stats::bucket( $previous->value, -1 );
			$new   = Stats::bucket( $status->value, 1 );
			$stats = new Stats();
			$stats->course( $course->id, 0, $old[1] + $new[1], $old[2] + $new[2] );
			$stats->org( $orgs, $course->id, 0, $old[0] + $new[0], $old[1] + $new[1], $old[2] + $new[2], $user_id );
		}
		Services::progress_repo()->forget( $user_id );
		Services::prerequisite_repo()->forget( $user_id );
		Services::gate()->forget();
		return new ProgressSnapshot( $user_id, $course->id, $cycle, $status, $percent, $done, $total, $started_at, $completed_at, $last );
	}

	private function final_quiz( int $user_id, int $course_id, int $cycle ): ?array {
		$hidden = Services::programme_gate()->hidden_items( $user_id, $course_id );
		$quiz   = array();
		foreach ( Services::curriculum_repo()->outline( $course_id )->items as $item ) {
			$unit = Services::unit_repo()->get_many( array( $item->unit_id ) )[ $item->unit_id ] ?? null;
			if ( $item->is_required && null !== $unit && UnitType::QUIZ === $unit->type && ! in_array( $item->id, $hidden, true ) ) {
				$quiz[ $item->id ] = \RoosterLMS\Assessment\QuizMode::GRADED->value === $unit->quiz_mode;
			}
		}
		if ( array() === $quiz ) {
			return null;
		}
		global $wpdb;
		$rows = array();
		$sql  = SqlPart::of( 'SELECT item_id' )->add( SqlPart::of( ', MAX(result = %d) AS passed, MAX(status IN (%d, %d)) AS final, MAX(CASE WHEN status = %d THEN score_pct END) AS best, MAX(status IN (%d, %d)) AS submitted, MAX(status IN (%d, %d) AND mode = %d) AS graded FROM %i WHERE user_id = %d AND cycle = %d AND ', QuizResult::PASSED->value, AttemptStatus::GRADED->value, AttemptStatus::ABANDONED->value, AttemptStatus::GRADED->value, AttemptStatus::GRADED->value, AttemptStatus::NEEDS_REVIEW->value, AttemptStatus::GRADED->value, AttemptStatus::NEEDS_REVIEW->value, \RoosterLMS\Assessment\QuizMode::GRADED->value, Db::table( 'attempts' ), $user_id, $cycle ) )->add( \RoosterLMS\Assessment\Attempt::visible_sql() )->add( SqlPart::of( ' AND item_id IN (' . implode( ',', array_fill( 0, count( $quiz ), '%d' ) ) . ') GROUP BY item_id', array_keys( $quiz ) ) )->add( ' LOCK IN SHARE MODE' );
		foreach ( Db::rows( $sql ) as $r ) {
			$rows[ (int) $r['item_id'] ] = $r;
		}
		$final = null;
		foreach ( $quiz as $item_id => $graded_now ) {
			$r      = $rows[ $item_id ] ?? null;
			$graded = ( null !== $r && 1 === (int) $r['submitted'] ) ? 1 === (int) $r['graded'] : $graded_now;
			if ( $graded ) {
				$final = $item_id;
			}
		}
		if ( null === $final ) {
			return null;
		}
		$row    = $rows[ $final ] ?? array();
		$passed = 1 === (int) ( $row['passed'] ?? 0 );
		$result = $passed ? ProgressResult::PASSED->value : ( 1 === (int) ( $row['final'] ?? 0 ) ? ProgressResult::FAILED->value : ProgressResult::NONE->value );
		return array(
			'item_id' => $final,
			'passed'  => $passed,
			'result'  => $result,
			'score'   => null === ( $row['best'] ?? null ) ? null : (float) $row['best'],
		);
	}

	private function lock_progress( int $user_id, int $course_id, int $cycle, string $now ): array {
		$read = static fn(): ?array => Db::row( 'SELECT user_id, course_id, cycle, status, result, percent, score, items_done, items_total, started_at, completed_at, last_activity_at, flags FROM %i WHERE user_id = %d AND course_id = %d AND cycle = %d FOR UPDATE', Db::table( 'progress' ), $user_id, $course_id, $cycle );
		$row  = $read();
		if ( null === $row ) {
			Db::query( 'INSERT INTO %i (user_id, course_id, cycle, status, updated_at) VALUES (%d, %d, %d, 0, %s)', Db::table( 'progress' ), $user_id, $course_id, $cycle, $now );
			$row = $read();
		}
		return (array) $row;
	}

	private function counts_locked( int $user_id, int $course_id, int $cycle, array $hidden ): array {
		global $wpdb;
		$hidden = array_values( array_map( 'intval', $hidden ) );
		$row    = Db::row(
			SqlPart::of( 'SELECT COALESCE(SUM(i.is_required = 1), 0) AS total, COALESCE(SUM(i.is_required = 1 AND ip.status = 2), 0) AS done' )->add( SqlPart::of(
				'
				FROM %i i
				JOIN %i u ON u.id = i.unit_id AND u.state = %d
				LEFT JOIN %i ip ON ip.item_id = i.id AND ip.user_id = %d AND ip.cycle = %d
				WHERE i.course_id = %d AND i.state = 1',
				Db::table( 'items' ),
				Db::table( 'units' ),
				ObjectState::ACTIVE->value,
				Db::table( 'item_progress' ),
				$user_id,
				$cycle,
				$course_id
			) )->add( array() === $hidden ? SqlPart::of( '' ) : SqlPart::of( ' AND i.id NOT IN (' . implode( ',', array_fill( 0, count( $hidden ), '%d' ) ) . ')', $hidden ) )->add( ' LOCK IN SHARE MODE' )
		);
		return array(
			'total' => (int) ( $row['total'] ?? 0 ),
			'done'  => (int) ( $row['done'] ?? 0 ),
		);
	}

	public static function in_scope_items( array $user_ids, array $course_ids ): array {
		$user_ids   = \RoosterLMS\Content\CourseRepository::ids( $user_ids );
		$course_ids = \RoosterLMS\Content\CourseRepository::ids( $course_ids );
		$out        = array(
			'items'      => array(),
			'programmed' => array(),
		);
		if ( array() === $user_ids || array() === $course_ids ) {
			return $out;
		}
		$rows = Db::rows(

				'SELECT /* outside-tx */ sc.user_id, sc.course_id, i.id AS item_id, COALESCE(ip.status = %d, 0) AS done,
					EXISTS ( SELECT 1 FROM %i m WHERE m.user_id = sc.user_id AND m.left_at IS NULL AND m.job_role_id > 0 ) AS programmed
				FROM (
					SELECT g.user_id, g.course_id FROM %i g LEFT JOIN %i s ON s.grant_id = g.id
					WHERE g.user_id IN (' . implode( ',', array_fill( 0, count( $user_ids ), '%d' ) ) . ') AND g.course_id IN (' . implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) . ') AND g.revoked_at IS NULL
					GROUP BY g.user_id, g.course_id HAVING SUM(s.grant_id IS NULL OR ( g.sources & %d ) <> 0) = 0
				) sc
				JOIN %i e ON e.user_id = sc.user_id AND e.course_id = sc.course_id
				LEFT JOIN %i i ON i.course_id = sc.course_id AND i.state = 1 AND i.is_required = 1
					AND EXISTS ( SELECT 1 FROM %i u WHERE u.id = i.unit_id AND u.state = %d )
					AND EXISTS ( SELECT 1 FROM %i g2 JOIN %i s2 ON s2.grant_id = g2.id WHERE g2.user_id = sc.user_id AND g2.course_id = sc.course_id AND g2.revoked_at IS NULL AND ( ( s2.kind = %d AND s2.scope_id = i.section_id ) OR ( s2.kind = %d AND s2.scope_id = i.id ) ) )
				LEFT JOIN %i ip ON ip.item_id = i.id AND ip.user_id = sc.user_id AND ip.cycle = e.cycle',
				array_merge(
					array( ProgressStatus::COMPLETED->value, Db::table( 'org_members' ), Db::table( 'grants' ), Db::table( 'grant_scope' ) ),
					$user_ids,
					$course_ids,
					array( \RoosterLMS\Enrolment\GrantScope::WHOLE_SOURCES, Db::table( 'enrolments' ), Db::table( 'items' ), Db::table( 'units' ), ObjectState::ACTIVE->value, Db::table( 'grants' ), Db::table( 'grant_scope' ), \RoosterLMS\Enrolment\ScopeKind::SECTION->value, \RoosterLMS\Enrolment\ScopeKind::ITEM->value, Db::table( 'item_progress' ) )
				)

		);
		foreach ( $rows as $row ) {
			$user_id   = (int) $row['user_id'];
			$course_id = (int) $row['course_id'];
			if ( ! isset( $out['items'][ $user_id ][ $course_id ] ) ) {
				$out['items'][ $user_id ][ $course_id ] = array();
			}
			if ( null !== $row['item_id'] ) {
				$out['items'][ $user_id ][ $course_id ][ (int) $row['item_id'] ] = 1 === (int) $row['done'];
			}
			if ( 1 === (int) $row['programmed'] ) {
				$out['programmed'][ $user_id ] = true;
			}
		}
		return $out;
	}

	private static function may_complete_content( CompletedBy $by, Actor $actor ): bool {
		return match ( $by ) {
			CompletedBy::SYSTEM, CompletedBy::CONTENT => true,
			CompletedBy::ADMIN => $actor->is_site_admin(),
			CompletedBy::IMPORT => $actor->is_import(),
			default => false,
		};
	}

	public static function assert_steering_locked( int $user_id, int $course_id, int $cycle, Actor $actor, int $opener_org, ?array $granting, ?bool $open ): bool {
		if ( $opener_org <= 0 || $actor->is_trusted() || $actor->is_site_admin() || $actor->user_id <= 0 ) {
			return false;
		}
		if ( ! \RoosterLMS\Orgs\OrgScope::for_user( $actor->user_id )->multi_org( $opener_org ) ) {
			return false;
		}
		if ( (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE user_id = %d AND left_at IS NULL LOCK IN SHARE MODE', Db::table( 'org_members' ), $user_id ) < 2 ) {
			return false;
		}
		$granting = $granting ?? self::active_grants( $user_id, $course_id )[0];
		if ( ! in_array( $opener_org, array_map( 'intval', $granting ), true ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		if ( null === $open ) {
			$status = Db::value( 'SELECT status FROM %i WHERE user_id = %d AND course_id = %d AND cycle = %d FOR UPDATE', Db::table( 'progress' ), $user_id, $course_id, $cycle );
			$open   = ProgressStatus::COMPLETED->value !== (int) ( $status ?? ProgressStatus::NOT_STARTED->value );
		}
		if ( $open && Services::steering()->org_for_locked( $user_id, $course_id, $cycle ) !== $opener_org ) {
			DomainError::raise( ErrorCode::NOT_STEERING );
		}
		return true;
	}

	private static function active_grants( int $user_id, int $course_id ): array {
		$orgs = array();
		$mask = 0;
		foreach ( Db::rows( 'SELECT org_id, sources FROM %i WHERE user_id = %d AND course_id = %d AND revoked_at IS NULL ORDER BY org_id LOCK IN SHARE MODE', Db::table( 'grants' ), $user_id, $course_id ) as $row ) {
			$orgs[] = (int) $row['org_id'];
			$mask  |= (int) $row['sources'];
		}
		return array( $orgs, GrantSource::counts( $mask ) );
	}

	private static function earliest( ?string $a, ?string $b ): ?string {
		if ( null === $a || '' === $a ) {
			return null === $b || '' === $b ? null : $b;
		}
		return null === $b || '' === $b ? $a : min( $a, $b );
	}

	private static function refuse( AccessReason $reason ): never {
		DomainError::raise( $reason->error_code(), array( 'reason' => $reason->value ) );
	}
}
