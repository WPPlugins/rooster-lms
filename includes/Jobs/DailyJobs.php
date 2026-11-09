<?php

namespace RoosterLMS\Jobs;

use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class DailyJobs {

	public const HOOK = 'rooster_lms_daily_s1';

	public const INTERVAL = DAY_IN_SECONDS;

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( \RoosterLMS\Ledger\UnitStats::FILL_HOOK, array( \RoosterLMS\Ledger\UnitStats::class, 'run_fill' ) );
		add_action( \RoosterLMS\Enrolment\GrantService::EXPIRE_HOOK, array( self::class, 'expire_slice' ) );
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
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, self::INTERVAL, self::HOOK, array(), Runs::GROUP, true );
		}
	}

	public static function uninstall(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, array(), Runs::GROUP );
		}
	}

	public static function expire_slice( $after = 0 ): void {
		Services::grants()->expire_due( max( 0, (int) $after ) );
	}

	public static function run(): array {
		$out   = array();
		$steps = array(
			'plans'               => static fn() => Services::plan_lifecycle()->run(),
			'sales'               => static fn() => Services::sales()->expire_due(),
			'sales_ended'         => static fn() => Services::sales()->settle_pending(),
			'enrolments_expired'  => static fn() => Services::grants()->expire_due(),
			'registration'        => static fn() => Services::registration_pending()->cleanup(),
			'invitation_outcomes' => static fn() => \RoosterLMS\Invitations\Outcomes::daily(),
			'structure_ops'       => static fn() => \RoosterLMS\Orgs\Builder\Store::prune(),
			'unit_stats'          => static fn() => \RoosterLMS\Ledger\UnitStats::nightly(),
			'member_name_keys'    => static fn() => \RoosterLMS\Orgs\People::repair_member_keys( 0, 60.0 ),
			'signin_markers'      => static fn() => \RoosterLMS\Live\MaterialQr\SignInLink::purge(),
			'attachment_refs'     => static fn() => \RoosterLMS\Media\AttachmentRefs::sweep(),
		);
		foreach ( $steps as $name => $step ) {
			try {
				$out[ $name ] = $step();
			} catch ( \Throwable $e ) {
				$out[ $name ] = 'error';
				Services::reset();
			}
		}
		return $out;
	}
}
