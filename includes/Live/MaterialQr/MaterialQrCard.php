<?php

namespace RoosterLMS\Live\MaterialQr;

use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Live\Lesson\QrCode;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class MaterialQrCard {

	public static function data( MaterialQrKind $kind, int $id, int $user_id ): array {
		$service = new MaterialQrService();
		$row     = $service->get( $kind, $id );
		$on      = null !== $row && $row['active'];
		$url     = $on ? MaterialQrService::url( $row['code'] ) : '';
		$svg     = '';
		if ( $on ) {
			try {
				$svg = QrCode::svg( $url, __( 'Material QR code', 'rooster-lms' ) );
			} catch ( \InvalidArgumentException $e ) {
				unset( $e );
			}
		}
		return array(
			'kind'        => $kind->slug(),
			'id'          => $id,
			'eligible'    => $service->eligible( $kind, $id ),
			'can_manage'  => $service->can_manage( $kind, $id, $user_id ),
			'on'          => $on,
			'code'        => $on ? $row['code'] : '',
			'url'         => $url,
			'svg'         => $svg,
			'png_url'     => $on ? QrActions::image_url( 'm', $kind->slug(), $id, 'png' ) : '',
			'svg_url'     => $on ? QrActions::image_url( 'm', $kind->slug(), $id, 'svg' ) : '',
			'show_url'    => $on ? QrActions::image_url( 'm', $kind->slug(), $id, 'show' ) : '',
			'scans_today' => $on ? MaterialQrService::scans_today( $row ) : 0,
		);
	}

	public static function html( MaterialQrKind $kind, int $id, int $user_id, string $back ): string {
		return implode( '', self::parts( $kind, $id, $user_id, $back ) );
	}

	private static function ask_off( string $form_id ): array {
		$question = __( 'Switch the material QR off? Its link stops working until you switch it on again (the same code comes back).', 'rooster-lms' );
		if ( ! Ui::kit_markup() || ! class_exists( '\Rooster\Admin\States' ) ) {
			return array(
				'attrs'  => array( 'data-rooster-lms-confirm' => $question ),
				'dialog' => '',
			);
		}
		$parts  = preg_split( '/(?<=\?)\s+/u', $question, 2 );
		$id     = $form_id . '-off';
		$dialog = \Rooster\Admin\States::confirm( $id, 'off', (string) ( $parts[0] ?? $question ), isset( $parts[1] ) ? '<p>' . esc_html( (string) $parts[1] ) . '</p>' : '', array( 'confirm' => __( 'Switch off', 'rooster-lms' ) ) );
		return array(
			'attrs'  => \RoosterLMS\UI\LibraryTable::confirm_attrs( $id ),
			'dialog' => $dialog,
		);
	}

	public static function parts( MaterialQrKind $kind, int $id, int $user_id, string $back ): array {
		$d = self::data( $kind, $id, $user_id );
		if ( ! $d['can_manage'] || ( ! $d['eligible'] && ! $d['on'] ) ) {
			return array(
				'body'   => '',
				'footer' => '',
			);
		}
		$form_id = 'rooster-lms-material-qr-' . $kind->slug() . '-' . $id;
		$form    = (string) preg_replace(
			'/^<form\b/',
			'<form id="' . esc_attr( $form_id ) . '"',
			AdminPost::form(
				QrActions::TOGGLE,
				$id,
				array(
					'kind' => $kind->slug(),
					'on'   => $d['on'] ? '0' : '1',
				),
				'rooster-lms-inline-form rooster-lms-material-qr__switch'
			),
			1
		) . AdminPost::back_field( $back )
			. '<p><strong>' . esc_html__( 'Material QR for the attendees', 'rooster-lms' ) . ':</strong> '
			. ( $d['on'] ? Ui::badge( __( 'On', 'rooster-lms' ), 'success sm' ) : Ui::badge( __( 'Off', 'rooster-lms' ), 'secondary sm' ) ) . '</p></form>';
		$ask    = $d['on'] ? self::ask_off( $form_id ) : null;
		$footer = Ui::button(
			$d['on'] ? __( 'Switch off', 'rooster-lms' ) : __( 'Switch on', 'rooster-lms' ),
			$d['on'] ? 'outline' : 'primary',
			array(
				'type' => 'submit',
				'form' => $form_id,
			) + ( null !== $ask ? $ask['attrs'] : array() )
		) . ( null !== $ask ? $ask['dialog'] : '' );
		if ( ! $d['on'] ) {
			return array(
				'body'   => '<div class="rooster-lms-material-qr">' . $form . '<p class="' . ( Ui::kit_markup() ? 'rooster-admin-card__desc' : 'rooster-lms-card__desc' ) . '">' . esc_html__( 'Off: no code exists. On: a code and a short link to put on a slide, so that the attendees open the material on their phones and tablets. A scan during the session also marks the attendee present.', 'rooster-lms' ) . '</p></div>',
				'footer' => $footer,
			);
		}
		$tools = Ui::button(
			__( 'Download PNG', 'rooster-lms' ),
			'secondary',
			array(
				'href' => $d['png_url'],
				'size' => 'sm',
			)
		) . ' ' . Ui::button(
			__( 'Download SVG', 'rooster-lms' ),
			'secondary',
			array(
				'href' => $d['svg_url'],
				'size' => 'sm',
			)
		) . ' ' . Ui::button(
			__( 'Copy link', 'rooster-lms' ),
			'secondary',
			array(
				'size'                => 'sm',
				'class'               => 'rooster-lms-live-copy',
				'data-rl-live-copy'   => $d['url'],
				'data-rl-live-copied' => __( 'Copied', 'rooster-lms' ),
			)
		) . ' ' . Ui::button(
			__( 'Show full screen', 'rooster-lms' ),
			'secondary',
			array(
				'href'   => $d['show_url'],
				'size'   => 'sm',
				'target' => '_blank',
				'rel'    => 'noopener',
			)
		);
		$scans = sprintf(
			/* translators: %s: number of scans. */
			_n( 'Scanned %s time today.', 'Scanned %s times today.', (int) $d['scans_today'], 'rooster-lms' ),
			number_format_i18n( (int) $d['scans_today'] )
		);
		return array(
			'body'   => '<div class="rooster-lms-material-qr">' . $form
				. '<figure class="rooster-lms-material-qr__code" style="max-width:220px;margin:12px 0;">' . $d['svg'] . '<figcaption><code>' . esc_html( $d['url'] ) . '</code></figcaption></figure>'
				. '<p class="rooster-lms-material-qr__tools">' . $tools . '</p>'
				. '<p class="' . ( Ui::kit_markup() ? 'rooster-admin-card__desc' : 'rooster-lms-card__desc' ) . '">' . esc_html( $scans ) . ' ' . esc_html__( 'Put the code on a slide or project it: the attendees open the material in their language; a scan during the session (30 minutes before the start to 30 minutes after the end) also marks them present.', 'rooster-lms' ) . '</p></div>',
			'footer' => $footer,
		);
	}
}
