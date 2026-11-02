<?php

namespace RoosterLMS\Newsletter;

use RoosterLMS\Core\Clock;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Invitations\ChannelInvitees;
use RoosterLMS\Invitations\Invitation;
use RoosterLMS\Invitations\InvitationRepository;
use RoosterLMS\Invitations\InviteeSource;
use RoosterLMS\Invitations\RsvpAnswer;
use RoosterLMS\Invitations\RsvpRoute;
use RoosterLMS\Invitations\RsvpService;
use RoosterLMS\Invitations\Tokens;
use RoosterLMS\Live\Lesson\Links;
use RoosterLMS\Routing\Urls;

defined( 'ABSPATH' ) || exit;

final class RsvpTags {

	private static array $invitations = array();

	private static array $fallbacks = array();

	private static array $rows = array();

	public static function message( $message, $email = null, $user = null ) {
		unset( $email );
		if ( ! is_object( $message ) ) {
			return $message;
		}
		$body = isset( $message->body ) && is_string( $message->body ) ? $message->body : '';
		$text = isset( $message->body_text ) && is_string( $message->body_text ) ? $message->body_text : '';
		if ( ! self::has_tags( $body ) && ! self::has_tags( $text ) ) {
			return $message;
		}
		try {
			$recipient = self::recipient( $user );
			if ( '' !== $body ) {
				$message->body = self::replace( $body, $recipient, true );
			}
			if ( '' !== $text ) {
				$message->body_text = self::replace( $text, $recipient, false );
			}
		} catch ( \Throwable $e ) {
			unset( $e );
			if ( '' !== $body ) {
				$message->body = self::fallback_all( $body, true );
			}
			if ( '' !== $text ) {
				$message->body_text = self::fallback_all( $text, false );
			}
		}
		return $message;
	}

	public static function view( $message ) {
		if ( ! is_string( $message ) || ! self::has_tags( $message ) ) {
			return $message;
		}
		return self::fallback_all( $message, true );
	}

	public static function has_tags( string $text ): bool {
		return str_contains( $text, '{' . EventsBlock::TAG_PREFIX . '_' );
	}

	public static function fallback( int $invitation_id ): string {
		$ctx = self::invitation( $invitation_id );
		$key = $invitation_id . ':' . Switcher::current();
		if ( isset( self::$fallbacks[ $key ] ) ) {
			return self::$fallbacks[ $key ];
		}
		$url = '';
		$inv = $ctx['inv'];
		if ( null !== $inv && $inv->unit_id > 0 ) {
			$url = Links::unit( $inv->unit_id, $inv->course_id );
		}
		if ( '' === $url && null !== $inv && $inv->course_id > 0 ) {
			$url = Urls::course_url( $inv->course_id );
		}
		if ( '' === $url ) {
			$url = home_url( '/' );
		}
		self::$fallbacks[ $key ] = $url;
		return $url;
	}

	public static function reset(): void {
		self::$invitations = array();
		self::$fallbacks   = array();
		self::$rows        = array();
	}

	private static function recipient( $user ): ?array {
		if ( ! is_object( $user ) || (int) ( $user->id ?? 0 ) <= 0 || ! empty( $user->test ) ) {
			return null;
		}
		$email = Tokens::address( (string) ( $user->email ?? '' ) );
		if ( '' === $email ) {
			return null;
		}
		return array(
			'email'      => $email,
			'first_name' => (string) ( $user->name ?? '' ),
			'last_name'  => (string) ( $user->surname ?? '' ),
			'lang'       => (string) ( $user->language ?? '' ),
		);
	}

	private static function replace( string $text, ?array $recipient, bool $html ): string {
		return (string) preg_replace_callback(
			EventsBlock::TAG_PATTERN,
			static function ( array $m ) use ( $recipient, $html ): string {
				$id     = (int) $m[1];
				$answer = RsvpAnswer::from_slug( $m[2] );
				$url    = null === $answer ? '' : self::link( $id, $answer, $m[3], $recipient );
				if ( '' === $url ) {
					$url = self::fallback( $id );
				}
				return $html ? esc_url( $url ) : esc_url_raw( $url );
			},
			$text
		);
	}

	private static function link( int $id, RsvpAnswer $answer, string $sig, ?array $recipient ): string {
		if ( null === $recipient || ! EventsBlock::valid_signature( $id, $sig ) ) {
			return '';
		}
		$ctx = self::invitation( $id );
		$inv = $ctx['inv'];
		if ( null === $inv || ! $ctx['open'] || 0 === ( $inv->rsvp & $answer->bit() ) ) {
			return '';
		}
		$key = $id . ':' . Tokens::email_hash( (string) $recipient['email'] );
		if ( ! array_key_exists( $key, self::$rows ) ) {
			self::$rows[ $key ] = ChannelInvitees::ensure( $inv, (string) $recipient['email'], InviteeSource::NEWSLETTER, $recipient, $ctx['expiry'] );
		}
		$row = self::$rows[ $key ];
		if ( null === $row ) {
			return '';
		}
		$token = Tokens::for_invitee( (int) $row['id'], (string) $row['seed'] );
		return '' === $token ? '' : RsvpRoute::url( $token, $answer );
	}

	private static function invitation( int $id ): array {
		if ( isset( self::$invitations[ $id ] ) ) {
			return self::$invitations[ $id ];
		}
		$inv    = $id > 0 ? InvitationRepository::get( $id ) : null;
		$open   = false;
		$expiry = '';
		if ( null !== $inv && $inv->asks() && ! $inv->is_cancelled() ) {
			$closes = RsvpService::closes_at( $inv );
			$open   = '' === $closes || $closes >= Clock::now();
			$expiry = '' !== $closes ? $closes : gmdate( 'Y-m-d H:i:s', Clock::timestamp() + RsvpService::FALLBACK_DAYS * DAY_IN_SECONDS );
		}
		self::$invitations[ $id ] = array(
			'inv'    => $inv,
			'open'   => $open,
			'expiry' => $expiry,
		);
		return self::$invitations[ $id ];
	}

	private static function fallback_all( string $text, bool $html ): string {
		return (string) preg_replace_callback(
			EventsBlock::TAG_PATTERN,
			static function ( array $m ) use ( $html ): string {
				try {
					$url = self::fallback( (int) $m[1] );
				} catch ( \Throwable $e ) {
					unset( $e );
					$url = home_url( '/' );
				}
				return $html ? esc_url( $url ) : esc_url_raw( $url );
			},
			$text
		);
	}
}
