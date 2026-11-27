<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Certificates\CertificateCode;
use RoosterLMS\Certificates\CertificateKind;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\UI\EarlyScripts;

defined( 'ABSPATH' ) || exit;

final class CertificateVerify {

	private const EMPTY_SCRIPT = '(function(){document.querySelectorAll("form[data-rl-empty]").forEach(function(f){if(f.rlEmpty){return;}f.rlEmpty=1;f.addEventListener("submit",function(e){var i=f.querySelector("input[name=rl_code]");if(!i){return;}if(i.value.trim()!==""){return;}e.preventDefault();i.setAttribute("aria-invalid","true");var m=document.getElementById(i.getAttribute("aria-describedby"));if(m){m.textContent=f.getAttribute("data-rl-empty");m.hidden=false;}i.focus();});});})();';

	public static function attributes( array $attributes ): array {
		unset( $attributes );
		return array();
	}

	public static function render( array $attributes = array(), string $content = '', ?\WP_Block $block = null ): string {
		unset( $attributes, $content );
		$typed   = Request::code();
		$result  = '';
		$refused = false;
		if ( '' !== $typed ) {
			$code        = CertificateCode::lookup( $typed );
			$certificate = null === $code ? null : Services::certificate_repo()->by_code( $code );
			$refused     = null === $certificate;
			$result      = $refused ? '' : self::card( Services::certificate_renderer()->verification( $certificate, Switcher::current() ) );
		}
		$id      = 'rooster-lms-verify-' . wp_unique_id();
		$message = $refused ? __( 'No certificate matches this code. Check the code and try again.', 'rooster-lms' ) : '';
		$form    = '<form class="rooster-lms-certificate-verify__form" method="get" action="' . esc_url( Request::base() ) . '" role="search" novalidate'
			. ' data-rl-empty="' . esc_attr__( 'Enter the code printed on the certificate.', 'rooster-lms' ) . '">'
			. Markup::hidden_args( array( 'rl_code' ) )
			. '<label class="rooster-lms-certificate-verify__label" for="' . esc_attr( $id ) . '">' . esc_html__( 'Certificate code', 'rooster-lms' ) . '</label> '
			. '<input class="rooster-lms-certificate-verify__input" type="text" id="' . esc_attr( $id ) . '" name="rl_code" value="' . esc_attr( $typed ) . '" maxlength="40" autocomplete="off" spellcheck="false" placeholder="XXXX-XXXX-XXXX-XXXX" required'
			. ' aria-describedby="' . esc_attr( $id . '-error' ) . '"' . ( $refused ? ' aria-invalid="true" autofocus' : '' ) . '> '
			. '<button type="submit" class="rooster-lms-button wp-element-button">' . esc_html__( 'Verify', 'rooster-lms' ) . '</button>'
			. '<p class="rooster-lms-certificate-verify__error rooster-lms-certificate-verify__none" id="' . esc_attr( $id . '-error' ) . '" role="alert"' . ( $refused ? '' : ' hidden' ) . '>' . esc_html( $message ) . '</p>'
			. '</form>';
		return EarlyScripts::after( '<div ' . Markup::wrapper( 'certificate-verify', $block ) . '>' . $form . $result . '</div>', self::EMPTY_SCRIPT );
	}

	public static function card( array $v ): string {
		$kind   = CertificateKind::tryFrom( (int) ( $v['kind'] ?? CertificateKind::COURSE->value ) ) ?? CertificateKind::COURSE;
		$labels = self::field_labels( $kind );
		$status = (string) ( $v['status'] ?? 'valid' );
		$texts  = array(
			'valid'   => __( 'This certificate is valid.', 'rooster-lms' ),
			'expired' => __( 'This certificate has expired.', 'rooster-lms' ),
			'revoked' => __( 'This certificate has been revoked.', 'rooster-lms' ),
		);
		$rows   = '<dt class="rooster-lms-certificate-card__term">' . esc_html__( 'Certificate code', 'rooster-lms' ) . '</dt><dd class="rooster-lms-certificate-card__value"><code class="rooster-lms-certificate-card__code">' . esc_html( (string) ( $v['code'] ?? '' ) ) . '</code></dd>';
		foreach ( (array) ( $v['fields'] ?? array() ) as $field => $value ) {
			if ( '' === (string) $value || ! isset( $labels[ $field ] ) ) {
				continue;
			}
			$rows .= '<dt class="rooster-lms-certificate-card__term">' . esc_html( $labels[ $field ] ) . '</dt><dd class="rooster-lms-certificate-card__value" data-field="' . esc_attr( (string) $field ) . '">' . esc_html( (string) $value ) . '</dd>';
		}
		return '<div class="rooster-lms-certificate-card is-' . esc_attr( $status ) . '" data-status="' . esc_attr( $status ) . '" data-kind="' . esc_attr( $kind->slug() ) . '" role="status">'
			. '<p class="rooster-lms-certificate-card__status">' . esc_html( $texts[ $status ] ?? $texts['valid'] ) . '</p>'
			. '<dl class="rooster-lms-certificate-card__fields">' . $rows . '</dl></div>';
	}

	public static function field_labels( ?CertificateKind $kind = null ): array {
		$attendance = null !== $kind && $kind->is_attendance();
		return array(
			'learner_name' => __( 'Name', 'rooster-lms' ),
			'course_title' => $attendance ? __( 'Event', 'rooster-lms' ) : __( 'Course', 'rooster-lms' ),
			'completed_on' => $attendance ? __( 'Attended on', 'rooster-lms' ) : __( 'Completed on', 'rooster-lms' ),
			'org_name'     => __( 'Organisation', 'rooster-lms' ),
			'expires_on'   => __( 'Valid until', 'rooster-lms' ),
			'score'        => __( 'Score', 'rooster-lms' ),
		);
	}
}
