<?php

namespace RoosterLMS\Messages;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\GrantSource;
use RoosterLMS\Jobs\Runs;
use RoosterLMS\Live\Notices\Audience;
use RoosterLMS\Live\Notices\LiveNotices;
use RoosterLMS\Notify\NotificationKey;
use RoosterLMS\Notify\Notifier;

defined( 'ABSPATH' ) || exit;

final class EventDispatcher {

	public const SEND = 'rooster_lms_message_event';

	public const STAFF_COPIES = array(
		'live_changed'   => 'live_changed',
		'live_cancelled' => 'live_cancelled',
		'live_recorded'  => 'recording_available',
	);

	private static array $digests = array();

	public static function register(): void {
		add_action( 'rooster_lms_event', array( self::class, 'on_event' ), 20, 2 );
		add_action( 'rooster_lms_events_flushed', array( self::class, 'flush_digests' ), 20, 0 );
		add_action( self::SEND, array( self::class, 'run' ), 10, 4 );
		add_action( 'rooster_lms_plan_expiring', array( self::class, 'plan_expiring' ), 30, 4 );
		add_action( 'rooster_lms_plan_status_changed', array( self::class, 'plan_status' ), 30, 4 );
	}

	public static function on_event( $type, $ctx ): int {
		$type = (string) $type;
		$ctx  = is_array( $ctx ) ? $ctx : array();
		if ( in_array( $type, array( 'course_enrolled', 'course_completed' ), true ) ) {
			self::collect( 'course_enrolled' === $type ? NotificationKey::STAFF_ENROLLED : NotificationKey::STAFF_COMPLETED, (int) ( $ctx['course_id'] ?? 0 ), (int) ( $ctx['user_id'] ?? 0 ) );
		}
		$course = (int) ( $ctx['course_id'] ?? 0 );
		$unit   = (int) ( $ctx['unit_id'] ?? 0 );
		$rows   = array_values( array_filter( Scope::applicable( $type, null, $course, $unit ), static fn( Template $t ): bool => $t->is_custom() ) );
		if ( 'course_enrolled' === $type && GrantSource::BULK->slug() === (string) ( $ctx['source'] ?? '' ) && Notifier::enabled( NotificationKey::ENROLLED_BULK ) ) {
			$rows = array_values( array_filter( $rows, static fn( Template $t ): bool => Side::LEARNER !== $t->side ) );
		}
		if ( isset( self::STAFF_COPIES[ $type ] ) ) {
			$rows = array_merge( $rows, Scope::applicable( self::STAFF_COPIES[ $type ], Side::STAFF, $course, $unit, false ) );
		}
		$n = 0;
		foreach ( $rows as $t ) {
			$n += self::enqueue( $t, $type, $ctx ) ? 1 : 0;
		}
		return $n;
	}

	public static function plan_expiring( $assignment_id, $days, $org_id, $user_id ): void {
		foreach ( Scope::applicable( NotificationKey::PLAN_EXPIRING->value, Side::STAFF, 0, 0, false ) as $t ) {
			self::enqueue(
				$t,
				'plan_expiring',
				array(
					'assignment_id' => (int) $assignment_id,
					'org_id'        => (int) $org_id,
					'user_id'       => (int) $user_id,
					'days'          => (int) $days,
				)
			);
		}
	}

	public static function plan_status( $assignment_id, $status, $org_id, $user_id ): void {
		if ( ! in_array( $status, array( 'grace', 'lapsed' ), true ) ) {
			return;
		}
		foreach ( Scope::applicable( NotificationKey::PLAN_STATUS->value, Side::STAFF, 0, 0, false ) as $t ) {
			self::enqueue(
				$t,
				'plan_status',
				array(
					'assignment_id' => (int) $assignment_id,
					'org_id'        => (int) $org_id,
					'user_id'       => (int) $user_id,
					'status'        => (string) $status,
				)
			);
		}
	}

	public static function staff_notice( string $key, array $ctx ): int {
		$rows = Scope::applicable( $key, Side::STAFF, (int) ( $ctx['course_id'] ?? 0 ), 0, false );
		if ( array() === $rows && null === TemplateRepository::default_row( $key, Side::STAFF ) && null !== Catalog::entry( $key ) && Seeder::seed() > 0 ) {
			$rows = Scope::applicable( $key, Side::STAFF, (int) ( $ctx['course_id'] ?? 0 ), 0, false );
		}
		$n = 0;
		foreach ( $rows as $t ) {
			$n += self::enqueue( $t, $key, $ctx ) ? 1 : 0;
		}
		return $n;
	}

	public static function enqueue( Template $t, string $type, array $ctx ): bool {
		if ( ! did_action( 'action_scheduler_init' ) || ! function_exists( 'as_schedule_single_action' ) ) {
			return false;
		}
		$args = self::args( $ctx );
		$when = time();
		if ( $t->is_timed() ) {
			$anchor = (int) strtotime( (string) ( $ctx['occurred_at'] ?? gmdate( 'Y-m-d H:i:s' ) ) . ' UTC' );
			$at     = $t->send_at( $anchor > 0 ? $anchor : time(), wp_timezone() );
			$when   = null === $at ? $when : max( $when, $at );
		}
		as_schedule_single_action( $when, self::SEND, array( $t->id, $type, $args, 0 ), Runs::GROUP, false );
		return true;
	}

	private static function args( array $ctx ): array {
		$extra = array();
		foreach ( array( 'old_start', 'old_end', 'new_start', 'new_end', 'days', 'status', 'result', 'cohort_id', 'session_id', 'org_unit_id', 'application_id', 'flow_id', 'sale_id', 'notice' ) as $key ) {
			if ( isset( $ctx[ $key ] ) && is_scalar( $ctx[ $key ] ) ) {
				$extra[ $key ] = $ctx[ $key ];
			}
		}
		return array(
			'learner'    => (int) ( $ctx['user_id'] ?? 0 ),
			'course'     => (int) ( $ctx['course_id'] ?? 0 ),
			'unit'       => (int) ( $ctx['unit_id'] ?? 0 ),
			'occurrence' => (int) ( $ctx['occurrence_id'] ?? 0 ),
			'org'        => (int) ( $ctx['org_id'] ?? 0 ),
			'assignment' => (int) ( $ctx['assignment_id'] ?? 0 ),
			'order'      => (int) ( $ctx['order_id'] ?? 0 ),
			'invitation' => (int) ( $ctx['invitation_id'] ?? 0 ),
			'extra'      => $extra,
		);
	}

	public static function run( $template_id, $type, $args = array(), $after = 0 ): array {
		$out = array(
			'sent' => 0,
			'more' => false,
		);
		$t   = TemplateRepository::get( (int) $template_id );
		if ( null === $t || ! $t->enabled ) {
			return $out;
		}
		$args    = is_array( $args ) ? $args : array();
		$ctx     = Sender::context( $args );
		$quiet   = ! $t->is_timed();
		$session = (int) ( $ctx->extra['session_id'] ?? 0 );
		if ( $ctx->occurrence_id > 0 ) {
			$session = (int) ( Services::live_session_repo()->occurrence( $ctx->occurrence_id )?->session_id ?? $session );
		}
		$object = $ctx->occurrence_id > 0 ? LogObject::OCCURRENCE : ( $ctx->assignment_id > 0 ? LogObject::ASSIGNMENT : ( $ctx->course_id > 0 ? LogObject::COURSE : LogObject::EVENT ) );
		$id     = match ( $object ) {
			LogObject::OCCURRENCE => $ctx->occurrence_id,
			LogObject::ASSIGNMENT => $ctx->assignment_id,
			LogObject::COURSE => $ctx->course_id,
			default => 0,
		};
		if ( Side::STAFF === $t->side ) {
			$reviewers = array();
			if ( $t->staff_roles & StaffRoles::REVIEWERS ) {
				$reviewers = array_map( 'intval', (array) apply_filters( 'rooster_lms_message_reviewers', array(), $ctx, $t ) );
			}
			$people = Recipients::staff( $t->staff_roles, $ctx->course_id, $session, $ctx->org_id, $ctx->learner_id, (int) ( $ctx->extra['org_unit_id'] ?? 0 ), $reviewers );
			$own = match ( (string) $type ) {
				'plan_expiring' => NotificationKey::PLAN_EXPIRING,
				'plan_status', 'plan_lapsed' => NotificationKey::PLAN_STATUS,
				default => null,
			};
			if ( null !== $own && TemplateRepository::key_enabled( $own ) ) {
				$people = array_values( array_diff( $people, \RoosterLMS\S1b\PlanNotices::recipients( $ctx->org_id, $ctx->learner_id ) ) );
			}
			foreach ( $people as $user_id ) {
				$out['sent'] += 'sent' === Sender::send( $t, $user_id, $ctx, $object, $id, null, $quiet ) ? 1 : 0;
			}
			return $out;
		}
		if ( $ctx->learner_id > 0 ) {
			$out['sent'] += 'sent' === Sender::send( $t, $ctx->learner_id, $ctx, $object, $id, null, $quiet ) ? 1 : 0;
			return $out;
		}
		$people = array();
		if ( $session > 0 ) {
			$s = Services::live_session_repo()->get( $session );
			if ( null !== $s ) {
				$people      = Audience::holders( $s, (int) $after, LiveNotices::BATCH + 1 );
				$out['more'] = count( $people ) > LiveNotices::BATCH;
				$people      = array_slice( $people, 0, LiveNotices::BATCH );
			}
		} elseif ( (int) ( $ctx->extra['cohort_id'] ?? 0 ) > 0 ) {
			$people = Services::cohort_repo()->member_ids( (int) $ctx->extra['cohort_id'] );
		}
		$last = (int) $after;
		foreach ( $people as $user_id ) {
			$last         = $user_id;
			$out['sent'] += 'sent' === Sender::send( $t, $user_id, $ctx->with_learner( $user_id ), $object, $id, null, $quiet ) ? 1 : 0;
		}
		if ( $out['more'] && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time(), self::SEND, array( $t->id, (string) $type, $args, $last ), Runs::GROUP, false );
		}
		return $out;
	}

	private static function collect( NotificationKey $key, int $course_id, int $user_id ): void {
		if ( $course_id <= 0 || $user_id <= 0 || ! TemplateRepository::key_enabled( $key ) ) {
			return;
		}
		$row = TemplateRepository::default_row( $key->value, Side::STAFF );
		if ( null === $row ) {
			return;
		}
		foreach ( Recipients::staff( StaffRoles::TRAINERS, $course_id ) as $trainer ) {
			$slot                  = self::$digests[ $key->value ][ $trainer ] ?? array(
				'course_ids'  => array(),
				'learner_ids' => array(),
			);
			$slot['course_ids'][]  = $course_id;
			$slot['learner_ids'][] = $user_id;

			self::$digests[ $key->value ][ $trainer ] = $slot;
		}
	}

	public static function flush_digests(): int {
		$digests       = self::$digests;
		self::$digests = array();
		$n             = 0;
		foreach ( $digests as $key => $trainers ) {
			$nkey = NotificationKey::from( $key );
			foreach ( $trainers as $trainer => $payload ) {
				Services::notifier()->queue(
					$nkey,
					(int) $trainer,
					0,
					array(
						'course_ids'  => array_values( array_unique( $payload['course_ids'] ) ),
						'learner_ids' => array_values( array_unique( $payload['learner_ids'] ) ),
					),
					Actor::system()
				);
				++$n;
			}
		}
		return $n;
	}

	public static function reset(): void {
		self::$digests = array();
	}
}
