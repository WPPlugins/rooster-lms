<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Enrolment\ChangeResult;
use RoosterLMS\UI\Assets;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Output;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class Confirmation {

	public const LINK_TAGS = array(
		'link' => array(
			'rel'   => true,
			'id'    => true,
			'href'  => true,
			'media' => true,
			'type'  => true,
		),
	);

	public static function ask( ChangeResult $result, string $nonce_action, string $back_url, array $names ): void {
		wp_die(
			wp_kses( self::styles_html(), self::LINK_TAGS ) . wp_kses( self::html( $result, $nonce_action, $back_url, self::fields( $names ) ), Kses::admin() ),
			esc_html__( 'Confirm the change', 'rooster-lms' ),
			array(
				'response'  => 200,
				'back_link' => false,
			)
		);
	}

	public static function styles_html(): string {
		if ( ! wp_style_is( Assets::UI, 'registered' ) ) {
			return '';
		}
		return Output::capture( static fn() => wp_print_styles( array( Assets::UI ) ) );
	}

	public static function fields( array $names ): array {
		$out = array();
		foreach ( array_merge( array( 'action' ), $names ) as $name ) {
			if ( in_array( $name, array( '_wpnonce', '_wp_http_referer', 'confirm' ), true ) || isset( $out[ $name ] ) ) {
				continue;
			}
			$value = Request::posted_value( $name );
			if ( null !== $value ) {
				$out[ $name ] = $value;
			}
		}
		return $out;
	}

	public static function html( ChangeResult $result, string $nonce_action, string $back_url, array $fields ): string {
		$html  = '<div class="rooster-lms-admin rooster-lms-confirm"><h1>' . esc_html__( 'Confirm the change', 'rooster-lms' ) . '</h1>';
		$html .= '<p>' . esc_html(
			sprintf(
				/* translators: %s: number of course assignments. */
				_n( 'This change removes %s course assignment.', 'This change removes %s course assignments.', $result->grants_removed, 'rooster-lms' ),
				number_format_i18n( $result->grants_removed )
			)
		) . ' ' . esc_html(
			sprintf(
				/* translators: %s: number of learners. */
				_n( 'It affects %s learner.', 'It affects %s learners.', $result->learners, 'rooster-lms' ),
				number_format_i18n( $result->learners )
			)
		) . '</p>';
		$html .= '<p>' . esc_html__( 'Learners keep their progress. Courses assigned by hand, by a bulk enrolment or by an import stay assigned.', 'rooster-lms' ) . '</p>';
		$html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$html .= self::hidden( $fields );
		$html .= '<input type="hidden" name="confirm" value="' . esc_attr( $result->confirm ) . '" />';
		$html .= '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( $nonce_action ) ) . '" />';
		$html .= '<p class="submit">' . Ui::button( __( 'Confirm and save', 'rooster-lms' ), 'primary', array( 'type' => 'submit' ) ) . ' ';
		$html .= Ui::button( __( 'Cancel', 'rooster-lms' ), 'secondary', array( 'href' => $back_url ) ) . '</p>';
		return $html . '</form></div>';
	}

	private static function hidden( array $fields, string $prefix = '' ): string {
		$html = '';
		foreach ( $fields as $name => $value ) {
			$full = '' === $prefix ? (string) $name : $prefix . '[' . $name . ']';
			if ( is_array( $value ) ) {
				$html .= self::hidden( $value, $full );
			} elseif ( is_scalar( $value ) ) {
				$html .= '<input type="hidden" name="' . esc_attr( $full ) . '" value="' . esc_attr( (string) $value ) . '" />';
			}
		}
		return $html;
	}
}
