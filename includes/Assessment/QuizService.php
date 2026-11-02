<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class QuizService {

	public const MAX_TIME_LIMIT = 86400;

	private array $memo = array();

	public function settings( int $unit_id ): QuizSettings {
		if ( ! isset( $this->memo[ $unit_id ] ) ) {
			Services::quiz_repo()->load( $unit_id );
		}
		return $this->memo[ $unit_id ] ?? new QuizSettings();
	}

	public function prime( int $unit_id, QuizSettings $settings ): void {
		$this->memo[ $unit_id ] = $settings;
	}

	public function update_settings( int $unit_id, QuizSettings $s, Actor $actor ): bool {
		$unit = Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null;
		if ( null === $unit || UnitType::QUIZ !== $unit->type ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		Authorize::edit_post( $actor, (int) $unit->home_post_id );
		if ( null !== $s->pass_percent && ( $s->pass_percent < 0 || $s->pass_percent > 100 ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'pass_percent' ) );
		}
		if ( null !== $s->max_attempts && ( $s->max_attempts < 1 || $s->max_attempts > 65535 ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'max_attempts' ) );
		}
		if ( null !== $s->time_limit_sec && ( $s->time_limit_sec < 1 || $s->time_limit_sec > self::MAX_TIME_LIMIT ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'time_limit' ) );
		}
		PolicyService::check( $s->policy->over( PolicyResolver::built_in() ) );
		\RoosterLMS\Assessment\Banks::check_settings( $unit_id, $s );
		$json    = (string) wp_json_encode( $s->settings_array() );
		$before  = null;
		$result  = Transaction::run(
			static function () use ( $unit_id, $s, $json, $actor, &$before ): bool {
			$row = Db::row( 'SELECT pass_percent, max_attempts, time_limit_sec, settings, quiz_mode FROM %i WHERE id = %d FOR UPDATE', Db::table( 'units' ), $unit_id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$old = self::from_row( $row );
				if ( $old == $s && $old->policy->equals( $s->policy ) ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- value objects: same property values.
					return false;
				}
				if ( $old->mode !== $s->mode && $s->mode->scores() ) {
					foreach ( Db::rows( 'SELECT v.answer_key FROM %i q JOIN %i v ON v.id = q.version_id WHERE q.unit_id = %d AND q.state = 1 ORDER BY q.id FOR UPDATE', Db::table( 'questions' ), Db::table( 'question_versions' ), $unit_id ) as $version ) {
						if ( ! QuestionKey::from_json( (string) $version['answer_key'] )->is_gradable() ) {
							DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'keys_missing' ) );
						}
					}
				}
				$sql  = 'UPDATE %i SET settings = %s, quiz_mode = %d, updated_at = %s'
					. ( null === $s->pass_percent ? ', pass_percent = NULL' : ', pass_percent = %d' )
					. ( null === $s->max_attempts ? ', max_attempts = NULL' : ', max_attempts = %d' )
					. ( null === $s->time_limit_sec ? ', time_limit_sec = NULL' : ', time_limit_sec = %d' )
					. ' WHERE id = %d';
				$args = array( Db::table( 'units' ), $json, $s->mode->value, Transaction::now() );
				foreach ( array( $s->pass_percent, $s->max_attempts, $s->time_limit_sec ) as $value ) {
					if ( null !== $value ) {
						$args[] = $value;
					}
				}
				$args[] = $unit_id;
				Db::query( $sql, $args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the query is built above from constant SQL and placeholders only; every value is a replacement.
				$rules_before = self::rules( $old );
				$rules_after  = self::rules( $s );
				if ( $rules_before !== $rules_after ) {
					$before = $rules_before;
					( new EventWriter() )->record( new Event( Verb::QUIZ_RULES_CHANGED, $actor, 0, 0, 0, 0, 0, null === $s->pass_percent ? null : (float) $s->pass_percent, $unit_id ) );
					Transaction::after_commit(
						static function () use ( $unit_id, $rules_before, $rules_after ): void {
							do_action( 'rooster_lms_quiz_rules_changed', $unit_id, $rules_before, $rules_after );
						}
					);
				}
				return true;
			}
		);
		$changed = (bool) $result;
		if ( $changed ) {
			unset( $this->memo[ $unit_id ] );
			Services::unit_repo()->forget( array( $unit_id ) );
			Services::quiz_repo()->forget( $unit_id );
		}
		if ( $changed && null !== $before && $before['mode'] !== $s->mode->slug() && (int) $unit->home_post_id > 0 ) {
			Services::quiz_sync()->sync_post( (int) $unit->home_post_id, $actor );
			unset( $this->memo[ $unit_id ] );
		}
		return $changed;
	}

	private static function rules( QuizSettings $s ): array {
		return array(
			'mode'         => $s->mode->slug(),
			'pass_percent' => $s->pass_percent,
			'max_attempts' => $s->max_attempts,
		);
	}

	public static function from_row( array $row ): QuizSettings {
		$json = is_string( $row['settings'] ?? null ) ? json_decode( (string) $row['settings'], true ) : null;
		$json = is_array( $json ) ? $json : array();
		return new QuizSettings(
			isset( $row['pass_percent'] ) ? (int) $row['pass_percent'] : null,
			isset( $row['max_attempts'] ) ? (int) $row['max_attempts'] : null,
			isset( $row['time_limit_sec'] ) ? (int) $row['time_limit_sec'] : null,
			! empty( $json['shuffle_questions'] ),
			! empty( $json['shuffle_options'] ),
			ReviewMode::tryFrom( (string) ( $json['review'] ?? '' ) ) ?? ReviewMode::ANSWERS,
			! empty( $json['retake_after_pass'] ),
			QuizMode::tryFrom( (int) ( $row['quiz_mode'] ?? 1 ) ) ?? QuizMode::GRADED,
			PolicyValues::from_array( is_array( $json['policy'] ?? null ) ? $json['policy'] : array() ),
			! empty( $json['require_all'] ),
			isset( $json['grade_scale_id'] ) && is_numeric( $json['grade_scale_id'] ) && (int) $json['grade_scale_id'] > 0 ? (int) $json['grade_scale_id'] : null,
			! array_key_exists( 'widgets', $json ) || ! empty( $json['widgets'] ),
			! array_key_exists( 'h5p_counts', $json ) || ! empty( $json['h5p_counts'] )
		);
	}

	public function forget(): void {
		$this->memo = array();
	}
}
