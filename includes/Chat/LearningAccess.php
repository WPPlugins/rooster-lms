<?php

namespace RoosterLMS\Chat;

use RoosterLMS\Commerce\Offer;
use RoosterLMS\Commerce\OfferTarget;
use RoosterLMS\Content\Course;
use RoosterLMS\Content\CourseVisibility;
use RoosterLMS\Content\EnrolPolicy;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Core\Clock;
use RoosterLMS\CourseInfo\ComingSoon;
use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;

defined( 'ABSPATH' ) || exit;

final class LearningAccess {

	public static function enrol( $map, $post_ids = array() ): array {
		$map      = is_array( $map ) ? $map : array();
		$post_ids = LearningFacts::ids( $post_ids );
		if ( array() === $post_ids ) {
			return $map;
		}
		try {
			$ids     = Services::course_repo()->ids_for_posts( $post_ids );
			$courses = Services::course_repo()->get_many( array_values( $ids ) );
			$now     = Clock::now();
			foreach ( $ids as $post_id => $course_id ) {
				$course = $courses[ $course_id ] ?? null;
				if ( null === $course ) {
					continue;
				}
				$map[ $post_id ] = self::enrol_line( $course, Services::posts()->permalink( $post_id ), $now );
			}
		} catch ( DomainError | DbError $e ) {
			unset( $e );
		}
		return $map;
	}

	public static function products( $map, $product_ids = array() ): array {
		$map         = is_array( $map ) ? $map : array();
		$product_ids = LearningFacts::ids( $product_ids );
		if ( array() === $product_ids ) {
			return $map;
		}
		try {
			$courses = array();
			foreach ( Services::offers()->for_products( $product_ids ) as $product_id => $offers ) {
				foreach ( $offers as $offer ) {
					if ( $offer->is_course_based() && $offer->target_id > 0 ) {
						$courses[ (int) $product_id ] = $offer->target_id;
						break;
					}
				}
			}
			if ( array() !== $courses ) {
				$posts = Services::posts()->for_objects( ObjectType::COURSE, array_values( $courses ) );
				foreach ( $courses as $product_id => $course_id ) {
					if ( ( $posts[ $course_id ] ?? 0 ) > 0 ) {
						$map[ $product_id ] = (int) $posts[ $course_id ];
					}
				}
			}
		} catch ( DomainError | DbError $e ) {
			unset( $e );
		}
		return $map;
	}

	public static function indexable( $post_ids ): array {
		$post_ids = LearningFacts::ids( $post_ids );
		if ( array() === $post_ids ) {
			return array();
		}
		try {
			$course_posts = Services::course_repo()->ids_for_posts( $post_ids );
			$unit_posts   = Services::unit_repo()->ids_for_posts( $post_ids );
			$course_ids   = array_values( $course_posts );
			$placements   = Services::curriculum_repo()->placements_for_units( array_values( $unit_posts ) );
			foreach ( $placements as $items ) {
				foreach ( $items as $item ) {
					$course_ids[] = $item->course_id;
				}
			}
			$courses = Services::course_repo()->get_many( $course_ids );
			$viewer  = Services::visibility()->viewer( 0 );
			$listed  = array();
			foreach ( $courses as $course ) {
				$listed[ $course->id ] = Services::visibility()->can_list_course( $viewer, $course );
			}
			$out = array();
			foreach ( $post_ids as $post_id ) {
				if ( isset( $course_posts[ $post_id ] ) ) {
					if ( ! empty( $listed[ $course_posts[ $post_id ] ] ) ) {
						$out[] = $post_id;
					}
					continue;
				}
				if ( isset( $unit_posts[ $post_id ] ) ) {
					foreach ( $placements[ $unit_posts[ $post_id ] ] ?? array() as $item ) {
						if ( ! empty( $listed[ $item->course_id ] ) ) {
							$out[] = $post_id;
							break;
						}
					}
					continue;
				}
				$out[] = $post_id;
			}
			return $out;
		} catch ( DomainError | DbError $e ) {
			unset( $e );
			return $post_ids;
		}
	}

	public static function enrol_line( Course $course, string $url, string $now ): array {
		$line = static fn( string $how, string $text, int $product = 0 ): array => array(
			'how'     => $how,
			'text'    => $text,
			'url'     => $url,
			'product' => $product,
		);
		if ( ! $course->is_active() ) {
			return $line( 'closed', __( 'Enrol: not available at the moment', 'rooster-lms' ) );
		}
		if ( CourseVisibility::PUBLIC !== $course->visibility ) {
			return $line( 'members', __( 'Enrol: members only (access is given by the organisation)', 'rooster-lms' ) );
		}
		if ( $course->is_coming_soon( $now ) && ! ComingSoon::enrolment_open( $course, $now ) ) {
			$text = null === $course->available_from
				? __( 'Enrol: coming soon', 'rooster-lms' )
				/* translators: %s: date. */
				: sprintf( __( 'Enrol: coming soon, opens on %s', 'rooster-lms' ), Format::date( $course->available_from ) );
			return $line( 'coming_soon', $text );
		}
		switch ( $course->enrol_policy ) {
			case EnrolPolicy::OPEN:
				if ( 0 === Services::capacity()->remaining( $course->id ) ) {
					return $line( 'closed', __( 'Enrol: no places left', 'rooster-lms' ) );
				}
				return $line( 'free', __( 'Enrol: free, sign in and enrol yourself', 'rooster-lms' ) );
			case EnrolPolicy::APPROVAL:
				return $line( 'members', __( 'Enrol: on request (approval needed)', 'rooster-lms' ) );
			case EnrolPolicy::EXTERNAL:
				$external = Services::external_courses()->get( $course->id );
				if ( null !== $external && '' !== $external->url ) {
					$text = null !== $external->price_minor && '' !== $external->currency
						/* translators: %s: price. */
						? sprintf( __( 'Enrol: %s on the provider\'s site', 'rooster-lms' ), self::minor_price( $external->sale_price_minor ?? $external->price_minor, $external->currency ) )
						: __( 'Enrol: on the provider\'s site', 'rooster-lms' );
					return array(
						'how'     => 'product',
						'text'    => $text,
						'url'     => $external->url,
						'product' => 0,
					);
				}
				return $line( 'closed', __( 'Enrol: offered by an external provider', 'rooster-lms' ) );
			case EnrolPolicy::PURCHASE:
				if ( 0 === Services::capacity()->remaining( $course->id ) ) {
					return $line( 'closed', __( 'Enrol: no places left', 'rooster-lms' ) );
				}
				$sale = self::cheapest_offer( $course->id );
				if ( null === $sale ) {
					return $line( 'closed', __( 'Enrol: not on sale at the moment', 'rooster-lms' ) );
				}
				list( $offer, $price, $product_id ) = $sale;
				if ( OfferTarget::COURSE === $offer->target_type ) {
					/* translators: %s: price. */
					return $line( 'product', sprintf( __( 'Enrol: %s', 'rooster-lms' ), $price ), $product_id );
				}
				/* translators: %s: price. */
				return $line( 'product', sprintf( __( 'Enrol: from %s (parts of the course are sold separately)', 'rooster-lms' ), $price ), $product_id );
			case EnrolPolicy::GRANTED:
			default:
				return $line( 'members', __( 'Enrol: members only (access is given by the organisation)', 'rooster-lms' ) );
		}
	}

	private static function cheapest_offer( int $course_id ): ?array {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return null;
		}
		$offers = Services::offers()->for_target( OfferTarget::COURSE, $course_id );
		foreach ( array( OfferTarget::SECTIONS, OfferTarget::LESSON ) as $target ) {
			$offers = array_merge( $offers, Services::offers()->for_target( $target, $course_id ) );
		}
		$best = null;
		foreach ( $offers as $offer ) {
			if ( ! Services::offers()->on_sale( $offer ) ) {
				continue;
			}
			$product = wc_get_product( $offer->variation_id > 0 ? $offer->variation_id : $offer->product_id );
			if ( ! $product instanceof \WC_Product || ! $product->is_purchasable() ) {
				continue;
			}
			$amount = (float) wc_get_price_to_display( $product );
			$rank   = array( OfferTarget::COURSE === $offer->target_type ? 0 : 1, $amount );
			if ( null === $best || $rank < $best[3] ) {
				$best = array( $offer, self::plain( wc_price( $amount ) ), $product->get_id(), $rank );
			}
		}
		return null === $best ? null : array( $best[0], $best[1], $best[2] );
	}

	private static function minor_price( int $minor, string $currency ): string {
		$amount = $minor / 100;
		if ( function_exists( 'wc_price' ) ) {
			return self::plain( wc_price( $amount, array( 'currency' => $currency ) ) );
		}
		return number_format_i18n( $amount, 2 ) . ' ' . $currency;
	}

	private static function plain( string $html ): string {
		$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( str_replace( "\u{a0}", ' ', $text ) );
	}
}
