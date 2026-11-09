<?php

namespace RoosterLMS\Invitations;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Earlier\Unsubscribe;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Live\Lesson\Links;
use RoosterLMS\Live\Lesson\ProtectedFiles;
use RoosterLMS\Messages\Context;
use RoosterLMS\Messages\Renderer;
use RoosterLMS\Messages\Tracking;
use RoosterLMS\Routing\Urls;

defined( 'ABSPATH' ) || exit;

final class InvitationMail {

	public static function message( Invitation $inv, int $user_id, string $first, string $lang, string $token, int $log = 0, bool $reminder = false ): array {
		return Switcher::with(
			$lang,
			static function () use ( $inv, $user_id, $first, $lang, $token, $log, $reminder ): array {
				$font = 'font-family:Arial,Helvetica,sans-serif;';
				$text = InvitationTexts::for_language( $inv, $lang );
				if ( isset( $text['template_id'] ) ) {
					$details = self::attachments( $inv ) . ( str_contains( $text['body'], 'invitation.rsvp_buttons' ) ? '' : self::buttons( $inv, $token ) );
					$ctx     = new Context(
						$user_id,
						$lang,
						$user_id,
						$inv->course_id,
						$inv->unit_id,
						$inv->occurrence_id,
						0,
						0,
						0,
						$inv->id,
						array(
							'recipient.first_name' => $first,
							'message.details'      => $details,
						),
						array( 'rsvp_token' => $token )
					);
					$parts   = Renderer::resolve(
						array(
							'subject' => $text['subject'],
							'body'    => $text['body'],
							'format'  => (int) ( $text['format'] ?? 2 ),
						),
						$ctx
					);
					$subject = $parts['subject'];
					$html    = $parts['body'] . self::footer( $user_id, $token );
				} else {
					$values = InvitationTexts::values( $inv, $first, $lang );
					$facts  = InvitationTexts::facts( $inv, $lang );
					$body   = InvitationTexts::fill( $text['body'], $values );
					$paras  = preg_split( '/\n{2,}/', trim( $body ) );
					$html   = '';
					foreach ( is_array( $paras ) ? $paras : array( $body ) as $para ) {
						$html .= '<p style="' . $font . 'margin:0 0 12px;font-size:15px;line-height:1.5;color:#3c434a;">' . nl2br( esc_html( trim( $para ) ) ) . '</p>';
					}
					if ( '' !== $facts['when'] && ! str_contains( $text['body'], '{when}' ) ) {
						/* translators: %s: date and time of the lesson. */
						$html .= '<p style="' . $font . 'margin:0 0 12px;font-size:15px;color:#1d2327;"><strong>' . esc_html( sprintf( __( 'When: %s', 'rooster-lms' ), $facts['when'] ) ) . '</strong></p>';
					}
					$html   .= self::attachments( $inv );
					$html   .= self::buttons( $inv, $token );
					$html   .= self::footer( $user_id, $token );
					$html   .= '<p style="' . $font . 'margin:16px 0 0;font-size:14px;color:#3c434a;">' . esc_html( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) ) . '</p>';
					$subject = InvitationTexts::fill( $text['subject'], $values );
				}
				if ( $reminder ) {
					/* translators: %s: the invitation's subject. */
					$subject = sprintf( __( 'Reminder: %s', 'rooster-lms' ), $subject );
					/* translators: shown at the top of a reminder to answer an invitation. */
					$note = '<p style="' . $font . 'margin:0 0 12px;font-size:15px;color:#1d2327;"><strong>' . esc_html__( 'We have not had your answer yet. Please let us know whether you will attend.', 'rooster-lms' ) . '</strong></p>';
					$html = 1 === preg_match( '#^(?:<div\b[^>]*>)?<p\b[^>]*>[^<]{1,120},</p>#u', $html, $hello ) ? $hello[0] . $note . substr( $html, strlen( $hello[0] ) ) : $note . $html;
				}
				$html = Services::branded_renderer()->render( 0, $lang, $subject, $html );
				if ( $log > 0 && Tracking::on() ) {
					$html = Tracking::instrument( $html, $log );
				}
				return array(
					'subject' => $subject,
					'html'    => $html,
					'headers' => self::headers( $user_id, $token ),
				);
			}
		);
	}

	public static function subject( Invitation $inv, string $lang ): string {
		return Switcher::with(
			$lang,
			static function () use ( $inv, $lang ): string {
				$text = InvitationTexts::for_language( $inv, $lang );
				if ( isset( $text['template_id'] ) ) {
					$ctx = new Context( 0, $lang, 0, $inv->course_id, $inv->unit_id, $inv->occurrence_id, 0, 0, 0, $inv->id, array( 'recipient.first_name' => '' ) );
					return Renderer::resolve(
						array(
							'subject' => $text['subject'],
							'body'    => '',
							'format'  => (int) ( $text['format'] ?? 2 ),
						),
						$ctx
					)['subject'];
				}
				return InvitationTexts::fill( $text['subject'], InvitationTexts::values( $inv, '', $lang ) );
			}
		);
	}

	public static function preview( \WP_User $user, string $lang ): ?array {
		$id  = (int) Db::value( 'SELECT /* outside-tx */ id FROM %i WHERE kind = %d ORDER BY id DESC LIMIT 1', Db::table( 'invitations' ), InvitationKind::RSVP->value );
		$inv = InvitationRepository::get( $id );
		return null === $inv ? null : self::message( $inv, (int) $user->ID, (string) $user->first_name, $lang, '' );
	}

	public static function headers( int $user_id, string $token ): array {
		if ( $user_id > 0 ) {
			return Unsubscribe::headers( $user_id );
		}
		if ( '' === $token ) {
			return array();
		}
		return array(
			'List-Unsubscribe: <' . esc_url_raw( RsvpRoute::stop_url( $token ) ) . '>',
			'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
		);
	}

	public static function buttons( Invitation $inv, string $token ): string {
		$font = 'font-family:Arial,Helvetica,sans-serif;';
		if ( ! $inv->asks() ) {
			$url = $inv->unit_id > 0 ? Links::unit( $inv->unit_id, $inv->course_id ) : Urls::course_url( $inv->course_id, Switcher::current() );
			return '' === $url ? '' : '<p style="margin:16px 0;"><a href="' . esc_url( $url ) . '" style="' . $font . 'display:inline-block;padding:10px 18px;background:#2a69b8;color:#ffffff;text-decoration:none;border-radius:6px;font-size:15px;">' . esc_html__( 'See the lesson', 'rooster-lms' ) . '</a></p>';
		}
		$colours = array(
			'yes'   => '#1a7f37',
			'no'    => '#b32d2e',
			'maybe' => '#646970',
		);
		$html    = '<p style="margin:18px 0 6px;">';
		foreach ( RsvpAnswer::offered( $inv->rsvp ) as $answer ) {
			$url   = '' === $token ? home_url( '/' ) : RsvpRoute::url( $token, $answer );
			$html .= '<a data-rl-notrack="1" href="' . esc_url( $url ) . '" style="' . $font . 'display:inline-block;margin:0 8px 8px 0;padding:10px 18px;background:' . $colours[ $answer->slug() ] . ';color:#ffffff;text-decoration:none;border-radius:6px;font-size:15px;">' . esc_html( $answer->button() ) . '</a>';
		}
		$html .= '</p>';
		$until = RsvpService::closes_at( $inv );
		if ( '' !== $until ) {
			/* translators: %s: date and time. */
			$html .= '<p style="' . $font . 'margin:0 0 12px;font-size:13px;color:#646970;">' . esc_html( sprintf( __( 'You can change your answer until %s.', 'rooster-lms' ), (string) wp_date( (string) get_option( 'date_format', 'j F Y' ) . ' ' . (string) get_option( 'time_format', 'H:i' ), (int) strtotime( $until . ' UTC' ) ) ) ) . '</p>';
		}
		return $html;
	}

	private static function attachments( Invitation $inv ): string {
		if ( array() === $inv->attachment_ids ) {
			return '';
		}
		$font  = 'font-family:Arial,Helvetica,sans-serif;';
		$items = '';
		_prime_post_caches( $inv->attachment_ids, false, true );
		foreach ( $inv->attachment_ids as $id ) {
			$post = get_post( $id );
			$url = $post instanceof \WP_Post && 'attachment' === $post->post_type && ! ProtectedFiles::is_protected( (int) $id ) ? (string) wp_get_attachment_url( $id ) : '';
			if ( '' === $url ) {
				continue;
			}
			$title  = trim( (string) get_the_title( $post ) );
			$items .= '<li style="margin:2px 0;"><a href="' . esc_url( $url ) . '" style="color:#2a69b8;">' . esc_html( '' !== $title ? $title : wp_basename( $url ) ) . '</a></li>';
		}
		return '' === $items ? '' : '<p style="' . $font . 'margin:12px 0 4px;font-size:14px;color:#1d2327;">' . esc_html__( 'Programme and documents:', 'rooster-lms' ) . '</p><ul style="' . $font . 'margin:0 0 12px;padding-inline-start:20px;font-size:14px;">' . $items . '</ul>';
	}

	private static function footer( int $user_id, string $token ): string {
		$font = 'font-family:Arial,Helvetica,sans-serif;';
		$url  = $user_id > 0 ? Unsubscribe::url( $user_id ) : ( '' === $token ? '' : RsvpRoute::stop_url( $token ) );
		$html = '<p style="' . $font . 'margin:20px 0 0;font-size:12px;color:#646970;">' . esc_html__( 'You get this invitation because you agreed to hear about our lessons and events.', 'rooster-lms' );
		if ( '' !== $url ) {
			$html .= ' <a data-rl-notrack="1" href="' . esc_url( $url ) . '" style="color:#2a69b8;">' . esc_html__( 'Stop these e-mails', 'rooster-lms' ) . '</a>';
		}
		return $html . '</p>';
	}
}
