<?php

namespace RoosterLMS\Newsletter;

use RoosterLMS\Blocks\LiveMarkup;
use RoosterLMS\Core\Clock;
use RoosterLMS\Events\CalendarLinks;
use RoosterLMS\Events\Event;
use RoosterLMS\Events\EventPosts;
use RoosterLMS\Events\EventQuery;
use RoosterLMS\Events\EventRepository;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Invitations\Invitation;
use RoosterLMS\Invitations\InvitationRepository;
use RoosterLMS\Invitations\InvitationService;
use RoosterLMS\Invitations\InvitationState;
use RoosterLMS\Invitations\RsvpAnswer;
use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class EventsBlock {

	public const ID = 'rooster-lms-events';

	public const NAME = 'Rooster LMS events';

	public const TAG_PREFIX = 'rooster_lms_rsvp';

	public const TAG_PATTERN = '/\{rooster_lms_rsvp_(\d{1,20})_(yes|no|maybe)_([0-9a-f]{16})\}/';

	public const BUDGET = 4;

	public const PICKER_MONTHS = 12;

	public const PICKER_MAX = 100;

	public const MAX_COUNT = 12;

	public const MAX_MONTHS = 12;

	public const TEXT_MAX = 120;

	public const EMAIL_CSS = array( 'mso-padding-alt', 'mso-line-height-rule' );

	public static function defaults(): array {
		return array(
			'mode'                 => 'next',
			'occurrence'           => 0,
			'invitation'           => 0,
			'rsvp_sig'             => '',
			'count'                => 3,
			'months'               => 3,
			'categories'           => array(),
			'delivery'             => '',
			'city'                 => '',
			'trainer'              => 0,
			'series'               => 0,
			'layout'               => 'cards',
			'show_image'           => 1,
			'show_course'          => 1,
			'show_venue'           => 1,
			'show_calendar'        => 1,
			'heading'              => '',
			'details_label'        => '',
			'yes_label'            => '',
			'no_label'             => '',
			'maybe_label'          => '',
			'language'             => '',
			'automated'            => 'stop',
			'automated_text'       => '',
			'button_font_family'   => '',
			'button_font_size'     => '',
			'button_font_weight'   => '',
			'button_font_color'    => '',
			'button_background'    => '',
			'block_padding_top'    => 15,
			'block_padding_bottom' => 15,
			'block_padding_left'   => 15,
			'block_padding_right'  => 15,
			'block_background'     => '',
		);
	}

	public static function clean( array $raw ): array {
		$o    = array_merge( self::defaults(), $raw );
		$text = static fn( $v ): string => mb_substr( trim( sanitize_text_field( is_scalar( $v ) ? (string) $v : '' ) ), 0, self::TEXT_MAX );
		$flag = static fn( $v ): int => ! empty( $v ) && '0' !== $v ? 1 : 0;

		$o['mode']       = 'one' === $o['mode'] ? 'one' : 'next';
		$o['occurrence'] = max( 0, (int) $o['occurrence'] );
		$o['invitation'] = max( 0, (int) $o['invitation'] );
		$o['rsvp_sig']   = is_string( $o['rsvp_sig'] ) && 1 === preg_match( '/^[0-9a-f]{16}$/', $o['rsvp_sig'] ) ? $o['rsvp_sig'] : '';
		$o['count']      = max( 1, min( self::MAX_COUNT, (int) $o['count'] ) );
		$o['months']     = max( 1, min( self::MAX_MONTHS, (int) $o['months'] ) );
		$o['categories'] = EventQuery::ids( $o['categories'] );
		$o['delivery']   = EventQuery::delivery( is_scalar( $o['delivery'] ) ? (string) $o['delivery'] : '' );
		$o['city']       = EventQuery::city( is_scalar( $o['city'] ) ? (string) $o['city'] : '' );
		$o['trainer']    = max( 0, (int) $o['trainer'] );
		$o['series']     = $flag( $o['series'] );
		$o['layout']     = 'list' === $o['layout'] ? 'list' : 'cards';
		foreach ( array( 'show_image', 'show_course', 'show_venue', 'show_calendar' ) as $key ) {
			$o[ $key ] = $flag( $o[ $key ] );
		}
		foreach ( array( 'heading', 'details_label', 'yes_label', 'no_label', 'maybe_label', 'automated_text' ) as $key ) {
			$o[ $key ] = $text( $o[ $key ] );
		}
		$o['language']  = self::language( is_scalar( $o['language'] ) ? (string) $o['language'] : '' );
		$o['automated'] = in_array( $o['automated'], array( 'stop', 'skip', 'text' ), true ) ? $o['automated'] : 'stop';
		return $o;
	}

	public static function render( array $options, array $context = array(), array $composer = array() ): array {
		$o   = self::clean( $options );
		$inv = null;
		if ( $o['invitation'] > 0 ) {
			$inv = InvitationRepository::get( $o['invitation'] );
			if ( null === $inv || ! $inv->asks() || $inv->is_cancelled() || ! self::valid_signature( $inv->id, $o['rsvp_sig'] ) ) {
				$inv           = null;
				$o['rsvp_sig'] = '';
			}
		} else {
			$o['rsvp_sig'] = '';
		}
		$lang = '' !== $o['language'] ? $o['language'] : Names::default_language();
		$out  = self::in_language( $lang, static fn(): array => self::build( $o, $inv, $context, $composer, $lang ) );
		return array(
			'html'    => $out['html'],
			'options' => $o,
			'stop'    => $out['stop'],
			'skip'    => $out['skip'],
		);
	}

	public static function kses( string $html ): string {
		$extra = static fn( $props ) => is_array( $props ) ? array_values( array_unique( array_merge( $props, self::EMAIL_CSS ) ) ) : $props;
		add_filter( 'safe_style_css', $extra );
		try {
			return wp_kses( $html, Kses::front() );
		} finally {
			remove_filter( 'safe_style_css', $extra );
		}
	}

	public static function allowed(): array {
		return Kses::front();
	}

	public static function allow_css(): void {
		add_filter( 'safe_style_css', array( self::class, 'email_css' ) );
	}

	public static function release_css(): void {
		remove_filter( 'safe_style_css', array( self::class, 'email_css' ) );
	}

	public static function email_css( $props ) {
		return is_array( $props ) ? array_values( array_unique( array_merge( $props, self::EMAIL_CSS ) ) ) : $props;
	}

	public static function signature( int $invitation_id ): string {
		return substr( hash_hmac( 'sha256', 'nl-rsvp|' . $invitation_id, wp_salt( 'auth' ) ), 0, 16 );
	}

	public static function valid_signature( int $invitation_id, string $sig ): bool {
		return $invitation_id > 0 && 16 === strlen( $sig ) && hash_equals( self::signature( $invitation_id ), $sig );
	}

	public static function sign_for( int $invitation_id, int $user_id ): string {
		$inv = $invitation_id > 0 ? InvitationRepository::get( $invitation_id ) : null;
		if ( null === $inv || $user_id <= 0 || ! $inv->asks() || $inv->is_cancelled() || ! InvitationService::may_manage_invitation( $inv, $user_id ) ) {
			return '';
		}
		return self::signature( $inv->id );
	}

	public static function tag( int $invitation_id, RsvpAnswer $answer, string $sig ): string {
		return '{' . self::TAG_PREFIX . '_' . $invitation_id . '_' . $answer->slug() . '_' . $sig . '}';
	}

	public static function picker( string $lang = '' ): array {
		$q      = new EventQuery( array(), array(), '', '', 0, '', self::PICKER_MONTHS, EventQuery::MAX_PER_PAGE, 1, false );
		$events = EventRepository::find( $q, 0, self::now(), EventRepository::GUEST, false, self::PICKER_MAX, 0 );
		$posts  = EventPosts::of( $events, $lang );
		$out    = array();
		foreach ( $events as $e ) {
			$post   = $posts[ $e->id() ] ?? array();
			$title  = (string) ( $post['title'] ?? '' );
			$course = (string) ( $post['course_title'] ?? '' );
			$label  = LiveMarkup::when( $e->session, $e->occurrence->start() ) . ' · ' . $title;
			if ( '' !== $course && $course !== $title ) {
				$label .= ' (' . $course . ')';
			}
			$out[ $e->id() ] = $label;
		}
		return $out;
	}

	public static function invitations( int $occurrence_id, int $user_id ): array {
		$event = self::occurrence( $occurrence_id );
		if ( null === $event || $user_id <= 0 ) {
			return array();
		}
		$out = array();
		foreach ( InvitationRepository::for_target( $event->course_id, $event->session->unit_id ) as $inv ) {
			if ( ! self::fits( $inv, $event ) || ! $inv->asks() || $inv->is_cancelled() || ! InvitationService::may_manage_invitation( $inv, $user_id ) ) {
				continue;
			}
			$answers = implode( ' / ', array_map( static fn( RsvpAnswer $a ): string => $a->label(), RsvpAnswer::offered( $inv->rsvp ) ) );
			$state   = match ( $inv->state ) {
				InvitationState::DRAFT => __( 'Draft', 'rooster-lms' ),
				InvitationState::SCHEDULED => __( 'Scheduled', 'rooster-lms' ),
				InvitationState::SENDING => __( 'Sending', 'rooster-lms' ),
				InvitationState::SENT => __( 'Sent', 'rooster-lms' ),
				InvitationState::CANCELLED => __( 'Stopped', 'rooster-lms' ),
			};
			$label = sprintf(
				/* translators: 1: invitation number, 2: the answers offered (e.g. "Yes / No"), 3: the invitation's state. */
				__( 'Invitation #%1$d · %2$s · %3$s', 'rooster-lms' ),
				$inv->id,
				$answers,
				$state
			);
			if ( '' !== $inv->subject ) {
				$label .= ' · ' . $inv->subject;
			}
			$out[ $inv->id ] = $label;
		}
		return $out;
	}

	public static function languages(): array {
		$codes = Names::languages();
		foreach ( self::bundled() as $code => $locale ) {
			if ( ! in_array( $code, $codes, true ) ) {
				$codes[] = $code;
			}
		}
		$out = array();
		foreach ( $codes as $code ) {
			$out[ $code ] = Names::native_name( $code );
		}
		return $out;
	}

	public static function language( string $code ): string {
		$code = Language::normalize( $code );
		return '' !== $code && isset( self::languages()[ $code ] ) ? $code : '';
	}

	public static function in_language( string $lang, callable $callback ): mixed {
		if ( in_array( $lang, Names::languages(), true ) ) {
			return Switcher::with( $lang, $callback );
		}
		$locale = self::bundled()[ $lang ] ?? '';
		if ( '' === $locale ) {
			return $callback();
		}
		if ( function_exists( 'switch_to_locale' ) && switch_to_locale( $locale ) ) {
			try {
				return $callback();
			} finally {
				restore_previous_locale();
			}
		}
		$filter = static fn(): string => $locale;
		add_filter( 'determine_locale', $filter, 1 );
		add_filter( 'locale', $filter, 1 );
		self::reload_textdomain();
		try {
			return $callback();
		} finally {
			remove_filter( 'determine_locale', $filter, 1 );
			remove_filter( 'locale', $filter, 1 );
			self::reload_textdomain();
		}
	}

	private static function reload_textdomain(): void {
		unload_textdomain( 'rooster-lms', true );
		unset( $GLOBALS['l10n_unloaded']['rooster-lms'] );
	}

	private static function bundled(): array {
		static $out = null;
		if ( null === $out ) {
			$out = array();
			$packs = wp_get_installed_translations( 'plugins' );
			$files = (array) glob( ROOSTER_LMS_DIR . 'languages/rooster-lms-*.mo' );
			foreach ( array_keys( (array) ( $packs['rooster-lms'] ?? array() ) ) as $pack ) {
				$files[] = 'rooster-lms-' . $pack . '.mo';
			}
			foreach ( $files as $file ) {
				if ( 1 === preg_match( '/rooster-lms-([a-z]{2,3}(?:_[A-Za-z]{2,4})?)\.mo$/', (string) $file, $m ) ) {
					$code = Language::normalize( $m[1] );
					if ( '' !== $code && ! isset( $out[ $code ] ) ) {
						$out[ $code ] = $m[1];
					}
				}
			}
		}
		return $out;
	}

	private static function now(): \DateTimeImmutable {
		return new \DateTimeImmutable( '@' . Clock::timestamp() );
	}

	private static function occurrence( int $occurrence_id ): ?Event {
		if ( $occurrence_id <= 0 ) {
			return null;
		}
		$q      = new EventQuery( array(), array(), '', '', 0, '', EventQuery::MAX_MONTHS, 1, 1, false, 0, 0, $occurrence_id );
		$events = EventRepository::find( $q, 0, self::now(), EventRepository::GUEST, false, 1, 0 );
		return $events[0] ?? null;
	}

	private static function fits( Invitation $inv, Event $event ): bool {
		if ( $inv->course_id !== $event->course_id || $inv->unit_id !== $event->session->unit_id ) {
			return false;
		}
		return 0 === $inv->occurrence_id || $inv->occurrence_id === $event->id();
	}

	private static function events( array $o ): array {
		if ( 'one' === $o['mode'] ) {
			$event = self::occurrence( (int) $o['occurrence'] );
			return null === $event ? array() : array( $event );
		}
		$q = new EventQuery( EventQuery::ids( $o['categories'] ), array(), (string) $o['delivery'], (string) $o['city'], (int) $o['trainer'], '', (int) $o['months'], (int) $o['count'], 1, 1 === (int) $o['series'] );
		return EventRepository::find( $q, 0, self::now(), EventRepository::GUEST, false, (int) $o['count'], 0 );
	}

	private static function build( array $o, ?Invitation $inv, array $context, array $composer, string $lang ): array {
		$st     = self::styles( $composer );
		$events = self::events( $o );
		if ( array() === $events ) {
			$note = '' !== $o['automated_text'] ? $o['automated_text'] : __( 'No upcoming events.', 'rooster-lms' );
			if ( 'automated' === (string) ( $context['type'] ?? '' ) && 'text' !== $o['automated'] ) {
				return array(
					'html' => empty( $context['last_run'] ) ? self::paragraph( $note, $st ) : '',
					'stop' => 'stop' === $o['automated'],
					'skip' => 'skip' === $o['automated'],
				);
			}
			return array(
				'html' => self::paragraph( $note, $st ),
				'stop' => false,
				'skip' => false,
			);
		}
		$posts = EventPosts::of( $events, $lang );
		$html  = '<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="border-collapse:collapse;width:100%;">';
		if ( '' !== $o['heading'] ) {
			$html .= '<tr><td style="padding:0 0 14px;' . $st['title'] . 'font-size:' . $st['heading_size'] . 'px;">' . esc_html( $o['heading'] ) . '</td></tr>';
		}
		foreach ( $events as $e ) {
			$html .= '<tr><td style="padding:0 0 ' . ( 'cards' === $o['layout'] ? '18' : '12' ) . 'px;">' . self::card( $e, $posts[ $e->id() ] ?? array(), $o, null !== $inv && self::fits( $inv, $e ) ? $inv : null, $st ) . '</td></tr>';
		}
		return array(
			'html' => $html . '</table>',
			'stop' => false,
			'skip' => false,
		);
	}

	private static function card( Event $e, array $post, array $o, ?Invitation $inv, array $st ): string {
		$title  = (string) ( $post['title'] ?? '' );
		$course = (string) ( $post['course_title'] ?? '' );
		$url    = (string) ( $post['url'] ?? '' );
		$image  = $post['image'] ?? null;
		$cards  = 'cards' === $o['layout'];
		$inner  = '';
		if ( $cards && 1 === (int) $o['show_image'] && is_array( $image ) && '' !== (string) ( $image['src'] ?? '' ) ) {
			$width  = (int) $st['width'];
			$inner .= '<tr><td style="padding:0;">' . ( '' !== $url ? '<a href="' . esc_url( $url ) . '" style="text-decoration:none;">' : '' )
				. '<img src="' . esc_url( (string) $image['src'] ) . '" width="' . esc_attr( (string) $width ) . '" alt="' . esc_attr( (string) ( $image['alt'] ?? '' ) ) . '" style="display:block;width:100%;max-width:' . esc_attr( (string) $width ) . 'px;height:auto;border:0;border-radius:8px 8px 0 0;" />'
				. ( '' !== $url ? '</a>' : '' ) . '</td></tr>';
		}
		$body = '<p style="margin:0 0 4px;' . $st['title'] . 'font-size:' . $st['event_size'] . 'px;">' . ( '' !== $url ? '<a href="' . esc_url( $url ) . '" style="color:' . esc_attr( $st['title_color'] ) . ';text-decoration:none;">' . esc_html( $title ) . '</a>' : esc_html( $title ) ) . '</p>';
		if ( 1 === (int) $o['show_course'] && '' !== $course && $course !== $title ) {
			$body .= '<p style="margin:0 0 6px;' . $st['text'] . 'font-size:' . $st['small_size'] . 'px;color:' . esc_attr( $st['muted'] ) . ';">' . esc_html( $course ) . '</p>';
		}
		$body .= '<p style="margin:0 0 4px;' . $st['text'] . '">' . esc_html( LiveMarkup::when( $e->session, $e->occurrence->start() ) ) . '</p>';
		if ( 1 === (int) $o['show_venue'] ) {
			$body .= '<p style="margin:0 0 10px;' . $st['text'] . 'font-size:' . $st['small_size'] . 'px;color:' . esc_attr( $st['muted'] ) . ';">' . esc_html( $e->location() ) . '</p>';
		}
		$links = array();
		if ( '' !== $url ) {
			$links[] = '<a href="' . esc_url( $url ) . '" style="color:' . esc_attr( $st['link'] ) . ';">' . esc_html( '' !== $o['details_label'] ? $o['details_label'] : __( 'Details', 'rooster-lms' ) ) . '</a>';
		}
		if ( 1 === (int) $o['show_calendar'] ) {
			$start   = $e->occurrence->start();
			$end     = $e->occurrence->end();
			$zone    = $e->zone()->getName();
			$links[] = '<a href="' . esc_url( CalendarLinks::google( $title, $start, $end, $url, $e->location(), $zone ) ) . '" style="color:' . esc_attr( $st['link'] ) . ';" target="_blank" rel="noopener">' . esc_html__( 'Google Calendar', 'rooster-lms' ) . '</a>';
			$links[] = '<a href="' . esc_url( CalendarLinks::outlook( $title, $start, $end, $url, $e->location(), $zone ) ) . '" style="color:' . esc_attr( $st['link'] ) . ';" target="_blank" rel="noopener">' . esc_html__( 'Outlook.com', 'rooster-lms' ) . '</a>';
		}
		if ( array() !== $links ) {
			$body .= '<p style="margin:0 0 ' . ( null === $inv ? '0' : '12px' ) . ';' . $st['text'] . 'font-size:' . $st['small_size'] . 'px;">' . implode( ' &middot; ', $links ) . '</p>';
		}
		if ( null !== $inv ) {
			$body .= self::buttons( $inv, $o, $st );
		}
		$inner .= '<tr><td style="padding:' . ( $cards ? '16px' : '0' ) . ';">' . $body . '</td></tr>';
		$frame  = $cards ? 'border:1px solid ' . esc_attr( $st['border'] ) . ';border-radius:8px;border-collapse:separate;' : 'border-collapse:collapse;';
		return '<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="' . $frame . 'width:100%;">' . $inner . '</table>';
	}

	private static function buttons( Invitation $inv, array $o, array $st ): string {
		$cells = '';
		foreach ( RsvpAnswer::offered( $inv->rsvp ) as $answer ) {
			$own    = (string) $o[ $answer->slug() . '_label' ];
			$label  = '' !== $own ? $own : $answer->button();
			$href   = self::tag( $inv->id, $answer, (string) $o['rsvp_sig'] );
			$cells .= '<td style="padding:0 8px 8px 0;">' . self::button( $label, $href, $o, $st ) . '</td>';
		}
		return '<table role="presentation" border="0" cellpadding="0" cellspacing="0" style="border-collapse:collapse;"><tr>' . $cells . '</tr></table>';
	}

	private static function button( string $label, string $href, array $o, array $st ): string {
		$opts = array(
			'button_label'       => esc_html( $label ),
			'button_url'         => $href,
			'button_font_family' => (string) $o['button_font_family'],
			'button_font_size'   => (string) $o['button_font_size'],
			'button_font_weight' => (string) $o['button_font_weight'],
			'button_font_color'  => (string) $o['button_font_color'],
			'button_background'  => (string) $o['button_background'],
			'button_align'       => 'left',
		);
		if ( class_exists( '\TNP_Composer' ) && method_exists( '\TNP_Composer', 'button' ) ) {
			$html = \TNP_Composer::button( $opts, 'button', $st['composer'] );
			if ( is_string( $html ) && '' !== $html ) {
				return $html;
			}
		}
		$bg    = '' !== $opts['button_background'] ? $opts['button_background'] : $st['button_bg'];
		$color = '' !== $opts['button_font_color'] ? $opts['button_font_color'] : $st['button_color'];
		$font  = '' !== $opts['button_font_family'] ? $opts['button_font_family'] : $st['button_font'];
		$size  = '' !== $opts['button_font_size'] ? (int) $opts['button_font_size'] : (int) $st['button_size'];
		return '<table role="presentation" border="0" cellpadding="0" cellspacing="0" align="left" style="border-collapse:separate;line-height:100%;"><tr>'
			. '<td align="center" bgcolor="' . esc_attr( $bg ) . '" style="border-radius:6px;background:' . esc_attr( $bg ) . ';">'
			. '<a href="' . esc_attr( $href ) . '" style="display:inline-block;color:' . esc_attr( $color ) . ';font-family:' . esc_attr( $font ) . ';font-size:' . esc_attr( (string) $size ) . 'px;font-weight:bold;line-height:120%;margin:0;text-decoration:none;padding:10px 22px;border-radius:6px;">' . esc_html( $label ) . '</a>'
			. '</td></tr></table>';
	}

	private static function paragraph( string $text, array $st ): string {
		return '<p style="margin:0;' . $st['text'] . '">' . esc_html( $text ) . '</p>';
	}

	private static function styles( array $composer ): array {
		$str          = static fn( string $key, string $default_value ): string => isset( $composer[ $key ] ) && is_scalar( $composer[ $key ] ) && '' !== (string) $composer[ $key ] ? (string) $composer[ $key ] : $default_value;
		$text_font    = $str( 'text_font_family', 'Helvetica, Arial, sans-serif' );
		$title_font   = $str( 'title_font_family', $text_font );
		$text_size    = max( 12, min( 24, (int) $str( 'text_font_size', '16' ) ) );
		$title_size   = max( 14, min( 36, (int) $str( 'title_font_size', '24' ) ) );
		$text_color   = sanitize_hex_color( $str( 'text_font_color', '#444444' ) );
		$title_color  = sanitize_hex_color( $str( 'title_font_color', '#222222' ) );
		$title_weight = $str( 'title_font_weight', 'bold' );
		$width        = max( 280, min( 900, (int) $str( 'content_width', $str( 'width', '600' ) ) ) );
		$text_color   = is_string( $text_color ) && '' !== $text_color ? $text_color : '#444444';
		$title_color  = is_string( $title_color ) && '' !== $title_color ? $title_color : '#222222';
		$link         = sanitize_hex_color( $str( 'button_background_color', '#2a69b8' ) );
		$button_color = sanitize_hex_color( $str( 'button_font_color', '#ffffff' ) );
		return array(
			'composer'     => $composer,
			'width'        => $width,
			'text'         => 'font-family:' . esc_attr( $text_font ) . ';font-size:' . $text_size . 'px;line-height:1.45;color:' . esc_attr( $text_color ) . ';',
			'title'        => 'font-family:' . esc_attr( $title_font ) . ';font-weight:' . esc_attr( $title_weight ) . ';line-height:1.3;color:' . esc_attr( $title_color ) . ';',
			'title_color'  => $title_color,
			'heading_size' => $title_size,
			'event_size'   => max( 15, (int) round( $title_size * 0.8 ) ),
			'small_size'   => max( 12, $text_size - 2 ),
			'muted'        => '#646970',
			'link'         => is_string( $link ) && '' !== $link ? $link : '#2a69b8',
			'border'       => '#e5e7eb',
			'button_bg'    => is_string( $link ) && '' !== $link ? $link : '#000000',
			'button_color' => is_string( $button_color ) && '' !== $button_color ? $button_color : '#ffffff',
			'button_font'  => $str( 'button_font_family', $text_font ),
			'button_size'  => max( 12, min( 24, (int) $str( 'button_font_size', '16' ) ) ),
		);
	}
}
