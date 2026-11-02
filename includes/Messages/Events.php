<?php

namespace RoosterLMS\Messages;

use RoosterLMS\Core\Clock;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Live\PhaseService;

defined( 'ABSPATH' ) || exit;

final class Events {

	public const BATCH = 100;

	public const INACTIVE_MAX = 1000;

	public const DAILY_OPTION = 'rooster_lms_events_daily_at';

	private static array $buffer = array();

	private static bool $hooked = false;

	private static int $silent = 0;

	private const IDS = array( 'user_id', 'course_id', 'unit_id', 'item_id', 'occurrence_id', 'session_id', 'org_id', 'invitation_id', 'assignment_id', 'plan_id' );

	public static function fire( string $type, array $context ): void {
		if ( self::$silent > 0 || 1 !== preg_match( '/^[a-z][a-z0-9_]{1,40}$/', $type ) ) {
			return;
		}
		self::$buffer[] = array( $type, $context );
		if ( ! self::$hooked ) {
			self::$hooked = true;
			add_action( 'shutdown', array( self::class, 'flush' ), 5 );
		}
		if ( count( self::$buffer ) >= self::BATCH ) {
			self::flush();
		}
	}

	public static function silently( callable $fn ): mixed {
		++self::$silent;
		try {
			return $fn();
		} finally {
			--self::$silent;
		}
	}

	public static function flush(): int {
		if ( array() === self::$buffer ) {
			return 0;
		}
		$events       = self::$buffer;
		self::$buffer = array();
		global $wpdb;
		$users    = array();
		$items    = array();
		$attempts = array();
		foreach ( $events as $e ) {
			$users[] = (int) ( $e[1]['user_id'] ?? 0 );
			$items[] = (int) ( $e[1]['item_id'] ?? 0 );
			if ( 0 === (int) ( $e[1]['course_id'] ?? 0 ) ) {
				$attempts[] = (int) ( $e[1]['attempt_id'] ?? 0 );
			}
		}
		$attempts = array_values( array_unique( array_filter( $attempts ) ) );
		$users    = array_values( array_unique( array_filter( $users ) ) );
		$items    = array_values( array_unique( array_filter( $items ) ) );
		$langs    = array();
		$multi    = array();
		if ( array() !== $users ) {
			cache_users( $users );
			if ( \RoosterLMS\Orgs\OrgService::multi_org_used() ) {
				$people = SqlPart::of( 'SELECT user_id, lang, ( SELECT COUNT(*) FROM %i rlb2m WHERE rlb2m.user_id = rlb2pe.user_id AND rlb2m.left_at IS NULL ) AS rl_orgs FROM %i rlb2pe WHERE 1 = 1', Db::table( 'org_members' ), Db::table( 'people' ) );
			} else {
				$people = SqlPart::of( 'SELECT user_id, lang FROM %i WHERE 1 = 1', Db::table( 'people' ) );
			}
			foreach ( Db::rows( $people->add( SqlPart::and_in( 'user_id', $users ) )->add( ' /* outside-tx */' ) ) as $row ) {
				$langs[ (int) $row['user_id'] ] = (string) $row['lang'];
				if ( (int) ( $row['rl_orgs'] ?? 0 ) >= 2 ) {
					$multi[ (int) $row['user_id'] ] = true;
				}
			}
		}
		$units = array();
		if ( array() !== $items ) {
			foreach ( Db::rows( SqlPart::of( 'SELECT id, unit_id FROM %i WHERE 1 = 1', Db::table( 'items' ) )->add( SqlPart::and_in( 'id', $items ) )->add( ' /* outside-tx */' ) ) as $row ) {
				$units[ (int) $row['id'] ] = (int) $row['unit_id'];
			}
		}
		$courses = array();
		if ( array() !== $attempts ) {
			foreach ( Db::rows( SqlPart::of( 'SELECT id, course_id FROM %i WHERE 1 = 1', Db::table( 'attempts' ) )->add( SqlPart::and_in( 'id', $attempts ) )->add( ' /* outside-tx */' ) ) as $row ) {
				$courses[ (int) $row['id'] ] = (int) $row['course_id'];
			}
		}
		$default = \RoosterLMS\I18n\Names::default_language();
		$n       = 0;
		foreach ( $events as $e ) {
			if ( 0 === (int) ( $e[1]['course_id'] ?? 0 ) && isset( $courses[ (int) ( $e[1]['attempt_id'] ?? 0 ) ] ) ) {
				$e[1]['course_id'] = $courses[ (int) $e[1]['attempt_id'] ];
			}
			$cohort_id = (int) ( $e[1]['cohort_id'] ?? 0 );
			if ( $cohort_id > 0 && ( 0 === (int) ( $e[1]['org_id'] ?? 0 ) || ! isset( $e[1]['org_unit_id'] ) ) ) {
				$cohort = Services::cohort_repo()->get( $cohort_id );
				if ( null !== $cohort ) {
					$e[1]['org_id']      = 0 === (int) ( $e[1]['org_id'] ?? 0 ) ? $cohort->org_id : (int) $e[1]['org_id'];
					$e[1]['org_unit_id'] = (int) ( $e[1]['org_unit_id'] ?? ( $cohort->org_id === (int) $e[1]['org_id'] ? $cohort->unit_id : 0 ) );
				}
			}
			$learner = (int) ( $e[1]['user_id'] ?? 0 );
			if ( isset( $multi[ $learner ] ) && 0 === (int) ( $e[1]['org_id'] ?? 0 ) && (int) ( $e[1]['course_id'] ?? 0 ) > 0 ) {
				$e[1]['org_id'] = Services::steering()->org_for( $learner, (int) $e[1]['course_id'], (int) ( $e[1]['cycle'] ?? 0 ) );
			}
			$ctx = self::context( $e[0], $e[1], $langs, $units, $default );
			do_action( 'rooster_lms_event', $e[0], $ctx );
			do_action( 'rooster_lms_event_' . $e[0], $ctx );
			++$n;
		}
		do_action( 'rooster_lms_events_flushed', $n );
		return $n;
	}

	public static function reset(): void {
		self::$buffer = array();
	}

	private static function context( string $type, array $raw, array $langs, array $units, string $site ): array {
		$ctx = array( 'type' => $type );
		foreach ( self::IDS as $key ) {
			$ctx[ $key ] = max( 0, (int) ( $raw[ $key ] ?? 0 ) );
		}
		if ( 0 === $ctx['unit_id'] && $ctx['item_id'] > 0 ) {
			$ctx['unit_id'] = $units[ $ctx['item_id'] ] ?? 0;
		}
		if ( $ctx['occurrence_id'] > 0 && ( 0 === $ctx['session_id'] || 0 === $ctx['course_id'] ) ) {
			$o = Services::live_session_repo()->occurrence( $ctx['occurrence_id'] );
			$s = null === $o ? null : Services::live_session_repo()->get( $o->session_id );
			if ( null !== $s ) {
				$ctx['session_id'] = $s->id;
				$ctx['course_id']  = 0 === $ctx['course_id'] ? $s->course_id : $ctx['course_id'];
				$ctx['unit_id']    = 0 === $ctx['unit_id'] ? $s->unit_id : $ctx['unit_id'];
			}
		}
		$user               = $ctx['user_id'] > 0 ? get_userdata( $ctx['user_id'] ) : false;
		$ctx['email_hash']  = $user instanceof \WP_User ? MessageLog::hash( (string) $user->user_email ) : (string) ( $raw['email_hash'] ?? '' );
		$lang               = (string) ( $raw['lang'] ?? '' );
		$ctx['lang']        = '' !== $lang ? $lang : ( '' !== ( $langs[ $ctx['user_id'] ] ?? '' ) ? $langs[ $ctx['user_id'] ] : $site );
		$ctx['occurred_at'] = (string) ( $raw['occurred_at'] ?? Clock::now() );
		foreach ( $raw as $key => $value ) {
			if ( is_string( $key ) && ! array_key_exists( $key, $ctx ) && ( is_scalar( $value ) || null === $value ) && ! in_array( $key, array( 'email', 'name', 'first_name', 'last_name' ), true ) ) {
				$ctx[ $key ] = $value;
			}
		}
		return $ctx;
	}

	public static function register(): void {
		add_action( 'rooster_lms_enrolled', array( self::class, 'enrolled' ), 50, 5 );
		add_action( 'rooster_lms_item_completed', array( self::class, 'item_completed' ), 50, 5 );
		add_action( 'rooster_lms_course_completed', array( self::class, 'course_completed' ), 50, 3 );
		add_action( 'rooster_lms_attempt_graded', array( self::class, 'attempt_graded' ), 50, 6 );
		add_action( 'rooster_lms_certificate_issued', array( self::class, 'certificate_issued' ), 50, 4 );
		add_action( 'rooster_lms_attendance_certificate_issued', array( self::class, 'attendance_certificate_issued' ), 50, 4 );
		add_action( 'rooster_lms_live_session_changed', array( self::class, 'live_session_changed' ), 50, 2 );
		add_action( 'rooster_lms_live_session_rescheduled', array( self::class, 'live_rescheduled' ), 50, 6 );
		add_action( 'rooster_lms_live_phase_changed', array( self::class, 'live_phase' ), 50, 4 );
		add_action( 'rooster_lms_recording_attached', array( self::class, 'recording_attached' ), 50, 3 );
		add_action( 'rooster_lms_plan_assigned', array( self::class, 'plan_assigned' ), 50, 4 );
		add_action( 'rooster_lms_plan_status_changed', array( self::class, 'plan_status' ), 50, 4 );
		add_action( \RoosterLMS\Jobs\DailyJobs::HOOK, array( self::class, 'daily' ), 30, 0 );
	}

	public static function enrolled( $enrolment_id, $user_id, $course_id, $org_id, $source = 0 ): void {
		self::fire(
			'course_enrolled',
			array(
				'user_id'      => (int) $user_id,
				'course_id'    => (int) $course_id,
				'org_id'       => (int) $org_id,
				'enrolment_id' => (int) $enrolment_id,
				'source'       => \RoosterLMS\Enrolment\GrantSource::tryFrom( (int) $source )?->slug() ?? '',
			)
		);
	}

	public static function item_completed( $user_id, $item_id, $course_id, $cycle, $actor_id = 0 ): void {
		unset( $actor_id );
		self::fire(
			'lesson_completed',
			array(
				'user_id'   => (int) $user_id,
				'item_id'   => (int) $item_id,
				'course_id' => (int) $course_id,
				'cycle'     => (int) $cycle,
			)
		);
	}

	public static function course_completed( $user_id, $course_id, $cycle ): void {
		self::fire(
			'course_completed',
			array(
				'user_id'   => (int) $user_id,
				'course_id' => (int) $course_id,
				'cycle'     => (int) $cycle,
			)
		);
	}

	public static function attempt_graded( $attempt_id, $user_id, $item_id, $result, $score_pct, $grader_id = 0 ): void {
		unset( $grader_id );
		if ( ! in_array( $result, array( 'passed', 'failed' ), true ) ) {
			return;
		}
		self::fire(
			'passed' === $result ? 'quiz_passed' : 'quiz_failed',
			array(
				'user_id'    => (int) $user_id,
				'item_id'    => (int) $item_id,
				'attempt_id' => (int) $attempt_id,
				'result'     => (string) $result,
				'score_pct'  => null === $score_pct ? null : round( (float) $score_pct, 2 ),
			)
		);
	}

	public static function certificate_issued( $certificate_id, $user_id, $course_id, $cycle ): void {
		self::fire(
			'certificate_issued',
			array(
				'user_id'        => (int) $user_id,
				'course_id'      => (int) $course_id,
				'certificate_id' => (int) $certificate_id,
				'cycle'          => (int) $cycle,
			)
		);
	}

	public static function attendance_certificate_issued( $certificate_id, $user_id, $kind, $source_id ): void {
		$certificate = Services::certificate_repo()->get( (int) $certificate_id );
		if ( null === $certificate ) {
			return;
		}
		self::fire(
			'attendance_certificate_issued',
			array(
				'user_id'        => (int) $user_id,
				'course_id'      => $certificate->course_id,
				'occurrence_id'  => 2 === (int) $kind ? (int) $source_id : 0,
				'certificate_id' => $certificate->id,
				'kind'           => (int) $kind,
				'source_id'      => (int) $source_id,
			)
		);
	}

	public static function live_session_changed( $session_id, $change ): void {
		if ( ! in_array( $change, array( 'created', 'cancelled' ), true ) ) {
			return;
		}
		$s = Services::live_session_repo()->get( (int) $session_id );
		if ( null === $s ) {
			return;
		}
		$next = Services::live_session_repo()->next_occurrences( array( $s->id ), PhaseService::now() )[ $s->id ] ?? null;
		if ( 'cancelled' === $change && null === $next ) {
			$row  = Db::row( 'SELECT id FROM %i WHERE session_id = %d AND ends_at > %s ORDER BY starts_at LIMIT 1', Db::table( 'live_occurrences' ), $s->id, PhaseService::now()->format( 'Y-m-d H:i:s' ) );
			$next = null === $row ? null : Services::live_session_repo()->occurrence( (int) $row['id'] );
		}
		self::fire(
			'created' === $change ? 'live_scheduled' : 'live_cancelled',
			array(
				'session_id'    => $s->id,
				'course_id'     => $s->course_id,
				'unit_id'       => $s->unit_id,
				'occurrence_id' => null === $next ? 0 : $next->id,
				'starts_at'     => null === $next ? '' : $next->starts_at,
			)
		);
	}

	public static function live_rescheduled( $session_id, $old_start, $old_end, $new_start, $new_end, $occurrence_id ): void {
		if ( '' === (string) $new_start || (int) $occurrence_id <= 0 ) {
			return;
		}
		self::fire(
			'live_changed',
			array(
				'session_id'    => (int) $session_id,
				'occurrence_id' => (int) $occurrence_id,
				'old_start'     => (string) $old_start,
				'old_end'       => (string) $old_end,
				'new_start'     => (string) $new_start,
				'new_end'       => (string) $new_end,
			)
		);
	}

	public static function live_phase( $occurrence_id, $session_id, $phase, $actor_id = 0 ): void {
		if ( 'live' !== $phase ) {
			return;
		}
		self::fire(
			'live_started',
			array(
				'occurrence_id' => (int) $occurrence_id,
				'session_id'    => (int) $session_id,
				'phase'         => 'live',
				'actor_id'      => (int) $actor_id,
			)
		);
	}

	public static function recording_attached( $occurrence_id, $session_id, $kind ): void {
		self::fire(
			'live_recorded',
			array(
				'occurrence_id'  => (int) $occurrence_id,
				'session_id'     => (int) $session_id,
				'recording_kind' => (string) $kind,
			)
		);
	}

	public static function plan_assigned( $assignment_id, $plan_id, $org_id, $user_id ): void {
		self::fire(
			'plan_assigned',
			array(
				'assignment_id' => (int) $assignment_id,
				'plan_id'       => (int) $plan_id,
				'org_id'        => (int) $org_id,
				'user_id'       => (int) $user_id,
			)
		);
	}

	public static function plan_status( $assignment_id, $status, $org_id, $user_id ): void {
		if ( 'lapsed' !== $status ) {
			return;
		}
		$a = Services::plan_repo()->assignment( (int) $assignment_id );
		self::fire(
			'plan_lapsed',
			array(
				'assignment_id' => (int) $assignment_id,
				'plan_id'       => (int) ( $a?->plan_id ?? 0 ),
				'org_id'        => (int) $org_id,
				'user_id'       => (int) $user_id,
			)
		);
	}

	public static function daily(): array {
		$now   = Clock::now();
		$last  = (string) get_option( self::DAILY_OPTION, '' );
		$since = 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $last ) ? $last : gmdate( 'Y-m-d H:i:s', Clock::timestamp() - DAY_IN_SECONDS );
		$out   = array(
			'cohorts'  => 0,
			'inactive' => 0,
		);
		foreach ( Db::rows( 'SELECT id, org_id, course_id, starts_at FROM %i WHERE state = 1 AND starts_at > %s AND starts_at <= %s ORDER BY starts_at LIMIT 500 /* outside-tx */', Db::table( 'cohorts' ), $since, $now ) as $row ) {
			self::fire(
				'cohort_starts',
				array(
					'cohort_id' => (int) $row['id'],
					'org_id'    => (int) $row['org_id'],
					'course_id' => (int) $row['course_id'],
					'starts_at' => (string) $row['starts_at'],
				)
			);
			++$out['cohorts'];
		}
		$days = (int) Settings::get( 'learner_inactive_days' );
		if ( $days > 0 ) {
			$to   = gmdate( 'Y-m-d H:i:s', Clock::timestamp() - $days * DAY_IN_SECONDS );
			$from = gmdate( 'Y-m-d H:i:s', max( Clock::timestamp() - ( $days + 1 ) * DAY_IN_SECONDS, (int) strtotime( $since . ' UTC' ) - $days * DAY_IN_SECONDS ) );
			$rows = Db::rows(

					'SELECT p.user_id, MAX(p.last_activity_at) AS last_at, SUBSTRING_INDEX(GROUP_CONCAT(p.course_id ORDER BY p.last_activity_at DESC), \',\', 1) AS course_id FROM %i p JOIN %i e ON e.user_id = p.user_id AND e.course_id = p.course_id AND e.status = %d GROUP BY p.user_id HAVING last_at > %s AND last_at <= %s ORDER BY p.user_id LIMIT %d /* outside-tx */',
					Db::table( 'progress' ),
					Db::table( 'enrolments' ),
					\RoosterLMS\Enrolment\EnrolmentStatus::ACTIVE->value,
					$from,
					$to,
					self::INACTIVE_MAX

			);
			foreach ( $rows as $row ) {
				self::fire(
					'learner_inactive',
					array(
						'user_id'          => (int) $row['user_id'],
						'course_id'        => (int) $row['course_id'],
						'days'             => $days,
						'last_activity_at' => (string) $row['last_at'],
					)
				);
				++$out['inactive'];
			}
		}
		update_option( self::DAILY_OPTION, $now, false );
		self::flush();
		return $out;
	}
}
