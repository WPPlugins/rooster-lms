<?php

namespace RoosterLMS\Display;

use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Commerce\WooCommerce\BuyButton;
use RoosterLMS\Content\CatalogueRow;
use RoosterLMS\Content\Delivery;
use RoosterLMS\Content\EnrolPolicy;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\CourseInfo\ComingSoonFlag;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\I18n\Format;
use RoosterLMS\Persons\CourseTeachers;
use RoosterLMS\UI\CardImage;

defined( 'ABSPATH' ) || exit;

final class CourseRow {

	public static function picture( CatalogueRow $row, int $index, int $first ): string {
		$image = null === $row->thumbnail_id ? '' : CardImage::html( $row->thumbnail_id, 'medium', $index, $first );
		return '<div class="rooster-lms-card__media' . ( '' === $image ? ' is-empty' : '' ) . '"' . ( '' === $image ? ' data-state="empty"' : '' ) . ' aria-hidden="true">' . $image . '</div>';
	}

	public static function teachers( array $rows ): array {
		$out = array();
		foreach ( CourseTeachers::of_courses( array_map( static fn( CatalogueRow $r ): int => $r->course_id, $rows ) ) as $course_id => $persons ) {
			$names = array_values( array_filter( array_map( static fn( array $p ): string => (string) $p['name'], $persons ) ) );
			if ( array() !== $names ) {
				$out[ (int) $course_id ] = '<p class="rooster-lms-card__byline rooster-lms-card__teachers">' . esc_html( implode( wp_get_list_item_separator(), $names ) ) . '</p>';
			}
		}
		return $out;
	}

	public static function cells( array $rows ): array {
		$facts = CatalogueProspectus::facts( $rows );
		$out   = array();
		foreach ( $rows as $row ) {
			$f        = $facts[ $row->course_id ] ?? null;
			$delivery = null === $f ? Delivery::SELF_PACED : $f['delivery'];
			$length   = array();
			if ( $row->lessons > 0 ) {
				/* translators: %s: number of lessons. */
				$length[] = esc_html( sprintf( _n( '%s lesson', '%s lessons', $row->lessons, 'rooster-lms' ), Format::number( $row->lessons ) ) );
			}
			$long = CatalogueProspectus::length( $row, null === $f ? 0 : (int) $f['minutes'] );
			if ( '' !== $long ) {
				$length[] = esc_html( $long );
			}
			$out[ $row->course_id ] = '<p class="rooster-lms-card__meta-line rooster-lms-card__cells">'
				. '<span class="rooster-lms-card__delivery" data-delivery="' . esc_attr( $delivery->slug() ) . '">' . self::icon( $delivery ) . '<span>' . self::delivery( $delivery, null === $f ? '' : (string) $f['city'], null === $f ? null : $f['next'] ) . '</span></span>'
				. '<span class="rooster-lms-card__length">' . implode( esc_html( wp_get_list_item_separator() ), $length ) . '</span>'
				. '</p>';
		}
		return $out;
	}

	public static function facts( array $rows ): array {
		$ids = array_values( array_unique( array_map( static fn( CatalogueRow $r ): int => $r->course_id, $rows ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows(
			'SELECT id, certificate_tpl_id, length_minutes, coming_soon_flags FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
			array_merge( array( Db::table( 'courses' ) ), $ids )
		) as $r ) {
			$out[ (int) $r['id'] ] = array(
				'certificate' => null !== ( $r['certificate_tpl_id'] ?? null ),
				'minutes'     => (int) ( $r['length_minutes'] ?? 0 ),
				'pre_order'   => 0 !== ( (int) ( $r['coming_soon_flags'] ?? 0 ) & ComingSoonFlag::PRE_ORDER->value ),
			);
		}
		return $out;
	}

	public static function categories_from( array $rows, string $branch, string $lang, string $fallback ): array {
		$ids    = array_values( array_unique( array_map( static fn( CatalogueRow $r ): int => $r->course_id, $rows ) ) );
		$branch = trim( $branch );
		if ( array() === $ids || '' === $branch ) {
			return array();
		}
		global $wpdb;
		$at         = ctype_digit( $branch )
			? SqlPart::of( 'p.ancestor_id = %d', (int) $branch )
			: SqlPart::of( 'p.ancestor_id IN ( SELECT bct.category_id FROM %i bct JOIN %i bt ON bt.term_id = bct.term_id WHERE bt.slug = %s )', Db::table( 'category_terms' ), $wpdb->terms, sanitize_title( $branch ) );
		$rows_found = Db::rows(
			SqlPart::of(
				'SELECT co.object_id AS course_id, t.name FROM %i co
					JOIN %i k ON k.id = co.category_id AND k.state = 1 AND k.taxonomy = %d
					JOIN %i p ON p.descendant_id = k.id AND p.depth > 0 AND ',
				Db::table( 'category_objects' ),
				Db::table( 'categories' ),
				CategoryTaxonomy::COURSE->value,
				Db::table( 'category_paths' )
			)->add( $at )->add(
				SqlPart::of(
					' JOIN %i ct ON ct.category_id = k.id JOIN %i t ON t.term_id = ct.term_id
					WHERE co.object_type = %d AND co.object_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')
					ORDER BY co.object_id, k.depth DESC, k.tree_rank, k.id, ct.lang = %s DESC, ct.lang = %s DESC, ct.term_id',
					array_merge( array( Db::table( 'category_terms' ), $wpdb->terms, ObjectType::COURSE->value ), $ids, array( $lang, $fallback ) )
				)
			)
		);

		$out = array();
		foreach ( $rows_found as $r ) {
			$id = (int) $r['course_id'];
			if ( ! isset( $out[ $id ] ) ) {
				$out[ $id ] = wp_specialchars_decode( (string) $r['name'], ENT_QUOTES );
			}
		}
		return $out;
	}

	public static function end_line( CatalogueRow $row, ?array $facts ): string {
		$parts  = array();
		$length = CatalogueProspectus::length( $row, null === $facts ? 0 : $facts['minutes'] );
		if ( '' !== $length ) {
			$parts[] = esc_html( $length );
		}
		$parts[] = null !== $facts && $facts['certificate'] ? esc_html__( 'Certificate', 'rooster-lms' ) : esc_html__( 'No certificate', 'rooster-lms' );
		return implode( ' · ', $parts );
	}

	public static function action( CatalogueRow $row, ?array $facts, array $prices, bool $enrolled ): string {
		$buy = '' === ( $prices[ $row->course_id ] ?? '' ) ? '' : self::buy_url( $row->offer_product );
		if ( $enrolled ) {
			$kind  = 'continue';
			$label = __( 'Continue', 'rooster-lms' );
			$url   = $row->url;
		} elseif ( $row->upcoming && null !== $facts && $facts['pre_order'] ) {
			$kind  = 'pre-order';
			$label = __( 'Pre-order', 'rooster-lms' );
			$url   = '' !== $buy ? $buy : $row->url;
		} elseif ( $row->upcoming ) {
			$kind  = 'view';
			$label = __( 'View course', 'rooster-lms' );
			$url   = $row->url;
		} elseif ( '' !== $buy ) {
			$kind  = 'buy';
			$label = __( 'Buy now', 'rooster-lms' );
			$url   = $buy;
		} elseif ( EnrolPolicy::OPEN === EnrolPolicy::tryFrom( $row->enrol_policy ) ) {
			$kind  = 'start';
			$label = __( 'Start now', 'rooster-lms' );
			$url   = $row->url;
		} else {
			$kind  = 'view';
			$label = __( 'View course', 'rooster-lms' );
			$url   = $row->url;
		}
		return '<a class="rooster-lms-card__start is-' . esc_attr( $kind ) . '" href="' . esc_url( $url ) . '"' . ( $url !== $row->url ? ' rel="nofollow"' : '' ) . '>' . esc_html( $label ) . '</a>';
	}

	private static function buy_url( int $product_id ): string {
		if ( $product_id <= 0 || ! function_exists( 'wc_get_product' ) || ! class_exists( BuyButton::class ) ) {
			return '';
		}
		$product = wc_get_product( $product_id );
		return $product instanceof \WC_Product && $product->is_purchasable() ? BuyButton::buy_url( $product ) : '';
	}

	private static function delivery( Delivery $delivery, string $city, ?array $next ): string {
		$start = null === $next || Delivery::SELF_PACED === $delivery ? false : strtotime( $next[0] . ' UTC' );
		$day   = false === $start ? '' : '<time datetime="' . esc_attr( gmdate( 'c', $start ) ) . '">' . esc_html( (string) wp_date( 'j M', $start ) ) . '</time>';
		return match ( $delivery ) {
			Delivery::ONLINE => '' !== $day
				/* translators: A course's delivery in its row: %s: the day of its next live class («3 Dec»). */
				? sprintf( esc_html__( 'Online, live %s', 'rooster-lms' ), $day )
				: esc_html__( 'Online, live', 'rooster-lms' ),
			Delivery::IN_PERSON => match ( true ) {
				'' !== $city && '' !== $day => esc_html( $city ) . esc_html( wp_get_list_item_separator() ) . $day,
				'' !== $city => esc_html( $city ),
				/* translators: %s: city. */
				'' !== $day => sprintf( esc_html__( 'In person, %s', 'rooster-lms' ), $day ),
				default => esc_html__( 'In person', 'rooster-lms' ),
			},
			/* translators: %s: city. */
			Delivery::HYBRID => '' !== $city ? sprintf( esc_html__( 'Hybrid, %s', 'rooster-lms' ), esc_html( $city ) ) : esc_html__( 'Hybrid', 'rooster-lms' ),
			default => esc_html__( 'Online, own pace', 'rooster-lms' ),
		};
	}

	private static function icon( Delivery $delivery ): string {
		if ( ! function_exists( 'rooster_icon' ) || ! \RoosterLMS\UI\Theme::declares( 'C11' ) ) {
			return '';
		}
		$slug = 'monitor';
		if ( Delivery::IN_PERSON === $delivery || Delivery::HYBRID === $delivery ) {
			$slug = function_exists( 'rooster_has_icon' ) && rooster_has_icon( 'door-open' ) ? 'door-open' : 'map-pin';
		}
		$icon = (string) rooster_icon(
			$slug,
			array(
				'width'  => 24,
				'height' => 24,
			)
		);
		return '' === $icon ? '' : '<span class="rooster-lms-card__delivery-icon" aria-hidden="true">' . $icon . '</span>';
	}
}
