<?php

namespace RoosterLMS\Messages;

use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Jobs\Runs;
use RoosterLMS\Live\Notices\Audience;
use RoosterLMS\Live\Notices\LiveNotices;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\PhaseService;
use RoosterLMS\Live\Session;
use RoosterLMS\Notify\NotificationKey;

defined( 'ABSPATH' ) || exit;

final class ReminderScheduler {

	public const REARM = 'rooster_lms_message_rearm';

	public static function kind_of( Template $t ): string {
		if ( $t->is_default() && Side::LEARNER === $t->side ) {
			if ( NotificationKey::LIVE_REMINDER_24H->value === $t->msg_key ) {
				return '24h';
			}
			if ( NotificationKey::LIVE_REMINDER_1H->value === $t->msg_key ) {
				return '1h';
			}
		}
		return 't' . $t->id;
	}

	public static function template_of( string $kind ): ?Template {
		if ( '24h' === $kind ) {
			return TemplateRepository::default_row( NotificationKey::LIVE_REMINDER_24H->value, Side::LEARNER );
		}
		if ( '1h' === $kind ) {
			return TemplateRepository::default_row( NotificationKey::LIVE_REMINDER_1H->value, Side::LEARNER );
		}
		return 1 === preg_match( '/^t(\d+)$/', $kind, $m ) ? TemplateRepository::get( (int) $m[1] ) : null;
	}

	private static function zone( Session $s ): \DateTimeZone {
		return new \DateTimeZone( '' !== $s->timezone && \RoosterLMS\Live\Schedule::is_zone( $s->timezone ) ? $s->timezone : ( '' !== (string) wp_timezone_string() ? (string) wp_timezone_string() : 'UTC' ) );
	}

	public static function schedule_occurrence( Occurrence $o, \DateTimeImmutable $now ): int {
		if ( $o->is_cancelled() || ! self::scheduler() ) {
			return 0;
		}
		$s = Services::live_session_repo()->get( $o->session_id );
		if ( null === $s || ! $s->is_active() || ! $s->placement->has_audience() ) {
			return 0;
		}
		$start = $o->start()->getTimestamp();
		$zone  = self::zone( $s );
		$n     = 0;
		$near = $now->getTimestamp() + LiveNotices::HORIZON_DAYS * DAY_IN_SECONDS;
		foreach ( Scope::reminders( $s->course_id, $s->unit_id ) as $t ) {
			$at = $t->send_at( $start, $zone );
			if ( null === $at || $at <= $now->getTimestamp() || ( $start > $near && $at > $near ) || ( $t->min_lead_min > 0 && $start - $now->getTimestamp() < $t->min_lead_min * MINUTE_IN_SECONDS ) ) {
				continue;
			}
			$kind = self::kind_of( $t );
			if ( in_array( $kind, array( '24h', '1h' ), true ) && ! LiveNotices::enabled( $t->msg_key ) ) {
				continue;
			}
			$args = array( $o->id, $kind, $o->starts_at, 0 );
			if ( ! as_has_scheduled_action( LiveNotices::REMINDER, $args, Runs::GROUP ) ) {
				as_schedule_single_action( $at, LiveNotices::REMINDER, $args, Runs::GROUP, true );
				++$n;
			}
		}
		return $n;
	}

	public static function lead_min(): int {
		$lead = 0;
		foreach ( TemplateRepository::all() as $t ) {
			if ( ! $t->enabled || ! $t->on_live_lesson() ) {
				continue;
			}
			if ( Timing::BEFORE === $t->timing ) {
				$lead = max( $lead, $t->offset_min );
			} elseif ( Timing::AT_TIME === $t->timing ) {
				$lead = max( $lead, max( 0, -intdiv( $t->offset_min, 1440 ) ) * 1440 + 1440 );
			}
		}
		return min( $lead, 366 * 1440 );
	}

	public static function applies( string $kind, Session $s ): ?Template {
		$t = self::template_of( $kind );
		if ( null === $t || ! $t->enabled ) {
			return null;
		}
		foreach ( Scope::reminders( $s->course_id, $s->unit_id ) as $row ) {
			if ( $row->id === $t->id ) {
				return $t;
			}
		}
		return null;
	}

	public static function run( int $occurrence_id, string $kind, string $starts_at, int $after = 0 ): array {
		$out = array(
			'queued' => 0,
			'more'   => false,
			'after'  => $after,
		);
		$o   = Services::live_session_repo()->occurrence( $occurrence_id );
		$s   = null === $o ? null : Services::live_session_repo()->get( $o->session_id );
		if ( null === $o || null === $s || $o->is_cancelled() || $o->starts_at !== $starts_at || ! $s->is_active() ) {
			return $out;
		}
		$t = self::applies( $kind, $s );
		if ( null === $t || ( Timing::BEFORE === $t->timing && $o->start() <= PhaseService::now() ) ) {
			return $out;
		}
		$ctx = new Context( 0, '', 0, $s->course_id, $s->unit_id, $o->id );
		if ( Side::STAFF === $t->side ) {
			foreach ( Recipients::staff( $t->staff_roles, $s->course_id, $s->id ) as $user_id ) {
				if ( 'sent' === Sender::send( $t, $user_id, $ctx, LogObject::OCCURRENCE, $o->id, $o->starts_at ) ) {
					++$out['queued'];
				}
			}
			return $out;
		}
		$users       = Audience::holders( $s, $after, LiveNotices::BATCH + 1 );
		$out['more'] = count( $users ) > LiveNotices::BATCH;
		foreach ( array_slice( $users, 0, LiveNotices::BATCH ) as $user_id ) {
			$out['after'] = $user_id;
			$learner      = new Context( 0, '', $user_id, $s->course_id, $s->unit_id, $o->id );
			if ( 'sent' === Sender::send( $t, $user_id, $learner, LogObject::OCCURRENCE, $o->id, $o->starts_at ) ) {
				++$out['queued'];
			}
		}
		if ( $out['more'] && self::scheduler() ) {
			as_schedule_single_action( time(), LiveNotices::REMINDER, array( $o->id, $kind, $o->starts_at, $out['after'] ), Runs::GROUP, true );
		}
		unset( $ctx );
		return $out;
	}

	public static function rescheduled( $session_id, $old_start, $old_end, $new_start, $new_end, $occurrence_id ): void {
		unset( $session_id, $old_end, $new_end );
		if ( (int) $occurrence_id > 0 ) {
			MessageLog::invalidate( (int) $occurrence_id, (string) $new_start );
		}
		if ( '' !== (string) $old_start && (string) $old_start !== (string) $new_start && (int) $occurrence_id > 0 && self::scheduler() ) {
			foreach ( array( '24h', '1h' ) as $kind ) {
				as_unschedule_action( LiveNotices::REMINDER, array( (int) $occurrence_id, $kind, (string) $old_start, 0 ), Runs::GROUP );
			}
		}
	}

	public static function session_changed( $session_id, $change ): void {
		if ( ! in_array( $change, array( 'cancelled', 'trashed' ), true ) ) {
			return;
		}
		global $wpdb;
		$ids = array_map( 'intval', \RoosterLMS\Data\Db::col( SqlPart::of( 'SELECT id FROM %i WHERE session_id = %d AND ends_at > %s LIMIT 500', \RoosterLMS\Data\Db::table( 'live_occurrences' ), (int) $session_id, PhaseService::now()->format( 'Y-m-d H:i:s' ) ) ) );
		foreach ( $ids as $id ) {
			MessageLog::invalidate( $id, '' );
		}
	}

	public static function template_changed( $template_id, $what ): void {
		unset( $what );
		if ( ! self::scheduler() ) {
			return;
		}
		$args = array( (int) $template_id );
		if ( ! as_has_scheduled_action( self::REARM, $args, Runs::GROUP ) ) {
			as_schedule_single_action( time(), self::REARM, $args, Runs::GROUP, false );
		}
	}

	public static function rearm( $template_id ): array {
		$out = array(
			'dropped'   => 0,
			'scheduled' => 0,
		);
		if ( ! self::scheduler() || ! function_exists( 'as_get_scheduled_actions' ) ) {
			return $out;
		}
		TemplateRepository::reset();
		$t     = TemplateRepository::get( (int) $template_id );
		$kinds = array( 't' . (int) $template_id );
		if ( null !== $t ) {
			$kinds[] = self::kind_of( $t );
		}
		$actions = as_get_scheduled_actions(
			array(
				'hook'     => LiveNotices::REMINDER,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'group'    => Runs::GROUP,
				'per_page' => 2000,
			)
		);
		foreach ( $actions as $action ) {
			$args = is_object( $action ) && method_exists( $action, 'get_args' ) ? (array) $action->get_args() : array();
			if ( isset( $args[1] ) && in_array( $args[1], $kinds, true ) && 0 === (int) ( $args[3] ?? 0 ) ) {
				as_unschedule_action( LiveNotices::REMINDER, $args, Runs::GROUP );
				++$out['dropped'];
			}
		}
		$out['scheduled'] = LiveNotices::sweep();
		return $out;
	}

	private static function scheduler(): bool {
		return did_action( 'action_scheduler_init' ) && function_exists( 'as_schedule_single_action' ) && function_exists( 'as_has_scheduled_action' );
	}
}
