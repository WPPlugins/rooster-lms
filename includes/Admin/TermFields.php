<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Categories\Category;
use RoosterLMS\Categories\CategoryAttributes;
use RoosterLMS\Categories\CategorySync;
use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Categories\CourseOrder;
use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class TermFields {

	public const FIELD = 'rooster_lms_category';

	public const NONCE_FIELD = 'rooster_lms_category_nonce';

	public const NONCE_ACTION = 'rooster_lms_category_fields';

	public const ICON_PATTERN = '/^[a-z0-9-]{0,64}$/';

	private array $notices = array();

	public function register(): void {
		foreach ( CategoryTaxonomy::cases() as $taxonomy ) {
			add_action( $taxonomy->taxonomy() . '_add_form_fields', array( $this, 'add_fields' ), 10, 1 );
			add_action( $taxonomy->taxonomy() . '_edit_form_fields', array( $this, 'edit_fields' ), 10, 2 );
			add_action( 'saved_' . $taxonomy->taxonomy(), array( $this, 'save' ), 10, 4 );
		}
		add_filter( 'redirect_term_location', array( $this, 'redirect_location' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	public function notice( int $term_id ): string {
		return $this->notices[ $term_id ] ?? '';
	}

	public function enqueue( $hook_suffix ): void {
		if ( ! in_array( $hook_suffix, array( 'edit-tags.php', 'term.php' ), true ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( null === $screen || null === CategoryTaxonomy::from_taxonomy( (string) $screen->taxonomy ) ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_style( 'rooster-lms-term-fields', plugins_url( 'assets/admin/term-fields.css', ROOSTER_LMS_FILE ), array(), ROOSTER_LMS_VERSION );
		wp_enqueue_script(
			'rooster-lms-term-fields',
			plugins_url( 'assets/admin/term-fields.js', ROOSTER_LMS_FILE ),
			array( 'media-editor' ),
			ROOSTER_LMS_VERSION,
			array( 'in_footer' => true )
		);
	}

	public function add_fields( $taxonomy ): void {
		$tax = CategoryTaxonomy::from_taxonomy( is_string( $taxonomy ) ? $taxonomy : '' );
		if ( null === $tax || ! current_user_can( AdminModule::CATEGORIES_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			return;
		}
		echo '<div class="rooster-lms-term-fields" data-rooster-lms-term-fields="add">';
		foreach ( $this->fields( $tax, null ) as $field ) {
			printf(
				'<div class="form-field rooster-lms-term-field-%1$s">%2$s%3$s</div>',
				esc_attr( $field['key'] ),
				wp_kses( self::label_html( $field ), Kses::admin() ),
				wp_kses( $field['html'], Kses::admin() )
			);
		}
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD, false );
		echo '</div>';
	}

	public function edit_fields( $term, $taxonomy = '' ): void {
		$tax = CategoryTaxonomy::from_taxonomy( is_string( $taxonomy ) ? $taxonomy : '' );
		if ( null === $tax || ! $term instanceof \WP_Term || ! current_user_can( AdminModule::CATEGORIES_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			return;
		}
		$category = Services::category_repo()->for_term( (int) $term->term_id );
		$category = null !== $category && $category->is_active() ? $category : null;
		if ( null === $category ) {
			echo '<tr class="form-field"><th scope="row">' . esc_html__( 'Category', 'rooster-lms' ) . '</th><td>';
			echo wp_kses( Notices::message_html( 'warning', __( 'This term is not linked to a category yet (for example, it has no language yet). Save it again, or rebuild the categories on the Category tree screen.', 'rooster-lms' ) ), Kses::admin() );
			echo '</td></tr>';
			return;
		}
		foreach ( $this->fields( $tax, $category ) as $i => $field ) {
			printf(
				'<tr class="form-field rooster-lms-term-field-%1$s"><th scope="row">%2$s</th><td>%3$s%4$s</td></tr>',
				esc_attr( $field['key'] ),
				wp_kses( self::label_html( $field ), Kses::admin() ),
				wp_kses( $field['html'], Kses::admin() ),
				wp_kses( 0 === $i ? wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD, false, false ) : '', Kses::admin() )
			);
		}
	}

	private static function label_html( array $field ): string {
		if ( 'image' === $field['key'] ) {
			return '<span class="rooster-lms-field-label" id="rooster-lms-category-image-label">' . esc_html( $field['label'] ) . '</span>';
		}
		return '<label for="' . esc_attr( $field['id'] ) . '">' . esc_html( $field['label'] ) . '</label>';
	}

	private function fields( CategoryTaxonomy $taxonomy, ?Category $category ): array {
		$name     = self::FIELD;
		$image_id = null !== $category && null !== $category->image_id ? (int) $category->image_id : 0;
		$preview  = $image_id > 0 ? wp_get_attachment_image( $image_id, 'thumbnail', false, array( 'alt' => '' ) ) : '';
		$icon     = null !== $category ? $category->icon : '';
		$color    = null !== $category ? $category->color : '';
		$out      = array();

		$out[] = array(
			'key'   => 'image',
			'id'    => 'rooster-lms-category-image-select',
			'label' => __( 'Image', 'rooster-lms' ),
			'html'  => sprintf(
				'<div class="rooster-lms-image-field" role="group" aria-labelledby="rooster-lms-category-image-label" data-rooster-lms-image data-title="%1$s" data-button="%2$s"><input type="hidden" name="%3$s[image_id]" value="%4$s" data-rooster-lms-image-id /><div class="rooster-lms-image-preview" data-rooster-lms-image-preview>%5$s</div>%6$s %7$s</div><p class="description">%8$s</p>',
				esc_attr__( 'Category image', 'rooster-lms' ),
				esc_attr__( 'Use this image', 'rooster-lms' ),
				esc_attr( $name ),
				esc_attr( $image_id > 0 ? (string) $image_id : '' ),
				$preview,
				\RoosterLMS\UI\Ui::button(
					__( 'Select image', 'rooster-lms' ),
					'secondary',
					array(
						'id'                            => 'rooster-lms-category-image-select',
						'data-rooster-lms-image-select' => true,
					)
				),
				\RoosterLMS\UI\Ui::button(
					__( 'Remove image', 'rooster-lms' ),
					'dim',
					array(
						'class'                         => 'rooster-lms-button--destructive',
						'data-rooster-lms-image-remove' => true,
						'hidden'                        => $image_id <= 0,
					)
				),
				esc_html__( 'Shown on the category tiles.', 'rooster-lms' )
			),
		);
		$out[] = array(
			'key'   => 'icon',
			'id'    => 'rooster-lms-category-icon',
			'label' => __( 'Icon', 'rooster-lms' ),
			'html'  => sprintf(
				'<input type="text" id="rooster-lms-category-icon" name="%1$s[icon]" value="%2$s" pattern="[a-z0-9-]*" maxlength="64" class="regular-text" autocomplete="off" aria-describedby="rooster-lms-category-icon-help" data-rooster-lms-icon /><p class="description" id="rooster-lms-category-icon-help">%3$s</p>',
				esc_attr( $name ),
				esc_attr( $icon ),
				esc_html__( 'A Dashicons name without the "dashicons-" prefix, such as welcome-learn-more. Leave empty for none.', 'rooster-lms' )
			),
		);
		$out[] = array(
			'key'   => 'color',
			'id'    => 'rooster-lms-category-color',
			'label' => __( 'Colour', 'rooster-lms' ),
			'html'  => sprintf(
				'<input type="color" id="rooster-lms-category-color" name="%1$s[color]" value="%2$s" data-rooster-lms-color /> %3$s',
				esc_attr( $name ),
				esc_attr( '' !== $color ? $color : '#000000' ),
				\RoosterLMS\UI\Ui::check(
					sprintf(
						'<input type="checkbox" name="%1$s[no_color]" value="1"%2$s data-rooster-lms-no-color />',
						esc_attr( $name ),
						checked( '' === $color, true, false )
					),
					esc_html__( 'No colour', 'rooster-lms' ),
					array( 'class' => 'rooster-lms-inline-label' )
				)
			),
		);
		if ( CategoryTaxonomy::COURSE === $taxonomy ) {
			$current = null !== $category ? $category->course_order : CourseOrder::MANUAL;
			$options = '';
			foreach ( CourseOrder::cases() as $order ) {
				$options .= sprintf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $order->slug() ), selected( $order->slug(), $current->slug(), false ), esc_html( $order->label() ) );
			}
			$out[] = array(
				'key'   => 'order',
				'id'    => 'rooster-lms-category-order',
				'label' => __( 'Order of courses', 'rooster-lms' ),
				'html'  => sprintf(
					'<select id="rooster-lms-category-order" name="%1$s[course_order]" data-rooster-lms-order>%2$s</select><p class="description">%3$s</p>',
					esc_attr( $name ),
					$options,
					esc_html__( 'How course grids of this category order its courses. The manual order is set on the Category tree screen.', 'rooster-lms' )
				),
			);
		}
		return $out;
	}

	public function save( $term_id, $tt_id = 0, $update = false, $args = array() ): void {
		unset( $tt_id, $args );
		$term_id  = (int) $term_id;
		$taxonomy = CategoryTaxonomy::from_taxonomy( (string) preg_replace( '/^saved_/', '', (string) current_filter() ) );
		if ( $term_id <= 0 || null === $taxonomy || CategorySync::is_mirroring() ) {
			return;
		}
		if ( ! Request::posted_nonce_valid( self::NONCE_FIELD, self::NONCE_ACTION ) || ! current_user_can( AdminModule::CATEGORIES_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			return;
		}
		if ( ! $this->is_form_term( $term_id, (bool) $update ) ) {
			return;
		}
		$category = Services::category_repo()->for_term( $term_id );
		if ( null === $category || ! $category->is_active() ) {
			$this->notices[ $term_id ] = ErrorCode::NOT_FOUND->value;
			return;
		}
		$patch = CategoryAttributes::patch( self::changes( Request::posted_array( self::FIELD ), $taxonomy ) );
		if ( $patch->is_empty() ) {
			return;
		}
		try {
			Services::categories()->set_attributes( $category->id, $patch, Actor::admin( get_current_user_id() ) );
		} catch ( DomainError $e ) {
			$this->notices[ $term_id ] = $e->error->value;
		} catch ( DbError $e ) {
			$this->notices[ $term_id ] = ErrorCode::DB->value;
		}
	}

	private function is_form_term( int $term_id, bool $update ): bool {
		$posted = absint( Request::posted_key( 'tag_ID' ) );
		if ( $posted > 0 ) {
			return $update && $posted === $term_id;
		}
		return ! $update;
	}

	public static function changes( array $fields, CategoryTaxonomy $taxonomy ): array {
		$scalar  = static fn( $value ): string => is_scalar( $value ) ? trim( (string) $value ) : '';
		$changes = array();
		if ( array_key_exists( 'image_id', $fields ) ) {
			$image_id            = absint( $scalar( $fields['image_id'] ) );
			$changes['image_id'] = $image_id > 0 && wp_attachment_is_image( $image_id ) ? $image_id : null;
		}
		if ( array_key_exists( 'icon', $fields ) ) {
			$icon            = sanitize_key( $scalar( $fields['icon'] ) );
			$icon            = (string) preg_replace( '/^dashicons-/', '', $icon );
			$changes['icon'] = 1 === preg_match( self::ICON_PATTERN, $icon ) ? $icon : '';
		}
		if ( ! empty( $fields['no_color'] ) ) {
			$changes['color'] = '';
		} elseif ( array_key_exists( 'color', $fields ) ) {
			$color = strtolower( (string) sanitize_hex_color( $scalar( $fields['color'] ) ) );
			if ( 1 === preg_match( '/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $color, $m ) ) {
				$color = '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
			}
			$changes['color'] = 1 === preg_match( '/^#[0-9a-f]{6}$/', $color ) ? $color : '';
		}
		if ( CategoryTaxonomy::COURSE === $taxonomy && array_key_exists( 'course_order', $fields ) ) {
			$order = CourseOrder::from_slug( sanitize_key( $scalar( $fields['course_order'] ) ) );
			if ( null !== $order ) {
				$changes['course_order'] = $order;
			}
		}
		return $changes;
	}

	public function redirect_location( $location, $tax = null ) {
		unset( $tax );
		if ( ! is_string( $location ) || array() === $this->notices ) {
			return $location;
		}
		$key           = (string) end( $this->notices );
		$this->notices = array();
		return Notices::url( $location, $key );
	}
}
