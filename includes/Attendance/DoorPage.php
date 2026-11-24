<?php

namespace RoosterLMS\Attendance;

use RoosterLMS\Blocks\LiveData;
use RoosterLMS\Blocks\LiveMarkup;
use RoosterLMS\Core\Output;
use RoosterLMS\Live\Lesson\QrCode;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\Session;
use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class DoorPage {

	public const SCRIPT = 'rooster-lms-door';

	public const DECODER = 'rooster-lms-qr-decode';

	private const CSS = 'body{margin:0;background:#f6f7f9;color:#1d2327;font:16px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Arial,sans-serif}'
		. '.rl-door{max-width:640px;margin:0 auto;padding:16px}.rl-door h1{font-size:22px;line-height:1.3;margin:0 0 4px}.rl-door__site{color:#646970;font-size:14px;margin:0 0 8px}'
		. '.rl-door__card{background:#fff;border:1px solid #e2e4e7;border-radius:12px;padding:16px;margin:0 0 16px}'
		. '.rl-door__counter{font-size:18px;margin:8px 0 0}.rl-door__counter strong{font-size:28px}'
		. '.rl-door__result{border-radius:12px;padding:20px;margin:0 0 16px;font-size:22px;font-weight:600;text-align:center;background:#eef0f2;color:#1d2327;min-height:32px}'
		. '.rl-door__result--green{background:#1a7f37;color:#fff}.rl-door__result--amber{background:#dba617;color:#1d2327}.rl-door__result--red{background:#b32d2e;color:#fff}.rl-door__result--queued{background:#646970;color:#fff}'
		. '.rl-door__video{width:100%;max-height:60vh;background:#000;border-radius:8px;display:block}.rl-door__video[hidden]{display:none}'
		. '.rl-door__btn{display:inline-block;padding:12px 18px;border:0;border-radius:8px;font-size:16px;cursor:pointer;color:#fff;background:#2a69b8;text-decoration:none}.rl-door__btn--secondary{background:#646970}'
		. '.rl-door input[type=text],.rl-door input[type=search]{width:100%;box-sizing:border-box;padding:12px;font-size:16px;border:1px solid #8c8f94;border-radius:8px;margin:0 0 8px}'
		. '.rl-door__people{list-style:none;margin:8px 0 0;padding:0}.rl-door__people li{display:flex;justify-content:space-between;align-items:center;gap:8px;padding:8px 0;border-top:1px solid #e2e4e7}'
		. '.rl-door__hint,.rl-door__queue{color:#646970;font-size:14px}.rl-door__steps{padding-left:20px}.rl-door__steps li{margin:4px 0}'
		. '.rl-door__staff-qr{max-width:200px;margin:8px 0}.rl-door__staff-qr svg,.rl-door__ticket svg{width:100%;height:auto}.rl-door__ticket{max-width:280px;margin:16px auto;text-align:center}'
		. '.rl-door__msg{padding:10px 12px;border-radius:8px;background:#eef4fb}.rl-door__msg--red{background:#fcf0f1}'
		. '.rl-door code{word-break:break-all}';

	private static bool $scripts = false;

	public static function html( Occurrence $o, Session $s, array $scope ): string {
		$title   = LiveData::titles( array( $s ) )[ $s->id ] ?? '';
		$counter = DoorCheckin::counter( $o, $s, $scope );
		$html    = '<h1>' . esc_html__( 'Door check-in', 'rooster-lms' ) . '</h1>'
			. '<div class="rl-door__card"><p><strong>' . esc_html( $title ) . '</strong><br>' . esc_html( LiveMarkup::when( $s, $o->start() ) ) . '</p>'
			. ( $o->is_cancelled() ? '<p class="rl-door__msg rl-door__msg--red">' . esc_html( DoorCheckin::reason_text( 'date_cancelled' ) ) . '</p>' : '' )
			. '<p class="rl-door__counter" id="rl-door-counter" aria-live="polite">' . self::counter_html( $counter['in'], $counter['expected'] ) . '</p></div>';
		$html   .= '<div class="rl-door__result" id="rl-door-result" role="status" aria-live="assertive">' . esc_html__( 'Ready to scan.', 'rooster-lms' ) . '</div>';
		$html   .= '<div class="rl-door__card"><video class="rl-door__video" id="rl-door-video" playsinline muted hidden></video>'
			. '<p><button type="button" class="rl-door__btn" id="rl-door-camera">' . esc_html__( 'Start the camera', 'rooster-lms' ) . '</button></p>'
			. '<p class="rl-door__hint" id="rl-door-camera-state"></p></div>';
		$html   .= '<div class="rl-door__card"><form id="rl-door-manual" autocomplete="off"><label for="rl-door-code">' . esc_html__( 'Ticket code', 'rooster-lms' ) . '</label>'
			. '<input type="text" id="rl-door-code" name="code" inputmode="text" autocomplete="off" spellcheck="false" placeholder="T.i123.…" maxlength="2000">'
			. '<button type="submit" class="rl-door__btn">' . esc_html__( 'Check in', 'rooster-lms' ) . '</button></form></div>';
		$html   .= '<div class="rl-door__card"><label for="rl-door-search">' . esc_html__( 'No phone or no ticket? Search by name', 'rooster-lms' ) . '</label>'
			. '<input type="search" id="rl-door-search" autocomplete="off" spellcheck="false" minlength="2" maxlength="100">'
			. '<ul class="rl-door__people" id="rl-door-people" aria-live="polite"></ul></div>';
		$html   .= '<p class="rl-door__queue" id="rl-door-queue" aria-live="polite"></p>';
		$html   .= '<div class="rl-door__card"><details><summary>' . esc_html__( 'How to check people in at the door', 'rooster-lms' ) . '</summary>' . self::instructions( $o->id, false ) . '</details></div>';
		self::enqueue( $o->id );
		return $html;
	}

	public static function counter_html( int $in, int $expected ): string {
		/* translators: 1: people checked in, 2: people expected. */
		return wp_kses( sprintf( __( '<strong>%1$s</strong> of %2$s expected', 'rooster-lms' ), number_format_i18n( $in ), number_format_i18n( $expected ) ), array( 'strong' => array() ) );
	}

	public static function instructions( int $occurrence_id, bool $staff_qr = true ): string {
		$url  = DoorRoute::door_url( $occurrence_id );
		$html = '<ol class="rl-door__steps rooster-lms-door-steps">'
			/* translators: %s: the site's login address. */
			. '<li>' . esc_html( sprintf( __( 'Log in on your phone at %s, or scan the staff code below: it opens this date\'s door page after you log in.', 'rooster-lms' ), \RoosterLMS\Account\AccountUrls::login_url() ) ) . '</li>'
			. '<li>' . esc_html__( 'On the door page, tap "Start the camera" and allow the camera.', 'rooster-lms' ) . '</li>'
			. '<li>' . esc_html__( 'Scan each ticket. Green: the person is in. Amber: already checked in (nothing is counted twice). Red: read the reason on the screen.', 'rooster-lms' ) . '</li>'
			. '<li>' . esc_html__( 'No phone or no ticket: search the name and check the person in by hand.', 'rooster-lms' ) . '</li>'
			. '<li>' . esc_html__( 'Weak Wi-Fi: keep scanning. Scans wait on your phone and are sent when the connection returns.', 'rooster-lms' ) . '</li>'
			. '<li>' . esc_html__( 'The attendance list and the counter update for the organisers as you scan.', 'rooster-lms' ) . '</li></ol>';
		if ( $staff_qr ) {
			try {
				$svg = QrCode::svg( $url, __( 'Staff code: the door page of this date', 'rooster-lms' ) );
			} catch ( \InvalidArgumentException $e ) {
				unset( $e );
				$svg = '';
			}
			$html .= '<figure class="rl-door__staff-qr rooster-lms-door-qr">' . $svg . '</figure>';
		}
		return $html . '<p class="rl-door__hint"><a href="' . esc_url( $url ) . '">' . esc_html( $url ) . '</a></p>';
	}

	private static function enqueue( int $occurrence_id ): void {
		wp_register_script( self::DECODER, plugins_url( 'assets/ui/qr-decode.js', ROOSTER_LMS_FILE ), array(), ROOSTER_LMS_VERSION, true );
		wp_register_script( self::SCRIPT, plugins_url( 'assets/ui/door.js', ROOSTER_LMS_FILE ), array( self::DECODER ), ROOSTER_LMS_VERSION, true );
		$config = array(
			'rest'       => esc_url_raw( rest_url( 'rooster-lms/v1/live/door/' . $occurrence_id ) ),
			'nonce'      => wp_create_nonce( 'wp_rest' ),
			'occurrence' => $occurrence_id,
			'poll'       => 30,
			'strings'    => array(
				'ready'       => __( 'Ready to scan.', 'rooster-lms' ),
				'sending'     => __( 'Checking…', 'rooster-lms' ),
				'queued'      => __( 'No connection: the scan is saved on this phone and will be sent.', 'rooster-lms' ),
				/* translators: %d: scans waiting. */
				'waiting'     => __( 'Scans waiting to be sent: %d', 'rooster-lms' ),
				'camera_on'   => __( 'Point the camera at a ticket.', 'rooster-lms' ),
				'camera_off'  => __( 'Start the camera', 'rooster-lms' ),
				'camera_stop' => __( 'Stop the camera', 'rooster-lms' ),
				'no_camera'   => __( 'The camera is not available here. Type the ticket code or search the name.', 'rooster-lms' ),
				'check_in'    => __( 'Check in', 'rooster-lms' ),
				'is_in'       => __( 'In', 'rooster-lms' ),
				'none'        => __( 'Nobody found.', 'rooster-lms' ),
				'error'       => __( 'That did not work. Try again.', 'rooster-lms' ),
				'login'       => __( 'Your session has ended. Reload the page and log in again.', 'rooster-lms' ),
				'invalid'     => DoorCheckin::reason_text( 'invalid' ),
				/* translators: 1: people checked in, 2: people expected. */
				'counter'     => __( '<strong>%1$s</strong> of %2$s expected', 'rooster-lms' ),
			),
		);
		wp_add_inline_script( self::SCRIPT, 'window.roosterLmsDoor = ' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
		self::$scripts = true;
	}

	public static function refused( bool $forbidden ): string {
		return '<h1>' . esc_html__( 'Door check-in', 'rooster-lms' ) . '</h1><p class="rl-door__msg rl-door__msg--red">'
			. esc_html( $forbidden ? __( 'You may not check people in at this date. Door helpers check in the dates of their own organisation: ask the organiser to add you to an organisation that takes part, as a door helper.', 'rooster-lms' ) : __( 'This date does not exist.', 'rooster-lms' ) ) . '</p>';
	}

	public static function output( string $body ): void {
		$site = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		echo '<!DOCTYPE html><html lang="' . esc_attr( str_replace( '_', '-', (string) get_locale() ) ) . '"><head><meta charset="utf-8" /><meta name="viewport" content="width=device-width, initial-scale=1" /><meta name="robots" content="noindex, nofollow" /><meta name="referrer" content="no-referrer" />'
			. '<title>' . esc_html( $site ) . '</title>';
		Output::style( 'rooster-lms-door', self::CSS );
		echo '</head><body><main class="rl-door"><p class="rl-door__site">' . esc_html( $site ) . '</p>';
		echo wp_kses( $body, Kses::front() );
		echo '</main>';
		if ( self::$scripts ) {
			wp_print_scripts( array( self::SCRIPT ) );
		}
		echo '</body></html>';
	}
}
