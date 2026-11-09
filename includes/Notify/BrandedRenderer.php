<?php

namespace RoosterLMS\Notify;

use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\OrgBranding;

defined( 'ABSPATH' ) || exit;

final class BrandedRenderer {

	public const MARKER = '<!--rooster-lms-branded-->';

	private const DEFAULT_COLOR = '#2a69b8';

	public function render( int $org_id, string $lang, string $subject, string $body_html, int $user_id = 0 ): string {
		if ( str_contains( $body_html, self::MARKER ) ) {
			return $body_html;
		}
		$org      = $org_id > 0 ? Services::org_repo()->get( $org_id ) : null;
		$branding = null === $org ? null : OrgBranding::of( $org, $lang, $user_id );
		$site     = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$name     = null === $branding ? $site : $branding->name;
		$color    = null !== $branding && '' !== $branding->color ? $branding->color : self::DEFAULT_COLOR;
		$text     = self::readable_text( $color );
		$logo     = null !== $branding && null !== $branding->logo_id ? (string) wp_get_attachment_image_url( $branding->logo_id, 'medium' ) : '';
		$site_img = self::site_logo();
		$footer   = null === $branding ? '' : $branding->footer;

		$left = '';
		if ( '' !== $logo ) {
			$left .= '<img src="' . esc_url( $logo ) . '" alt="' . esc_attr( $name ) . '" style="max-height:56px;max-width:180px;display:inline-block;vertical-align:middle;margin-inline-end:12px;">';
		}
		$left .= '<span style="display:inline-block;vertical-align:middle;font-size:' . ( '' !== $logo ? '18px' : '20px' ) . ';font-weight:600;color:' . esc_attr( $text ) . ';line-height:1.3;">' . esc_html( $name ) . '</span>';
		$right = '' !== $site_img
			? '<img src="' . esc_url( $site_img ) . '" alt="' . esc_attr( $site ) . '" style="max-height:44px;max-width:160px;display:inline-block;vertical-align:middle;">'
			: ( '' === $logo && $name === $site ? '' : '<span style="font-size:13px;color:' . esc_attr( $text ) . ';vertical-align:middle;">' . esc_html( $site ) . '</span>' );
		$home    = home_url( '/' );
		$address = '' === $footer ? self::site_address() : '';
		$foot    = '<div style="padding:16px 24px;color:#646970;font-size:12px;line-height:1.5;border-top:1px solid #eeeeee;background:#f8f9fa;">'
			. ( '' !== $footer
				? nl2br( esc_html( $footer ) )
				: esc_html( $site ) . ( '' !== $address ? '<br>' . nl2br( esc_html( $address ) ) : '' ) . '<br><a data-rl-notrack="1" href="' . esc_url( $home ) . '" style="color:#646970;">' . esc_html( (string) preg_replace( '#^https?://#i', '', untrailingslashit( $home ) ) ) . '</a>' )
			. '</div>';
		$dir  = is_rtl() ? 'rtl' : 'ltr';
		$html = self::MARKER
			. '<!doctype html><html lang="' . esc_attr( $lang ) . '" dir="' . esc_attr( $dir ) . '"><head><meta charset="utf-8"><meta name="color-scheme" content="light"><meta name="supported-color-schemes" content="light"><title>' . esc_html( $subject ) . '</title></head>'
			. '<body style="margin:0;padding:0;background:#f2f4f6;font-family:Arial,Helvetica,sans-serif;">'
			. '<div style="max-width:600px;margin:24px auto;background:#ffffff;border-radius:8px;overflow:hidden;">'
			. '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="width:100%;background:' . esc_attr( $color ) . ';"><tr>'
			. '<td valign="middle" style="padding:18px 24px;vertical-align:middle;">' . $left . '</td>'
			. ( '' !== $right ? '<td valign="middle" style="padding:18px 24px;vertical-align:middle;width:180px;text-align:end;">' . $right . '</td>' : '' )
			. '</tr></table>'
			. '<div style="padding:24px;color:#333333;font-size:14px;line-height:1.6;">' . $body_html . '</div>'
			. $foot
			. '</div></body></html>';
		$filtered = apply_filters( 'rooster_lms_branded_mail', $html, $org_id, $lang );
		return is_string( $filtered ) ? $filtered : $html;
	}

	public static function site_address(): string {
		$own     = trim( (string) \RoosterLMS\Core\Settings::get( 'mail_postal_address' ) );
		$address = '' !== $own ? $own : self::store_address();
		$filtered = apply_filters( 'rooster_lms_mail_postal_address', $address );
		return is_string( $filtered ) ? trim( $filtered ) : $address;
	}

	public static function store_address(): string {
		if ( ! function_exists( 'WC' ) || ! is_object( WC() ) || ! isset( WC()->countries ) ) {
			return '';
		}
		$country = explode( ':', (string) get_option( 'woocommerce_default_country', '' ) );
		$parts   = array(
			'address_1' => trim( (string) get_option( 'woocommerce_store_address', '' ) ),
			'address_2' => trim( (string) get_option( 'woocommerce_store_address_2', '' ) ),
			'city'      => trim( (string) get_option( 'woocommerce_store_city', '' ) ),
			'postcode'  => trim( (string) get_option( 'woocommerce_store_postcode', '' ) ),
			'country'   => $country[0],
			'state'     => $country[1] ?? '',
		);
		if ( '' === $parts['address_1'] && '' === $parts['city'] ) {
			return '';
		}
		add_filter( 'woocommerce_formatted_address_force_country_display', '__return_true' );
		$line = (string) WC()->countries->get_formatted_address( $parts, ', ' );
		remove_filter( 'woocommerce_formatted_address_force_country_display', '__return_true' );
		return trim( wp_strip_all_tags( $line ) );
	}

	public static function readable_text( string $hex ): string {
		$hex = ltrim( $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		if ( 6 !== strlen( $hex ) || ! ctype_xdigit( $hex ) ) {
			return '#ffffff';
		}
		$lum = ( 0.299 * hexdec( substr( $hex, 0, 2 ) ) + 0.587 * hexdec( substr( $hex, 2, 2 ) ) + 0.114 * hexdec( substr( $hex, 4, 2 ) ) ) / 255;
		return $lum > 0.6 ? '#1e1e1e' : '#ffffff';
	}

	private static function site_logo(): string {
		$logo = (int) get_theme_mod( 'custom_logo' );
		if ( $logo > 0 ) {
			$url = wp_get_attachment_image_url( $logo, 'medium' );
			if ( is_string( $url ) && '' !== $url ) {
				return $url;
			}
		}
		return (string) get_site_icon_url( 128 );
	}
}
