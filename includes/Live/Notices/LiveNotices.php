<?php

namespace RoosterLMS\Live\Notices;

use RoosterLMS\Consent\ServiceNotice;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Jobs\Runs;
use RoosterLMS\Live\LiveModule;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\PhaseService;
use RoosterLMS\Live\Placement;
use RoosterLMS\Live\SessionState;
use RoosterLMS\Notify\NotificationKey;
use RoosterLMS\Notify\NotificationStatus;
use RoosterLMS\Notify\Notifier;

defined( 'ABSPATH' ) || exit;

final class LiveNotices {

	public const REMINDER_24H = 'live_reminder_24h';

	public const REMINDER_1H = 'live_reminder_1h';

	public const CHANGED = 'live_changed';

	public const CANCELLED = 'live_cancelled';

	public const RECORDING = 'recording_available';

	public const REMINDER = 'rooster_lms_live_reminder';

	public const NOTICE = 'rooster_lms_live_notice';

	public const HORIZON_DAYS = 8;

	public const BATCH = 50;

	public function register(): void {
		add_action( self::REMINDER, array( self::class, 'run_reminder' ), 10, 4 );
		add_action( self::NOTICE, array( self::class, 'run_notice' ), 10, 5 );
		add_action( 'rooster_lms_live_session_changed', array( self::class, 'session_changed' ), 30, 2 );
		add_action( 'rooster_lms_live_occurrence_cancelled', array( self::class, 'occurrence_cancelled' ), 10, 2 );
		add_action( 'rooster_lms_live_session_rescheduled', array( self::class, 'rescheduled' ), 10, 7 );
		add_action( 'rooster_lms_recording_attached', array( self::class, 'recording_attached' ), 10, 3 );
		add_action( LiveModule::HOOK, array( self::class, 'sweep' ), 20, 0 );
	}

	public static function session_changed( $session_id, $change ): void {
		$session_id = (int) $session_id;
		if ( 'cancelled' === $change ) {
			$row = Db::row( 'SELECT id FROM %i WHERE session_id = %d AND state = %d AND ends_at > %s ORDER BY starts_at LIMIT 1', Db::table( 'live_occurrences' ), $session_id, Occurrence::CANCELLED, PhaseService::now()->format( 'Y-m-d H:i:s' ) );
			if ( null !== $row ) {
				self::enqueue( self::CANCELLED, $session_id, (int) $row['id'], array() );
			}
			return;
		}
		if ( in_array( $change, array( 'created', 'updated' ), true ) ) {
			self::schedule_session( $session_id );
		}
	}

	public static function occurrence_cancelled( $occurrence_id, $session_id ): void {
		if ( (int) $occurrence_id > 0 && (int) $session_id > 0 ) {
			self::enqueue( self::CANCELLED, (int) $session_id, (int) $occurrence_id, array() );
		}
	}

	public static function rescheduled( $session_id, $old_start, $old_end, $new_start, $new_end, $occurrence_id, $series = array() ): void {
		if ( '' === (string) $new_start || (int) $occurrence_id <= 0 ) {
			return;
		}
		$payload = array(
			'old_start' => (string) $old_start,
			'old_end'   => (string) $old_end,
			'new_start' => (string) $new_start,
			'new_end'   => (string) $new_end,
		);
		$series  = self::clean_series( $series );
		if ( null !== $series ) {
			$payload['series'] = $series;
		}
		self::enqueue( self::CHANGED, (int) $session_id, (int) $occurrence_id, $payload );
	}

	public static function clean_series( $series ): ?array {
		if ( ! is_array( $series ) || ! is_string( $series['l'] ?? null ) || ! is_string( $series['z'] ?? null ) || ! is_string( $series['r'] ?? null ) ) {
			return null;
		}
		$d = (int) ( $series['d'] ?? 0 );
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $series['l'] ) || ! \RoosterLMS\Live\Schedule::is_zone( $series['z'] ) || '' === $series['r'] || strlen( $series['r'] ) > 255 || $d < 1 || $d > 1440 ) {
			return null;
		}
		try {
			\RoosterLMS\Live\Rrule::parse( $series['r'] );
		} catch ( \Throwable $e ) {
			return null;
		}
		return array(
			'l' => $series['l'],
			'z' => $series['z'],
			'r' => $series['r'],
			'd' => $d,
		);
	}

	public static function recording_attached( $occurrence_id, $session_id, $kind ): void {
		unset( $kind );
		self::enqueue( self::RECORDING, (int) $session_id, (int) $occurrence_id, array() );
	}

	public static function horizon( \DateTimeImmutable $now ): \DateTimeImmutable {
		$minutes = max( self::HORIZON_DAYS * 1440, \RoosterLMS\Messages\ReminderScheduler::lead_min() + ( self::HORIZON_DAYS - 1 ) * 1440 );
		return $now->modify( '+' . $minutes . ' minutes' );
	}

	public static function schedule_session( int $session_id, ?\DateTimeImmutable $now = null ): int {
		$session = Services::live_session_repo()->get( $session_id );
		if ( null === $session || ! $session->is_active() || ! $session->placement->has_audience() || ! $session->is_scheduled() ) {
			return 0;
		}
		$now = $now ?? PhaseService::now();
		$n   = 0;
		foreach ( Services::live_session_repo()->occurrences( $session_id, $now, self::horizon( $now ), 50 ) as $o ) {
			$n += self::schedule_occurrence( $o, $now );
		}
		return $n;
	}

	public static function sweep( ?\DateTimeImmutable $now = null ): int {
		$now = $now instanceof \DateTimeImmutable ? $now : PhaseService::now();
		$rows = Db::rows(

				'SELECT o.* FROM %i o JOIN %i s ON s.id = o.session_id WHERE s.state = %d AND s.placement <> %d AND o.state = %d AND o.starts_at > %s AND o.starts_at <= %s ORDER BY o.starts_at LIMIT 2000 /* outside-tx */',
				Db::table( 'live_occurrences' ),
				Db::table( 'live_sessions' ),
				SessionState::ACTIVE->value,
				Placement::STANDALONE->value,
				Occurrence::SCHEDULED,
				$now->format( 'Y-m-d H:i:s' ),
				self::horizon( $now )->format( 'Y-m-d H:i:s' )

		);
		$n    = 0;
		foreach ( $rows as $row ) {
			$n += self::schedule_occurrence( Occurrence::from_row( $row ), $now );
		}
		return $n;
	}

	public static function schedule_occurrence( Occurrence $o, \DateTimeImmutable $now ): int {
		return \RoosterLMS\Messages\ReminderScheduler::schedule_occurrence( $o, $now );
	}

	public static function run_reminder( $occurrence_id, $kind, $starts_at, $after = 0 ): array {
		if ( ! in_array( $kind, array( '24h', '1h' ), true ) ) {
			return \RoosterLMS\Messages\ReminderScheduler::run( (int) $occurrence_id, (string) $kind, (string) $starts_at, (int) $after );
		}
		$o = Services::live_session_repo()->occurrence( (int) $occurrence_id );
		$s = null === $o ? null : Services::live_session_repo()->get( $o->session_id );
		if ( null === $o || null === $s || $o->is_cancelled() || $o->starts_at !== (string) $starts_at || $o->start() <= PhaseService::now() || ( \RoosterLMS\Messages\TemplateRepository::default_row( '24h' === $kind ? self::REMINDER_24H : self::REMINDER_1H, \RoosterLMS\Messages\Side::LEARNER ) && null === \RoosterLMS\Messages\ReminderScheduler::applies( (string) $kind, $s ) ) ) {
			return array(
				'queued' => 0,
				'more'   => false,
			);
		}
		$key  = '24h' === $kind ? self::REMINDER_24H : self::REMINDER_1H;
		$done = self::deliver( $key, $o->session_id, $o, array(), (int) $after );
		if ( $done['more'] && self::scheduler() ) {
			as_schedule_single_action( time(), self::REMINDER, array( $o->id, (string) $kind, $o->starts_at, $done['after'] ), Runs::GROUP, true );
		}
		return $done;
	}

	public static function run_notice( $key, $session_id, $occurrence_id, $payload = array(), $after = 0 ): array {
		$o = Services::live_session_repo()->occurrence( (int) $occurrence_id );
		if ( null === $o || ! in_array( $key, array( self::CHANGED, self::CANCELLED, self::RECORDING ), true ) ) {
			return array(
				'queued' => 0,
				'more'   => false,
			);
		}
		$done = self::deliver( (string) $key, (int) $session_id, $o, is_array( $payload ) ? $payload : array(), (int) $after );
		if ( $done['more'] && self::scheduler() ) {
			as_schedule_single_action( time(), self::NOTICE, array( (string) $key, (int) $session_id, $o->id, is_array( $payload ) ? $payload : array(), $done['after'] ), Runs::GROUP, true );
		}
		return $done;
	}

	public static function deliver( string $key, int $session_id, Occurrence $o, array $payload, int $after = 0 ): array {
		$out     = array(
			'queued' => 0,
			'more'   => false,
			'after'  => $after,
		);
		$session = Services::live_session_repo()->get( $session_id );
		$nkey    = NotificationKey::tryFrom( $key );
		if ( null === $session || null === $nkey || ! $nkey->is_live() || ! self::enabled( $key ) || ( self::CANCELLED !== $key && ! $session->is_active() ) ) {
			return $out;
		}
		if ( \RoosterLMS\Messages\Scope::default_replaced( $key, $session->course_id, $session->unit_id ) ) {
			return $out;
		}
		$item        = self::item( $key, $session_id, $o, $payload );
		$notice      = ServiceNotice::for_key( $key );
		$reminder    = in_array( $key, array( self::REMINDER_24H, self::REMINDER_1H ), true ) ? \RoosterLMS\Messages\TemplateRepository::default_row( $key, \RoosterLMS\Messages\Side::LEARNER ) : null;
		$users       = Audience::holders( $session, $after, self::BATCH + 1 );
		$out['more'] = count( $users ) > self::BATCH;
		$users       = array_slice( $users, 0, self::BATCH );
		foreach ( $users as $user_id ) {
			$out['after'] = $user_id;
			if ( null !== $notice && ! Services::consent()->service_allowed( $user_id, $notice ) ) {
				continue;
			}
			if ( self::already( $user_id, $key, $item['m'] ) ) {
				continue;
			}
			if ( null !== $reminder && ! self::claim( $reminder->id, $key, $user_id, $o ) ) {
				continue;
			}
			Services::notifier()->queue( $nkey, $user_id, 0, array( 'live' => array( $item ) ), Actor::system() );
			++$out['queued'];
		}
		return $out;
	}

	private static function claim( int $template_id, string $key, int $user_id, Occurrence $o ): bool {
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User ) {
			return false;
		}
		return \RoosterLMS\Messages\MessageLog::claim( $template_id, $key, $user_id, (string) $user->user_email, \RoosterLMS\Messages\LogObject::OCCURRENCE, $o->id, $o->starts_at ) > 0;
	}

	public static function item( string $key, int $session_id, Occurrence $o, array $payload ): array {
		$at = match ( $key ) {
			self::CHANGED => (string) ( $payload['new_start'] ?? $o->starts_at ),
			self::CANCELLED => 'cancelled',
			self::RECORDING => 'recording',
			default => $o->starts_at,
		};
		return (array) self::clean_item(
			array(
				'o'         => $o->id,
				's'         => $session_id,
				'at'        => $at,
				'old_start' => self::CHANGED === $key ? (string) ( $payload['old_start'] ?? '' ) : '',
				'old_end'   => self::CHANGED === $key ? (string) ( $payload['old_end'] ?? '' ) : '',
				'series'    => self::CHANGED === $key ? ( $payload['series'] ?? null ) : null,
			)
		);
	}

	public static function clean_item( $item ): ?array {
		if ( ! is_array( $item ) ) {
			return null;
		}
		$time = static fn( $v ): string => is_string( $v ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v ) ? $v : '';
		$o    = max( 0, (int) ( $item['o'] ?? 0 ) );
		$s    = max( 0, (int) ( $item['s'] ?? 0 ) );
		$at   = in_array( $item['at'] ?? '', array( 'cancelled', 'recording' ), true ) ? (string) $item['at'] : $time( $item['at'] ?? '' );
		if ( $o <= 0 || $s <= 0 || '' === $at ) {
			return null;
		}
		$out    = array(
			'm'         => $o . '@' . $at,
			'o'         => $o,
			's'         => $s,
			'at'        => $at,
			'old_start' => $time( $item['old_start'] ?? '' ),
			'old_end'   => $time( $item['old_end'] ?? '' ),
		);
		$series = self::clean_series( $item['series'] ?? null );
		if ( null !== $series ) {
			$out['series'] = $series;
		}
		return $out;
	}

	public static function merge_items( string $key, array $old, array $added ): array {
		$out = array();
		foreach ( array_merge( $old, $added ) as $raw ) {
			$item = self::clean_item( $raw );
			if ( null === $item ) {
				continue;
			}
			$id = self::CHANGED === $key ? 'o' . $item['o'] : $item['m'];
			if ( self::CHANGED === $key && isset( $out[ $id ] ) && '' !== $out[ $id ]['old_start'] ) {
				$item['old_start'] = $out[ $id ]['old_start'];
				$item['old_end']   = $out[ $id ]['old_end'];
				if ( isset( $out[ $id ]['series'] ) ) {
					$item['series'] = $out[ $id ]['series'];
				}
			}
			$out[ $id ] = $item;
		}
		return array_slice( array_values( $out ), -50 );
	}

	public static function already( int $user_id, string $key, string $mark ): bool {
		global $wpdb;
		return null !== Db::value( 'SELECT id FROM %i WHERE recipient_id = %d AND notif_key = %s AND org_id = 0 AND status IN (%d, %d) AND payload LIKE %s LIMIT 1 /* outside-tx */', Db::table( 'notifications' ), $user_id, $key, NotificationStatus::PENDING->value, NotificationStatus::SENT->value, '%' . $wpdb->esc_like( '"m":"' . $mark . '"' ) . '%' );
	}

	public static function deliverable( NotificationKey $key, int $recipient, array $payload ): ?array {
		$notice = ServiceNotice::for_key( $key->value );
		if ( ! self::enabled( $key->value ) || ( null !== $notice && ! Services::consent()->service_allowed( $recipient, $notice ) ) ) {
			return null;
		}
		$repo = Services::live_session_repo();
		$now  = PhaseService::now();
		$keep = array();
		foreach ( (array) ( $payload['live'] ?? array() ) as $raw ) {
			$item = self::clean_item( $raw );
			$o    = null === $item ? null : $repo->occurrence( $item['o'] );
			$s    = null === $o ? null : $repo->get( $o->session_id );
			if ( null === $s || SessionState::TRASHED === $s->state || ! Services::live_visibility()->can_see( $s, $recipient ) ) {
				continue;
			}
			$reminder = self::REMINDER_24H === $key->value || self::REMINDER_1H === $key->value;
			if ( $reminder && ! (bool) apply_filters( 'rooster_lms_live_session_reminder', true, $key->value, $s, $recipient ) ) {
				continue;
			}
			$true = match ( $key->value ) {
				self::REMINDER_24H, self::REMINDER_1H => ! $o->is_cancelled() && $o->starts_at === $item['at'] && $o->start() > $now && $s->is_active(),
				self::CHANGED => ! $o->is_cancelled() && $o->starts_at === $item['at'] && $s->is_active(),
				self::CANCELLED => $o->is_cancelled() || ! $s->is_active(),
				self::RECORDING => \RoosterLMS\Live\RecordingKind::NONE !== $o->recording_kind,
				default => false,
			};
			if ( $true && ! self::sent_elsewhere( $recipient, $key->value, $item['m'] ) ) {
				$keep[] = $item;
			}
		}
		return array() === $keep ? null : array( 'live' => $keep );
	}

	private static function sent_elsewhere( int $user_id, string $key, string $mark ): bool {
		global $wpdb;
		return null !== Db::value( 'SELECT id FROM %i WHERE recipient_id = %d AND notif_key = %s AND org_id = 0 AND status = %d AND payload LIKE %s LIMIT 1 /* outside-tx */', Db::table( 'notifications' ), $user_id, $key, NotificationStatus::SENT->value, '%' . $wpdb->esc_like( '"m":"' . $mark . '"' ) . '%' );
	}

	public static function enabled( string $key ): bool {
		$nkey = NotificationKey::tryFrom( $key );
		if ( null === $nkey || ! Notifier::enabled( $nkey ) ) {
			return false;
		}
		return (bool) apply_filters( 'rooster_lms_live_notice_enabled', true, $key );
	}

	private static function enqueue( string $key, int $session_id, int $occurrence_id, array $payload ): void {
		if ( ! self::enabled( $key ) || ! self::scheduler() || self::booking_plugin_tells( $key, $session_id ) ) {
			return;
		}
		$args = array( $key, $session_id, $occurrence_id, $payload, 0 );
		if ( ! as_has_scheduled_action( self::NOTICE, $args, Runs::GROUP ) ) {
			as_schedule_single_action( time(), self::NOTICE, $args, Runs::GROUP, false );
		}
	}

	private static function booking_plugin_tells( string $key, int $session_id ): bool {
		if ( self::CHANGED !== $key && self::CANCELLED !== $key ) {
			return false;
		}
		$session = Services::live_session_repo()->get( $session_id );
		return null !== $session && Placement::APPOINTMENT === $session->placement;
	}

	private static function scheduler(): bool {
		return did_action( 'action_scheduler_init' ) && function_exists( 'as_schedule_single_action' ) && function_exists( 'as_has_scheduled_action' );
	}

	public static function uninstall(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::REMINDER, null, Runs::GROUP );
			as_unschedule_all_actions( self::NOTICE, null, Runs::GROUP );
		}
	}
}
