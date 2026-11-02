<?php

namespace RoosterLMS\Registration\Front;

use RoosterLMS\Registration\RegistrationForm;

defined( 'ABSPATH' ) || exit;

final class Fields {

	public const FLOW_ARG = 'rl_flow';

	public const MAX_TEXT = 100;

	private static ?array $types = null;

	public static function label( string $key ): string {
		return match ( $key ) {
			'first_name' => __( 'First name', 'rooster-lms' ),
			'last_name' => __( 'Last name', 'rooster-lms' ),
			'email' => __( 'E-mail address', 'rooster-lms' ),
			'password' => __( 'Password', 'rooster-lms' ),
			'phone' => __( 'Phone', 'rooster-lms' ),
			'organisation' => __( 'Organisation', 'rooster-lms' ),
			'job_role' => __( 'Job role', 'rooster-lms' ),
			'registration_type' => self::registration_type_label(),
			default => $key,
		};
	}

	public static function registration_type_label(): string {
		$label = apply_filters( 'rooster_lms_registration_type_label', __( 'Registration type', 'rooster-lms' ) );
		return is_string( $label ) && '' !== trim( $label ) ? $label : __( 'Registration type', 'rooster-lms' );
	}

	public static function consent_label( string $key ): string {
		return match ( $key ) {
			'privacy' => __( 'Privacy policy', 'rooster-lms' ),
			'terms' => __( 'Terms and conditions', 'rooster-lms' ),
			'offers' => __( 'News about related lessons and courses', 'rooster-lms' ),
			default => $key,
		};
	}

	public static function input( string $key ): array {
		return match ( $key ) {
			'first_name' => array( 'text', 'given-name' ),
			'last_name' => array( 'text', 'family-name' ),
			'email' => array( 'email', 'email' ),
			'password' => array( 'password', 'new-password' ),
			'phone' => array( 'tel', 'tel' ),
			'organisation' => array( 'text', 'organization' ),
			'job_role' => array( 'text', 'organization-title' ),
			default => array( 'text', 'off' ),
		};
	}

	public static function types( RegistrationForm $form ): array {
		if ( null !== self::$types ) {
			return self::$types;
		}
		$raw = apply_filters( 'rooster_lms_registration_types', array(), $form );
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $type ) {
			$id = is_array( $type ) ? (int) ( $type['id'] ?? 0 ) : 0;
			if ( $id <= 0 || isset( $out[ $id ] ) ) {
				continue;
			}
			$out[ $id ] = array(
				'id'    => $id,
				'slug'  => sanitize_title( (string) ( $type['slug'] ?? '' ) ),
				'label' => sanitize_text_field( (string) ( $type['label'] ?? '' ) ),
			);
		}
		self::$types = array_values( $out );
		return self::$types;
	}

	public static function reset(): void {
		self::$types = null;
	}

	public static function preselected( array $types ): int {
		$raw = \RoosterLMS\Blocks\Request::slug( self::FLOW_ARG );
		if ( '' === $raw ) {
			return 0;
		}
		foreach ( $types as $type ) {
			if ( $type['slug'] === $raw || (string) $type['id'] === $raw ) {
				return $type['id'];
			}
		}
		return 0;
	}

	public static function privacy_url(): string {
		return (string) get_privacy_policy_url();
	}

	public static function privacy_page_id(): int {
		$page = (int) get_option( 'wp_page_for_privacy_policy', 0 );
		return $page > 0 && 'publish' === get_post_status( $page ) ? $page : 0;
	}

	public static function terms_page_id(): int {
		$page = (int) get_option( 'woocommerce_terms_page_id', 0 );
		return $page > 0 && 'publish' === get_post_status( $page ) ? $page : 0;
	}

	public static function terms_url(): string {
		$page = (int) get_option( 'woocommerce_terms_page_id', 0 );
		$url  = $page > 0 && 'publish' === get_post_status( $page ) ? (string) get_permalink( $page ) : '';
		$url = apply_filters( 'rooster_lms_registration_terms_url', $url );
		return is_string( $url ) ? esc_url_raw( $url ) : '';
	}
}
