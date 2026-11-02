<?php

namespace RoosterLMS\Core;

use RoosterLMS\Invitations\RsvpRoute;

defined( 'ABSPATH' ) || exit;

final class Leads {

	public const PROVIDER = 'rooster_lms';

	public const INVITATION = 'lms_invitation';

	public const REGISTRATION = 'lms_registration';

	public static function invitation( int $invitee_id, string $email ): void {
		if ( has_action( 'aieo_submission' ) ) {
			self::fire( self::INVITATION, 'rooster_lms_invite', $invitee_id, $email, home_url( '/' . RsvpRoute::BASE . '/' ) );
		}
	}

	public static function registration( int $user_id, string $email ): void {
		if ( has_action( 'aieo_submission' ) ) {
			self::fire( self::REGISTRATION, 'rooster_lms_register', $user_id, $email, '' );
		}
	}

	private static function fire( string $goal, string $surface, int $entry_id, string $email, string $page_url ): void {
		$lead = array(
			'provider'    => self::PROVIDER,
			'goal_key'    => $goal,
			'entry_id'    => max( 0, $entry_id ),
			'surface'     => $surface,
			'email'       => $email,
			'occurred_at' => Clock::now(),
		);
		if ( $entry_id > 0 ) {
			$lead['source_key'] = self::PROVIDER . ':' . $goal . ':' . $entry_id;
		}
		if ( '' !== $page_url ) {
			$lead['page_url'] = $page_url;
		}
		do_action( 'aieo_submission', $lead ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Rooster One's own action.
	}
}
