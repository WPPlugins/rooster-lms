<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Core\Clock;
use RoosterLMS\Domain\Services;
use RoosterLMS\Plans\Plan;
use RoosterLMS\Plans\PlanKind;
use RoosterLMS\Plans\PlanOffer;
use RoosterLMS\Plans\PlanStatus;
use RoosterLMS\S1b\PlanLinks;
use RoosterLMS\S1b\PlanPrice;

defined( 'ABSPATH' ) || exit;

final class PlansData {

	public const GROUP = 'rooster_lms_plans';

	public const MAX = 24;

	public static function cards( string $kind, array $ids, string $lang ): array {
		$kind_enum = '' === $kind ? null : PlanKind::from_slug( $kind );
		$ids       = array_slice( array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) ), 0, self::MAX );
		$key    = 'grid:' . self::version() . ':' . $lang . ':' . PlanPrice::context() . ':' . ( null === $kind_enum ? 'all' : $kind_enum->slug() ) . ':' . implode( ',', $ids );
		$cached = wp_cache_get( $key, self::GROUP );
		$now    = Clock::timestamp();
		if ( is_array( $cached ) && isset( $cached['cards'], $cached['until'] ) && is_array( $cached['cards'] ) && ( 0 === (int) $cached['until'] || $now < (int) $cached['until'] ) ) {
			return $cached['cards'];
		}
		$plans = array_slice( Services::plan_repo()->list( array( PlanStatus::ACTIVE ), $kind_enum, $ids ), 0, self::MAX );
		$cards = array() === $plans ? array() : self::build( $plans, $lang );
		$until = self::next_change( $cards, $now );
		wp_cache_set(
			$key,
			array(
				'cards' => $cards,
				'until' => $until,
			),
			self::GROUP,
			0 === $until ? HOUR_IN_SECONDS : max( 1, min( HOUR_IN_SECONDS, $until - $now ) )
		);
		return $cards;
	}

	public static function next_change( array $cards, int $now ): int {
		$next = 0;
		foreach ( $cards as $card ) {
			$offer = is_array( $card['offer'] ?? null ) ? $card['offer'] : array();
			foreach ( array( (int) ( $offer['next'] ?? 0 ), (int) ( $offer['ends_ts'] ?? 0 ) ) as $time ) {
				if ( $time > $now && ( 0 === $next || $time < $next ) ) {
					$next = $time;
				}
			}
		}
		return $next;
	}

	public static function flush(): void {
		wp_cache_set( 'version', (string) microtime( true ), self::GROUP );
	}

	public static function on_post( $post_id = 0 ): void {
		unset( $post_id );
		self::flush();
	}

	public static function build( array $plans, string $lang ): array {
		$ids   = array_map( static fn( Plan $p ): int => $p->id, $plans );
		$posts = Services::plan_repo()->posts( $ids, $lang );
		if ( array() !== $posts ) {
			_prime_post_caches( array_values( $posts ), false, false );
		}
		$prices = PlanPrice::details( $plans );
		$badges = PlanOffer::badge_texts( $plans, $lang );
		$out    = array();
		foreach ( $plans as $plan ) {
			$post  = isset( $posts[ $plan->id ] ) ? get_post( $posts[ $plan->id ] ) : null;
			$title = $post instanceof \WP_Post ? wp_strip_all_tags( (string) $post->post_title ) : '';
			if ( '' === $title ) {
				/* translators: %d: plan ID. */
				$title = sprintf( __( 'Plan %d', 'rooster-lms' ), $plan->id );
			}
			$out[] = array(
				'id'         => $plan->id,
				'kind'       => $plan->kind->slug(),
				'title'      => $title,
				'short'      => $post instanceof \WP_Post ? trim( wp_strip_all_tags( (string) $post->post_excerpt ) ) : '',
				'features'   => $post instanceof \WP_Post ? self::features( (string) $post->post_content ) : array(),
				'badge'      => (string) ( $badges[ $plan->id ] ?? '' ),
				'badge_key'  => $plan->badge->slug(),
				'price_html' => (string) ( $prices[ $plan->id ]['html'] ?? '' ),
				'period'     => '' !== (string) ( $prices[ $plan->id ]['html'] ?? '' ) ? PlanPrice::period_text( $plan ) : '',
				'mapped'     => (bool) ( $prices[ $plan->id ]['mapped'] ?? false ),
				'offer'      => $prices[ $plan->id ]['offer'] ?? null,
				'seats'      => PlanPrice::seats_text( $plan ),
				'seat_limit' => $plan->seat_limit,
				'cta'        => $plan->cta->slug(),
				'cta_label'  => PlanLinks::label( $plan->cta ),
				'cta_url'    => PlanLinks::cta_url( $plan, $title ),
				'ref'        => PlanLinks::sign( $plan->id ),
			);
		}
		return $out;
	}

	public static function features( string $content ): array {
		$text  = (string) preg_replace( '/<!--.*?-->/s', '', $content );
		$text  = (string) preg_replace( '#<\s*(br|/li|/p|/h[1-6]|/div)\s*/?>#i', "\n", $text );
		$out   = array();
		$lines = preg_split( '/\R/u', $text );
		foreach ( is_array( $lines ) ? $lines : array() as $line ) {
			$line = trim( html_entity_decode( wp_strip_all_tags( $line ), ENT_QUOTES, 'UTF-8' ) );
			$line = trim( (string) preg_replace( '/^[-*•·]\s*/u', '', $line ) );
			if ( '' !== $line ) {
				$out[] = mb_substr( $line, 0, 300 );
			}
		}
		return array_slice( $out, 0, 30 );
	}

	private static function version(): string {
		$version = wp_cache_get( 'version', self::GROUP );
		if ( ! is_string( $version ) || '' === $version ) {
			$version = (string) microtime( true );
			wp_cache_set( 'version', $version, self::GROUP );
		}
		return $version;
	}
}
