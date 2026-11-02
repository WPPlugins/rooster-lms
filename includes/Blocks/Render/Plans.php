<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\Markup;
use RoosterLMS\Core\Clock;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Plans\PlanOffer;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class Plans {

	public const NAME = 'plans';

	public const SHORTCODE = 'rooster_lms_plans';

	public const MAX_COLUMNS = 6;

	public const TOGGLES = array(
		'showHeading'      => 'show_heading',
		'showBadge'        => 'show_badge',
		'showSubtitle'     => 'show_subtitle',
		'showPrice'        => 'show_price',
		'showComparePrice' => 'show_compare_price',
		'showPeriod'       => 'show_period',
		'showTaxNote'      => 'show_tax_note',
		'showOfferEnds'    => 'show_offer_ends',
		'showSeats'        => 'show_seats',
		'showFeatures'     => 'show_features',
		'showCta'          => 'show_cta',
		'showFootnote'     => 'show_footnote',
		'hideEndedOffers'  => 'hide_ended_offers',
		'equalHeights'     => 'equal_heights',
	);

	public const CARD_STYLES = array( 'bordered', 'shadow', 'flat' );

	public const ALIGNMENTS = array( 'start', 'center', 'end' );

	public static function attributes( array $attributes ): array {
		$kind    = isset( $attributes['kind'] ) && in_array( $attributes['kind'], array( 'organisation', 'individual' ), true ) ? (string) $attributes['kind'] : '';
		$plans   = $attributes['plans'] ?? '';
		$plans   = is_array( $plans ) ? $plans : preg_split( '/[\s,]+/', (string) $plans );
		$columns = static fn( string $key, int $fallback ): int => max( 1, min( self::MAX_COLUMNS, isset( $attributes[ $key ] ) && is_numeric( $attributes[ $key ] ) ? (int) $attributes[ $key ] : $fallback ) );
		$desktop = $columns( 'columns', 3 );
		$tablet  = min( $desktop, $columns( 'columnsTablet', 2 ) );
		$out     = array(
			'columns'       => $desktop,
			'columnsTablet' => $tablet,
			'columnsPhone'  => min( $tablet, $columns( 'columnsPhone', 1 ) ),
			'kind'          => $kind,
			'plans'         => array_values( array_filter( array_map( 'intval', is_array( $plans ) ? $plans : array() ), static fn( int $id ): bool => $id > 0 ) ),
			'heading'       => isset( $attributes['heading'] ) && is_string( $attributes['heading'] ) ? trim( sanitize_text_field( $attributes['heading'] ) ) : '',
			'footnote'      => isset( $attributes['footnote'] ) && is_string( $attributes['footnote'] ) ? trim( sanitize_text_field( $attributes['footnote'] ) ) : '',
			'headingLevel'  => max( 2, min( 4, isset( $attributes['headingLevel'] ) ? (int) $attributes['headingLevel'] : 2 ) ),
			'highlightPlan' => max( 0, isset( $attributes['highlightPlan'] ) && is_numeric( $attributes['highlightPlan'] ) ? (int) $attributes['highlightPlan'] : 0 ),
			'cardStyle'     => isset( $attributes['cardStyle'] ) && in_array( $attributes['cardStyle'], self::CARD_STYLES, true ) ? (string) $attributes['cardStyle'] : self::CARD_STYLES[0],
			'textAlign'     => isset( $attributes['textAlign'] ) && in_array( $attributes['textAlign'], self::ALIGNMENTS, true ) ? (string) $attributes['textAlign'] : self::ALIGNMENTS[0],
		);
		foreach ( array_keys( self::TOGGLES ) as $key ) {
			$out[ $key ] = ! isset( $attributes[ $key ] ) || (bool) $attributes[ $key ];
		}
		return $out;
	}

	public static function default_heading(): string {
		return __( 'Subscription plans', 'rooster-lms' );
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$a     = self::attributes( $attributes );
		$cards = PlansData::cards( $a['kind'], $a['plans'], Switcher::current() );
		$html  = '<div ' . Markup::wrapper( self::NAME, $block, self::wrapper_extra( $a ) ) . '>';
		if ( $a['showHeading'] ) {
			$level = (int) $a['headingLevel'];
			$html .= '<h' . $level . ' class="rooster-lms-plans__heading">' . esc_html( '' !== $a['heading'] ? $a['heading'] : self::default_heading() ) . '</h' . $level . '>';
		}
		if ( array() === $cards ) {
			$html .= Markup::notice( __( 'No plans to show yet.', 'rooster-lms' ) );
		} else {
			$now   = Clock::timestamp();
			$html .= '<ul class="rooster-lms-plans__list">';
			foreach ( $cards as $card ) {
				$html .= self::card( $card, min( 6, (int) $a['headingLevel'] + 1 ), $a, $now );
			}
			$html .= '</ul>';
		}
		if ( $a['showFootnote'] && '' !== $a['footnote'] ) {
			$html .= '<p class="rooster-lms-plans__footnote">' . esc_html( $a['footnote'] ) . '</p>';
		}
		return $html . '</div>';
	}

	private static function wrapper_extra( array $a ): array {
		$style   = '--rooster-lms-columns:' . $a['columns'];
		$classes = array();
		if ( min( (int) $a['columns'], 2 ) !== $a['columnsTablet'] ) {
			$style    .= ';--rooster-lms-columns-tablet:' . $a['columnsTablet'];
			$classes[] = 'rooster-lms-plans--tablet-' . $a['columnsTablet'];
		}
		if ( 1 !== $a['columnsPhone'] ) {
			$style    .= ';--rooster-lms-columns-phone:' . $a['columnsPhone'];
			$classes[] = 'rooster-lms-plans--phone-' . $a['columnsPhone'];
		}
		if ( self::CARD_STYLES[0] !== $a['cardStyle'] ) {
			$classes[] = 'rooster-lms-plans--' . $a['cardStyle'];
		}
		if ( self::ALIGNMENTS[0] !== $a['textAlign'] ) {
			$classes[] = 'rooster-lms-plans--align-' . $a['textAlign'];
		}
		if ( ! $a['equalHeights'] ) {
			$classes[] = 'rooster-lms-plans--natural-height';
		}
		$extra = array(
			'style'     => $style,
			'data-kind' => '' === $a['kind'] ? 'all' : $a['kind'],
		);
		if ( array() !== $classes ) {
			$extra = array( 'class' => implode( ' ', $classes ) ) + $extra;
		}
		return $extra;
	}

	public static function shortcode( $atts = array() ): string {
		$text  = array(
			'kind'       => 'kind',
			'plans'      => 'plans',
			'heading'    => 'heading',
			'footnote'   => 'footnote',
			'card_style' => 'cardStyle',
			'text_align' => 'textAlign',
		);
		$ints  = array(
			'columns'        => 'columns',
			'columns_tablet' => 'columnsTablet',
			'columns_phone'  => 'columnsPhone',
			'heading_level'  => 'headingLevel',
			'highlight_plan' => 'highlightPlan',
		);
		$bools = array_flip( self::TOGGLES );
		$atts  = shortcode_atts( array_fill_keys( array_merge( array_keys( $text ), array_keys( $ints ), array_keys( $bools ) ), null ), is_array( $atts ) ? $atts : array(), self::SHORTCODE );
		$attrs = array();
		foreach ( $text as $key => $attr ) {
			if ( is_scalar( $atts[ $key ] ) ) {
				$attrs[ $attr ] = sanitize_text_field( (string) $atts[ $key ] );
			}
		}
		foreach ( $ints as $key => $attr ) {
			if ( is_scalar( $atts[ $key ] ) ) {
				$attrs[ $attr ] = (int) $atts[ $key ];
			}
		}
		foreach ( $bools as $key => $attr ) {
			if ( is_scalar( $atts[ $key ] ) ) {
				$attrs[ $attr ] = (bool) filter_var( (string) $atts[ $key ], FILTER_VALIDATE_BOOLEAN );
			}
		}
		if ( \RoosterLMS\Blocks\BlockRegistry::is_registered( self::NAME ) ) {
			return render_block(
				array(
					'blockName'    => 'rooster-lms/' . self::NAME,
					'attrs'        => $attrs,
					'innerHTML'    => '',
					'innerContent' => array(),
					'innerBlocks'  => array(),
				)
			);
		}
		return self::render( $attrs );
	}

	public static function offer_over( ?array $offer, int $now ): bool {
		if ( null === $offer ) {
			return false;
		}
		$ends = (int) ( $offer['ends_ts'] ?? 0 );
		return empty( $offer['on'] ) || ( $ends > 0 && $now >= $ends );
	}

	private static function card( array $card, int $level, array $a, int $now ): string {
		$offer = is_array( $card['offer'] ?? null ) ? $card['offer'] : null;
		$over  = self::offer_over( $offer, $now );
		$hide  = $over && $a['hideEndedOffers'];
		$badge = (string) $card['badge'];
		if ( $hide && 'special' === $card['badge_key'] ) {
			$badge = '';
		}
		$featured = $a['highlightPlan'] > 0 ? (int) $card['id'] === $a['highlightPlan'] : '' !== $badge;
		$html     = '<li class="rooster-lms-card rooster-lms-plan' . ( $featured ? ' is-featured' : '' ) . '" data-plan="' . esc_attr( (string) $card['id'] ) . '" data-plan-kind="' . esc_attr( (string) $card['kind'] ) . '">';
		$html    .= '<div class="rooster-lms-plan__head">';
		if ( $a['showBadge'] && '' !== $badge ) {
			$html .= '<p class="rooster-lms-plan__badge">' . Ui::badge( $badge, self::badge_variant( (string) $card['badge_key'] ) ) . '</p>';
		}
		$html .= '<h' . $level . ' class="rooster-lms-plan__title">' . esc_html( (string) $card['title'] ) . '</h' . $level . '>';
		if ( $a['showSubtitle'] && '' !== (string) $card['short'] ) {
			$html .= '<p class="rooster-lms-plan__short">' . esc_html( (string) $card['short'] ) . '</p>';
		}
		$html .= '</div>';
		if ( $a['showPrice'] && '' !== (string) $card['price_html'] ) {
			$amount = $a['showTaxNote'] ? (string) $card['price_html'] : self::without_tax_note( (string) $card['price_html'] );
			$was    = null !== $offer && ! $hide && $a['showComparePrice'] && '' !== (string) ( $offer['was_html'] ?? '' ) ? self::without_tax_note( (string) $offer['was_html'] ) : '';
			if ( '' !== $was && self::plain( $was ) === self::plain( $amount ) ) {
				$was = '';
			}
			$html .= '<p class="rooster-lms-plan__price">';
			if ( '' !== $was ) {
				$html .= '<span class="screen-reader-text">' . esc_html(
					sprintf(
						/* translators: 1: the earlier (compare-at) price, 2: the price now. */
						__( 'Was %1$s, now %2$s', 'rooster-lms' ),
						self::plain( $was ),
						self::plain( $amount )
					)
				) . '</span><del class="rooster-lms-plan__was" aria-hidden="true">' . wp_kses_post( $was ) . '</del> <span class="rooster-lms-plan__amount" aria-hidden="true">' . wp_kses_post( $amount ) . '</span>';
			} else {
				$html .= '<span class="rooster-lms-plan__amount">' . wp_kses_post( $amount ) . '</span>';
			}
			if ( $a['showPeriod'] && '' !== (string) $card['period'] ) {
				$html .= ' <span class="rooster-lms-plan__period">' . esc_html( (string) $card['period'] ) . '</span>';
			}
			$html .= '</p>';
		}
		$ends = null !== $offer ? (int) ( $offer['ends_ts'] ?? 0 ) : 0;
		if ( $a['showOfferEnds'] && ! $over && $ends > $now ) {
			$html .= '<p class="rooster-lms-plan__offer-ends"><time datetime="' . esc_attr( gmdate( 'Y-m-d\TH:i:s\Z', $ends ) ) . '">' . esc_html( PlanOffer::ends_text( $ends ) ) . '</time></p>';
		}
		if ( $a['showSeats'] && '' !== (string) $card['seats'] ) {
			$html .= '<p class="rooster-lms-plan__seats">' . esc_html( (string) $card['seats'] ) . '</p>';
		}
		if ( $a['showFeatures'] && array() !== $card['features'] ) {
			$html .= '<ul class="rooster-lms-plan__features">';
			foreach ( (array) $card['features'] as $feature ) {
				$html .= '<li>' . esc_html( (string) $feature ) . '</li>';
			}
			$html .= '</ul>';
		}
		if ( $a['showCta'] && '' !== (string) $card['cta_url'] ) {
			$html .= '<p class="rooster-lms-plan__cta">' . Ui::button(
				(string) $card['cta_label'],
				$featured ? 'primary' : 'outline',
				array(
					'href'      => (string) $card['cta_url'],
					'block'     => true,
					'data-cta'  => (string) $card['cta'],
					'data-plan' => (string) $card['id'],
				)
			) . '</p>';
		}
		return $html . '</li>';
	}

	private static function badge_variant( string $key ): string {
		return match ( $key ) {
			'popular' => 'primary solid',
			'special' => 'destructive solid',
			default => 'success solid',
		};
	}

	public static function without_tax_note( string $html ): string {
		return trim( (string) preg_replace( '#\s*<small class="(?:woocommerce-price-suffix|tax_label)">.*?</small>#s', '', $html ) );
	}

	private static function plain( string $html ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) ) );
	}
}
