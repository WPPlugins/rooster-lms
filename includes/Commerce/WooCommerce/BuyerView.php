<?php

namespace RoosterLMS\Commerce\WooCommerce;

use RoosterLMS\Blocks\LiveMarkup;
use RoosterLMS\Commerce\Sale;
use RoosterLMS\Commerce\SaleState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Core\Clock;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Live\IcsRoute;
use RoosterLMS\Live\JoinRoute;
use RoosterLMS\Live\Lesson\Links;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\Schedule;
use RoosterLMS\Live\Session;
use RoosterLMS\Routing\Urls;
use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class BuyerView {

	public const EMAILS = array( 'customer_processing_order', 'customer_completed_order', 'customer_invoice', 'customer_on_hold_order' );

	private static array $temp_files = array();

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'woocommerce_order_details_after_order_table', array( self::class, 'on_order_details' ), 5, 1 );
		add_action( 'woocommerce_email_after_order_table', array( self::class, 'on_email' ), 10, 4 );
		add_filter( 'woocommerce_email_attachments', array( self::class, 'attachments' ), 10, 4 );
		add_action( 'shutdown', array( self::class, 'cleanup' ) );
	}

	public static function courses( \WC_Order $order, string $context = 'page' ): array {
		$lines = Lines::order_lines( $order );
		if ( array() === $lines ) {
			return array();
		}
		$sales = array();
		foreach ( Services::sales()->for_order( (int) $order->get_id() ) as $sale ) {
			$sales[ $sale->order_item_id ] = $sale;
		}
		$courses = array();
		foreach ( $lines as $item_id => $line ) {
			$offer = $line['offer'] ?? ( $line['offers'][0] ?? null );
			if ( null === $offer || ! $offer->is_course_based() ) {
				continue;
			}
			$sale  = $sales[ $item_id ] ?? null;
			$state = $sale instanceof Sale ? ( SaleState::GRANTED === $sale->state ? 'granted' : 'ended' ) : 'waiting';
			if ( isset( $courses[ $offer->target_id ] ) && 'granted' !== $state ) {
				continue;
			}
			$courses[ $offer->target_id ] = $state;
		}
		if ( array() === $courses ) {
			return array();
		}
		$lang   = Switcher::current();
		$titles = Services::posts()->titles( ObjectType::COURSE, array_keys( $courses ), $lang );
		$out    = array();
		foreach ( $courses as $course_id => $state ) {
			$out[] = array(
				'course_id' => $course_id,
				'title'     => (string) ( $titles[ $course_id ]['title'] ?? '' ),
				'url'       => Urls::course_url( $course_id, $lang ),
				'state'     => $state,
				'live'      => 'granted' === $state ? self::next_live( $course_id, $order, $context, $lang ) : null,
			);
		}
		return $out;
	}

	public static function next_live( int $course_id, \WC_Order $order, string $context, string $lang ): ?array {
		$repo     = Services::live_session_repo();
		$sessions = array_values( array_filter( $repo->for_course( $course_id ), static fn( Session $s ): bool => $s->is_active() ) );
		if ( array() === $sessions ) {
			return null;
		}
		$now  = new \DateTimeImmutable( '@' . Clock::timestamp() );
		$next = $repo->next_occurrences( array_map( static fn( Session $s ): int => $s->id, $sessions ), $now );
		$best = null;
		foreach ( $sessions as $s ) {
			$o = $next[ $s->id ] ?? null;
			if ( $o instanceof Occurrence && ( null === $best || $o->start() < $best[1]->start() ) ) {
				$best = array( $s, $o );
			}
		}
		if ( null === $best ) {
			return null;
		}
		list( $session, $occurrence ) = $best;
		$zone                         = self::buyer_zone( $order );
		$your                         = '';
		if ( '' !== $zone && $zone !== $session->timezone ) {
			$your = sprintf(
				/* translators: 1: time, 2: city of the buyer's time zone. */
				__( '%1$s your time (%2$s)', 'rooster-lms' ),
				(string) wp_date( (string) get_option( 'time_format', 'H:i' ), $occurrence->start()->getTimestamp(), new \DateTimeZone( $zone ) ),
				LiveMarkup::city( $zone )
			);
		}
		$page = 'page' === $context;
		return array(
			'session_id'    => $session->id,
			'occurrence_id' => $occurrence->id,
			'title'         => $repo->title( $session, $lang ),
			'when'          => LiveMarkup::when( $session, $occurrence->start() ),
			'your_time'     => $your,
			'starts_at'     => $occurrence->start()->format( 'Y-m-d\TH:i:s\Z' ),
			'join_url'      => $order->get_customer_id() > 0 ? Links::personal_join( (int) $order->get_customer_id(), $session->id ) : JoinRoute::context_url( $session ),
			'ics_url'       => $page ? IcsRoute::url( $session ) : '',
		);
	}

	public static function buyer_zone( \WC_Order $order ): string {
		$country = strtoupper( (string) ( $order->get_billing_country() ? $order->get_billing_country() : $order->get_shipping_country() ) );
		if ( 1 !== preg_match( '/^[A-Z]{2}$/', $country ) ) {
			return '';
		}
		$zones = \DateTimeZone::listIdentifiers( \DateTimeZone::PER_COUNTRY, $country );
		return 1 === count( $zones ) && Schedule::is_zone( (string) $zones[0] ) ? (string) $zones[0] : '';
	}

	public static function on_order_details( $order ): void {
		if ( ! $order instanceof \WC_Order || $order instanceof \WC_Order_Refund ) {
			return;
		}
		$user = get_current_user_id();
		if ( $user <= 0 || (int) $order->get_customer_id() !== $user ) {
			return;
		}
		echo wp_kses( self::html( self::courses( $order, 'page' ), Granting::is_paid( $order ) ), Kses::front() );
	}

	public static function on_email( $order, $sent_to_admin = false, $plain_text = false, $email = null ): void {
		if ( ! $order instanceof \WC_Order || $sent_to_admin || ! self::is_customer_email( $email ) ) {
			return;
		}
		$courses = self::courses( $order, 'email' );
		if ( $plain_text ) {
			echo esc_html( self::text( $courses, Granting::is_paid( $order ) ) );
			return;
		}
		echo wp_kses( self::html( $courses, Granting::is_paid( $order ), true ), Kses::front() );
	}

	private static function is_customer_email( $email ): bool {
		$id = is_object( $email ) && isset( $email->id ) ? (string) $email->id : ( is_string( $email ) ? $email : '' );
		return in_array( $id, self::EMAILS, true );
	}

	public static function attachments( $attachments, $email_id = '', $order = null, $email = null ): array {
		$attachments = is_array( $attachments ) ? $attachments : array();
		unset( $email );
		if ( ! $order instanceof \WC_Order || ! in_array( (string) $email_id, self::EMAILS, true ) || ! Granting::is_paid( $order ) ) {
			return $attachments;
		}
		foreach ( self::calendars( $order ) as $name => $text ) {
			$dir  = trailingslashit( get_temp_dir() ) . 'rooster-lms-ics-' . wp_generate_password( 12, false );
			$file = $dir . '/' . sanitize_file_name( $name );
			if ( wp_mkdir_p( $dir ) && \RoosterLMS\Core\Files::put( $file, $text ) ) {
				$attachments[]      = $file;
				self::$temp_files[] = $file;
			}
		}
		return $attachments;
	}

	public static function calendars( \WC_Order $order ): array {
		$out = array();
		foreach ( self::courses( $order, 'email' ) as $course ) {
			if ( ! is_array( $course['live'] ) ) {
				continue;
			}
			$session = Services::live_session_repo()->get( (int) $course['live']['session_id'] );
			if ( null === $session ) {
				continue;
			}
			$text = IcsRoute::calendar( $session, 0, Switcher::current() );
			if ( null !== $text ) {
				$out[ \RoosterLMS\Live\Ics::filename( $session ) ] = $text;
			}
		}
		return $out;
	}

	public static function cleanup(): void {
		foreach ( self::$temp_files as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
			$dir = dirname( $file );
			if ( is_dir( $dir ) ) {
				\RoosterLMS\Core\Files::remove_dir( $dir );
			}
		}
		self::$temp_files = array();
	}

	public static function html( array $courses, bool $paid, bool $email = false ): string {
		if ( array() === $courses ) {
			return '';
		}
		$html = '<section class="rooster-lms-order-courses"' . ( $email ? ' style="margin-bottom:40px"' : '' ) . '><h2>' . esc_html__( 'Your courses', 'rooster-lms' ) . '</h2>';
		if ( ! $paid ) {
			$html .= '<p>' . esc_html__( 'Your access starts as soon as the payment is confirmed.', 'rooster-lms' ) . '</p>';
		}
		$html .= '<ul class="rooster-lms-order-courses__list">';
		foreach ( $courses as $c ) {
			$title = esc_html( (string) $c['title'] );
			$html .= '<li class="rooster-lms-order-courses__course" data-course="' . esc_attr( (string) $c['course_id'] ) . '">';
			$html .= 'granted' === $c['state'] && '' !== (string) $c['url'] ? '<a href="' . esc_url( (string) $c['url'] ) . '"><strong>' . $title . '</strong></a>' : '<strong>' . $title . '</strong>';
			if ( 'ended' === $c['state'] ) {
				$html .= ' — ' . esc_html__( 'access ended (refunded or cancelled)', 'rooster-lms' );
			} elseif ( 'granted' === $c['state'] ) {
				$html .= ' — ' . esc_html__( 'it is in My courses now', 'rooster-lms' );
			}
			if ( is_array( $c['live'] ) ) {
				$live  = $c['live'];
				$html .= '<br />' . sprintf(
					/* translators: 1: live session title, 2: date and time. */
					esc_html__( 'Next live session: %1$s, %2$s', 'rooster-lms' ),
					esc_html( (string) $live['title'] ),
					'<time datetime="' . esc_attr( (string) $live['starts_at'] ) . '">' . esc_html( (string) $live['when'] ) . '</time>'
				);
				if ( '' !== (string) $live['your_time'] ) {
					$html .= ' · ' . esc_html( (string) $live['your_time'] );
				}
				$html .= '<br /><a class="rooster-lms-order-courses__join" href="' . esc_url( (string) $live['join_url'] ) . '">' . esc_html__( 'Your personal join link', 'rooster-lms' ) . '</a>';
				$html .= ' <span class="rooster-lms-order-courses__note">' . esc_html__( '(it opens shortly before the session; please do not share it)', 'rooster-lms' ) . '</span>';
				if ( '' !== (string) $live['ics_url'] ) {
					$html .= ' · <a class="rooster-lms-order-courses__ics" href="' . esc_url( (string) $live['ics_url'] ) . '">' . esc_html__( 'Add to calendar', 'rooster-lms' ) . '</a>';
				} elseif ( $email ) {
					$html .= '<br />' . esc_html__( 'The calendar file is attached to this e-mail.', 'rooster-lms' );
				}
			}
			$html .= '</li>';
		}
		return $html . '</ul></section>';
	}

	public static function text( array $courses, bool $paid ): string {
		if ( array() === $courses ) {
			return '';
		}
		$lines = array( '', strtoupper( __( 'Your courses', 'rooster-lms' ) ) );
		if ( ! $paid ) {
			$lines[] = __( 'Your access starts as soon as the payment is confirmed.', 'rooster-lms' );
		}
		foreach ( $courses as $c ) {
			$lines[] = '- ' . (string) $c['title'] . ( 'granted' === $c['state'] && '' !== (string) $c['url'] ? ': ' . (string) $c['url'] : '' );
			if ( is_array( $c['live'] ) ) {
				$live    = $c['live'];
				$lines[] = '  ' . sprintf(
					/* translators: 1: live session title, 2: date and time. */
					__( 'Next live session: %1$s, %2$s', 'rooster-lms' ),
					(string) $live['title'],
					(string) $live['when'] . ( '' !== (string) $live['your_time'] ? ' · ' . (string) $live['your_time'] : '' )
				);
				$lines[] = '  ' . __( 'Your personal join link', 'rooster-lms' ) . ': ' . (string) $live['join_url'];
			}
		}
		return implode( "\n", $lines ) . "\n\n";
	}
}
