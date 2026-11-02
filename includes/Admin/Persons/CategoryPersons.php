<?php

namespace RoosterLMS\Admin\Persons;

use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\Notices;
use RoosterLMS\Admin\Request;
use RoosterLMS\Categories\CategorySync;
use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Domain\Services;
use RoosterLMS\Persons\PersonTarget;
use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class CategoryPersons {

	private static string $notice = '';

	public static function register(): void {
		foreach ( CategoryTaxonomy::cases() as $taxonomy ) {
			add_action( $taxonomy->taxonomy() . '_edit_form_fields', array( self::class, 'render' ), 20, 2 );
			add_action( 'saved_' . $taxonomy->taxonomy(), array( self::class, 'save' ), 20, 3 );
		}
		add_filter( 'redirect_term_location', array( self::class, 'redirect_location' ), 11, 2 );
	}

	public static function render( $term, $taxonomy = '' ): void {
		if ( ! $term instanceof \WP_Term || null === CategoryTaxonomy::from_taxonomy( is_string( $taxonomy ) ? $taxonomy : '' ) || ! current_user_can( PersonsPage::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- PE meta capability (Persons\PersonCaps).
			return;
		}
		$category = Services::category_repo()->for_term( (int) $term->term_id );
		if ( null === $category || ! $category->is_active() ) {
			return;
		}
		printf(
			'<tr class="form-field rooster-lms-term-field-persons" id="rooster-lms-category-persons"><th scope="row">%1$s</th><td>%2$s</td></tr>',
			esc_html__( 'Persons of this category', 'rooster-lms' ),
			wp_kses( '<div class="rooster-lms rooster-lms-category-persons">' . TargetPersons::part( PersonTarget::CATEGORY, $category->id, __( 'Persons shown on this category\'s pages (the Persons block; a block can include the subcategories\' persons), in this order. Showing a person gives them no rights.', 'rooster-lms' ) ) . '</div>', Kses::admin() )
		);
	}

	public static function save( $term_id, $tt_id = 0, $update = false ): void {
		unset( $tt_id );
		$term_id = (int) $term_id;
		if ( $term_id <= 0 || ! $update || CategorySync::is_mirroring() ) {
			return;
		}
		if ( ! Request::posted_nonce_valid( '_wpnonce', 'update-tag_' . $term_id ) ) {
			return;
		}
		$category = Services::category_repo()->for_term( $term_id );
		if ( null === $category || ! $category->is_active() ) {
			return;
		}
		$key = TargetPersons::save( PersonTarget::CATEGORY, $category->id, AdminPost::actor() );
		if ( null !== $key && 'tile_saved' !== $key ) {
			self::$notice = $key;
		}
	}

	public static function redirect_location( $location, $tax = null ) {
		unset( $tax );
		if ( ! is_string( $location ) || '' === self::$notice ) {
			return $location;
		}
		$key          = self::$notice;
		self::$notice = '';
		return null !== \RoosterLMS\Domain\ErrorCode::tryFrom( $key ) ? Notices::url( $location, $key ) : PersonsNotice::url( $location, $key );
	}

	public static function notice(): string {
		return self::$notice;
	}
}
