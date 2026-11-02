<?php

namespace RoosterLMS\Activities;

use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\AccessReason;

defined( 'ABSPATH' ) || exit;

final class Results {

	public const ACTION = 'rooster_lms_activity_result';

	public const SETTING_COMPLETION = 'completion';
	public const SETTING_GRADING    = 'grading';
	public const SETTING_PASS       = 'pass_percent';
	public const SETTING_MAX_TRIES  = 'max_tries';

	private static array $repositories = array();

	public static function register( string $provider, ResultRepository $repository ): void {
		self::$repositories[ $provider ] = $repository;
	}

	public static function repository( string $provider ): ?ResultRepository {
		return self::$repositories[ $provider ] ?? null;
	}

	public static function record( ActivityResult $result, Actor $actor ): Recorded {
		$repo = self::repository( $result->provider );
		if ( null === $repo ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'provider' ) );
		}
		if ( ( $actor->is_learner() && $actor->user_id !== $result->user_id ) || ( ! $actor->is_learner() && ! $actor->is_trusted() && ! $actor->is_site_admin() ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$item = Services::curriculum_repo()->items( array( $result->item_id ) )[ $result->item_id ] ?? null;
		if ( null === $item ) {
			DomainError::raise( ErrorCode::NOT_FOUND, array( 'reason' => AccessReason::ITEM_NOT_FOUND->value ) );
		}
		$settings  = Services::unit_repo()->settings( $item->unit_id );
		$rule      = self::completion_rule( $settings );
		$method    = self::grading_method( $settings );
		$pass      = self::pass_percent( $settings );
		$max_tries = max( 0, (int) ( $settings[ self::SETTING_MAX_TRIES ] ?? 0 ) );
		$outcome   = (array) Transaction::run(
			static function () use ( $repo, $result, $actor, $rule, $method, $pass, $max_tries ): array {
				Services::people()->lock( $result->user_id );
				if ( '' !== $result->external_id && $repo->exists( $result ) ) {
					return array( 'duplicate' => true );
				}
				$count = $repo->attempt_count( $result );
				if ( $max_tries > 0 && $count >= $max_tries ) {
					DomainError::raise( ErrorCode::FORBIDDEN, array( 'reason' => 'max_tries' ) );
				}
				$attempt_no = $result->attempt_no > 0 ? $result->attempt_no : $count + 1;
				$repo->insert( $result, $attempt_no );
				$score    = self::item_score( $method, $repo->percents( $result ) );
				$complete = self::meets( $rule, $result, $pass );
				$effect   = Services::progress()->quiz_result_locked( $result->user_id, $result->item_id, $result->cycle, $score, $result->duration_sec, $actor, true, $complete, array() );
				return array(
					'duplicate'  => false,
					'effect'     => $effect,
					'attempt_no' => $attempt_no,
					'score'      => $score,
					'complete'   => $complete,
				);
			}
		);
		if ( ! empty( $outcome['duplicate'] ) ) {
			return new Recorded( false, true, false, null, 0 );
		}
		$effect   = (array) $outcome['effect'];
		$recorded = new Recorded( (bool) ( $effect['recorded'] ?? false ), false, (bool) ( $effect['recorded'] ?? false ) && ( (bool) ( $effect['item'] ?? false ) || (bool) $outcome['complete'] ), $outcome['score'], (int) $outcome['attempt_no'] );
		do_action( 'rooster_lms_activity_result', $result, $recorded );
		return $recorded;
	}

	public static function completion_rule( array $settings ): CompletionRule {
		$slug = $settings[ self::SETTING_COMPLETION ] ?? '';
		return ( is_string( $slug ) ? CompletionRule::from_slug( $slug ) : null ) ?? CompletionRule::DEFAULT_RULE;
	}

	public static function grading_method( array $settings ): GradingMethod {
		$slug = $settings[ self::SETTING_GRADING ] ?? '';
		return ( is_string( $slug ) ? GradingMethod::from_slug( $slug ) : null ) ?? GradingMethod::DEFAULT_METHOD;
	}

	public static function pass_percent( array $settings ): ?float {
		$value = $settings[ self::SETTING_PASS ] ?? null;
		return is_numeric( $value ) ? max( 0.0, min( 100.0, (float) $value ) ) : null;
	}

	public static function item_score( GradingMethod $method, array $percents ): ?float {
		$scored = array();
		foreach ( $percents as $percent ) {
			if ( null !== $percent ) {
				$scored[] = (float) $percent;
			}
		}
		if ( array() === $scored ) {
			return null;
		}
		return match ( $method ) {
			GradingMethod::HIGHEST => max( $scored ),
			GradingMethod::LATEST => $scored[ count( $scored ) - 1 ],
			GradingMethod::FIRST => $scored[0],
			GradingMethod::AVERAGE => round( array_sum( $scored ) / count( $scored ), 2 ),
		};
	}

	public static function meets( CompletionRule $rule, ActivityResult $result, ?float $pass_percent ): bool {
		return match ( $rule ) {
			CompletionRule::OPENED => true,
			CompletionRule::FINISHED => $result->completed,
			CompletionRule::PASSED => null === $pass_percent ? true === $result->success : ( null !== $result->percent() && $result->percent() >= $pass_percent ),
			CompletionRule::MANUAL => false,
		};
	}
}
