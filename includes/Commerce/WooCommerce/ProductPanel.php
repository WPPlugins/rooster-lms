<?php

namespace RoosterLMS\Commerce\WooCommerce;

use RoosterLMS\Admin\Request as AdminRequest;
use RoosterLMS\Commerce\Offer;
use RoosterLMS\Commerce\OfferState;
use RoosterLMS\Commerce\OfferTarget;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Output;

defined( 'ABSPATH' ) || exit;

final class ProductPanel {

	public const TAB = 'rooster_lms';

	public const FIELD = 'rooster_lms_access';

	public const NONCE = 'rooster_lms_product_access';

	public const COURSE_LIMIT = 500;

	public const ERRORS = 'rooster_lms_product_access_errors_';

	public const AFTER_HOOK = 'rooster_lms_product_panel_after';

	public const TYPES = array( 'simple', 'variable' );

	public static function types(): array {
		$types = apply_filters( 'rooster_lms_sell_product_types', self::TYPES );
		$out   = array();
		foreach ( is_array( $types ) ? $types : array() as $type ) {
			$type = is_string( $type ) ? sanitize_key( $type ) : '';
			if ( '' !== $type && ! in_array( $type, $out, true ) ) {
				$out[] = $type;
			}
		}
		return array() === $out ? self::TYPES : $out;
	}

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_filter( 'woocommerce_product_data_tabs', array( self::class, 'tabs' ) );
		add_action( 'woocommerce_product_data_panels', array( self::class, 'panel' ) );
		add_action( 'woocommerce_process_product_meta', array( self::class, 'save' ), 30, 1 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	public static function enqueue( $hook_suffix ): void {
		if ( ! in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) || ! function_exists( 'rooster_admin_table_assets' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null !== $screen && 'product' === $screen->post_type ) {
			rooster_admin_table_assets( array( 'cards' ) );
		}
	}

	public static function tabs( $tabs ): array {
		$tabs              = is_array( $tabs ) ? $tabs : array();
		$tabs[ self::TAB ] = array(
			'label'    => __( 'Rooster LMS access', 'rooster-lms' ),
			'target'   => 'rooster_lms_access_data',
			'class'    => array_map( static fn( string $type ): string => 'show_if_' . $type, self::types() ),
			'priority' => 75,
		);
		return $tabs;
	}

	public static function panel(): void {
		$post_id = (int) get_the_ID();
		echo '<div id="rooster_lms_access_data" class="panel woocommerce_options_panel hidden">';
		echo wp_kses( self::html( $post_id ), Kses::admin() );
		echo '</div>';
	}

	public static function html( int $product_id ): string {
		$html   = '<div class="options_group rooster-lms-product-access" style="padding:0 12px">';
		$errors = $product_id > 0 ? get_transient( self::ERRORS . get_current_user_id() ) : false;
		if ( is_array( $errors ) && array() !== $errors ) {
			delete_transient( self::ERRORS . get_current_user_id() );
			foreach ( $errors as $error ) {
				$html .= '<div class="notice notice-error inline"><p>' . esc_html( (string) $error ) . '</p></div>';
			}
		}
		$html  .= wp_nonce_field( self::NONCE, self::FIELD . '_nonce', true, false );
		$html  .= '<p>' . esc_html__( 'Buyers of this product get these courses when the order is paid (Processing or Completed); a full refund or a cancellation ends the access.', 'rooster-lms' ) . '</p>';
		$offers = $product_id > 0 ? ( Lines::offers_for_products( array( $product_id ) )[ $product_id ] ?? array() ) : array();
		$names  = self::variation_names( $product_id );
		if ( array() !== $offers ) {
			$titles = Services::posts()->titles( ObjectType::COURSE, array_map( static fn( Offer $o ): int => $o->target_id, array_filter( $offers, static fn( Offer $o ): bool => $o->is_course_based() ) ), Switcher::current() );
			$rows   = '';
			foreach ( $offers as $offer ) {
				$rows .= self::row( $offer, $titles, $names );
			}
			$html .= DataTable::bare(
				array(
					new Column( 'gives', __( 'Gives', 'rooster-lms' ) ),
					new Column( 'for', __( 'For', 'rooster-lms' ) ),
					new Column( 'access', __( 'Access', 'rooster-lms' ) ),
					new Column( 'status', __( 'Status', 'rooster-lms' ) ),
					new Column( 'remove', __( 'Remove', 'rooster-lms' ) ),
				),
				$rows,
				'rooster-lms-product-access__offers',
				__( 'Courses this product gives', 'rooster-lms' ),
				array( 'cards' => true )
			);
		}
		$html .= self::add_row( $names );
		$more  = Output::capture(
			static function () use ( $product_id ): void {
				do_action( 'rooster_lms_product_panel_after', $product_id );
			}
		);
		if ( '' !== trim( $more ) ) {
			$html .= '<div class="rooster-lms-product-access__more">' . $more . '</div>';
		}
		return $html . '</div>';
	}

	private static function variation_names( int $product_id ): array {
		$product = $product_id > 0 ? wc_get_product( $product_id ) : null;
		if ( ! $product instanceof \WC_Product_Variable ) {
			return array();
		}
		$out = array();
		foreach ( $product->get_children() as $child ) {
			$variation = wc_get_product( (int) $child );
			if ( $variation instanceof \WC_Product ) {
				$out[ (int) $child ] = wp_strip_all_tags( $variation->get_formatted_name() );
			}
		}
		return $out;
	}

	private static function row( Offer $offer, array $titles, array $names ): string {
		$editable = null !== Services::offers()->handler( $offer->target_type, false );
		$course   = $titles[ $offer->target_id ] ?? null;
		if ( OfferTarget::PLAN === $offer->target_type ) {
			/* translators: %d: plan ID. */
			$gives = esc_html( sprintf( __( 'Plan #%d', 'rooster-lms' ), $offer->target_id ) );
		} elseif ( OfferTarget::ADMISSION === $offer->target_type ) {
			/* translators: %d: admission tier ID. */
			$gives = esc_html( sprintf( __( 'Admission tier #%d (Rooster LMS Pro)', 'rooster-lms' ), $offer->target_id ) );
		} else {
			$label = null === $course ? '#' . $offer->target_id : $course['title'];
			$link  = null !== $course && $course['post_id'] > 0 ? (string) get_edit_post_link( $course['post_id'], 'url' ) : '';
			$gives = '' !== $link ? '<a href="' . esc_url( $link ) . '">' . esc_html( $label ) . '</a>' : esc_html( $label );
			if ( OfferTarget::COURSE !== $offer->target_type ) {
				$gives .= ' <span class="description">(' . esc_html( OfferTarget::SECTIONS === $offer->target_type ? __( 'some sections, Rooster LMS Pro', 'rooster-lms' ) : __( 'one lesson, Rooster LMS Pro', 'rooster-lms' ) ) . ')</span>';
			}
		}
		$for  = 0 === $offer->variation_id ? __( 'Every variation', 'rooster-lms' ) : ( $names[ $offer->variation_id ] ?? '#' . $offer->variation_id );
		$days = null === $offer->access_days
			? __( 'No end', 'rooster-lms' )
			/* translators: %d: number of days. */
			: sprintf( _n( '%d day', '%d days', $offer->access_days, 'rooster-lms' ), $offer->access_days );
		$name = self::FIELD . '[offers][' . $offer->id . ']';
		if ( $editable ) {
			$state  = '<select name="' . esc_attr( $name . '[state]' ) . '">'
				. '<option value="1"' . selected( OfferState::ACTIVE === $offer->state, true, false ) . '>' . esc_html__( 'On sale', 'rooster-lms' ) . '</option>'
				. '<option value="2"' . selected( OfferState::PAUSED === $offer->state, true, false ) . '>' . esc_html__( 'Paused', 'rooster-lms' ) . '</option></select>';
			$remove = '<input type="checkbox" name="' . esc_attr( $name . '[remove]' ) . '" value="1" aria-label="' . esc_attr__( 'Remove this offer', 'rooster-lms' ) . '" />';
		} else {
			$state  = esc_html( OfferState::ACTIVE === $offer->state ? __( 'On sale', 'rooster-lms' ) : __( 'Paused', 'rooster-lms' ) );
			$remove = '<span class="description">' . esc_html__( 'Read only', 'rooster-lms' ) . '</span>';
		}
		if ( $offer->is_course_based() && true === \RoosterLMS\Domain\Services::course_repo()->get( $offer->target_id )?->is_archived() ) {
			$state .= ' <span class="description">' . esc_html__( 'Not on sale: the course is archived', 'rooster-lms' ) . '</span>';
		}
		return '<tr data-offer="' . esc_attr( (string) $offer->id ) . '"><td>' . $gives . '</td><td>' . esc_html( $for ) . '</td><td>' . esc_html( $days ) . '</td><td>' . $state . '</td><td>' . $remove . '</td></tr>';
	}

	private static function add_row( array $names ): string {
		$courses = Services::posts()->titles( ObjectType::COURSE, Services::course_repo()->active_ids( self::COURSE_LIMIT ), Switcher::current() );
		$options = '<option value="0">' . esc_html__( '— Choose a course —', 'rooster-lms' ) . '</option>';
		foreach ( $courses as $id => $entry ) {
			$options .= '<option value="' . esc_attr( (string) $id ) . '">' . esc_html( $entry['title'] ) . '</option>';
		}
		$html = '<p class="form-field"><label for="rooster_lms_access_course">' . esc_html__( 'Add a course', 'rooster-lms' ) . '</label>'
			. '<select id="rooster_lms_access_course" name="' . esc_attr( self::FIELD . '[add][course]' ) . '">' . $options . '</select></p>';
		if ( array() !== $names ) {
			$vars = '<option value="0">' . esc_html__( 'Every variation', 'rooster-lms' ) . '</option>';
			foreach ( $names as $id => $label ) {
				$vars .= '<option value="' . esc_attr( (string) $id ) . '">' . esc_html( $label ) . '</option>';
			}
			$html .= '<p class="form-field"><label for="rooster_lms_access_variation">' . esc_html__( 'For', 'rooster-lms' ) . '</label><select id="rooster_lms_access_variation" name="' . esc_attr( self::FIELD . '[add][variation]' ) . '">' . $vars . '</select></p>';
		}
		$html .= '<p class="form-field"><label for="rooster_lms_access_days">' . esc_html__( 'Access days', 'rooster-lms' ) . '</label>'
			. '<input type="number" min="1" max="36500" id="rooster_lms_access_days" name="' . esc_attr( self::FIELD . '[add][access_days]' ) . '" placeholder="' . esc_attr__( 'no end', 'rooster-lms' ) . '" /></p>';
		return $html . '<p class="description">' . esc_html__( 'One product (or variation) gives one course. The course is added when you update the product.', 'rooster-lms' ) . '</p>';
	}

	public static function save( $product_id ): void {
		$product_id = (int) $product_id;
		if ( $product_id <= 0 || ! AdminRequest::posted_nonce_valid( self::FIELD . '_nonce', self::NONCE ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_product', $product_id ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's product capability.
			return;
		}
		$errors = self::apply( $product_id, AdminRequest::posted_array( self::FIELD ), Actor::admin( get_current_user_id() ) );
		if ( array() !== $errors ) {
			set_transient( self::ERRORS . get_current_user_id(), $errors, 5 * MINUTE_IN_SECONDS );
		}
	}

	public static function apply( int $product_id, array $posted, Actor $actor ): array {
		$errors  = array();
		$courses = array();
		$own     = array();
		foreach ( Lines::offers_for_products( array( $product_id ) )[ $product_id ] ?? array() as $offer ) {
			$own[ $offer->id ] = $offer;
			if ( OfferTarget::COURSE === $offer->target_type ) {
				$courses[ $offer->target_id ] = true;
			}
		}
		foreach ( (array) ( $posted['offers'] ?? array() ) as $id => $row ) {
			$offer = $own[ (int) $id ] ?? null;
			if ( null === $offer || ! is_array( $row ) || null === Services::offers()->handler( $offer->target_type, false ) ) {
				continue;
			}
			try {
				if ( ! empty( $row['remove'] ) ) {
					Services::offers()->delete( $offer->id, $actor );
				} else {
					$state = OfferState::tryFrom( (int) ( $row['state'] ?? 0 ) );
					if ( null !== $state && $state !== $offer->state ) {
						Services::offers()->set_state( $offer->id, $state, $actor );
					}
				}
				if ( $offer->is_course_based() ) {
					$courses[ $offer->target_id ] = true;
				}
			} catch ( DomainError | DbError $e ) {
				$errors[] = self::error_text( $e );
			}
		}
		$add    = (array) ( $posted['add'] ?? array() );
		$course = (int) ( $add['course'] ?? 0 );
		if ( $course > 0 ) {
			$variation = (int) ( $add['variation'] ?? 0 );
			try {
				$product = wc_get_product( $product_id );
				if ( $product instanceof \WC_Product_Variable && $variation > 0 && ! in_array( $variation, array_map( 'intval', $product->get_children() ), true ) ) {
					DomainError::raise( \RoosterLMS\Domain\ErrorCode::INVALID, array( 'reason' => 'product' ) );
				}
				SellBox::assert_line_free( $product_id, $variation, OfferTarget::COURSE, $course );
				$days = trim( (string) ( $add['access_days'] ?? '' ) );
				Services::offers()->save( $product_id, $variation, OfferTarget::COURSE, $course, array( 'access_days' => '' === $days ? null : (int) $days ), $actor );
				$courses[ $course ] = true;
			} catch ( DomainError | DbError $e ) {
				$errors[] = self::error_text( $e );
			}
		}
		Lines::forget();
		foreach ( array_keys( $courses ) as $id ) {
			StockMirror::sync_course( $id );
		}
		return $errors;
	}

	private static function error_text( \Throwable $e ): string {
		$reason = $e instanceof DomainError ? 'error-' . (string) ( $e->data['reason'] ?? '' ) : 'error';
		if ( $e instanceof DomainError && \RoosterLMS\Domain\ErrorCode::FORBIDDEN === $e->error ) {
			$reason = 'error-forbidden';
		}
		$messages = SellBox::messages();
		return $messages[ $reason ] ?? $messages['error'];
	}
}
