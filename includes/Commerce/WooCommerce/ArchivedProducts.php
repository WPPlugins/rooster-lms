<?php

namespace RoosterLMS\Commerce\WooCommerce;

use RoosterLMS\Commerce\OfferState;
use RoosterLMS\Commerce\OfferTarget;
use RoosterLMS\Content\CatalogueVisibility;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Routing\ListingGuard;

defined( 'ABSPATH' ) || exit;

final class ArchivedProducts {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_filter( 'posts_where', array( self::class, 'posts_where' ), 10, 2 );
		add_filter( 'woocommerce_is_purchasable', array( self::class, 'purchasable' ), 10, 2 );
	}

	public static function posts_where( $where, $query = null ) {
		if ( ! is_string( $where ) || ! $query instanceof \WP_Query || ! self::applies( $query ) ) {
			return $where;
		}
		global $wpdb;
		return $where . Db::prepared( self::hidden_sql( $wpdb->posts ) );
	}

	public static function hidden_sql( string $posts ): SqlPart {
		$targets = array( OfferTarget::COURSE->value, OfferTarget::SECTIONS->value, OfferTarget::LESSON->value );
		return SqlPart::of(
			' AND %i.ID NOT IN ( SELECT rlao.product_id FROM %i rlao JOIN %i rlac ON rlac.id = rlao.target_id AND rlac.state = %d WHERE rlao.state = %d AND rlao.target_type IN ( %d, %d, %d )'
			. ' AND NOT EXISTS ( SELECT 1 FROM %i rlao2 LEFT JOIN %i rlac2 ON rlac2.id = rlao2.target_id AND rlao2.target_type IN ( %d, %d, %d ) WHERE rlao2.product_id = rlao.product_id AND rlao2.state = %d AND ( rlac2.id IS NULL OR rlac2.state <> %d ) ) )',
			array_merge(
				array( $posts, Db::table( 'offers' ), Db::table( 'courses' ), ObjectState::ARCHIVED->value, OfferState::ACTIVE->value ),
				$targets,
				array( Db::table( 'offers' ), Db::table( 'courses' ) ),
				$targets,
				array( OfferState::ACTIVE->value, ObjectState::ARCHIVED->value )
			)
		)->add( SqlPart::of( " AND %s <> ''", 'v' . wp_cache_get_last_changed( CatalogueVisibility::VISIBILITY_GROUP ) ) );
	}

	private static function applies( \WP_Query $query ): bool {
		if ( ( is_admin() && ! wp_doing_ajax() ) || ListingGuard::in_background() || $query->get( 'suppress_filters' ) || $query->is_singular() ) {
			return false;
		}
		if ( \RoosterLMS\Core\Migrator::installed_version() <= 0 ) {
			return false;
		}
		$types = array_filter( (array) $query->get( 'post_type' ), static fn( $t ): bool => is_string( $t ) && '' !== $t );
		if ( in_array( 'product', $types, true ) ) {
			return true;
		}
		return ( $query->is_search() && ( array() === $types || in_array( 'any', $types, true ) ) ) || $query->is_tax( array( 'product_cat', 'product_tag' ) );
	}

	public static function purchasable( $purchasable, $product = null ) {
		if ( true !== $purchasable || ! $product instanceof \WC_Product || ! is_singular( 'product' ) ) {
			return $purchasable;
		}
		$id = $product->get_parent_id() > 0 ? (int) $product->get_parent_id() : (int) $product->get_id();
		return ! self::sells_archived_only( $id );
	}

	public static function sells_archived_only( int $product_id ): bool {
		$active = array_values( array_filter( Lines::offers_for_products( array( $product_id ) )[ $product_id ] ?? array(), static fn( $o ): bool => OfferState::ACTIVE === $o->state ) );
		if ( array() === $active ) {
			return false;
		}
		$courses = array();
		foreach ( $active as $offer ) {
			if ( ! $offer->is_course_based() ) {
				return false;
			}
			$courses[] = $offer->target_id;
		}
		$found = Services::course_repo()->get_many( $courses );
		if ( count( $found ) !== count( array_unique( $courses ) ) ) {
			return false;
		}
		foreach ( $found as $course ) {
			if ( ! $course->is_archived() ) {
				return false;
			}
		}
		return true;
	}
}
