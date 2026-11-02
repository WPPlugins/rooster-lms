<?php

namespace RoosterLMS\Messages;

use RoosterLMS\Consent\ServiceNotice;
use RoosterLMS\Domain\Services;
use RoosterLMS\Jobs\Runs;

defined( 'ABSPATH' ) || exit;

final class Sender {

	public const DEFERRED = 'rooster_lms_message_deferred';

	public static function send( Template $t, int $user_id, Context $ctx, LogObject $type, int $object_id, ?string $start = null, bool $quiet = false ): string {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( ! $user instanceof \WP_User || ! is_email( (string) $user->user_email ) ) {
			return 'suppressed';
		}
		$email = (string) $user->user_email;
		if ( null !== $start ) {
			$log = MessageLog::claim( $t->id, $t->trigger(), $user_id, $email, $type, $object_id, $start );
			if ( 0 === $log ) {
				return 'duplicate';
			}
		} else {
			$log = MessageLog::add( $t->id, $t->trigger(), $user_id, $email, $type, $object_id, LogState::PREPARED );
		}
		if ( Side::LEARNER === $t->side ) {
			$notice = self::service_notice( $t );
			if ( null !== $notice && ! Services::consent()->service_allowed( $user_id, $notice ) ) {
				MessageLog::mark( $log, LogState::SUPPRESSED, 'switched_off' );
				return 'suppressed';
			}
		}
		if ( $quiet && QuietHours::active() && self::defer( $log, $t, $user_id, $ctx ) ) {
			return 'deferred';
		}
		return self::deliver( $log, $t, $user_id, $email, $ctx );
	}

	public static function deliver( int $log, Template $t, int $user_id, string $email, Context $ctx ): string {
		$lang    = Services::notifier()->language_of( $user_id, $ctx->org_id );
		$message = Renderer::render( $t, $ctx->for_recipient( $user_id, $lang ) );
		$html    = Tracking::on() ? Tracking::instrument( $message['html'], $log ) : $message['html'];
		if ( '' === trim( $message['subject'] ) ) {
			MessageLog::mark( $log, LogState::SUPPRESSED, 'empty' );
			return 'suppressed';
		}
		$ok = Services::notifier()->deliver( $email, $message['subject'], $html, $ctx->org_id, $lang, array(), array(), '', $user_id );
		MessageLog::mark( $log, $ok ? LogState::SENT : LogState::FAILED, $ok ? '' : 'mail', $lang );
		if ( $ok ) {
			do_action( 'rooster_lms_message_sent', $log, $t->id, $user_id );
		}
		return $ok ? 'sent' : 'failed';
	}

	public static function service_notice( Template $t ): ?ServiceNotice {
		if ( $t->on_live_lesson() ) {
			return ServiceNotice::REMINDERS;
		}
		return match ( $t->trigger() ) {
			'live_changed', 'live_cancelled' => ServiceNotice::CHANGES,
			'live_recorded', 'recording_available' => ServiceNotice::RECORDINGS,
			default => ServiceNotice::for_key( $t->trigger() ),
		};
	}

	private static function defer( int $log, Template $t, int $user_id, Context $ctx ): bool {
		if ( ! did_action( 'action_scheduler_init' ) || ! function_exists( 'as_schedule_single_action' ) ) {
			return false;
		}
		MessageLog::mark( $log, LogState::PREPARED, 'quiet_hours' );
		as_schedule_single_action( QuietHours::ends_at(), self::DEFERRED, array( $log, $t->id, $user_id, self::args( $ctx ) ), Runs::GROUP, false );
		return true;
	}

	public static function run_deferred( $log, $template, $user_id, $args = array() ): string {
		$t    = TemplateRepository::get( (int) $template );
		$user = get_userdata( (int) $user_id );
		if ( null === $t || ! $t->enabled || ! $user instanceof \WP_User ) {
			MessageLog::mark( (int) $log, LogState::SUPPRESSED, 'gone' );
			return 'suppressed';
		}
		return self::deliver( (int) $log, $t, (int) $user_id, (string) $user->user_email, self::context( is_array( $args ) ? $args : array() ) );
	}

	public static function args( Context $ctx ): array {
		$extra = array();
		foreach ( $ctx->extra as $k => $v ) {
			if ( is_scalar( $v ) ) {
				$extra[ (string) $k ] = $v;
			}
		}
		return array(
			'learner'    => $ctx->learner_id,
			'course'     => $ctx->course_id,
			'unit'       => $ctx->unit_id,
			'occurrence' => $ctx->occurrence_id,
			'org'        => $ctx->org_id,
			'assignment' => $ctx->assignment_id,
			'order'      => $ctx->order_id,
			'invitation' => $ctx->invitation_id,
			'extra'      => $extra,
		);
	}

	public static function context( array $args ): Context {
		return new Context(
			0,
			'',
			(int) ( $args['learner'] ?? 0 ),
			(int) ( $args['course'] ?? 0 ),
			(int) ( $args['unit'] ?? 0 ),
			(int) ( $args['occurrence'] ?? 0 ),
			(int) ( $args['org'] ?? 0 ),
			(int) ( $args['assignment'] ?? 0 ),
			(int) ( $args['order'] ?? 0 ),
			(int) ( $args['invitation'] ?? 0 ),
			array(),
			is_array( $args['extra'] ?? null ) ? $args['extra'] : array()
		);
	}

	public static function test( Template $t, string $email, string $lang, int $user ): array {
		$lang    = '' !== $lang ? $lang : \RoosterLMS\I18n\Names::default_language();
		$samples = \RoosterLMS\I18n\Switcher::with( $lang, static fn(): array => Placeholders::samples() );
		$ctx     = new Context( 0, $lang, 0, 0, 0, 0, 0, 0, 0, 0, $samples );
		$message = Renderer::render( $t, $ctx );
		/* translators: %s: the e-mail's subject. */
		$subject = sprintf( __( '[Test] %s', 'rooster-lms' ), $message['subject'] );
		$ok      = Services::notifier()->deliver( $email, $subject, $message['html'], 0, $lang );
		MessageLog::add( $t->id, $t->trigger(), $user, $email, LogObject::TEST, $t->id, $ok ? LogState::SENT : LogState::FAILED, $ok ? 'test' : 'mail', $lang );
		return array(
			'sent'    => $ok,
			'subject' => $subject,
			'html'    => $message['html'],
		);
	}
}
