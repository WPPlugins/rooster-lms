<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\Verb;
use RoosterLMS\Notify\NotificationKey;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class ReleaseService {

	public const INLINE = 200;

	public function preview( int $item_id, int $org_id, int $cohort_id, Actor $actor ): Run {
		$this->authorize( $item_id, $org_id, $cohort_id, $actor, true );
		return $this->start_run( $item_id, $org_id, $cohort_id, true, $actor );
	}

	public function release_now( int $item_id, int $org_id, int $cohort_id, Actor $actor ): Run {
		$this->authorize( $item_id, $org_id, $cohort_id, $actor, false );
		global $wpdb;
		$now = Clock::now();
		Transaction::run(
			static function () use ( $wpdb, $item_id, $org_id, $cohort_id, $now ): void {
				Db::query( SqlPart::of( 'UPDATE %i SET release_at = %s WHERE ', Db::table( 'attempts' ), $now )->add( self::scope_sql( $item_id, $org_id, $cohort_id ) )->add( SqlPart::of( ' AND release_at > %s', $now ) ) );
			}
		);
		Services::attempt_repo()->forget();
		return $this->start_run( $item_id, $org_id, $cohort_id, false, $actor );
	}

	public function release_one( int $attempt_id, Actor $actor, int $run_id = 0 ): bool {
		$head = Services::attempt_repo()->get( $attempt_id );
		if ( null === $head ) {
			return false;
		}
		return (bool) Transaction::run(
			static function () use ( $head, $actor, $run_id ): bool {
			$now = Transaction::now();
				Services::people()->lock( $head->user_id );
				$row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'attempts' ), $head->id );
				if ( null === $row ) {
					return false;
				}
				$a = Attempt::from_row( $row );
				if ( ! $a->withheld() || (string) $a->release_at > $now ) {
					return false;
				}
				Db::query( 'UPDATE %i SET released_at = %s WHERE id = %d', Db::table( 'attempts' ), $now, $a->id );
				$fresh = Attempt::from_row( array_merge( $row, array( 'released_at' => $now ) ) );
				Services::attempt_repo()->forget( $a->id );
				$score  = AttemptStatus::GRADED === $fresh->status ? $fresh->score_pct : null;
				$events = array( new Event( Verb::RESULTS_RELEASED, $actor->is_learner() ? Actor::system() : $actor, $fresh->user_id, $fresh->course_id, $fresh->item_id, 0, $fresh->cycle, $score, $fresh->id ) );
				Services::attempts()->item_effect( $fresh, Actor::system(), false, 0, $events );
				Services::notifier()->queue(
					NotificationKey::RESULTS_RELEASED,
					$fresh->user_id,
					$fresh->org_id,
					array(
						'attempt_ids' => array( $fresh->id ),
						'unit_id'     => $fresh->unit_id,
					),
					Actor::system()
				);
				Transaction::after_commit(
					static function () use ( $fresh, $run_id ): void {
						if ( AttemptStatus::GRADED === $fresh->status ) {
							do_action( 'rooster_lms_attempt_graded', $fresh->id, $fresh->user_id, $fresh->item_id, $fresh->result->slug(), (float) $fresh->score_pct, 0 );
						}
						do_action( 'rooster_lms_results_released', $fresh->id, $fresh->user_id, $fresh->item_id, $fresh->result->slug(), AttemptStatus::GRADED === $fresh->status ? (float) $fresh->score_pct : null, $run_id );
					}
				);
				return true;
			}
		);
	}

	public function due_count(): int {
		return (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE status IN (%d, %d) AND release_at <= %s AND released_at IS NULL /* outside-tx */', Db::table( 'attempts' ), AttemptStatus::GRADED->value, AttemptStatus::NEEDS_REVIEW->value, Clock::now() );
	}

	public function sealed( int $item_id, int $org_id, int $cohort_id ): array {
		global $wpdb;
		if ( $item_id <= 0 && $org_id <= 0 ) {
			return array(
				'count'           => 0,
				'next_release_at' => null,
			);
		}
		$row = Db::row( SqlPart::of( 'SELECT COUNT(*) AS n, MIN(release_at) AS next /* outside-tx */ FROM %i WHERE ', Db::table( 'attempts' ) )->add( self::scope_sql( $item_id, $org_id, $cohort_id ) ) );
		return array(
			'count'           => (int) ( $row['n'] ?? 0 ),
			'next_release_at' => isset( $row['next'] ) ? (string) $row['next'] : null,
		);
	}

	public function totals( int $item_id, int $org_id, int $cohort_id ): array {
		global $wpdb;
		$bins = array();
		for ( $i = 0; $i < 10; $i++ ) {
			$bins[] = SqlPart::of( 'SUM(status = %d AND LEAST(9, FLOOR(score_pct / 10)) = %d) AS b%d', AttemptStatus::GRADED->value, $i, $i );
		}
		$row  = Db::row( SqlPart::of( 'SELECT /* outside-tx */ COUNT(*) AS n, SUM(result = %d) AS passed, SUM(result = %d) AS failed, SUM(status = %d) AS essays, ', QuizResult::PASSED->value, QuizResult::FAILED->value, AttemptStatus::NEEDS_REVIEW->value )->add( SqlPart::join( ', ', $bins ) )->add( SqlPart::of( ' FROM %i WHERE ', Db::table( 'attempts' ) ) )->add( self::scope_sql( $item_id, $org_id, $cohort_id ) ) );
		$hist = array();
		for ( $i = 0; $i < 10; $i++ ) {
			$hist[] = (int) ( $row[ 'b' . $i ] ?? 0 );
		}
		return array(
			'withheld'       => (int) ( $row['n'] ?? 0 ),
			'passed'         => (int) ( $row['passed'] ?? 0 ),
			'failed'         => (int) ( $row['failed'] ?? 0 ),
			'essays_pending' => (int) ( $row['essays'] ?? 0 ),
			'histogram'      => $hist,
		);
	}

	public function can( int $item_id, int $org_id, int $cohort_id, Actor $actor, bool $preview ): bool {
		try {
			$this->authorize( $item_id, $org_id, $cohort_id, $actor, $preview );
			return true;
		} catch ( DomainError $e ) {
			return false;
		}
	}

	public static function scope_sql( int $item_id, int $org_id, int $cohort_id ): SqlPart {
		global $wpdb;
		$sql = SqlPart::of( 'status IN (%d, %d) AND release_at IS NOT NULL AND released_at IS NULL', AttemptStatus::GRADED->value, AttemptStatus::NEEDS_REVIEW->value );
		if ( $item_id > 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND item_id = %d', $item_id ) );
		}
		if ( $org_id > 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND ' )->add( SteeredAttempts::pinned( SteeredAttempts::table(), 'org_id', $org_id, SteeredAttempts::multi_org( $org_id ) ) ) );
		}
		if ( $cohort_id > 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND cohort_id = %d', $cohort_id ) );
		}
		return $sql;
	}

	public static function sealed_by_items( int $org, array $unit_ids, SqlPart $members = new SqlPart() ): array {
		$unit_ids = array_values( array_unique( array_filter( array_map( 'intval', $unit_ids ) ) ) );
		if ( $org <= 0 || array() === $unit_ids ) {
			return array();
		}
		global $wpdb;
		$multi = SteeredAttempts::multi_org( $org );
		$where = $multi ? SteeredAttempts::pinned( SteeredAttempts::table(), 'org_id', $org, true ) : SqlPart::of( 'org_id = %d', $org );
		$out   = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT item_id, COUNT(*) AS n, MIN(release_at) AS next /* outside-tx */ FROM %i WHERE ', Db::table( 'attempts' ) )->add( $where )->add( SqlPart::of( ' AND unit_id IN (' . implode( ',', array_fill( 0, count( $unit_ids ), '%d' ) ) . ') AND status IN (%d, %d) AND release_at IS NOT NULL AND released_at IS NULL', array_merge( $unit_ids, array( AttemptStatus::GRADED->value, AttemptStatus::NEEDS_REVIEW->value ) ) ) )->add( $members )->add( ' GROUP BY item_id' ) ) as $row ) {
			$out[ (int) $row['item_id'] ] = array(
				'count' => (int) $row['n'],
				'next'  => isset( $row['next'] ) ? (string) $row['next'] : null,
			);
		}
		return $out;
	}

	private function start_run( int $item_id, int $org_id, int $cohort_id, bool $dry, Actor $actor ): Run {
		$count = $this->sealed( $item_id, $org_id, $cohort_id )['count'];
		$run   = Services::runs()->create(
			'release:' . $item_id,
			array(
				'item_id'   => $item_id,
				'org_id'    => $org_id,
				'cohort_id' => $cohort_id,
				'dry_run'   => $dry,
			),
			$actor
		);
		if ( $dry || $count <= self::INLINE ) {
			return Services::runs()->run_until_done( $run->id );
		}
		Services::runs()->enqueue( $run->id );
		return Services::runs()->get( $run->id ) ?? $run;
	}

	private function authorize( int $item_id, int $org_id, int $cohort_id, Actor $actor, bool $preview ): void {
		unset( $preview );
		$item = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		if ( null === $item ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( $cohort_id > 0 ) {
			$cohort = Services::cohort_repo()->get( $cohort_id );
			if ( null === $cohort || $cohort->org_id !== $org_id ) {
				DomainError::raise( ErrorCode::NOT_FOUND );
			}
		}
		if ( $actor->is_trusted() ) {
			return;
		}
		if ( $actor->is_learner() || $actor->user_id <= 0 ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$course = Services::course_repo()->get( $item->course_id );
		$post   = null === $course ? 0 : $course->home_post_id;
		if ( $post > 0 && Users::can( $actor->user_id, 'edit_post', $post ) ) {
			return;
		}
		if ( $org_id > 0 && ( OrgScope::for_user( $actor->user_id )->is_site_wide() || Users::can( $actor->user_id, 'rooster_lms_manage_org', $org_id ) ) ) {
			return;
		}
		Authorize::edit_post( $actor, $post );
	}
}
