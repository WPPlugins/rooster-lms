<?php

namespace RoosterLMS\S1b;

use RoosterLMS\Plans\Plan;
use RoosterLMS\Plans\PlanBadge;
use RoosterLMS\Plans\PlanCta;

defined( 'ABSPATH' ) || exit;

final class PlanLinks {

	public const ARG = 'rl_plan';

	public const CONTACT_ARG = 'plan';

	public static function sign( int $plan_id ): string {
		return $plan_id . '.' . self::mac( $plan_id );
	}

	public static function verify( string $value ): int {
		if ( 1 !== preg_match( '/^([1-9]\d{0,18})\.([a-f0-9]{16})$/', trim( $value ), $m ) ) {
			return 0;
		}
		$id = (int) $m[1];
		return hash_equals( self::mac( $id ), $m[2] ) ? $id : 0;
	}

	public static function from_request(): int {
		$raw = \RoosterLMS\UI\TableRequest::get( self::ARG );
		$raw = is_scalar( $raw ) ? sanitize_text_field( (string) $raw ) : '';
		return '' === $raw ? 0 : self::verify( $raw );
	}

	public static function ctas(): array {
		$ctas = array(
			PlanCta::CONTACT->slug() => __( 'Contact (a form page)', 'rooster-lms' ),
			PlanCta::LINK->slug()    => __( 'Link', 'rooster-lms' ),
		);
		$filtered = apply_filters( 'rooster_lms_plan_ctas', $ctas );
		$out      = array();
		foreach ( is_array( $filtered ) ? $filtered : $ctas as $slug => $label ) {
			if ( is_string( $slug ) && null !== PlanCta::from_slug( $slug ) && is_string( $label ) && '' !== trim( $label ) ) {
				$out[ $slug ] = wp_strip_all_tags( $label );
			}
		}
		return array() === $out ? $ctas : $out;
	}

	public static function available( PlanCta $cta ): bool {
		return isset( self::ctas()[ $cta->slug() ] );
	}

	public static function flows(): array {
		$flows = apply_filters( 'rooster_lms_plan_flows', array() );
		$out   = array();
		foreach ( is_array( $flows ) ? $flows : array() as $id => $name ) {
			if ( is_int( $id ) && $id > 0 && is_string( $name ) ) {
				$out[ $id ] = wp_strip_all_tags( $name );
			}
		}
		return $out;
	}

	public static function label( PlanCta $cta ): string {
		return match ( $cta ) {
			PlanCta::APPLY => __( 'Apply', 'rooster-lms' ),
			PlanCta::BUY => __( 'Subscribe', 'rooster-lms' ),
			PlanCta::CONTACT => __( 'Contact us', 'rooster-lms' ),
			PlanCta::LINK => __( 'Learn more', 'rooster-lms' ),
		};
	}

	public static function badge( PlanBadge $badge ): string {
		return match ( $badge ) {
			PlanBadge::NONE => '',
			PlanBadge::POPULAR => __( 'Popular', 'rooster-lms' ),
			PlanBadge::BEST_VALUE => __( 'Best value', 'rooster-lms' ),
			PlanBadge::SPECIAL => __( 'Special offer', 'rooster-lms' ),
		};
	}

	public static function cta_url( Plan $plan, string $title ): string {
		if ( ! self::available( $plan->cta ) ) {
			return '';
		}
		$signed = self::sign( $plan->id );
		$url    = '';
		if ( PlanCta::CONTACT === $plan->cta || PlanCta::LINK === $plan->cta ) {
			$url = $plan->cta_url;
		}
		if ( '' !== $url ) {
			$args = array( self::ARG => $signed );
			if ( PlanCta::CONTACT === $plan->cta && '' !== $title ) {
				$args[ self::CONTACT_ARG ] = rawurlencode( $title );
			}
			$url = add_query_arg( $args, $url );
		}
		$url = apply_filters( 'rooster_lms_plan_cta_url', $url, $plan, $signed );
		return is_string( $url ) ? esc_url_raw( $url ) : '';
	}

	private static function mac( int $plan_id ): string {
		return substr( hash_hmac( 'sha256', 'rooster_lms_plan:' . $plan_id, wp_salt( 'auth' ) ), 0, 16 );
	}
}
