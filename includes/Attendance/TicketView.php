<?php

namespace RoosterLMS\Attendance;

use RoosterLMS\Blocks\LiveData;
use RoosterLMS\Blocks\LiveMarkup;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Invitations\InvitationKind;
use RoosterLMS\Invitations\InvitationState;
use RoosterLMS\Invitations\RsvpAnswer;
use RoosterLMS\Live\Lesson\QrCode;
use RoosterLMS\Live\Session;
use RoosterLMS\Live\Upcoming;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class TicketView {

	private const PNG_SCALE = 6;

	public static function register(): void {
		add_action( 'rooster_lms_rsvp_answered', array( self::class, 'answered' ), 20, 5 );
	}

	public static function page( array $ticket ): string {
		$row   = $ticket['row'];
		$facts = Tickets::INVITEE === $ticket['kind'] ? self::invitation_facts( (int) $row['course_id'], (int) $row['unit_id'], (int) $row['occurrence_id'] ) : self::facts( ObjectType::COURSE, (int) $row['course_id'], null, null );
		$none  = Tickets::INVITEE === $ticket['kind'] && ! Tickets::invitation_has_tickets( (int) $row['course_id'], (int) $row['unit_id'], (int) $row['occurrence_id'] );
		$html  = '<h1>' . esc_html( '' !== $facts['title'] ? $facts['title'] : __( 'Your ticket', 'rooster-lms' ) ) . '</h1>';
		$html .= '' !== $facts['when'] ? '<p class="rl-door__when">' . esc_html( $facts['when'] ) . '</p>' : '';
		$html .= '' !== $facts['venue'] ? '<p class="rl-door__venue">' . esc_html( $facts['venue'] ) . '</p>' : '';
		if ( Tickets::INVITEE === $ticket['kind'] && ( $none || RsvpAnswer::YES->value !== (int) $row['answer'] || InvitationState::CANCELLED->value === (int) $row['state'] ) ) {
			return $html . '<p class="rl-door__msg rl-door__msg--red" role="status">' . esc_html__( 'This booking was cancelled.', 'rooster-lms' ) . '</p>';
		}
		if ( Tickets::ENROLMENT === $ticket['kind'] && EnrolmentStatus::ACTIVE->value !== (int) $row['status'] ) {
			return $html . '<p class="rl-door__msg rl-door__msg--red" role="status">' . esc_html__( 'This booking was cancelled.', 'rooster-lms' ) . '</p>';
		}
		$every = Tickets::ENROLMENT === $ticket['kind'] || (int) $row['occurrence_id'] <= 0;
		return $html . self::qr_figure( $ticket['code'] )
			. '<p class="rl-door__hint">' . esc_html( $every ? __( 'Show this code at the door of each in-person date of this course.', 'rooster-lms' ) : __( 'Show this code at the door.', 'rooster-lms' ) ) . '</p>';
	}

	public static function qr_figure( string $code ): string {
		try {
			$svg = QrCode::svg( DoorRoute::ticket_url( $code ), __( 'Ticket code', 'rooster-lms' ) );
		} catch ( \InvalidArgumentException $e ) {
			unset( $e );
			$svg = '';
		}
		return '<figure class="rl-door__ticket">' . $svg . '<figcaption><code>' . esc_html( $code ) . '</code></figcaption></figure>';
	}

	public static function unknown(): string {
		return '<h1>' . esc_html__( 'Ticket not found', 'rooster-lms' ) . '</h1><p>' . esc_html__( 'This link is not a valid ticket. Open the ticket from your confirmation e-mail or your account.', 'rooster-lms' ) . '</p>';
	}

	private static function invitation_facts( int $course_id, int $unit_id, int $occurrence_id ): array {
		$o = $occurrence_id > 0 ? Services::live_session_repo()->occurrence( $occurrence_id ) : null;
		$s = null !== $o ? Services::live_session_repo()->get( $o->session_id ) : ( $occurrence_id > 0 ? null : Tickets::invitation_session( $course_id, $unit_id, 0 ) );
		return $unit_id > 0 ? self::facts( ObjectType::UNIT, $unit_id, $s, $o ) : self::facts( ObjectType::COURSE, $course_id, $s, $o );
	}

	private static function facts( ObjectType $type, int $id, ?Session $s, ?\RoosterLMS\Live\Occurrence $o ): array {
		$title = $id > 0 ? (string) ( Services::posts()->titles( $type, array( $id ) )[ $id ]['title'] ?? '' ) : '';
		$venue = '';
		if ( null !== $s && $s->venue_id > 0 && DoorCheckin::has_tickets( $s ) ) {
			$v     = Services::venue_repo()->names( array( $s->venue_id ) )[ $s->venue_id ] ?? null;
			$venue = null === $v ? '' : trim( $v['name'] . ( '' !== $v['address'] ? ', ' . $v['address'] : '' ) );
		}
		return array(
			'title' => $title,
			'when'  => null !== $s && null !== $o ? LiveMarkup::when( $s, $o->start() ) : '',
			'venue' => $venue,
		);
	}

	public static function png( string $text, int $scale = self::PNG_SCALE ): string {
		try {
			$matrix = QrCode::matrix( $text );
		} catch ( \InvalidArgumentException $e ) {
			unset( $e );
			return '';
		}
		$scale = max( 1, min( 20, $scale ) );
		$n     = count( $matrix );
		$side  = ( $n + 8 ) * $scale;
		$raw   = '';
		for ( $y = 0; $y < $side; $y++ ) {
			$my   = intdiv( $y, $scale ) - 4;
			$bits = '';
			for ( $x = 0; $x < $side; $x++ ) {
				$mx    = intdiv( $x, $scale ) - 4;
				$dark  = $my >= 0 && $my < $n && $mx >= 0 && $mx < $n && $matrix[ $my ][ $mx ];
				$bits .= $dark ? '0' : '1';
			}
			$bits = str_pad( $bits, (int) ( ceil( $side / 8 ) * 8 ), '1' );
			$raw .= "\0";
			foreach ( str_split( $bits, 8 ) as $byte ) {
				$raw .= chr( (int) bindec( $byte ) );
			}
		}
		$chunk = static fn( string $type, string $data ): string => pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
		return "\x89PNG\r\n\x1a\n" . $chunk( 'IHDR', pack( 'NNCCCCC', $side, $side, 1, 0, 0, 0, 0 ) ) . $chunk( 'IDAT', (string) gzcompress( $raw, 9 ) ) . $chunk( 'IEND', '' );
	}

	public static function mail_block( string $code ): string {
		$url = DoorRoute::ticket_url( $code );
		return '<div style="margin:16px 0;padding:16px;border:1px solid #e2e4e7;border-radius:8px;text-align:center;">'
			. '<p style="margin:0 0 8px;font-weight:600;">' . esc_html__( 'Your ticket', 'rooster-lms' ) . '</p>'
			. '<img src="' . esc_url( DoorRoute::ticket_png_url( $code ) ) . '" width="200" height="200" alt="' . esc_attr__( 'Ticket code', 'rooster-lms' ) . '" style="display:inline-block;width:200px;height:200px;" />'
			. '<p style="margin:8px 0 0;font-family:monospace;font-size:13px;">' . esc_html( $code ) . '</p>'
			. '<p style="margin:8px 0 0;"><a href="' . esc_url( $url ) . '">' . esc_html__( 'Open the ticket on your phone', 'rooster-lms' ) . '</a></p>'
			. '<p style="margin:8px 0 0;font-size:12px;color:#646970;">' . esc_html__( 'Show this code at the door.', 'rooster-lms' ) . '</p></div>';
	}

	private static array $queue = array();

	public static function answered( $invitee_id, $invitation_id = 0, $answer = '', $source = '', $user_id = 0 ): void {
		unset( $invitation_id, $source, $user_id );
		if ( 'yes' !== $answer || (int) $invitee_id <= 0 ) {
			return;
		}
		if ( array() === self::$queue ) {
			add_action( 'shutdown', array( self::class, 'flush' ), 5 );
		}
		self::$queue[ (int) $invitee_id ] = true;
	}

	public static function flush(): int {
		$ids         = array_keys( self::$queue );
		self::$queue = array();
		remove_action( 'shutdown', array( self::class, 'flush' ), 5 );
		$sent = 0;
		foreach ( $ids as $id ) {
			$sent += self::send( $id ) ? 1 : 0;
		}
		return $sent;
	}

	public static function send( int $invitee_id ): bool {
		$row = Db::row( 'SELECT /* outside-tx */ i.id, i.invitation_id, i.created_at, i.user_id, i.email, i.first_name, i.lang, i.answer, i.state AS invitee_state, v.kind, v.state, v.course_id, v.unit_id, v.occurrence_id FROM %i i JOIN %i v ON v.id = i.invitation_id WHERE i.id = %d', Db::table( 'invitees' ), Db::table( 'invitations' ), $invitee_id );
		if ( null === $row || InvitationKind::RSVP->value !== (int) $row['kind'] || InvitationState::CANCELLED->value === (int) $row['state'] || RsvpAnswer::YES->value !== (int) $row['answer'] ) {
			return false;
		}
		if ( ! Tickets::invitation_has_tickets( (int) $row['course_id'], (int) $row['unit_id'], (int) $row['occurrence_id'] ) ) {
			return false;
		}
		$user  = (int) $row['user_id'] > 0 ? get_userdata( (int) $row['user_id'] ) : null;
		$email = $user instanceof \WP_User ? (string) $user->user_email : (string) $row['email'];
		$first = $user instanceof \WP_User ? (string) $user->first_name : (string) $row['first_name'];
		if ( '' === $email || ! is_email( $email ) ) {
			return false;
		}
		$lang = Language::normalize( (string) $row['lang'] );
		$lang = '' !== $lang && in_array( $lang, Names::languages(), true ) ? $lang : Names::default_language();
		$code = Tickets::for_invitee_row( $row );
		return (bool) Switcher::with(
			$lang,
			static function () use ( $row, $email, $first, $lang, $code ): bool {
				$facts = self::invitation_facts( (int) $row['course_id'], (int) $row['unit_id'], (int) $row['occurrence_id'] );
				/* translators: %s: the event's title. */
				$subject = sprintf( __( 'Your ticket: %s', 'rooster-lms' ), '' !== $facts['title'] ? $facts['title'] : wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
				/* translators: %s: the recipient's first name. */
				$hello = '' !== trim( $first ) ? sprintf( __( 'Hello %s,', 'rooster-lms' ), trim( $first ) ) : __( 'Hello,', 'rooster-lms' );
				$body  = '<p>' . esc_html( $hello ) . '</p><p>' . esc_html__( 'Thank you for your answer. We look forward to seeing you:', 'rooster-lms' ) . '</p>'
					. '<p><strong>' . esc_html( $facts['title'] ) . '</strong>' . ( '' !== $facts['when'] ? '<br>' . esc_html( $facts['when'] ) : '' ) . ( '' !== $facts['venue'] ? '<br>' . esc_html( $facts['venue'] ) : '' ) . '</p>'
					. self::mail_block( $code );
				$html  = Services::branded_renderer()->render( 0, $lang, $subject, $body );
				return Services::notifier()->deliver( $email, $subject, $html, 0, $lang, array(), array(), '', (int) $row['user_id'] );
			}
		);
	}

	public static function rsvp_block( array $ctx ): string {
		if ( RsvpAnswer::YES->value !== (int) ( $ctx['answer'] ?? 0 ) || InvitationKind::RSVP->value !== (int) ( $ctx['kind'] ?? 0 ) ) {
			return '';
		}
		$occurrence = (int) ( $ctx['occurrence_id'] ?? 0 );
		$delivery   = $occurrence > 0 ? (int) ( $ctx['session_delivery'] ?? 0 ) : null;
		if ( ! Tickets::invitation_has_tickets( (int) ( $ctx['course_id'] ?? 0 ), (int) ( $ctx['unit_id'] ?? 0 ), $occurrence, $delivery ) ) {
			return '';
		}
		$code = Tickets::for_invitee_row( $ctx );
		return '<div class="rl-rsvp__ticket"><h2>' . esc_html__( 'Your ticket', 'rooster-lms' ) . '</h2>' . self::qr_figure( $code ) . '<p class="rl-rsvp__hint">' . esc_html__( 'Show this code at the door.', 'rooster-lms' ) . ' <a href="' . esc_url( DoorRoute::ticket_url( $code ) ) . '">' . esc_html__( 'Open the ticket on its own page', 'rooster-lms' ) . '</a></p></div>';
	}

	public static function account_html( int $user_id, array $upcoming ): string {
		$dates   = array();
		$courses = array();
		foreach ( $upcoming as $entry ) {
			if ( $entry instanceof Upcoming && Tickets::session_has_tickets( $entry->session ) ) {
				$dates[] = $entry;
				if ( $entry->session->course_id > 0 ) {
					$courses[ $entry->session->course_id ] = true;
				}
			}
		}
		if ( $user_id <= 0 || array() === $dates ) {
			return '';
		}
		global $wpdb;
		$tickets = array();
		if ( array() !== $courses ) {
			foreach ( Db::rows( SqlPart::of( 'SELECT /* outside-tx */ id, course_id FROM %i WHERE user_id = %d AND status = %d', Db::table( 'enrolments' ), $user_id, EnrolmentStatus::ACTIVE->value )->add( SqlPart::and_in( 'course_id', array_keys( $courses ) ) ) ) as $e ) {
				$tickets[ (int) $e['course_id'] ] = Tickets::for_enrolment( (int) $e['id'], $user_id, (int) $e['course_id'] );
			}
		}
		$answers = Db::rows( 'SELECT /* outside-tx */ i.id, i.invitation_id, i.created_at, v.course_id, v.unit_id, v.occurrence_id FROM %i i JOIN %i v ON v.id = i.invitation_id WHERE i.user_id = %d AND i.answer = %d AND v.kind = %d AND v.state <> %d ORDER BY i.id LIMIT 200', Db::table( 'invitees' ), Db::table( 'invitations' ), $user_id, RsvpAnswer::YES->value, InvitationKind::RSVP->value, InvitationState::CANCELLED->value );
		$titles  = LiveData::titles( array_map( static fn( Upcoming $u ): Session => $u->session, $dates ) );
		$html    = '';
		foreach ( $dates as $entry ) {
			$code = $tickets[ $entry->session->course_id ] ?? '';
			if ( '' === $code ) {
				foreach ( $answers as $a ) {
					if ( Tickets::invitation_covers( (int) $a['course_id'], (int) $a['unit_id'], (int) $a['occurrence_id'], $entry->occurrence, $entry->session ) ) {
						$code = Tickets::for_invitee_row( $a );
						break;
					}
				}
			}
			if ( '' === $code ) {
				continue;
			}
			$html .= '<li class="rooster-lms-account-page__ticket"><span>' . esc_html( ( $titles[ $entry->session->id ] ?? '' ) . ' · ' . LiveMarkup::short_when( $entry->session, $entry->occurrence->start() ) ) . '</span> '
				. Ui::button(
					__( 'Ticket', 'rooster-lms' ),
					'outline',
					array(
						'href' => DoorRoute::ticket_url( $code ),
						'size' => 'sm',
					)
				) . '</li>';
		}
		return '' === $html ? '' : '<div class="rooster-lms-account-page__tickets"><h4>' . esc_html__( 'Your tickets for in-person dates', 'rooster-lms' ) . '</h4><ul>' . $html . '</ul></div>';
	}
}
