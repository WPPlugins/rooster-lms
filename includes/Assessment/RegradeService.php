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
use RoosterLMS\Jobs\Run;
use RoosterLMS\Jobs\RunStatus;

defined( 'ABSPATH' ) || exit;

final class RegradeService {

	private array $applied = array();

	public const INLINE = 200;

	public const KEEP = 'keep';

	public const REGRADE = 'regrade';

	public function preview( int $unit_id, array $question_ids, Actor $actor, array $award_full = array(), string $grading = self::REGRADE, bool $keep_right = false ): Run {
		if ( ! in_array( $grading, array( self::KEEP, self::REGRADE ), true ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'grading' ) );
		}
		$this->authorize( $unit_id, $actor );
		$current = array();
		foreach ( Services::quiz_repo()->questions( $unit_id, false ) as $q ) {
			if ( $q['version_id'] > 0 ) {
				$current[ $q['id'] ] = $q['version_id'];
			}
		}
		$drawn = self::drawn( $unit_id, array_keys( $current ) );
		global $wpdb;
		$selected = array();
		if ( array() === $question_ids ) {
			foreach ( $current as $question_id => $version_id ) {
				if ( null !== Db::value( 'SELECT 1 FROM %i WHERE question_id = %d AND version_id <> %d AND (flags & %d) = 0 LIMIT 1', Db::table( 'attempt_answers' ), $question_id, $version_id, AttemptRepository::KEEPS_GRADE ) ) {
					$selected[ $question_id ] = $version_id;
				}
			}
			foreach ( $drawn as $question_id => $q ) {
				if ( $q['stale'] ) {
					$selected[ $question_id ] = $q['version_id'];
				}
			}
		} else {
			$current += array_map( static fn( array $q ): int => $q['version_id'], $drawn );
			foreach ( array_map( 'intval', $question_ids ) as $question_id ) {
				if ( ! isset( $current[ $question_id ] ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'question' ) );
				}
				$selected[ $question_id ] = $current[ $question_id ];
			}
		}
		ksort( $selected );
		$award = array();
		foreach ( array_unique( array_map( 'intval', $award_full ) ) as $question_id ) {
			if ( ! isset( $selected[ $question_id ] ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'question' ) );
			}
			$award[] = $question_id;
		}
		sort( $award );
		$run        = Services::runs()->create(
			'regrade:' . $unit_id,
			array(
				'dry_run'    => true,
				'unit_id'    => $unit_id,
				'versions'   => (object) $selected,
				'award_full' => $award,
				'grading'    => $grading,
				'keep_right' => $keep_right,
			),
			$actor
		);
		$candidates = array() === $selected ? 0 : (int) Db::value(
			SqlPart::of( 'SELECT COUNT(DISTINCT aa.attempt_id) FROM %i aa WHERE ', Db::table( 'attempt_answers' ) )->add( self::mismatch( $selected, 'aa' ) )
		);
		if ( $candidates <= self::INLINE ) {
			return Services::runs()->run_until_done( $run->id );
		}
		Services::runs()->enqueue( $run->id );
		return Services::runs()->get( $run->id ) ?? $run;
	}

	public function apply( int $preview_run_id, bool $notify, Actor $actor ): Run {
		$preview = Services::runs()->get( $preview_run_id );
		if ( null === $preview || 'regrade' !== $preview->handler_kind() ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$unit_id = (int) ( $preview->options['unit_id'] ?? 0 );
		$this->authorize( $unit_id, $actor );
		if ( RunStatus::DONE !== $preview->status ) {
			DomainError::raise( ErrorCode::STALE_PREVIEW );
		}
		$versions = self::versions_of( $preview );
		$current  = array();
		foreach ( Services::quiz_repo()->questions( $unit_id, false ) as $q ) {
			$current[ $q['id'] ] = $q['version_id'];
		}
		$current += array_map( static fn( array $q ): int => $q['version_id'], self::drawn( $unit_id, array_keys( $current ) ) );
		foreach ( $versions as $question_id => $version_id ) {
			if ( ( $current[ $question_id ] ?? 0 ) !== $version_id ) {
				DomainError::raise( ErrorCode::STALE_PREVIEW );
			}
		}
		$grading = self::grading_of( $preview );
		$run_id = (int) Transaction::run(
			static function () use ( $preview, $unit_id, $versions, $notify, $actor, $grading ): int {
			Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'runs' ), $preview->id );
				foreach ( Db::rows( 'SELECT id, status FROM %i WHERE parent_id = %d AND kind = %s FOR UPDATE', Db::table( 'runs' ), $preview->id, 'regrade_apply:' . $unit_id ) as $row ) {
					if ( ! in_array( (int) $row['status'], array( RunStatus::FAILED->value, RunStatus::CANCELLED->value ), true ) ) {
						DomainError::raise( ErrorCode::RUN_STATE, array( 'run_status' => ( RunStatus::tryFrom( (int) $row['status'] ) ?? RunStatus::FAILED )->slug() ) );
					}
				}
				return Services::runs()->create(
					'regrade_apply:' . $unit_id,
					array(
						'unit_id'        => $unit_id,
						'preview_run_id' => $preview->id,
						'versions'       => (object) $versions,
						'award_full'     => self::award_of( $preview ),
						'grading'        => $grading['mode'],
						'keep_right'     => $grading['keep_right'],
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

	public function rows( int $run_id, int $after_attempt = 0, int $limit = 50, int $kind = RegradeRow::CHANGED, int $offset = 0 ): array {
		$run = Services::runs()->get( $run_id );
		if ( null === $run ) {
			return array();
		}
		$preview = in_array( $run->handler_kind(), array( 'regrade_apply', 'reeval_apply' ), true ) ? $run->parent_id : $run->id;
		$out = array();
		foreach ( Db::rows( 'SELECT * FROM %i WHERE run_id = %d AND kind = %d AND attempt_id > %d ORDER BY attempt_id LIMIT %d OFFSET %d', Db::table( 'regrades' ), $preview, $kind, $after_attempt, max( 1, min( 200, $limit ) ), max( 0, $offset ) ) as $row ) {
			$out[] = RegradeRow::from_row( $row );
		}
		return $out;
	}

	public function kept_summary( int $run_id ): array {
		$run = Services::runs()->get( $run_id );
		if ( null === $run ) {
			return array();
		}
		if ( 'regrade_apply' === $run->handler_kind() ) {
			$run = Services::runs()->get( $run->parent_id ) ?? $run;
		}
		$out = array();
		foreach ( array_keys( self::versions_of( $run ) ) as $question_id ) {
			$out[ $question_id ] = array(
				'mapped'  => 0,
				'held'    => 0,
				'kept'    => 0,
				'awarded' => 0,
				'reasons' => array(),
			);
		}
		foreach ( $run->totals as $key => $value ) {
			if ( 1 !== preg_match( '/^q(\d+)_(mapped|held|kept|awarded|reason_([a-z_]+))$/', (string) $key, $m ) ) {
				continue;
			}
			$question_id = (int) $m[1];
			if ( ! isset( $out[ $question_id ] ) ) {
				continue;
			}
			if ( isset( $m[3] ) && '' !== $m[3] ) {
				$out[ $question_id ]['reasons'][ $m[3] ] = (int) $value;
			} else {
				$out[ $question_id ][ $m[2] ] = (int) $value;
			}
		}
		return $out;
	}

	public function history( int $unit_id, int $after_run = 0, int $limit = 20 ): array {
		global $wpdb;
		$sql  = SqlPart::of( 'SELECT id FROM %i WHERE kind = %s AND status = %d', Db::table( 'runs' ), 'regrade_apply:' . $unit_id, RunStatus::DONE->value );
		$sql = $sql->add( $after_run > 0 ? SqlPart::of( ' AND id < %d', $after_run ) : SqlPart::of( '' ) );
		$sql = $sql->add( SqlPart::of( ' ORDER BY id DESC LIMIT %d', max( 1, min( 100, $limit ) ) ) );
		$out  = array();
		foreach ( Db::col( $sql ) as $id ) {
			$run     = Services::runs()->get( (int) $id );
			$preview = null === $run ? null : Services::runs()->get( $run->parent_id );
			if ( null === $run ) {
				continue;
			}
			$totals = null === $preview ? array() : $preview->totals;
			$out[]  = array(
				'run_id'          => $run->id,
				'applied_at'      => $run->finished_at,
				'actor_id'        => $run->actor_id,
				'scanned'         => (int) ( $totals['scanned'] ?? 0 ),
				'changed'         => (int) ( $totals['changed'] ?? 0 ),
				'results_changed' => (int) ( $totals['fail_to_pass'] ?? 0 ) + (int) ( $totals['pass_to_fail'] ?? 0 ),
			);
		}
		return $out;
	}

	public function history_page( int $unit_id, int $limit, int $offset = 0, bool $oldest_first = false ): array {
		$out = array();
		foreach ( self::applied_runs( 'regrade_apply:' . $unit_id, $limit, $offset, $oldest_first ) as $row ) {
			$totals = $row['totals'];
			$out[]  = array(
				'run_id'          => $row['run_id'],
				'applied_at'      => $row['applied_at'],
				'actor_id'        => $row['actor_id'],
				'actor_name'      => $row['actor_name'],
				'scanned'         => (int) ( $totals['scanned'] ?? 0 ),
				'changed'         => (int) ( $totals['changed'] ?? 0 ),
				'fail_to_pass'    => (int) ( $totals['fail_to_pass'] ?? 0 ),
				'pass_to_fail'    => (int) ( $totals['pass_to_fail'] ?? 0 ),
				'results_changed' => (int) ( $totals['fail_to_pass'] ?? 0 ) + (int) ( $totals['pass_to_fail'] ?? 0 ),
			);
		}
		return $out;
	}

	public function history_total( int $unit_id ): int {
		return self::applied_total( 'regrade_apply:' . $unit_id );
	}

	public static function applied_runs( string $kind, int $limit, int $offset, bool $oldest_first ): array {
		global $wpdb;
		$sql = SqlPart::of( 'SELECT r.id, r.finished_at, r.actor_id, r.options_json, p.totals_json AS preview_totals, u.display_name AS actor_name FROM %i r LEFT JOIN %i p ON p.id = r.parent_id LEFT JOIN %i u ON u.ID = r.actor_id WHERE r.kind = %s AND r.status = %d', Db::table( 'runs' ), Db::table( 'runs' ), $wpdb->users, $kind, RunStatus::DONE->value )->add( ( $oldest_first ? ' ORDER BY r.id ASC' : ' ORDER BY r.id DESC' ) )->add( SqlPart::of( ' LIMIT %d OFFSET %d', max( 1, min( 200, $limit ) ), max( 0, $offset ) ) );
		$out = array();
		foreach ( Db::rows( $sql ) as $row ) {
			$totals  = json_decode( (string) ( $row['preview_totals'] ?? '' ), true );
			$options = json_decode( (string) ( $row['options_json'] ?? '' ), true );
			$out[]   = array(
				'run_id'     => (int) $row['id'],
				'applied_at' => null === $row['finished_at'] ? null : (string) $row['finished_at'],
				'actor_id'   => (int) $row['actor_id'],
				'actor_name' => null === $row['actor_name'] ? null : (string) $row['actor_name'],
				'totals'     => is_array( $totals ) ? $totals : array(),
				'options'    => is_array( $options ) ? $options : array(),
			);
		}
		return $out;
	}

	public static function applied_total( string $kind ): int {
		return (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE kind = %s AND status = %d', Db::table( 'runs' ), $kind, RunStatus::DONE->value );
	}

	public function for_attempt( int $attempt_id ): array {
		if ( isset( $this->applied[ $attempt_id ] ) ) {
			return $this->applied[ $attempt_id ];
		}
		$out = array();
		foreach ( Db::rows( 'SELECT g.*, r.kind AS run_kind, r.options_json AS run_options FROM %i g LEFT JOIN %i r ON r.id = g.run_id WHERE g.attempt_id = %d AND g.applied_at IS NOT NULL ORDER BY g.applied_at, g.run_id', Db::table( 'regrades' ), Db::table( 'runs' ), $attempt_id ) as $row ) {
			$out[ (int) $row['run_id'] ] = RegradeRow::from_row( $row );
		}
		$this->applied[ $attempt_id ] = $out;
		return $out;
	}

	public function forget(): void {
		$this->applied = array();
	}

	public static function recompute( array $answers, array $targets, array $versions, array $displays, AttemptRule $rule, AttemptStatus $status, array $award_full, array $grading = array(), int $unit_id = 0, ?Attempt $attempt = null ): array {
		$keep_type  = self::KEEP === ( $grading['mode'] ?? self::REGRADE );
		$keep_right = ! empty( $grading['keep_right'] );
		$grader     = Services::grader();
		$award      = array_flip( array_map( 'intval', $award_full ) );
		$changes    = array();
		$stats      = array();
		$rows       = array();
		foreach ( $answers as $question_id => $answer ) {
			$version_id = (int) $answer['version_id'];
			$target     = (int) ( $targets[ $question_id ] ?? 0 );
			$points     = $answer['points'];
			$own        = $versions[ $version_id ] ?? null;
			$max        = null === $own ? (float) ( $versions[ $version_id ]['points'] ?? 0.0 ) : AttemptService::weighted_max( $own['key'], (float) $own['points'], $unit_id );
			$new        = $versions[ $target ] ?? null;
			$flags      = (int) ( $answer['flags'] ?? 0 );
			if ( $target > 0 && $target !== $version_id && null !== $own && null !== $new && 0 === ( $flags & AttemptRepository::KEEPS_GRADE ) && empty( $answer['imported'] ) ) {
				$fd       = $displays[ $version_id ] ?? null;
				$td       = $displays[ $target ] ?? null;
				$response = (array) $answer['response'];
				$pending  = AnswerVerdict::PENDING === ( $answer['verdict'] ?? null );
				if ( $pending ) {
					$mapped = null;
					$reason = 'pending';
				} elseif ( null === $fd || null === $td ) {
					$same   = $own['key']->type === $new['key']->type && QuestionType::ESSAY !== $new['key']->type && QuestionType::H5P !== $new['key']->type;
					$mapped = $same && $new['key']->is_gradable() ? $response : null;
					$h5p    = QuestionType::H5P === $own['key']->type || QuestionType::H5P === $new['key']->type;
					$reason = $same ? ( null === $mapped ? 'no_key' : '' ) : ( $h5p ? 'h5p' : ( QuestionType::ESSAY === $own['key']->type || QuestionType::ESSAY === $new['key']->type ? 'essay' : 'type_changed' ) );
				} else {
					$mapped = TypeConversion::map( $own['key'], $fd, $new['key'], $td, $response );
					$reason = null === $mapped ? TypeConversion::reason( $own['key'], $fd, $new['key'], $td, $response ) : '';
				}
				$full = null !== $points && (float) $points + 0.005 >= $max;
				if ( null !== $mapped ) {
					$graded  = $grader->grade( $new['key'], (float) $new['points'], $mapped );
					$verdict = $graded->verdict;
					$earned  = $graded->points;
					$was     = $answer['verdict'] ?? null;
					$held    = false;
					if ( $keep_type && $own['key']->type !== $new['key']->type && in_array( $was, array( AnswerVerdict::CORRECT, AnswerVerdict::PARTIAL, AnswerVerdict::WRONG ), true ) ) {
						$verdict = $was;
						$earned  = self::rescaled( null === $points ? null : (float) $points, $max, (float) $new['points'], $was );
						$held    = true;
					} elseif ( $keep_right && AnswerVerdict::CORRECT === $was && AnswerVerdict::CORRECT !== $verdict ) {
						$verdict = AnswerVerdict::CORRECT;
						$earned  = (float) $new['points'];
						$held    = true;
					}
					$points                  = $earned;
					$max                     = AttemptService::weighted_max( $new['key'], (float) $new['points'], $unit_id );
					$changes[ $question_id ] = array(
						'version_id' => $target,
						'verdict'    => $verdict,
						'points'     => $earned,
						'response'   => $mapped === $response ? null : $mapped,
						'flags'      => 0,
					);
					$stats[ $question_id ]   = array(
						'outcome' => 'mapped',
						'reason'  => '',
						'held'    => $held,
					);
				} elseif ( isset( $award[ (int) $question_id ] ) && ! $pending && ! $full ) {
					$points                  = $max;
					$changes[ $question_id ] = array(
						'version_id' => $version_id,
						'verdict'    => AnswerVerdict::CORRECT,
						'points'     => $max,
						'response'   => null,
						'flags'      => 2,
					);
					$stats[ $question_id ]   = array(
						'outcome' => 'awarded',
						'reason'  => $reason,
						'held'    => false,
					);
				} else {
					$stats[ $question_id ] = array(
						'outcome' => 'kept',
						'reason'  => $reason,
						'held'    => false,
					);
				}
			}
			$rows[] = array(
				'points' => $points,
				'max'    => $max,
			);
		}
		$totals = AttemptService::totals( $rows );
		$result = AttemptStatus::GRADED === $status ? $rule->result_of( $totals['score_pct'] ) : QuizResult::NONE;
		if ( null !== $attempt && QuizMode::SURVEY !== $attempt->mode ) {
			$outcome             = AttemptService::outcome_of( $attempt, self::regraded( $answers, $changes ), $totals, $result, $status );
			$totals['score_pct'] = $outcome['score_pct'];
			$result              = $outcome['result'];
		}
		return array(
			'points'    => $totals['points'],
			'max'       => $totals['max'],
			'score_pct' => $totals['score_pct'],
			'result'    => $result,
			'changes'   => $changes,
			'stats'     => $stats,
		);
	}

	public static function award_of( Run $run ): array {
		$out = array();
		foreach ( (array) ( $run->options['award_full'] ?? array() ) as $question_id ) {
			if ( (int) $question_id > 0 ) {
				$out[] = (int) $question_id;
			}
		}
		sort( $out );
		return $out;
	}

	public static function grading_of( Run $run ): array {
		$mode = (string) ( $run->options['grading'] ?? self::REGRADE );
		return array(
			'mode'       => self::KEEP === $mode ? self::KEEP : self::REGRADE,
			'keep_right' => ! empty( $run->options['keep_right'] ),
		);
	}

	private static function rescaled( ?float $points, float $old_max, float $new_max, AnswerVerdict $was ): float {
		if ( null !== $points && $old_max > 0.0 ) {
			return round( max( 0.0, min( $new_max, $points / $old_max * $new_max ) ), 2 );
		}
		return AnswerVerdict::CORRECT === $was ? $new_max : 0.0;
	}

	private static function regraded( array $answers, array $changes ): array {
		$out = array();
		foreach ( $answers as $question_id => $answer ) {
			$answer['feedback'] = $answer['feedback'] ?? null;
			$change             = $changes[ $question_id ] ?? null;
			if ( null !== $change ) {
				$answer['shown_version_id'] = (int) ( $answer['shown_version_id'] ?? $answer['version_id'] );
				$answer['version_id']       = $change['version_id'];
				$answer['verdict']          = $change['verdict'];
				$answer['points']           = $change['points'];
				$answer['flags']            = (int) ( $answer['flags'] ?? 0 ) | (int) $change['flags'];
				if ( is_array( $change['response'] ) ) {
					$answer['response'] = $change['response'];
				}
			}
			$out[ (int) $question_id ] = $answer;
		}
		return $out;
	}

	public static function versions_of( Run $run ): array {
		$out = array();
		foreach ( (array) ( $run->options['versions'] ?? array() ) as $question_id => $version_id ) {
			if ( (int) $question_id > 0 && (int) $version_id > 0 ) {
				$out[ (int) $question_id ] = (int) $version_id;
			}
		}
		ksort( $out );
		return $out;
	}

	public static function mismatch( array $versions, string $alias ): SqlPart {
		global $wpdb;
		$parts = array();
		foreach ( $versions as $question_id => $version_id ) {
			$parts[] = SqlPart::of( '( %i.question_id = %d AND %i.version_id <> %d AND (%i.flags & %d) = 0 )', $alias, $question_id, $alias, $version_id, $alias, AttemptRepository::KEEPS_GRADE );
		}
		return SqlPart::of( '( ' )->add( SqlPart::join( ' OR ', $parts ) )->add( ' )' );
	}

	private static function drawn( int $unit_id, array $own ): array {
		if ( true !== \RoosterLMS\Core\Settings::get( 'question_draws_in_use' ) ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT q.id, q.version_id, MAX(aa.version_id <> q.version_id AND (aa.flags & %d) = 0) AS stale FROM %i a JOIN %i aa ON aa.attempt_id = a.id JOIN %i q ON q.id = aa.question_id WHERE a.unit_id = %d AND q.unit_id <> %d AND q.version_id > 0 GROUP BY q.id, q.version_id ORDER BY q.id', AttemptRepository::KEEPS_GRADE, Db::table( 'attempts' ), Db::table( 'attempt_answers' ), Db::table( 'questions' ), $unit_id, $unit_id ) as $row ) {
			if ( ! in_array( (int) $row['id'], $own, true ) ) {
				$out[ (int) $row['id'] ] = array(
					'version_id' => (int) $row['version_id'],
					'stale'      => 1 === (int) $row['stale'],
				);
			}
		}
		return $out;
	}

	private function authorize( int $unit_id, Actor $actor ): void {
		$unit = Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null;
		if ( null === $unit || UnitType::QUIZ !== $unit->type ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		Authorize::edit_post( $actor, (int) $unit->home_post_id );
	}
}
