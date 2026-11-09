<?php

namespace RoosterLMS\Commerce\WooCommerce;

use RoosterLMS\Admin\Request as AdminRequest;
use RoosterLMS\Commerce\Offer;
use RoosterLMS\Commerce\OfferState;
use RoosterLMS\Commerce\OfferTarget;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Output;

defined( 'ABSPATH' ) || exit;

final class SellBox {

	public const ACTION = 'rooster_lms_sell';

	public const NONCE = 'rooster_lms_sell';

	public const NOTICE_VAR = 'rl_sell';

	public const BOX = 'rooster-lms-sell';

	public const SCRIPT = 'rooster-lms-sell';

	public const PRODUCT_LIMIT = 200;

	public const AFTER_HOOK = 'rooster_lms_sell_box_after';

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'add_meta_boxes_' . PostTypes::COURSE, array( $this, 'add' ), 20, 0 );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	public static function enqueue( $hook_suffix ): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) && null !== $screen && PostTypes::COURSE === $screen->post_type ) {
			wp_enqueue_script( self::SCRIPT, plugins_url( 'assets/admin/sell.js', ROOSTER_LMS_FILE ), array(), ROOSTER_LMS_VERSION, true );
		}
	}

	public function add(): void {
		if ( ! current_user_can( 'edit_products' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's product capability.
			return;
		}
		add_meta_box( self::BOX, __( 'Sell', 'rooster-lms' ), array( $this, 'render' ), PostTypes::COURSE, 'normal', 'default' );
	}

	public function render( $post ): void {
		$post_id   = $post instanceof \WP_Post ? (int) $post->ID : 0;
		$course_id = $post_id > 0 ? Services::course_repo()->id_for_post( $post_id ) : 0;
		if ( $course_id <= 0 ) {
			echo '<p>' . esc_html__( 'Save the course first; then you can sell it.', 'rooster-lms' ) . '</p>';
			return;
		}
		echo wp_kses( self::html( $course_id, $post_id ), Kses::admin() );
	}

	public static function html( int $course_id, int $post_id ): string {
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course ) {
			return '';
		}
		$html  = '<div class="rooster-lms-admin rooster-lms-sell" data-rl-sell data-rl-sell-url="' . esc_url( admin_url( 'admin-post.php' ) ) . '"'
			. ' data-rl-sell-action="' . esc_attr( self::ACTION ) . '" data-rl-sell-nonce="' . esc_attr( wp_create_nonce( self::NONCE ) ) . '"'
			. ' data-rl-sell-course="' . esc_attr( (string) $course_id ) . '" data-rl-sell-post="' . esc_attr( (string) $post_id ) . '">';
		$html .= self::notice_html();
		if ( \RoosterLMS\Content\EnrolPolicy::PURCHASE !== $course->enrol_policy ) {
			$html .= '<p class="description">' . esc_html__( 'Learners see the Buy button when the course\'s enrolment is "Purchase" (Settings above). Buyers get the course whatever the enrolment setting.', 'rooster-lms' ) . '</p>';
		}
		$remaining = Services::capacity()->remaining( $course_id );
		if ( null !== $remaining ) {
			/* translators: %d: number of places. */
			$html .= '<p>' . esc_html( sprintf( _n( '%d place left: the products\' stock follows it.', '%d places left: the products\' stock follows them.', $remaining, 'rooster-lms' ), $remaining ) ) . '</p>';
		}
		$html .= self::offers_html( $course_id );
		$html .= self::create_html( $course_id );
		$html .= self::link_html();
		$more  = Output::capture(
			static function () use ( $course_id, $post_id ): void {
				do_action( 'rooster_lms_sell_box_after', $course_id, $post_id );
			}
		);
		if ( '' !== trim( $more ) ) {
			$html .= '<div class="rooster-lms-sell__more">' . $more . '</div>';
		}
		return $html . '</div>';
	}

	private static function notice_html(): string {
		$key = AdminRequest::key( self::NOTICE_VAR );
		if ( '' === $key ) {
			return '';
		}
		$messages = self::messages();
		$text     = $messages[ $key ] ?? $messages['error'];
		$type     = isset( $messages[ $key ] ) && ! str_starts_with( $key, 'error' ) ? 'success' : 'error';
		return '<div class="notice notice-' . esc_attr( $type ) . ' inline"><p>' . esc_html( $text ) . '</p></div>';
	}

	public static function messages(): array {
		return array(
			'created'            => __( 'The product was created and sells this course.', 'rooster-lms' ),
			'linked'             => __( 'The product now sells this course.', 'rooster-lms' ),
			'paused'             => __( 'The offer is paused: the product no longer gives the course.', 'rooster-lms' ),
			'resumed'            => __( 'The offer is on sale again.', 'rooster-lms' ),
			'deleted'            => __( 'The offer was removed. The product itself is unchanged.', 'rooster-lms' ),
			'error'              => __( 'That did not work. Please check the values and try again.', 'rooster-lms' ),
			'error-price'        => __( 'Enter a price of 0 or more.', 'rooster-lms' ),
			'error-product'      => __( 'Choose a product (or one of its variations).', 'rooster-lms' ),
			'error-product_line' => __( 'That product already gives another course. One product sells one course; bundles need Rooster LMS Pro.', 'rooster-lms' ),
			'error-sold'         => __( 'This offer has sales: pause it instead of removing it.', 'rooster-lms' ),
			'error-access_days'  => __( 'Access days must be between 1 and 36500, or empty for no limit.', 'rooster-lms' ),
			'error-forbidden'    => __( 'Sorry, you are not allowed to do that.', 'rooster-lms' ),
			'error-woocommerce'  => __( 'WooCommerce could not save the product.', 'rooster-lms' ),
			'error-target'       => __( 'This kind of offer needs Rooster LMS Pro.', 'rooster-lms' ),
			'error-not_found'    => __( 'The offer no longer exists.', 'rooster-lms' ),
		);
	}

	private static function offers_html( int $course_id ): string {
		$offers = array_merge(
			Services::offers()->for_target( OfferTarget::COURSE, $course_id ),
			Services::offers()->for_target( OfferTarget::SECTIONS, $course_id ),
			Services::offers()->for_target( OfferTarget::LESSON, $course_id )
		);
		if ( array() === $offers ) {
			return '<p>' . esc_html__( 'This course is not sold yet.', 'rooster-lms' ) . '</p>';
		}
		$rows = '';
		foreach ( $offers as $offer ) {
			$rows .= self::offer_row( $offer );
		}
		return \RoosterLMS\UI\DataTable::bare(
			array(
				__( 'Product', 'rooster-lms' ),
				__( 'Gives', 'rooster-lms' ),
				__( 'Price', 'rooster-lms' ),
				__( 'Stock', 'rooster-lms' ),
				__( 'Access', 'rooster-lms' ),
				__( 'Status', 'rooster-lms' ),
				new \RoosterLMS\UI\Column( 'actions', __( 'Actions', 'rooster-lms' ), sr_only: true ),
			),
			$rows,
			'rooster-lms-sell__offers',
			__( 'Products that sell this course', 'rooster-lms' )
		);
	}

	private static function offer_row( Offer $offer ): string {
		$product  = wc_get_product( $offer->variation_id > 0 ? $offer->variation_id : $offer->product_id );
		$name     = $product instanceof \WC_Product ? $product->get_formatted_name() : sprintf( /* translators: %d: product ID. */ __( 'Missing product #%d', 'rooster-lms' ), $offer->product_id );
		$link     = get_edit_post_link( $offer->product_id, 'url' );
		$editable = null !== Services::offers()->handler( $offer->target_type, false );
		$gives    = match ( $offer->target_type ) {
			OfferTarget::COURSE    => __( 'The whole course', 'rooster-lms' ),
			OfferTarget::SECTIONS  => __( 'Some sections (Rooster LMS Pro)', 'rooster-lms' ),
			OfferTarget::LESSON    => __( 'One lesson (Rooster LMS Pro)', 'rooster-lms' ),
			OfferTarget::PLAN      => __( 'A plan (Rooster LMS Pro)', 'rooster-lms' ),
			OfferTarget::ADMISSION => __( 'An admission tier (Rooster LMS Pro)', 'rooster-lms' ),
		};
		$stock = $product instanceof \WC_Product && $product->get_manage_stock() ? (string) (int) $product->get_stock_quantity() : '—';
		$days  = null === $offer->access_days
			? __( 'No end', 'rooster-lms' )
			/* translators: %d: number of days. */
			: sprintf( _n( '%d day', '%d days', $offer->access_days, 'rooster-lms' ), $offer->access_days );
		$state = OfferState::ACTIVE === $offer->state ? __( 'On sale', 'rooster-lms' ) : __( 'Paused', 'rooster-lms' );
		if ( $offer->is_course_based() && true === \RoosterLMS\Domain\Services::course_repo()->get( $offer->target_id )?->is_archived() ) {
			$state = __( 'Not on sale: the course is archived', 'rooster-lms' );
		}
		$acts  = '';
		if ( $editable ) {
			$acts .= \RoosterLMS\UI\Ui::button(
				OfferState::ACTIVE === $offer->state ? __( 'Pause', 'rooster-lms' ) : __( 'Resume', 'rooster-lms' ),
				'secondary',
				array(
					'size'               => 'sm',
					'data-rl-sell-op'    => 'state',
					'data-rl-sell-offer' => (string) $offer->id,
					'data-rl-sell-value' => OfferState::ACTIVE === $offer->state ? 'paused' : 'active',
				)
			) . ' ';
			$acts .= \RoosterLMS\UI\Ui::button(
				__( 'Remove', 'rooster-lms' ),
				'dim',
				array(
					'size'                 => 'sm',
					'class'                => 'rooster-lms-button--destructive',
					'data-rl-sell-op'      => 'delete',
					'data-rl-sell-offer'   => (string) $offer->id,
					'data-rl-sell-confirm' => __( 'Remove this offer? The product stays; it simply stops giving the course.', 'rooster-lms' ),
				)
			);
		} else {
			$acts = '<span class="description">' . esc_html__( 'Read only', 'rooster-lms' ) . '</span>';
		}
		return sprintf(
			'<tr data-offer="%1$d"><td>%2$s</td><td>%3$s</td><td>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td></tr>',
			$offer->id,
			'' !== (string) $link ? '<a href="' . esc_url( (string) $link ) . '">' . esc_html( wp_strip_all_tags( $name ) ) . '</a>' : esc_html( wp_strip_all_tags( $name ) ),
			esc_html( $gives ),
			$product instanceof \WC_Product ? wp_kses_post( $product->get_price_html() ) : '—',
			esc_html( $stock ),
			esc_html( $days ),
			esc_html( $state ),
			$acts
		);
	}

	private static function create_html( int $course_id ): string {
		$title   = (string) ( Services::posts()->titles( ObjectType::COURSE, array( $course_id ), Switcher::current() )[ $course_id ]['title'] ?? '' );
		$classes = function_exists( 'wc_get_product_tax_class_options' ) ? wc_get_product_tax_class_options() : array( '' => __( 'Standard', 'rooster-lms' ) );
		$options = '';
		foreach ( $classes as $slug => $label ) {
			$options .= '<option value="' . esc_attr( (string) $slug ) . '">' . esc_html( (string) $label ) . '</option>';
		}
		$can  = current_user_can( 'publish_products' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's product capability.
		$html = '<h4>' . esc_html__( 'Create product', 'rooster-lms' ) . '</h4>';
		if ( ! $can ) {
			return $html . '<p class="description">' . esc_html__( 'Creating products needs the right to publish products.', 'rooster-lms' ) . '</p>';
		}
		return $html . '<p class="rooster-lms-sell__fields">'
			. '<label>' . esc_html__( 'Name', 'rooster-lms' ) . ' <input type="text" class="regular-text" data-rl-sell-field="name" value="' . esc_attr( $title ) . '" /></label> '
			/* translators: %s: currency symbol. */
			. '<label>' . esc_html( sprintf( __( 'Price (%s)', 'rooster-lms' ), html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES ) ) ) . ' <input type="text" inputmode="decimal" size="8" data-rl-sell-field="price" /></label> '
			. '<label>' . esc_html__( 'Tax class', 'rooster-lms' ) . ' <select data-rl-sell-field="tax_class">' . $options . '</select></label> '
			. '<label>' . esc_html__( 'Access days', 'rooster-lms' ) . ' <input type="number" min="1" max="36500" size="6" data-rl-sell-field="access_days" placeholder="' . esc_attr__( 'no end', 'rooster-lms' ) . '" /></label> '
			. \RoosterLMS\UI\Ui::button( __( 'Create product', 'rooster-lms' ), 'primary', array( 'data-rl-sell-op' => 'create' ) )
			. '</p><p class="description">' . esc_html__( 'A virtual product named after the course; its stock follows the remaining places when the course has a capacity. Prices are entered as your shop enters prices (with or without tax).', 'rooster-lms' ) . '</p>';
	}

	private static function link_html(): string {
		$options = '';
		foreach ( self::product_choices() as $value => $label ) {
			$options .= '<option value="' . esc_attr( $value ) . '">' . esc_html( $label ) . '</option>';
		}
		return '<h4>' . esc_html__( 'Link existing product', 'rooster-lms' ) . '</h4><p class="rooster-lms-sell__fields">'
			. '<label>' . esc_html__( 'Product', 'rooster-lms' ) . ' <select data-rl-sell-field="line"><option value="">' . esc_html__( '— Choose —', 'rooster-lms' ) . '</option>' . $options . '</select></label> '
			. '<label>' . esc_html__( 'Access days', 'rooster-lms' ) . ' <input type="number" min="1" max="36500" size="6" data-rl-sell-field="access_days" placeholder="' . esc_attr__( 'no end', 'rooster-lms' ) . '" /></label> '
			. \RoosterLMS\UI\Ui::button( __( 'Link product', 'rooster-lms' ), 'secondary', array( 'data-rl-sell-op' => 'link' ) ) . '</p>';
	}

	public static function product_choices(): array {
		$products = wc_get_products(
			array(
				'type'    => ProductPanel::types(),
				'status'  => array( 'publish', 'private', 'draft' ),
				'limit'   => self::PRODUCT_LIMIT,
				'orderby' => 'date',
				'order'   => 'DESC',
			)
		);
		$out      = array();
		$parents  = array();
		foreach ( is_array( $products ) ? $products : array() as $product ) {
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}
			$out[ $product->get_id() . ':0' ] = wp_strip_all_tags( $product->get_formatted_name() );
			if ( $product instanceof \WC_Product_Variable ) {
				$parents[] = (int) $product->get_id();
			}
		}
		if ( array() === $parents ) {
			return $out;
		}
		$children   = array();
		$variations = wc_get_products(
			array(
				'type'   => 'variation',
				'parent' => $parents,
				'status' => array( 'publish', 'private' ),
				'limit'  => -1,
			)
		);
		foreach ( is_array( $variations ) ? $variations : array() as $variation ) {
			if ( $variation instanceof \WC_Product ) {
				$children[ (int) $variation->get_parent_id() ][ $variation->get_parent_id() . ':' . $variation->get_id() ] = '— ' . wp_strip_all_tags( $variation->get_formatted_name() );
			}
		}
		$sorted = array();
		foreach ( $out as $value => $label ) {
			$sorted[ $value ] = $label;
			foreach ( $children[ (int) $value ] ?? array() as $child => $child_label ) {
				$sorted[ $child ] = $child_label;
			}
		}
		return $sorted;
	}

	public static function create_product( int $course_id, array $data, Actor $actor ): Offer {
		if ( ! user_can( $actor->user_id, 'publish_products' ) && ! $actor->is_trusted() ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's product capability.
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		Services::offers()->handler( OfferTarget::COURSE )->authorize( $course_id, $actor );
		$price = trim( str_replace( ',', '.', (string) ( $data['price'] ?? '' ) ) );
		if ( '' === $price || ! is_numeric( $price ) || (float) $price < 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'price' ) );
		}
		$name = trim( sanitize_text_field( (string) ( $data['name'] ?? '' ) ) );
		if ( '' === $name ) {
			$name = (string) ( Services::posts()->titles( ObjectType::COURSE, array( $course_id ) )[ $course_id ]['title'] ?? '' );
		}
		$tax_class = sanitize_title( (string) ( $data['tax_class'] ?? '' ) );
		$classes   = function_exists( 'wc_get_product_tax_class_options' ) ? array_keys( wc_get_product_tax_class_options() ) : array( '' );
		$tax_class = in_array( $tax_class, array_map( 'strval', $classes ), true ) ? $tax_class : '';
		$remaining = Services::capacity()->remaining( $course_id );
		$product   = new \WC_Product_Simple();
		$product->set_name( $name );
		$product->set_status( 'publish' );
		$product->set_virtual( true );
		$product->set_regular_price( wc_format_decimal( $price ) );
		$product->set_tax_status( 'taxable' );
		$product->set_tax_class( $tax_class );
		$product->set_sold_individually( true );
		if ( null !== $remaining ) {
			$product->set_manage_stock( true );
			$product->set_backorders( 'no' );
			$product->set_stock_quantity( $remaining );
		}
		$product_id = (int) $product->save();
		if ( $product_id <= 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'woocommerce' ) );
		}
		try {
			$offer = Services::offers()->save( $product_id, 0, OfferTarget::COURSE, $course_id, array( 'access_days' => self::days( $data ) ), $actor );
		} catch ( DomainError | DbError $e ) {
			$product->delete( true );
			throw $e;
		}
		Lines::forget();
		return $offer;
	}

	public static function link_product( int $course_id, int $product_id, int $variation_id, array $data, Actor $actor ): Offer {
		$product = $product_id > 0 ? wc_get_product( $product_id ) : null;
		if ( ! $product instanceof \WC_Product || ! $product->is_type( ProductPanel::types() ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'product' ) );
		}
		if ( $variation_id > 0 ) {
			$variation = wc_get_product( $variation_id );
			if ( ! $variation instanceof \WC_Product_Variation || (int) $variation->get_parent_id() !== $product_id ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'product' ) );
			}
		}
		if ( ! user_can( $actor->user_id, 'edit_product', $product_id ) && ! $actor->is_trusted() ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's product capability.
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		self::assert_line_free( $product_id, $variation_id, OfferTarget::COURSE, $course_id );
		$offer = Services::offers()->save( $product_id, $variation_id, OfferTarget::COURSE, $course_id, array( 'access_days' => self::days( $data ) ), $actor );
		Lines::forget();
		StockMirror::sync_course( $course_id );
		return $offer;
	}

	public static function assert_line_free( int $product_id, int $variation_id, OfferTarget $target, int $target_id ): void {
		Lines::forget();
		foreach ( Lines::offers_for_products( array( $product_id ) )[ $product_id ] ?? array() as $offer ) {
			if ( $offer->variation_id === $variation_id && ( $offer->target_type !== $target || $offer->target_id !== $target_id ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'product_line' ) );
			}
		}
	}

	private static function days( array $data ): ?int {
		$days = trim( (string) ( $data['access_days'] ?? '' ) );
		return '' === $days ? null : (int) $days;
	}

	public static function handle(): void {
		if ( ! AdminRequest::posted_nonce_valid( '_wpnonce', self::NONCE ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$course = AdminRequest::posted_int( 'course' );
		$home   = $course > 0 ? (int) ( Services::course_repo()->get( $course )?->home_post_id ?? 0 ) : 0;
		if ( $home <= 0 || ! current_user_can( 'edit_products' ) || ! current_user_can( 'edit_post', $home ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's product capability.
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$post = AdminRequest::posted_int( 'post' );
		$data = array();
		foreach ( array( 'name', 'price', 'tax_class', 'access_days', 'line', 'value' ) as $field ) {
			$data[ $field ] = AdminRequest::posted_text( $field );
		}
		$key = self::run( AdminRequest::posted_key( 'op' ), $course, AdminRequest::posted_int( 'offer' ), $data, Actor::admin( get_current_user_id() ) );
		$url = $post > 0 ? (string) get_edit_post_link( $post, 'url' ) : admin_url( 'edit.php?post_type=' . PostTypes::COURSE );
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( add_query_arg( self::NOTICE_VAR, $key, $url ) . '#' . self::BOX ) );
		exit;
	}

	public static function run( string $op, int $course_id, int $offer_id, array $data, Actor $actor ): string {
		try {
			switch ( $op ) {
				case 'create':
					self::create_product( $course_id, $data, $actor );
					return 'created';
				case 'link':
					$parts = array_map( 'intval', explode( ':', (string) ( $data['line'] ?? '' ) ) + array( 0, 0 ) );
					self::link_product( $course_id, $parts[0], $parts[1] ?? 0, $data, $actor );
					return 'linked';
				case 'state':
				case 'delete':
					$offer = Services::offers()->get( $offer_id );
					if ( null === $offer || ! $offer->is_course_based() || $offer->target_id !== $course_id ) {
						return 'error-not_found';
					}
					if ( 'delete' === $op ) {
						Services::offers()->delete( $offer_id, $actor );
						Lines::forget();
						return 'deleted';
					}
					$state = 'paused' === ( $data['value'] ?? '' ) ? OfferState::PAUSED : OfferState::ACTIVE;
					Services::offers()->set_state( $offer_id, $state, $actor );
					Lines::forget();
					return OfferState::PAUSED === $state ? 'paused' : 'resumed';
			}
		} catch ( DomainError $e ) {
			$reason = (string) ( $e->data['reason'] ?? '' );
			if ( ErrorCode::FORBIDDEN === $e->error ) {
				return 'error-forbidden';
			}
			if ( ErrorCode::NOT_FOUND === $e->error ) {
				return 'error-not_found';
			}
			return isset( self::messages()[ 'error-' . $reason ] ) ? 'error-' . $reason : 'error';
		} catch ( DbError $e ) {
			unset( $e );
		}
		return 'error';
	}
}
