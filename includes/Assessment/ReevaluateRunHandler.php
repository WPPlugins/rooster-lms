<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Jobs\RunHandler;
use RoosterLMS\Jobs\RunStatus;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;
use RoosterLMS\Notify\NotificationKey;

defined( 'ABSPATH' ) || exit;

final class ReevaluateRunHandler implements RunHandler {

	private const PREVIEW_BATCH = 200;

	private const APPLY_BATCH = 50;

	public function __construct( private readonly string $kind ) {}

	public function kind(): string {
		return $this->kind;
	}

	public function batch( Run $run, array $cursor, float $deadline ): ?array {
		return 'reeval_apply' === $this->kind ? $this->apply_batch( $run, $cursor, $deadline ) : $this->preview_batch( $run, $cursor, $deadline );
	}

	public function finish( Run $run, RunStatus $status ): void {
		if ( 'reeval_apply' !== $this->kind || RunStatus::DONE !== $status ) {
			return;
		}
		$unit_id = (int) ( $run->options['unit_id'] ?? 0 );
		$changed = (int) ( $run->totals['applied'] ?? 0 );
		do_action( 'rooster_lms_reevaluation_applied', $run->id, $unit_id, $changed );
	}

	private function preview_batch( Run $run, array $cursor, float $deadline ): ?array {
		global $wpdb;
		$unit_id = (int) ( $run->options['unit_id'] ?? 0 );
		$rules   = (array) ( $run->options['rules'] ?? array() );
		if ( $unit_id <= 0 ) {
			return null;
		}
		$after = (int) ( $cursor['after'] ?? 0 );
		$users = array_map( 'intval', Db::col( 'SELECT DISTINCT user_id FROM %i WHERE unit_id = %d AND status IN (%d, %d) AND user_id > %d ORDER BY user_id LIMIT %d /* outside-tx */', Db::table( 'attempts' ), $unit_id, AttemptStatus::GRADED->value, AttemptStatus::NEEDS_REVIEW->value, $after, self::PREVIEW_BATCH ) );
		if ( array() === $users ) {
			return null;
		}
		$by_user = array();
		foreach ( $this->attempts( $unit_id, $users, $rules ) as $row ) {
			$by_user[ (int) $row['user_id'] ][] = $row;
		}
		$values = array();
		$totals = array();
		$last   = $after;
		foreach ( $users as $user_id ) {
			if ( microtime( true ) >= $deadline && $last > $after ) {
				break;
			}
			$last = $user_id;
			$rows = $by_user[ $user_id ] ?? array();
			if ( array() === $rows ) {
				continue;
			}
			$result = ReevaluateService::evaluate( $rows, $rules );
			foreach ( $result['totals'] as $key => $n ) {
				$totals[ $key ] = ( $totals[ $key ] ?? 0 ) + $n;
			}
			foreach ( $rows as $row ) {
				$change = $result['attempts'][ (int) $row['id'] ] ?? null;
				if ( null === $change ) {
					continue;
				}
				$values[] = SqlPart::of(
					'(%d, %d, %d, %d, %f, %f, %f, %d, %f, %f, %f, %d, %d, %d)',
					$run->id,
					(int) $row['id'],
					$unit_id,
					$user_id,
					(float) $row['points'],
					(float) $row['max_points'],
					(float) $row['score_pct'],
					$change['before']->value,
					(float) $row['points'],
					(float) $row['max_points'],
					(float) $row['score_pct'],
					$change['after']->value,
					RegradeRow::CHANGED,
					$change['completes'] ? 1 : 0
				);
			}
		}
		$run_id = $run->id;
		Transaction::run(
			static function () use ( $values, $totals, $run_id ): void {
				global $wpdb;
				if ( array() !== $values ) {
					Db::query(
						SqlPart::of( 'INSERT INTO %i (run_id, attempt_id, unit_id, user_id, before_points, before_max, before_pct, before_result, after_points, after_max, after_pct, after_result, kind, completes) VALUES ', Db::table( 'regrades' ) )->add( SqlPart::join( ', ', $values )->add( ' ON DUPLICATE KEY UPDATE after_result = VALUES(after_result), completes = VALUES(completes)' ) )
					);
				}
				Services::runs()->add_totals( $run_id, array_filter( $totals ) );
			}
		);
		if ( $last === $after ) {
			return null;
		}
		return count( $users ) < self::PREVIEW_BATCH && $last === $users[ count( $users ) - 1 ] ? null : array( 'after' => $last );
	}

	private function attempts( int $unit_id, array $users, array $rules ): array {
		$items = array_map( 'intval', array_keys( (array) ( $rules['items'] ?? array() ) ) );
		if ( array() === $items ) {
			return array();
		}
		return Db::rows(

				'SELECT a.*, p.status AS p_status FROM %i a JOIN %i e ON e.user_id = a.user_id AND e.course_id = a.course_id AND e.cycle = a.cycle AND e.status = %d LEFT JOIN %i p ON p.user_id = a.user_id AND p.item_id = a.item_id AND p.cycle = a.cycle WHERE a.unit_id = %d AND a.status IN (%d, %d) AND a.user_id IN (' . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ') AND a.item_id IN (' . implode( ',', array_fill( 0, count( $items ), '%d' ) ) . ') ORDER BY a.user_id, a.item_id, a.attempt_no /* outside-tx */',
				array_merge(
					array( Db::table( 'attempts' ), Db::table( 'enrolments' ), EnrolmentStatus::ACTIVE->value, Db::table( 'item_progress' ), $unit_id, AttemptStatus::GRADED->value, AttemptStatus::NEEDS_REVIEW->value ),
					$users,
					$items
				)

		);
	}

	private function apply_batch( Run $run, array $cursor, float $deadline ): ?array {
		$unit_id = (int) ( $run->options['unit_id'] ?? 0 );
		$preview = (int) ( $run->options['preview_run_id'] ?? $run->parent_id );
		$rules   = (array) ( $run->options['rules'] ?? array() );
		$after   = (int) ( $cursor['after'] ?? 0 );
		if ( $unit_id <= 0 ) {
			return null;
		}
		$rows = Db::rows( 'SELECT attempt_id, user_id FROM %i WHERE run_id = %d AND kind = %d AND attempt_id > %d AND applied_at IS NULL ORDER BY attempt_id LIMIT %d /* outside-tx */', Db::table( 'regrades' ), $preview, RegradeRow::CHANGED, $after, self::APPLY_BATCH );
		if ( array() === $rows ) {
			return null;
		}
		$notify = ! empty( $run->options['notify'] );
		$actor  = $run->actor();
		$last   = $after;
		foreach ( $rows as $row ) {
			if ( microtime( true ) >= $deadline && $last > $after ) {
				break;
			}
			$this->apply_one( $run->id, $preview, (int) $row['attempt_id'], (int) $row['user_id'], $rules, $notify, $actor );
			$last = (int) $row['attempt_id'];
		}
		return count( $rows ) < self::APPLY_BATCH && $last === (int) $rows[ count( $rows ) - 1 ]['attempt_id'] ? null : array( 'after' => $last );
	}

	private function apply_one( int $run_id, int $preview, int $attempt_id, int $user_id, array $rules, bool $notify, Actor $actor ): void {
		Transaction::run(
			function () use ( $run_id, $preview, $attempt_id, $user_id, $rules, $notify, $actor ): void {
				global $wpdb;
				$now = Transaction::now();
				Services::people()->lock( $user_id );
				$mark = Db::row( 'SELECT applied_at, before_result, after_result, completes FROM %i WHERE run_id = %d AND attempt_id = %d FOR UPDATE', Db::table( 'regrades' ), $preview, $attempt_id );
				if ( null === $mark || null !== $mark['applied_at'] ) {
					return;
				}
				$done = static function () use ( $wpdb, $now, $preview, $attempt_id ): void {
					Db::query( 'UPDATE %i SET applied_at = %s WHERE run_id = %d AND attempt_id = %d', Db::table( 'regrades' ), $now, $preview, $attempt_id );
				};
				$head = Services::attempt_repo()->get( $attempt_id );
				if ( null === $head ) {
					$done();
					return;
				}
				$enrolment = Db::row( 'SELECT status, cycle FROM %i WHERE user_id = %d AND course_id = %d FOR UPDATE', Db::table( 'enrolments' ), $user_id, $head->course_id );
				$row       = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'attempts' ), $attempt_id );
				if ( null === $row || null === $enrolment || EnrolmentStatus::ACTIVE->value !== (int) $enrolment['status'] || (int) $enrolment['cycle'] !== (int) $row['cycle'] || ! in_array( (int) $row['status'], array( AttemptStatus::GRADED->value, AttemptStatus::NEEDS_REVIEW->value ), true ) ) {
					$done();
					return;
				}
				$attempt = Attempt::from_row( $row );
				$after   = QuizResult::tryFrom( (int) $mark['after_result'] ) ?? $attempt->result;
				$mode    = QuizMode::tryFrom( (int) ( $rules['mode'] ?? 1 ) ) ?? QuizMode::GRADED;
				$pass    = isset( $rules['pass_percent'] ) && null !== $rules['pass_percent'] ? (int) $rules['pass_percent'] : null;
				$check   = ReevaluateService::evaluate( array( array_merge( $row, array( 'p_status' => -1 ) ) ), $rules )['attempts'][ $attempt->id ] ?? null;
				$changes = $attempt->result->value === (int) $mark['before_result'] && $after !== $attempt->result && null !== $check && $check['after'] === $after;
				$pin    = $mode->decides_result() ? $mode : QuizMode::PRACTICE;
				$events = array();
				if ( $changes ) {
					$sql  = 'UPDATE %i SET result = %d, mode = %d, pass_percent = ' . ( null === $pass ? 'NULL' : '%d' ) . ' WHERE id = %d';
					$args = array( Db::table( 'attempts' ), $after->value, $pin->value );
					if ( null !== $pass ) {
						$args[] = $pass;
					}
					$args[] = $attempt->id;
					Db::query( $sql, $args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the query is built above from constant SQL and placeholders only; every value is a replacement.
					if ( QuizResult::NONE !== $after ) {
						$events[] = new Event( QuizResult::PASSED === $after ? Verb::PASSED : Verb::FAILED, $actor, $attempt->user_id, $attempt->course_id, $attempt->item_id, 0, $attempt->cycle, $attempt->score_pct, $attempt->id );
					}
				}
				if ( ! $changes && 1 !== (int) $mark['completes'] ) {
					$done();
					return;
				}
				$events[] = new Event( Verb::REEVALUATED, $actor, $attempt->user_id, $attempt->course_id, $attempt->item_id, 0, $attempt->cycle, $attempt->score_pct, $run_id );
				$done();
				Services::attempt_repo()->forget( $attempt->id );
				Services::regrades()->forget();
				$fresh = $changes ? Attempt::from_row( array_merge( $row, array( 'result' => $after->value, 'mode' => $pin->value, 'pass_percent' => $pass ) ) ) : $attempt; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- the row as written.
				$effect = Services::attempts()->item_effect( $fresh, Actor::system(), false, 0, $events, $mode );
				if ( $notify && $changes && ! $fresh->withheld() ) {
					$org = Db::value( 'SELECT MIN(org_id) FROM %i WHERE user_id = %d AND course_id = %d AND revoked_at IS NULL LOCK IN SHARE MODE', Db::table( 'grants' ), $attempt->user_id, $attempt->course_id );
					Services::notifier()->queue(
						NotificationKey::QUIZ_REGRADED,
						$attempt->user_id,
						null === $org ? 0 : (int) $org,
						array(
							'attempt_ids' => array( $attempt->id ),
							'unit_id'     => $attempt->unit_id,
							'reason'      => 'reevaluated',
						),
						$actor
					);
				}
				if ( $changes || $effect['item'] ) {
					Services::runs()->add_totals( $run_id, array( 'applied' => 1 ) );
				}
			}
		);
	}
}
