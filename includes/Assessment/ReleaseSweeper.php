<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Jobs\Runs;

defined( 'ABSPATH' ) || exit;

final class ReleaseSweeper {

	public const HOOK = 'rooster_lms/release_due';

	public const INTERVAL = 300;

	public const BATCH = 50;

	public const BUDGET = 20;

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( self::HOOK, array( $this, 'run' ), 10, 0 );
	}

	public static function install(): void {
		if ( ! did_action( 'action_scheduler_init' ) ) {
			if ( false === has_action( 'action_scheduler_init', array( self::class, 'install' ) ) ) {
				add_action( 'action_scheduler_init', array( self::class, 'install' ) );
			}
			return;
		}
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( self::HOOK, array(), Runs::GROUP ) ) {
			as_schedule_recurring_action( time() + self::INTERVAL, self::INTERVAL, self::HOOK, array(), Runs::GROUP, true );
		}
	}

	public static function uninstall(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, array(), Runs::GROUP );
		}
	}

	public function run(): void {
		$done = $this->tick();
		if ( $done['more'] && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time(), self::HOOK, array(), Runs::GROUP, true );
		}
	}

	public function tick( int $budget = self::BUDGET ): array {
		$deadline = microtime( true ) + max( 1, $budget );
		$out      = array(
			'closed'   => 0,
			'released' => 0,
			'more'     => false,
		);
		$cut     = gmdate( 'Y-m-d H:i:s', Clock::timestamp() - AttemptService::grace( 0 ) );
		$expired = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE status = %d AND deadline_at < %s ORDER BY deadline_at LIMIT %d /* outside-tx */', Db::table( 'attempts' ), AttemptStatus::OPEN->value, $cut, self::BATCH ) );
		foreach ( $expired as $id ) {
			if ( microtime( true ) >= $deadline ) {
				$out['more'] = true;
				return $out;
			}
			if ( Services::attempts()->close_expired_one( $id ) ) {
				++$out['closed'];
			}
			Services::reset();
		}
		if ( count( $expired ) >= self::BATCH ) {
			$out['more'] = true;
		}
		while ( true ) {
			$due  = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE status IN (%d, %d) AND release_at <= %s AND released_at IS NULL ORDER BY release_at LIMIT %d /* outside-tx */', Db::table( 'attempts' ), AttemptStatus::GRADED->value, AttemptStatus::NEEDS_REVIEW->value, Clock::now(), self::BATCH ) );
			$seen = 0;
			foreach ( $due as $id ) {
				if ( microtime( true ) >= $deadline ) {
					$out['more'] = true;
					return $out;
				}
				++$seen;
				if ( Services::releases()->release_one( $id, Actor::system() ) ) {
					++$out['released'];
				}
				Services::reset();
			}
			if ( count( $due ) < self::BATCH || 0 === $seen ) {
				break;
			}
		}
		return $out;
	}
}
