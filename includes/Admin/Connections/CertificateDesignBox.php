<?php

namespace RoosterLMS\Admin\Connections;

use RoosterLMS\Admin\Request;
use RoosterLMS\Certificates\CertificateDesign;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Domain\Services;
use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class CertificateDesignBox {

	public const ID    = 'rooster-lms-tpl-design';
	public const FIELD = 'rooster_lms_tpl_design';
	public const NONCE = 'rooster_lms_tpl_design_nonce';

	private array $saved = array();

	public function register(): void {
		add_action( 'add_meta_boxes_' . PostTypes::CERTIFICATE_TPL, array( $this, 'add' ), 11, 0 );
		add_action( 'save_post_' . PostTypes::CERTIFICATE_TPL, array( $this, 'save' ), 20, 1 );
	}

	public function add(): void {
		add_meta_box( self::ID, __( 'Page design', 'rooster-lms' ), array( $this, 'render' ), PostTypes::CERTIFICATE_TPL, 'side', 'high' );
		wp_enqueue_media();
	}

	public static function nonce_action( int $post_id ): string {
		return 'rooster_lms_tpl_design_' . $post_id;
	}

	public function render( $post ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$d    = Services::cert_templates()->design_of( (int) $post->ID );
		$name = static fn( string $key ): string => self::FIELD . '[' . $key . ']';
		$id   = static fn( string $key ): string => self::ID . '-' . str_replace( '_', '-', $key );
		$opts = static function ( array $choices, string $current ): string {
			$html = '';
			foreach ( $choices as $value => $label ) {
				$html .= '<option value="' . esc_attr( (string) $value ) . '"' . selected( $current, (string) $value, false ) . '>' . esc_html( $label ) . '</option>';
			}
			return $html;
		};
		$html  = '<div class="rooster-lms rooster-lms-tpl-design">' . wp_nonce_field( self::nonce_action( (int) $post->ID ), self::NONCE, false, false );
		$html .= '<p class="description">' . esc_html__( 'The whole A4 landscape page around the template. Shared by every language of the template.', 'rooster-lms' ) . '</p>';

		$html .= '<p><label for="' . esc_attr( $id( 'bg_color' ) ) . '"><strong>' . esc_html__( 'Background colour', 'rooster-lms' ) . '</strong></label><br />'
			. '<input type="color" id="' . esc_attr( $id( 'bg_color' ) ) . '" name="' . esc_attr( $name( 'bg_color' ) ) . '" value="' . esc_attr( '' !== $d->bg_color ? $d->bg_color : '#ffffff' ) . '"' . ( '' === $d->bg_color ? ' disabled' : '' ) . ' /> '
			. '<label><input type="checkbox" data-rl-design-none="' . esc_attr( $id( 'bg_color' ) ) . '"' . checked( '' === $d->bg_color, true, false ) . ' /> ' . esc_html__( 'No colour', 'rooster-lms' ) . '</label></p>';

		$html .= self::image_field( $name( 'bg_image' ), $id( 'bg_image' ), __( 'Background image', 'rooster-lms' ), $d->bg_image );
		$html .= '<p><label for="' . esc_attr( $id( 'bg_fit' ) ) . '">' . esc_html__( 'Image fits the page', 'rooster-lms' ) . '</label><br /><select id="' . esc_attr( $id( 'bg_fit' ) ) . '" name="' . esc_attr( $name( 'bg_fit' ) ) . '">'
			. $opts(
				array(
					'cover'   => __( 'Fill the page (may crop)', 'rooster-lms' ),
					'contain' => __( 'Show it whole', 'rooster-lms' ),
					'stretch' => __( 'Stretch to the page', 'rooster-lms' ),
				),
				$d->bg_fit
			) . '</select></p>';

		$html .= '<p><label for="' . esc_attr( $id( 'logo' ) ) . '"><strong>' . esc_html__( 'Logo', 'rooster-lms' ) . '</strong></label><br /><select id="' . esc_attr( $id( 'logo' ) ) . '" name="' . esc_attr( $name( 'logo' ) ) . '">'
			. $opts(
				array(
					'none'  => __( 'None', 'rooster-lms' ),
					'org'   => __( 'The certificate\'s organisation', 'rooster-lms' ),
					'site'  => __( 'The site\'s logo', 'rooster-lms' ),
					'image' => __( 'An image', 'rooster-lms' ),
				),
				$d->logo
			) . '</select></p>';
		$html .= self::image_field( $name( 'logo_image' ), $id( 'logo_image' ), __( 'Logo image (for "An image")', 'rooster-lms' ), $d->logo_image );
		$html .= '<p><label for="' . esc_attr( $id( 'logo_pos' ) ) . '">' . esc_html__( 'Position', 'rooster-lms' ) . '</label><br /><select id="' . esc_attr( $id( 'logo_pos' ) ) . '" name="' . esc_attr( $name( 'logo_pos' ) ) . '">'
			. $opts(
				array(
					'tl' => __( 'Top left', 'rooster-lms' ),
					'tc' => __( 'Top centre', 'rooster-lms' ),
					'tr' => __( 'Top right', 'rooster-lms' ),
					'bl' => __( 'Bottom left', 'rooster-lms' ),
					'bc' => __( 'Bottom centre', 'rooster-lms' ),
					'br' => __( 'Bottom right', 'rooster-lms' ),
				),
				$d->logo_pos
			) . '</select></p>';
		$html .= '<p><label for="' . esc_attr( $id( 'logo_size' ) ) . '">' . esc_html__( 'Logo width (mm)', 'rooster-lms' ) . '</label><br /><input type="number" class="small-text" id="' . esc_attr( $id( 'logo_size' ) ) . '" name="' . esc_attr( $name( 'logo_size' ) ) . '" min="' . (int) CertificateDesign::SIZE_MIN . '" max="' . (int) CertificateDesign::SIZE_MAX . '" step="1" value="' . (int) $d->logo_size . '" /></p>';
		$html .= '</div>';
		echo wp_kses( $html, Kses::admin() );
		wp_print_inline_script_tag( self::script() );
	}

	private static function image_field( string $name, string $id, string $label, int $value ): string {
		$src = $value > 0 ? wp_get_attachment_image_url( $value, 'medium' ) : false;
		return '<div class="rooster-lms-tpl-design__image" data-rl-design-image><p><strong>' . esc_html( $label ) . '</strong></p>'
			. '<input type="hidden" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . (int) $value . '" />'
			. '<img alt="" style="display:' . ( is_string( $src ) ? 'block' : 'none' ) . ';max-width:100%;height:auto;margin:0 0 6px;border:1px solid #dcdcde" src="' . esc_url( is_string( $src ) ? $src : '' ) . '" />'
			. '<button type="button" class="button" data-rl-design-pick>' . esc_html__( 'Choose image', 'rooster-lms' ) . '</button> '
			. '<button type="button" class="button-link" data-rl-design-clear' . ( $value > 0 ? '' : ' hidden' ) . '>' . esc_html__( 'Remove', 'rooster-lms' ) . '</button></div>';
	}

	private static function script(): string {
		$title = esc_js( __( 'Choose an image', 'rooster-lms' ) );
		return "(function(){var box=document.getElementById('" . self::ID . "');if(!box){return;}"
			. "box.querySelectorAll('[data-rl-design-image]').forEach(function(field){var input=field.querySelector('input'),img=field.querySelector('img'),clear=field.querySelector('[data-rl-design-clear]');"
			. "field.querySelector('[data-rl-design-pick]').addEventListener('click',function(){if(!window.wp||!wp.media){return;}var frame=wp.media({title:'" . $title . "',library:{type:'image'},multiple:false});"
			. "frame.on('select',function(){var a=frame.state().get('selection').first().toJSON();input.value=a.id;img.src=(a.sizes&&a.sizes.medium?a.sizes.medium.url:a.url);img.style.display='block';clear.hidden=false;});frame.open();});"
			. "clear.addEventListener('click',function(){input.value='0';img.style.display='none';clear.hidden=true;});});"
			. "box.querySelectorAll('[data-rl-design-none]').forEach(function(toggle){var color=document.getElementById(toggle.getAttribute('data-rl-design-none'));toggle.addEventListener('change',function(){color.disabled=toggle.checked;});});})();";
	}

	public function save( $post_id ): void {
		$post_id = (int) $post_id;
		if ( isset( $this->saved[ $post_id ] ) || wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( ! Request::posted_nonce_valid( self::NONCE, self::nonce_action( $post_id ) ) ) {
			return;
		}
		$this->saved[ $post_id ] = true;
		Services::cert_templates()->set_design( $post_id, CertificateDesign::from( Request::posted_array( self::FIELD ) ) );
	}
}
