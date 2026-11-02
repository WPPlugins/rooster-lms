<?php

namespace RoosterLMS\Invitations;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Core\Output;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class RsvpPage {

	public const HEADERS = array(
		'Referrer-Policy'        => 'no-referrer',
		'Cache-Control'          => 'no-store, private',
		'X-Robots-Tag'           => 'noindex, nofollow',
		'X-Content-Type-Options' => 'nosniff',
	);

	private const CSS = 'body{margin:0;background:#f6f7f9;color:#1d2327;font:16px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Arial,sans-serif}'
		. '.rl-rsvp{max-width:560px;margin:48px auto;padding:28px;background:#fff;border:1px solid #e2e4e7;border-radius:12px}'
		. '.rl-rsvp h1{font-size:22px;line-height:1.3;margin:0 0 12px}.rl-rsvp__site{color:#646970;font-size:14px;margin:0 0 16px}'
		. '.rl-rsvp__btn{display:inline-block;margin:0 8px 8px 0;padding:10px 18px;border:2px solid transparent;border-radius:8px;font-size:15px;cursor:pointer;color:#fff;background:#2a69b8}'
		. '.rl-rsvp__btn--yes{background:#1a7f37}.rl-rsvp__btn--no{background:#b32d2e}.rl-rsvp__btn--maybe{background:#646970}.rl-rsvp__btn.is-chosen{border-color:#1d2327;box-shadow:0 0 0 2px #fff inset}'
		. '.rl-rsvp__hint{color:#646970;font-size:14px}.rl-rsvp__msg{padding:10px 12px;border-radius:8px;background:#eef4fb}.rl-rsvp label{display:block;margin:6px 0}'
		. '.rl-door__ticket{margin:12px 0;text-align:center}.rl-door__ticket svg{width:240px;max-width:100%;height:auto}.rl-door__ticket code{font-size:13px;word-break:break-all}'
		. '@media (max-width:600px){.rl-rsvp{margin:16px;padding:20px}}';

	private const JS = '(function(){try{document.querySelectorAll("time[data-rl-local]").forEach(function(t){var d=new Date(t.getAttribute("datetime"));if(!isNaN(d)){t.textContent=new Intl.DateTimeFormat(document.documentElement.lang||undefined,{dateStyle:"full",timeStyle:"short"}).format(d);}});}catch(e){}})();';

	public static function answer( array $ctx, string $token, ?RsvpAnswer $preselect, string $done ): string {
		$lang = Language::normalize( (string) ( $ctx['invitee_lang'] ?? '' ) );
		$lang = '' !== $lang && in_array( $lang, Names::languages(), true ) ? $lang : Names::default_language();
		return Switcher::with(
			$lang,
			static function () use ( $ctx, $token, $preselect, $done, $lang ): string {
				$unit   = (int) $ctx['unit_id'];
				$course = (int) $ctx['course_id'];
				$type   = $unit > 0 ? ObjectType::UNIT : ObjectType::COURSE;
				$id     = $unit > 0 ? $unit : $course;
				$join   = YesAction::JOIN_COHORT->value === (int) $ctx['yes_action'];
				$title   = $course <= 0 && (int) ( $ctx['target_cohort_id'] ?? 0 ) > 0 ? (string) ( $ctx['cohort_name'] ?? '' ) : (string) ( Services::posts()->titles( $type, array( $id ), $lang )[ $id ]['title'] ?? '' );
				$current = RsvpAnswer::tryFrom( (int) $ctx['answer'] ) ?? RsvpAnswer::NONE;
				$chosen  = RsvpAnswer::NONE !== $current ? $current : ( $preselect ?? RsvpAnswer::NONE );
				$html    = '<h1>' . esc_html( '' !== $title ? $title : __( 'Invitation', 'rooster-lms' ) ) . '</h1>';
				$html   .= self::when( $ctx );
				$html   .= self::message( $done, (int) ( $ctx['target_cohort_id'] ?? 0 ) );
				if ( RsvpAnswer::NONE !== $current ) {
					/* translators: %s: the answer (Yes, No, Maybe). */
					$html .= '<p class="rl-rsvp__answer" role="status"><strong>' . esc_html( sprintf( __( 'Your answer: %s', 'rooster-lms' ), $current->label() ) ) . '</strong></p>';
				}
				$offered = RsvpAnswer::offered( (int) $ctx['rsvp'] );
				$html   .= '<form method="post" action="' . esc_url( RsvpRoute::url( $token ) ) . '" class="rl-rsvp__form">';
				$html   .= '<input type="hidden" name="' . esc_attr( RsvpRoute::SECRET ) . '" value="' . esc_attr( Tokens::form_secret( (string) $ctx['token_hash'] ) ) . '" />' . self::nonce_input( RsvpRoute::nonce_action( $token ) );
				$ask     = $join ? __( 'Do you want to join?', 'rooster-lms' ) : __( 'Will you attend?', 'rooster-lms' );
				$html   .= '<p class="rl-rsvp__question">' . esc_html( RsvpAnswer::NONE === $current ? $ask : __( 'Changed your mind? Choose again:', 'rooster-lms' ) ) . '</p>';
				$html .= $join ? self::also_join( $ctx, $lang ) : '';
				$html .= '<p class="rl-rsvp__buttons">';
				foreach ( $offered as $answer ) {
					$class = 'rl-rsvp__btn rl-rsvp__btn--' . $answer->slug() . ( $answer === $chosen ? ' is-chosen' : '' );
					$html .= '<button type="submit" name="' . esc_attr( RsvpRoute::ANSWER ) . '" value="' . esc_attr( $answer->slug() ) . '" class="' . esc_attr( $class ) . '" aria-pressed="' . ( $answer === $current ? 'true' : 'false' ) . '"' . ( $answer === $chosen && RsvpAnswer::NONE === $current ? ' autofocus' : '' ) . '>' . esc_html( $answer->button() ) . '</button> ';
				}
				$html .= '</p></form>';
				$html .= \RoosterLMS\Attendance\TicketView::rsvp_block( $ctx );
				if ( RsvpAnswer::YES === $current && (int) $ctx['user_id'] <= 0 && YesAction::NONE->value !== (int) $ctx['yes_action'] && ! in_array( $done, array( 'link_sent', 'exists' ), true ) ) {
					$html .= self::register_form( $ctx, $token );
				}
				$closes = RsvpService::closes_at_row( $ctx );
				if ( '' !== $closes ) {
					/* translators: %s: date and time. */
					$html .= '<p class="rl-rsvp__hint">' . esc_html( sprintf( __( 'You can change your answer until %s.', 'rooster-lms' ), self::local( (int) strtotime( $closes . ' UTC' ), (string) ( $ctx['timezone'] ?? '' ), false ) ) ) . '</p>';
				}
				return $html;
			}
		);
	}

	private static function also_join( array $ctx, string $lang ): string {
		$user = (int) ( $ctx['user_id'] ?? 0 );
		$org  = (int) ( $ctx['cohort_org'] ?? 0 );
		if ( $user <= 0 || $org <= 0 ) {
			return '';
		}
		$memberships = Services::member_repo()->memberships_of( $user );
		if ( array() === $memberships || null !== Services::member_repo()->membership_in( $org, $user ) || ! \RoosterLMS\Orgs\MemberService::may_join( $org, $user ) ) {
			return '';
		}
		$name = (string) ( Services::org_repo()->names( array( $org ), $lang )[ $org ] ?? '' );
		/* translators: %s: the organisation's name. */
		return '<p class="rl-rsvp__also">' . esc_html( sprintf( __( 'You will also join “%s”.', 'rooster-lms' ), $name ) ) . '</p>';
	}

	public const NONCE_FIELD = '_rl_nonce';

	public static function nonce_input( string $action ): string {
		return '<input type="hidden" name="' . esc_attr( self::NONCE_FIELD ) . '" value="' . esc_attr( wp_create_nonce( $action ) ) . '" />';
	}

	public static function stop_question( string $token ): string {
		return '<h1>' . esc_html__( 'Stop invitations', 'rooster-lms' ) . '</h1>'
			. '<p>' . esc_html__( 'Do you want to stop getting invitations to our lessons and events at this address?', 'rooster-lms' ) . '</p>'
			. '<form method="post" action="' . esc_url( RsvpRoute::stop_url( $token ) ) . '"><input type="hidden" name="List-Unsubscribe" value="One-Click" />'
			. '<p><button type="submit" class="rl-rsvp__btn rl-rsvp__btn--no">' . esc_html__( 'Stop these e-mails', 'rooster-lms' ) . '</button></p></form>';
	}

	public static function stopped(): string {
		return '<h1>' . esc_html__( 'Stop invitations', 'rooster-lms' ) . '</h1><p role="status">' . esc_html__( 'Done: you will not get our invitations at this address any more.', 'rooster-lms' ) . '</p>';
	}

	public static function generic(): string {
		return '<h1>' . esc_html__( 'This link does not work', 'rooster-lms' ) . '</h1><p>' . esc_html__( 'The invitation may have ended, or the link is incomplete. Copy the whole link from the e-mail, or contact the organiser.', 'rooster-lms' ) . '</p>';
	}

	public static function output( string $body, string $referrer = 'no-referrer' ): void {
		$site     = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$referrer = 'same-origin' === $referrer ? 'same-origin' : 'no-referrer';
		echo '<!DOCTYPE html><html lang="' . esc_attr( str_replace( '_', '-', (string) get_locale() ) ) . '"><head><meta charset="utf-8" /><meta name="viewport" content="width=device-width, initial-scale=1" /><meta name="robots" content="noindex, nofollow" /><meta name="referrer" content="' . esc_attr( $referrer ) . '" />'
			. '<title>' . esc_html( $site ) . '</title>';
		Output::style( 'rooster-lms-rsvp', self::CSS );
		echo '</head><body><main class="rl-rsvp"><p class="rl-rsvp__site">' . esc_html( $site ) . '</p>';
		echo wp_kses( $body, Kses::front() );
		echo '</main>';
		wp_print_inline_script_tag( self::JS );
		echo '</body></html>';
	}

	private static function when( array $ctx ): string {
		$start = null === ( $ctx['starts_at'] ?? null ) ? 0 : (int) strtotime( (string) $ctx['starts_at'] . ' UTC' );
		if ( $start <= 0 ) {
			return '';
		}
		return '<p class="rl-rsvp__when"><time datetime="' . esc_attr( gmdate( 'Y-m-d\TH:i:s\Z', $start ) ) . '" data-rl-local>' . esc_html( self::local( $start, (string) ( $ctx['timezone'] ?? '' ), true ) ) . '</time></p>';
	}

	private static function local( int $ts, string $timezone, bool $city ): string {
		try {
			$zone = '' !== $timezone ? new \DateTimeZone( $timezone ) : wp_timezone();
		} catch ( \Exception $e ) {
			unset( $e );
			$zone = wp_timezone();
		}
		/* translators: PHP date format of the RSVP page's date and time, e.g. "Thu 5 Nov 2026, 18:00". */
		$text = (string) wp_date( __( 'D j M Y, H:i', 'rooster-lms' ), $ts, $zone );
		if ( ! $city ) {
			return $text;
		}
		$name = $zone->getName();
		$name = str_replace( '_', ' ', (string) substr( (string) strrchr( '/' . $name, '/' ), 1 ) );
		return '' !== $name ? $text . ' (' . $name . ')' : $text;
	}

	private static function message( string $done, int $cohort = 0 ): string {
		$word = in_array( $done, array( 'joined', 'member' ), true ) && $cohort > 0 ? self::cohort_text( $cohort, $done ) : null;
		$text = $word ?? match ( $done ) {
			'enrolled' => __( 'Thank you. You are enrolled: the lesson is in your account.', 'rooster-lms' ),
			'joined' => __( 'Thank you. You are now a member of this cohort.', 'rooster-lms' ),
			'member' => __( 'Thank you. You are already a member of this cohort.', 'rooster-lms' ),
			'full' => __( 'Sorry, there are no places left. Your answer was not changed.', 'rooster-lms' ),
			'full_course' => __( 'Thank you. The course is full at the moment: the organiser will contact you.', 'rooster-lms' ),
			'link_sent' => __( 'Check your e-mail: we sent you a link to confirm your account.', 'rooster-lms' ),
			'exists' => __( 'This address already has an account: log in to see the lesson.', 'rooster-lms' ),
			'consent' => __( 'Please accept the required terms to create your account.', 'rooster-lms' ),
			default => '',
		};
		return '' === $text ? '' : '<p class="rl-rsvp__msg" role="status">' . esc_html( $text ) . '</p>';
	}

	private static function cohort_text( int $cohort, string $done ): ?string {
		$row = Services::cohort_repo()->get( $cohort );
		return null === $row ? null : \RoosterLMS\Orgs\CohortWords::rsvp( $row->org_id, $done );
	}

	private static function register_form( array $ctx, string $token ): string {
		$form = Services::registration_forms()->default_form();
		$html = '<form method="post" action="' . esc_url( RsvpRoute::url( $token ) ) . '" class="rl-rsvp__register"><h2>' . esc_html__( 'Create your account to join', 'rooster-lms' ) . '</h2>'
			. '<p class="rl-rsvp__hint">' . esc_html__( 'We will e-mail you a link to confirm your account.', 'rooster-lms' ) . '</p>'
			. '<input type="hidden" name="' . esc_attr( RsvpRoute::SECRET ) . '" value="' . esc_attr( Tokens::form_secret( (string) $ctx['token_hash'] ) ) . '" />'
			. self::nonce_input( RsvpRoute::nonce_action( $token ) )
			. '<input type="hidden" name="' . esc_attr( RsvpRoute::STEP ) . '" value="register" />';
		foreach ( array( 'privacy', 'terms', 'offers' ) as $key ) {
			$rule = (array) ( $form->consents[ $key ] ?? array() );
			if ( empty( $rule['shown'] ) ) {
				continue;
			}
			$label = \RoosterLMS\Registration\Front\Fields::consent_label( $key );
			$html .= '<label><input type="checkbox" name="rl_' . esc_attr( $key ) . '" value="1"' . ( empty( $rule['required'] ) ? '' : ' required' ) . ' /> ' . esc_html( $label ) . '</label>';
		}
		return $html . '<p><button type="submit" class="rl-rsvp__btn">' . esc_html__( 'Create my account', 'rooster-lms' ) . '</button></p></form>';
	}
}
