<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Jobs\RunStatus;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class ReevaluateService {

	public const INLINE = 200;

	public function pending( int $unit_id ): array {
		global $wpdb;
		$s      = Services::quizzes()->settings( $unit_id );
		$graded = QuizMode::GRADED === $s->mode;
		$reach  = null === $s->pass_percent ? SqlPart::of( '1 = 1' ) : SqlPart::of( 'a.score_pct + 0.005 >= %d', $s->pass_percent );
		$below  = null === $s->pass_percent ? SqlPart::of( '1 = 0' ) : SqlPart::of( 'a.score_pct + 0.005 < %d', $s->pass_percent );
		$open = SqlPart::of( '( p.status IS NULL OR p.status <> %d )', ProgressStatus::COMPLETED->value );
		if ( $s->mode->completes_on_submit() ) {
			$met = SqlPart::of( '1 = 1' );
		} else {
			$met = SqlPart::of( '( i.quiz_completion = %d OR a.result = %d OR ( a.status = %d AND ( ( a.mode = %d AND a.result = %d ) OR ( a.mode = %d AND a.result = %d ) ) AND ', QuizCompletion::ATTEMPT->value, QuizResult::PASSED->value, AttemptStatus::GRADED->value, QuizMode::GRADED->value, QuizResult::FAILED->value, QuizMode::PRACTICE->value, QuizResult::NONE->value )->add( $reach )->add( ' ) )' );
		}
		$sql = SqlPart::of( 'SELECT COALESCE(SUM(a.mode = %d AND a.status = %d AND a.result = %d AND ', QuizMode::GRADED->value, AttemptStatus::GRADED->value, QuizResult::FAILED->value )->add( $reach )->add( SqlPart::of( '), 0) AS upgradable, COALESCE(SUM(a.mode = %d AND a.status = %d AND a.result = %d), 0) AS practice, COALESCE(SUM(a.mode = %d AND a.status = %d AND a.result = %d AND ', QuizMode::PRACTICE->value, AttemptStatus::GRADED->value, QuizResult::NONE->value, QuizMode::GRADED->value, AttemptStatus::GRADED->value, QuizResult::PASSED->value ) )->add( $below )->add( SqlPart::of( '), 0) AS kept_passed, COALESCE(SUM(a.mode = %d), 0) AS survey, COALESCE(SUM(a.mode = %d AND a.status = %d AND a.result = %d), 0) AS released, COUNT(DISTINCT CASE WHEN ', QuizMode::SURVEY->value, QuizMode::GRADED->value, AttemptStatus::GRADED->value, QuizResult::FAILED->value ) )->add( $open )->add( ' AND ' )->add( $met )->add( SqlPart::of(
				" THEN CONCAT(a.user_id, ':', a.item_id) END) AS completable FROM %i a JOIN %i e ON e.user_id = a.user_id AND e.course_id = a.course_id AND e.cycle = a.cycle AND e.status = %d JOIN %i i ON i.id = a.item_id AND i.state = 1 LEFT JOIN %i p ON p.user_id = a.user_id AND p.item_id = a.item_id AND p.cycle = a.cycle WHERE a.unit_id = %d AND a.status IN (%d, %d)",
				Db::table( 'attempts' ),
				Db::table( 'enrolments' ),
				EnrolmentStatus::ACTIVE->value,
				Db::table( 'items' ),
				Db::table( 'item_progress' ),
				$unit_id,
				AttemptStatus::GRADED->value,
				AttemptStatus::NEEDS_REVIEW->value
			) );
		$row = Db::row( $sql );
		return array(
			'upgradable'  => $graded ? (int) ( $row['upgradable'] ?? 0 ) : 0,
			'practice'    => $graded ? (int) ( $row['practice'] ?? 0 ) : 0,
			'completable' => (int) ( $row['completable'] ?? 0 ),
			'released'    => $graded ? 0 : (int) ( $row['released'] ?? 0 ),
			'kept_passed' => $graded ? (int) ( $row['kept_passed'] ?? 0 ) : 0,
			'survey'      => (int) ( $row['survey'] ?? 0 ),
		);
	}

	public function preview( int $unit_id, Actor $actor ): Run {
		$this->authorize( $unit_id, $actor );
		$pending = $this->pending( $unit_id );
		$run     = Services::runs()->create(
			'reeval:' . $unit_id,
			array(
				'dry_run' => true,
				'unit_id' => $unit_id,
				'rules'   => self::rules( $unit_id ),
			),
			$actor
		);
		if ( $pending['upgradable'] + $pending['practice'] + $pending['completable'] + $pending['released'] <= self::INLINE ) {
			return Services::runs()->run_until_done( $run->id );
		}
		Services::runs()->enqueue( $run->id );
		return Services::runs()->get( $run->id ) ?? $run;
	}

	public function apply( int $preview_run_id, bool $notify, Actor $actor ): Run {
		$preview = Services::runs()->get( $preview_run_id );
		if ( null === $preview || 'reeval' !== $preview->handler_kind() ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$unit_id = (int) ( $preview->options['unit_id'] ?? 0 );
		$this->authorize( $unit_id, $actor );
		if ( RunStatus::DONE !== $preview->status || self::rules( $unit_id ) != (array) ( $preview->options['rules'] ?? array() ) ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- JSON round trip: item keys become strings.
			DomainError::raise( ErrorCode::STALE_PREVIEW );
		}
		$run_id = (int) Transaction::run(
			static function () use ( $preview, $unit_id, $notify, $actor ): int {
			Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'runs' ), $preview->id );
				foreach ( Db::rows( 'SELECT id, status FROM %i WHERE parent_id = %d AND kind = %s FOR UPDATE', Db::table( 'runs' ), $preview->id, 'reeval_apply:' . $unit_id ) as $row ) {
					if ( ! in_array( (int) $row['status'], array( RunStatus::FAILED->value, RunStatus::CANCELLED->value ), true ) ) {
						DomainError::raise( ErrorCode::RUN_STATE, array( 'run_status' => ( RunStatus::tryFrom( (int) $row['status'] ) ?? RunStatus::FAILED )->slug() ) );
					}
				}
				return Services::runs()->create(
					'reeval_apply:' . $unit_id,
					array(
						'unit_id'        => $unit_id,
						'preview_run_id' => $preview->id,
						'rules'          => (array) ( $preview->options['rules'] ?? array() ),
						'notify'         => $notify,
					),
					$actor,
					$preview->id
				)->id;
			}
		);
		Services::runs()->enqueue( $run_id );
		return Services::runs()->get( $run_id ) ?? DomainError::raise( ErrorCode::DB );
	}

	public function rows( int $run_id, int $after_attempt = 0, int $limit = 50 ): array {
		return Services::regrades()->rows( $run_id, $after_attempt, $limit, RegradeRow::CHANGED );
	}

	public function history( int $unit_id, int $after_run = 0, int $limit = 20 ): array {
		global $wpdb;
		$sql  = SqlPart::of( 'SELECT id FROM %i WHERE kind = %s AND status = %d', Db::table( 'runs' ), 'reeval_apply:' . $unit_id, RunStatus::DONE->value );
		$sql = $sql->add( $after_run > 0 ? SqlPart::of( ' AND id < %d', $after_run ) : SqlPart::of( '' ) );
		$sql = $sql->add( SqlPart::of( ' ORDER BY id DESC LIMIT %d', max( 1, min( 100, $limit ) ) ) );
		$out  = array();
		foreach ( Db::col( $sql ) as $id ) {
			$run = Services::runs()->get( (int) $id );
			if ( null === $run ) {
				continue;
			}
			$preview = Services::runs()->get( $run->parent_id );
			$totals  = null === $preview ? array() : $preview->totals;
			$out[]   = array(
				'run_id'       => $run->id,
				'applied_at'   => $run->finished_at,
				'actor_id'     => $run->actor_id,
				'scanned'      => (int) ( $totals['scanned'] ?? 0 ),
				'upgraded'     => (int) ( $totals['upgraded'] ?? 0 ),
				'newly_failed' => (int) ( $totals['newly_failed'] ?? 0 ),
				'completes'    => (int) ( $totals['completes'] ?? 0 ),
				'rules'        => (array) ( $run->options['rules'] ?? array() ),
			);
		}
		return $out;
	}

	public function history_page( int $unit_id, int $limit, int $offset = 0, bool $oldest_first = false ): array {
		$out = array();
		foreach ( RegradeService::applied_runs( 'reeval_apply:' . $unit_id, $limit, $offset, $oldest_first ) as $row ) {
			$totals = $row['totals'];
			$out[]  = array(
				'run_id'       => $row['run_id'],
				'applied_at'   => $row['applied_at'],
				'actor_id'     => $row['actor_id'],
				'actor_name'   => $row['actor_name'],
				'scanned'      => (int) ( $totals['scanned'] ?? 0 ),
				'upgraded'     => (int) ( $totals['upgraded'] ?? 0 ),
				'newly_failed' => (int) ( $totals['newly_failed'] ?? 0 ),
				'completes'    => (int) ( $totals['completes'] ?? 0 ),
				'rules'        => (array) ( $row['options']['rules'] ?? array() ),
			);
		}
		return $out;
	}

	public function history_total( int $unit_id ): int {
		return RegradeService::applied_total( 'reeval_apply:' . $unit_id );
	}

	public static function rules( int $unit_id ): array {
		$s     = Services::quizzes()->settings( $unit_id );
		$items = array();
		foreach ( Services::curriculum_repo()->placements_for_units( array( $unit_id ) )[ $unit_id ] ?? array() as $item ) {
			$items[ (string) $item->id ] = $item->rules->quiz_completion->value;
		}
		ksort( $items );
		return array(
			'mode'         => $s->mode->value,
			'pass_percent' => $s->pass_percent,
			'items'        => $items,
		);
	}

	public static function evaluate( array $rows, array $rules ): array {
		$mode    = QuizMode::tryFrom( (int) ( $rules['mode'] ?? 1 ) ) ?? QuizMode::GRADED;
		$pass    = isset( $rules['pass_percent'] ) && null !== $rules['pass_percent'] ? (int) $rules['pass_percent'] : null;
		$rule    = new AttemptRule( $mode, $pass );
		$items   = (array) ( $rules['items'] ?? array() );
		$out     = array();
		$totals  = array(
			'scanned'      => 0,
			'upgraded'     => 0,
			'newly_failed' => 0,
			'completes'    => 0,
			'released'     => 0,
			'kept_passed'  => 0,
			'survey'       => 0,
		);
		$by_item = array();
		foreach ( $rows as $row ) {
			$a      = Attempt::from_row( $row );
			$after  = $a->result;
			$status = $a->status;
			if ( ! in_array( $status, array( AttemptStatus::GRADED, AttemptStatus::NEEDS_REVIEW ), true ) ) {
				continue;
			}
			++$totals['scanned'];
			if ( QuizMode::SURVEY === $a->mode ) {
				++$totals['survey'];
			} elseif ( QuizMode::GRADED === $mode && AttemptStatus::GRADED === $status ) {
				$new = self::outcome( $row, $a, $mode, $pass, $rule->result_of( $a->score_pct ) );
				if ( QuizMode::GRADED === $a->mode && QuizResult::FAILED === $a->result && QuizResult::PASSED === $new ) {
					$after = QuizResult::PASSED;
					++$totals['upgraded'];
				} elseif ( QuizMode::PRACTICE === $a->mode && QuizResult::NONE === $a->result ) {
					$after = $new;
					++$totals[ QuizResult::PASSED === $new ? 'upgraded' : 'newly_failed' ];
				} elseif ( QuizMode::GRADED === $a->mode && QuizResult::PASSED === $a->result && QuizResult::PASSED !== $new ) {
					++$totals['kept_passed'];
				}
			} elseif ( ! $mode->decides_result() && QuizMode::GRADED === $a->mode && AttemptStatus::GRADED === $status && QuizResult::FAILED === $a->result ) {
				$after = QuizResult::NONE;
				++$totals['released'];
			}
			$out[ $a->id ]                              = array(
				'before'    => $a->result,
				'after'     => $after,
				'completes' => false,
			);
			$by_item[ $a->item_id . ':' . $a->cycle ][] = array(
				'id'     => $a->id,
				'after'  => $after,
				'status' => $status,
				'done'   => ProgressStatus::COMPLETED->value === (int) ( $row['p_status'] ?? -1 ),
				'item'   => $a->item_id,
			);
		}
		foreach ( $by_item as $list ) {
			if ( $list[0]['done'] ) {
				continue;
			}
			$completion = QuizCompletion::tryFrom( (int) ( $items[ (string) $list[0]['item'] ] ?? QuizCompletion::PASS->value ) ) ?? QuizCompletion::PASS;
			$met        = null;
			$changed    = null;
			foreach ( $list as $entry ) {
				if ( $mode->completes_on_submit() || QuizCompletion::ATTEMPT === $completion || QuizResult::PASSED === $entry['after'] ) {
					$met = $entry['id'];
					if ( null === $changed && $out[ $entry['id'] ]['before'] !== $out[ $entry['id'] ]['after'] ) {
						$changed = $entry['id'];
					}
				}
			}
			$met = $changed ?? $met;
			if ( null !== $met ) {
				$out[ $met ]['completes'] = true;
				++$totals['completes'];
			}
		}
		foreach ( $out as $id => $change ) {
			if ( $change['before'] === $change['after'] && ! $change['completes'] ) {
				unset( $out[ $id ] );
			}
		}
		return array(
			'attempts' => $out,
			'totals'   => $totals,
		);
	}

	private static function outcome( array $row, Attempt $a, QuizMode $mode, ?int $pass, QuizResult $result ): QuizResult {
		if ( ! has_filter( 'rooster_lms_attempt_outcome' ) ) {
			return $result;
		}
		$pinned = Attempt::from_row(
			array_merge(
				$row,
				array(
					'mode'         => $mode->value,
					'pass_percent' => $pass,
				)
			)
		);
		$totals = array(
			'points'    => (float) $a->points,
			'max'       => (float) $a->max_points,
			'score_pct' => (float) $a->score_pct,
		);
		return AttemptService::outcome_of( $pinned, Services::attempt_repo()->answers( $a->id ), $totals, $result, AttemptStatus::GRADED )['result'];
	}

	private function authorize( int $unit_id, Actor $actor ): void {
		$unit = Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null;
		if ( null === $unit || UnitType::QUIZ !== $unit->type ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		Authorize::edit_post( $actor, (int) $unit->home_post_id );
	}
}
