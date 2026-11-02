<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Jobs\RunHandler;
use RoosterLMS\Jobs\RunStatus;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;
use RoosterLMS\Notify\NotificationKey;

defined( 'ABSPATH' ) || exit;

final class RegradeRunHandler implements RunHandler {

	private const PREVIEW_BATCH = 200;

	private const APPLY_BATCH = 50;

	public function __construct( private readonly string $kind ) {}

	private array $grading = array();

	public function kind(): string {
		return $this->kind;
	}

	public function batch( Run $run, array $cursor, float $deadline ): ?array {
		return 'regrade_apply' === $this->kind ? $this->apply_batch( $run, $cursor, $deadline ) : $this->preview_batch( $run, $cursor, $deadline );
	}

	public function finish( Run $run, RunStatus $status ): void {
		if ( 'regrade_apply' !== $this->kind || RunStatus::DONE !== $status ) {
			return;
		}
		$unit_id = (int) ( $run->options['unit_id'] ?? 0 );
		$changed = (int) ( $run->totals['applied'] ?? 0 );
		do_action( 'rooster_lms_regrade_applied', $run->id, $unit_id, $changed );
	}

	private function preview_batch( Run $run, array $cursor, float $deadline ): ?array {
		global $wpdb;
		$unit_id       = (int) ( $run->options['unit_id'] ?? 0 );
		$versions      = RegradeService::versions_of( $run );
		$award         = RegradeService::award_of( $run );
		$this->grading = RegradeService::grading_of( $run );
		if ( $unit_id <= 0 || array() === $versions ) {
			return null;
		}
		$after = (int) ( $cursor['after'] ?? 0 );
		$ids   = array_map(
			'intval',
			Db::col(
				SqlPart::of( 'SELECT DISTINCT aa.attempt_id FROM %i aa /* outside-tx */ WHERE aa.attempt_id > %d AND ', Db::table( 'attempt_answers' ), $after )->add( RegradeService::mismatch( $versions, 'aa' ) )->add( SqlPart::of( ' ORDER BY aa.attempt_id LIMIT %d', self::PREVIEW_BATCH ) )
			)
		);
		if ( array() === $ids ) {
			return null;
		}
		$targets = Services::quiz_repo()->versions( array_values( $versions ) );
		$rows    = array();
		$totals  = array(
			'scanned'       => 0,
			'changed'       => 0,
			'fail_to_pass'  => 0,
			'pass_to_fail'  => 0,
			'carried'       => 0,
			'kept'          => 0,
			'kept_attempts' => 0,
			'awarded'       => 0,
			'held'          => 0,
		);
		$last    = $after;
		foreach ( $ids as $attempt_id ) {
			if ( microtime( true ) >= $deadline && $last > $after ) {
				break;
			}
			$last    = $attempt_id;
			$attempt = Services::attempt_repo()->get( $attempt_id );
			if ( null === $attempt || $attempt->unit_id !== $unit_id || QuizMode::SURVEY === $attempt->mode || ! in_array( $attempt->status, array( AttemptStatus::GRADED, AttemptStatus::NEEDS_REVIEW ), true ) ) {
				continue;
			}
			++$totals['scanned'];
			$answers  = $this->answers( Services::attempt_repo()->answers( $attempt_id ) );
			$own      = Services::quiz_repo()->versions( array_map( static fn( array $a ): int => $a['version_id'], $answers ) );
			$all      = $own + $targets;
			$displays = Services::snapshots()->home( array_keys( $all ) );
			$new      = RegradeService::recompute( $answers, $versions, $all, $displays, AttemptRule::of( $attempt ), $attempt->status, $award, $this->grading, $attempt->unit_id, $attempt );
			$kept     = 0;
			foreach ( $new['stats'] as $question_id => $stat ) {
				$totals[ 'q' . $question_id . '_' . $stat['outcome'] ] = ( $totals[ 'q' . $question_id . '_' . $stat['outcome'] ] ?? 0 ) + 1;
				if ( ! empty( $stat['held'] ) ) {
					++$totals['held'];
					$totals[ 'q' . $question_id . '_held' ] = ( $totals[ 'q' . $question_id . '_held' ] ?? 0 ) + 1;
				}
				if ( 'mapped' !== $stat['outcome'] && '' !== $stat['reason'] ) {
					$totals[ 'q' . $question_id . '_reason_' . $stat['reason'] ] = ( $totals[ 'q' . $question_id . '_reason_' . $stat['reason'] ] ?? 0 ) + 1;
				}
				if ( 'kept' === $stat['outcome'] ) {
					++$totals['kept'];
					++$kept;
				} elseif ( 'awarded' === $stat['outcome'] ) {
					++$totals['awarded'];
				}
			}
			$differs = self::differs( $attempt, $new );
			if ( ! $differs ) {
				if ( array() !== $new['changes'] ) {
					++$totals['carried'];
				}
				if ( $kept > 0 ) {
					++$totals['kept_attempts'];
					$rows[] = self::row( $run->id, $attempt, $unit_id, $new, RegradeRow::KEPT );
				}
				continue;
			}
			if ( $kept > 0 ) {
				++$totals['kept_attempts'];
			}
			++$totals['changed'];
			if ( QuizResult::PASSED !== $attempt->result && QuizResult::PASSED === $new['result'] ) {
				++$totals['fail_to_pass'];
			}
			if ( QuizResult::PASSED === $attempt->result && QuizResult::PASSED !== $new['result'] ) {
				++$totals['pass_to_fail'];
			}
			$rows[] = self::row( $run->id, $attempt, $unit_id, $new, RegradeRow::CHANGED );
		}
		$run_id = $run->id;
		Transaction::run(
			static function () use ( $rows, $totals, $run_id ): void {
				global $wpdb;
				if ( array() !== $rows ) {
					Db::query(
						SqlPart::of( 'INSERT INTO %i (run_id, attempt_id, unit_id, user_id, before_points, before_max, before_pct, before_result, after_points, after_max, after_pct, after_result, kind) VALUES ', Db::table( 'regrades' ) )->add( SqlPart::join( ', ', $rows )->add( ' ON DUPLICATE KEY UPDATE after_points = VALUES(after_points), after_max = VALUES(after_max), after_pct = VALUES(after_pct), after_result = VALUES(after_result), kind = VALUES(kind)' ) )
					);
				}
				Services::runs()->add_totals( $run_id, array_filter( $totals ) );
			}
		);
		if ( $last === $after ) {
			return null;
		}
		return count( $ids ) < self::PREVIEW_BATCH && $last === $ids[ count( $ids ) - 1 ] ? null : array( 'after' => $last );
	}

	private static function row( int $run_id, Attempt $attempt, int $unit_id, array $after, int $kind ): SqlPart {
		$new = $after;
		global $wpdb;
		$kept = RegradeRow::KEPT === $kind;
		return SqlPart::of(
			'(%d, %d, %d, %d, %f, %f, %f, %d, %f, %f, %f, %d, %d)',
			$run_id,
			$attempt->id,
			$unit_id,
			$attempt->user_id,
			(float) $attempt->points,
			(float) $attempt->max_points,
			(float) $attempt->score_pct,
			$attempt->result->value,
			$kept ? (float) $attempt->points : $new['points'],
			$kept ? (float) $attempt->max_points : $new['max'],
			$kept ? (float) $attempt->score_pct : $new['score_pct'],
			$kept ? $attempt->result->value : $new['result']->value,
			$kind
		);
	}

	private function apply_batch( Run $run, array $cursor, float $deadline ): ?array {
		$unit_id       = (int) ( $run->options['unit_id'] ?? 0 );
		$preview       = (int) ( $run->options['preview_run_id'] ?? $run->parent_id );
		$versions      = RegradeService::versions_of( $run );
		$award         = RegradeService::award_of( $run );
		$this->grading = RegradeService::grading_of( $run );
		$after         = (int) ( $cursor['after'] ?? 0 );
		if ( $unit_id <= 0 ) {
			return null;
		}
		if ( 'carry' === ( $cursor['phase'] ?? '' ) ) {
			return $this->carry_batch( $unit_id, $versions, $award, $after, $deadline );
		}
		$rows = Db::rows( 'SELECT attempt_id, user_id FROM %i WHERE run_id = %d AND kind = %d AND attempt_id > %d AND applied_at IS NULL ORDER BY attempt_id LIMIT %d /* outside-tx */', Db::table( 'regrades' ), $preview, RegradeRow::CHANGED, $after, self::APPLY_BATCH );
		if ( array() === $rows ) {
			return self::carry_cursor( $versions, 0 );
		}
		$notify = ! empty( $run->options['notify'] );
		$actor  = $run->actor();
		$last   = $after;
		foreach ( $rows as $row ) {
			if ( microtime( true ) >= $deadline && $last > $after ) {
				break;
			}
			$attempt_id = (int) $row['attempt_id'];
			$this->apply_one( $run->id, $preview, $attempt_id, (int) $row['user_id'], $versions, $award, $notify, $actor );
			$last = $attempt_id;
		}
		if ( count( $rows ) < self::APPLY_BATCH && $last === (int) $rows[ count( $rows ) - 1 ]['attempt_id'] ) {
			return self::carry_cursor( $versions, 0 );
		}
		return array( 'after' => $last );
	}

	private static function carry_cursor( array $versions, int $after ): ?array {
		return array() === $versions ? null : array(
			'phase' => 'carry',
			'after' => $after,
		);
	}

	private function carry_batch( int $unit_id, array $versions, array $award, int $after, float $deadline ): ?array {
		global $wpdb;
		if ( array() === $versions ) {
			return null;
		}
		$ids = array_map(
			'intval',
			Db::col(
				SqlPart::of( 'SELECT DISTINCT aa.attempt_id FROM %i aa /* outside-tx */ WHERE aa.attempt_id > %d AND ', Db::table( 'attempt_answers' ), $after )->add( RegradeService::mismatch( $versions, 'aa' ) )->add( SqlPart::of( ' ORDER BY aa.attempt_id LIMIT %d', self::APPLY_BATCH ) )
			)
		);
		if ( array() === $ids ) {
			return null;
		}
		$last = $after;
		foreach ( $ids as $attempt_id ) {
			if ( microtime( true ) >= $deadline && $last > $after ) {
				break;
			}
			$this->carry_one( $attempt_id, $unit_id, $versions, $award );
			$last = $attempt_id;
		}
		return count( $ids ) < self::APPLY_BATCH && $last === $ids[ count( $ids ) - 1 ] ? null : self::carry_cursor( $versions, $last );
	}

	private function carry_one( int $attempt_id, int $unit_id, array $versions, array $award ): void {
		$attempt = Services::attempt_repo()->get( $attempt_id );
		if ( null === $attempt || $attempt->unit_id !== $unit_id || QuizMode::SURVEY === $attempt->mode ) {
			return;
		}
		Transaction::run(
			function () use ( $attempt, $versions, $award ): void {
			Services::people()->lock( $attempt->user_id );
				$row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'attempts' ), $attempt->id );
				if ( null === $row || ! in_array( (int) $row['status'], array( AttemptStatus::GRADED->value, AttemptStatus::NEEDS_REVIEW->value ), true ) ) {
					return;
				}
				$locked = Attempt::from_row( $row );
				$new    = $this->locked_recompute( $locked, $versions, $award );
				if ( array() === $new['changes'] || self::differs( $locked, $new ) ) {
					return;
				}
				$this->write_changes( $locked->id, $new['changes'] );
				Services::attempt_repo()->forget( $locked->id );
			}
		);
	}

	private function locked_recompute( Attempt $attempt, array $versions, array $award ): array {
		$answers = array();
		foreach ( Db::rows( 'SELECT question_id, version_id, response, verdict, points, graded_by, graded_at, feedback, position, flags FROM %i WHERE attempt_id = %d ORDER BY question_id FOR UPDATE', Db::table( 'attempt_answers' ), $attempt->id ) as $answer ) {
			$answers[ (int) $answer['question_id'] ] = AttemptRepository::answer( $answer );
		}
		$answers = $this->answers( $answers );
		$ids     = array_values( array_unique( array_merge( array_map( static fn( array $a ): int => $a['version_id'], $answers ), array_values( $versions ) ) ) );
		$all     = array();
		if ( array() !== $ids ) {
			foreach ( Db::rows( 'SELECT id, question_id, version_no, points, answer_key FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') LOCK IN SHARE MODE', array_merge( array( Db::table( 'question_versions' ) ), $ids ) ) as $v ) {
				$all[ (int) $v['id'] ] = QuizRepository::version( $v );
			}
		}
		$displays = Services::snapshots()->home( array_keys( $all ) );
		return RegradeService::recompute( $answers, $versions, $all, $displays, AttemptRule::of( $attempt ), $attempt->status, $award, $this->grading, $attempt->unit_id, $attempt );
	}

	private function write_changes( int $attempt_id, array $changes ): void {
		foreach ( $changes as $question_id => $change ) {
			$sql  = 'UPDATE %i SET shown_version_id = IF(shown_version_id = 0 AND version_id <> %d, version_id, shown_version_id), version_id = %d, verdict = %d, flags = flags | %d';
			$args = array( Db::table( 'attempt_answers' ), $change['version_id'], $change['version_id'], $change['verdict']->value, (int) ( $change['flags'] ?? 0 ) );
			if ( null === $change['points'] ) {
				$sql .= ', points = NULL';
			} else {
				$sql   .= ', points = %f';
				$args[] = $change['points'];
			}
			if ( is_array( $change['response'] ?? null ) ) {
				$sql   .= ', response = %s';
				$args[] = (string) wp_json_encode( (object) $change['response'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			}
			$sql   .= ' WHERE attempt_id = %d AND question_id = %d';
			$args[] = $attempt_id;
			$args[] = (int) $question_id;
			Db::query( $sql, $args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the query is built above from constant SQL and placeholders only; every value is a replacement.
		}
	}

	private function apply_one( int $run_id, int $preview, int $attempt_id, int $user_id, array $versions, array $award, bool $notify, Actor $actor ): void {
		Transaction::run(
			function () use ( $run_id, $preview, $attempt_id, $user_id, $versions, $award, $notify, $actor ): void {
			$now = Transaction::now();
				Services::people()->lock( $user_id );
				$mark = Db::row( 'SELECT applied_at FROM %i WHERE run_id = %d AND attempt_id = %d FOR UPDATE', Db::table( 'regrades' ), $preview, $attempt_id );
				if ( null === $mark || null !== $mark['applied_at'] ) {
					return;
				}
				$row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'attempts' ), $attempt_id );
				if ( null === $row || ! in_array( (int) $row['status'], array( AttemptStatus::GRADED->value, AttemptStatus::NEEDS_REVIEW->value ), true ) ) {
					Db::query( 'UPDATE %i SET applied_at = %s WHERE run_id = %d AND attempt_id = %d', Db::table( 'regrades' ), $now, $preview, $attempt_id );
					return;
				}
				$attempt = Attempt::from_row( $row );
				$new     = $this->locked_recompute( $attempt, $versions, $award );
				$this->write_changes( $attempt_id, $new['changes'] );
				Db::query( 'UPDATE %i SET points = %f, max_points = %f, score_pct = %f, result = %d WHERE id = %d', Db::table( 'attempts' ), $new['points'], $new['max'], $new['score_pct'], $new['result']->value, $attempt_id );
				Db::query( 'UPDATE %i SET applied_at = %s, after_points = %f, after_max = %f, after_pct = %f, after_result = %d WHERE run_id = %d AND attempt_id = %d', Db::table( 'regrades' ), $now, $new['points'], $new['max'], $new['score_pct'], $new['result']->value, $preview, $attempt_id );
				$events = array( new Event( Verb::REGRADED, $actor, $attempt->user_id, $attempt->course_id, $attempt->item_id, 0, $attempt->cycle, $new['score_pct'], $run_id ) );
				if ( $new['result'] !== $attempt->result && QuizResult::NONE !== $new['result'] ) {
					$events[] = new Event( QuizResult::PASSED === $new['result'] ? Verb::PASSED : Verb::FAILED, $actor, $attempt->user_id, $attempt->course_id, $attempt->item_id, 0, $attempt->cycle, $new['score_pct'], $attempt->id );
				}
				( new EventWriter() )->record( ...$events );
				Services::attempt_repo()->forget( $attempt_id );
				Services::regrades()->forget();
				$fresh = Attempt::from_row( (array) Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'attempts' ), $attempt_id ) );
				Services::attempts()->item_effect( $fresh, Actor::system(), false, 0 );
				$changed = self::differs( $attempt, $new );
				if ( $notify && $changed && ! $fresh->withheld() ) {
					$org = Db::value( 'SELECT MIN(org_id) FROM %i WHERE user_id = %d AND course_id = %d AND revoked_at IS NULL LOCK IN SHARE MODE', Db::table( 'grants' ), $attempt->user_id, $attempt->course_id );
					Services::notifier()->queue(
						NotificationKey::QUIZ_REGRADED,
						$attempt->user_id,
						null === $org ? 0 : (int) $org,
						array(
							'attempt_ids' => array( $attempt->id ),
							'unit_id'     => $attempt->unit_id,
						),
						$actor
					);
				}
				if ( $changed ) {
					Services::runs()->add_totals( $run_id, array( 'applied' => 1 ) );
				}
			}
		);
	}

	private function answers( array $answers ): array {
		foreach ( $answers as $question_id => $answer ) {
			$answers[ $question_id ]['imported'] = 0 !== ( (int) ( $answer['flags'] ?? 0 ) & 1 ) || ! empty( $answer['response']['imported'] );
		}
		return $answers;
	}

	private static function differs( Attempt $a, array $after ): bool {
		return abs( (float) $a->points - (float) $after['points'] ) >= 0.005
			|| abs( (float) $a->max_points - (float) $after['max'] ) >= 0.005
			|| $a->result !== $after['result'];
	}
}
