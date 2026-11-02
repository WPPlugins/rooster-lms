<?php

namespace RoosterLMS\Messages;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\GrantSource;

defined( 'ABSPATH' ) || exit;

final class Actions {

	public static array $last = array();

	public static function register(): void {
		add_action( 'rooster_lms_do_enrol', array( self::class, 'enrol' ), 10, 3 );
		add_action( 'rooster_lms_do_unenrol', array( self::class, 'unenrol' ), 10, 3 );
		add_action( 'rooster_lms_send_notification', array( self::class, 'send' ), 10, 3 );
		add_action( 'rooster_lms_do_invite', array( self::class, 'invite' ), 10, 3 );
	}

	public static function enrol( $user_id, $course_id, $org_id = 0 ): bool {
		try {
			$result = Services::grants()->grant( (int) $org_id, (int) $user_id, (int) $course_id, GrantSource::API, Actor::system() );
			return self::done( 'enrol', $result->changed() );
		} catch ( DomainError $e ) {
			return self::done( 'enrol', false, $e->error->value );
		}
	}

	public static function unenrol( $user_id, $course_id, $org_id = 0 ): bool {
		try {
			$result = Services::grants()->revoke( (int) $org_id, (int) $user_id, (int) $course_id, GrantSource::API, Actor::system() );
			return self::done( 'unenrol', $result->changed() );
		} catch ( DomainError $e ) {
			return self::done( 'unenrol', false, $e->error->value );
		}
	}

	public static function send( $template, $user_id, $context = array() ): bool {
		$context = is_array( $context ) ? $context : array();
		$t       = is_numeric( $template ) ? TemplateRepository::get( (int) $template ) : TemplateRepository::default_row( (string) $template, Side::from_slug( (string) ( $context['side'] ?? 'learner' ) ) ?? Side::LEARNER );
		if ( null === $t || ! $t->enabled ) {
			return self::done( 'send', false, 'template' );
		}
		$ctx   = new Context(
			0,
			'',
			(int) ( $context['learner_id'] ?? ( Side::LEARNER === $t->side ? (int) $user_id : 0 ) ),
			(int) ( $context['course_id'] ?? 0 ),
			(int) ( $context['unit_id'] ?? 0 ),
			(int) ( $context['occurrence_id'] ?? 0 ),
			(int) ( $context['org_id'] ?? 0 ),
			(int) ( $context['assignment_id'] ?? 0 ),
			(int) ( $context['order_id'] ?? 0 ),
			(int) ( $context['invitation_id'] ?? 0 )
		);
		$state = Sender::send( $t, (int) $user_id, $ctx, LogObject::EVENT, 0 );
		return self::done( 'send', 'sent' === $state, $state );
	}

	public static function invite( $occurrence_id, $email, $context = array() ): bool {
		$done = apply_filters( 'rooster_lms_invite', null, (int) $occurrence_id, sanitize_email( (string) $email ), is_array( $context ) ? $context : array() );
		return self::done( 'invite', true === $done, null === $done ? 'unavailable' : '' );
	}

	private static function done( string $action, bool $ok, string $reason = '' ): bool {
		self::$last[ $action ] = array(
			'ok'     => $ok,
			'reason' => $reason,
		);
		return $ok;
	}
}
