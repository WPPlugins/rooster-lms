<?php

namespace RoosterLMS\Admin\Connections;

use RoosterLMS\Admin\Request;
use RoosterLMS\Certificates\Artwork;
use RoosterLMS\Certificates\CertificateDesign;
use RoosterLMS\Certificates\ImageRules;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Rest\CertificatePreviewController;
use RoosterLMS\UI\Assets;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class CertificateDesignBox {

	public const ID      = 'rooster-lms-tpl-design';
	public const FIELD   = 'rooster_lms_tpl_design';
	public const NONCE   = 'rooster_lms_tpl_design_nonce';
	public const STYLE   = 'rooster-lms-certificate-design';
	public const SCRIPT  = 'rooster-lms-certificate-design';
	public const DIALOG  = 'rooster-lms-tpl-design-body';
	public const REFUSED = 'rooster_lms_tpl_design_refused_';

	public const START = array(
		'x'      => 50,
		'y'      => 76,
		'w'      => 30,
		'anchor' => 'tc',
	);

	private array $saved = array();

	public function register(): void {
		add_action( 'add_meta_boxes_' . PostTypes::CERTIFICATE_TPL, array( $this, 'add' ), 11, 0 );
		add_action( 'save_post_' . PostTypes::CERTIFICATE_TPL, array( $this, 'save' ), 20, 1 );
	}

	public function add(): void {
		add_meta_box( self::ID, __( 'Page design', 'rooster-lms' ), array( $this, 'render' ), PostTypes::CERTIFICATE_TPL, 'normal', 'high' );
		wp_enqueue_media();
		wp_enqueue_style( self::STYLE, plugins_url( 'assets/admin/certificate-design.css', ROOSTER_LMS_FILE ), array(), ROOSTER_LMS_VERSION );
		wp_enqueue_script(
			self::SCRIPT,
			plugins_url( 'assets/admin/certificate-design.js', ROOSTER_LMS_FILE ),
			array( 'wp-api-fetch' ),
			ROOSTER_LMS_VERSION,
			array( 'in_footer' => true )
		);
		Assets::enqueue_part( Assets::UI_DIALOG );
		add_action( 'admin_footer', array( $this, 'dialog' ) );
	}

	public static function nonce_action( int $post_id ): string {
		return 'rooster_lms_tpl_design_' . $post_id;
	}

	private static function refused_key( int $post_id ): string {
		return self::REFUSED . get_current_user_id() . '_' . $post_id;
	}

	public function render( $post ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$post_id = (int) $post->ID;
		$d       = Services::cert_templates()->design_of( $post_id );
		$checks  = CertificatePreviewController::checks( $d );
		$config  = array(
			'field'    => self::FIELD,
			'path'     => '/rooster-lms/v1/certificate-templates/' . $post_id . '/preview',
			'lang'     => Switcher::current(),
			'rules'    => ImageRules::config(),
			'max'      => CertificateDesign::ELEMENTS_MAX,
			'start'    => self::START,
			'helpId'   => self::ID . '-move-help',
			'dialog'   => self::DIALOG,
			'starters' => self::starters(),
			'l10n'     => self::strings(),
		);
		$html    = '<div class="rooster-lms rooster-lms-cert-design" data-rl-cert-design="' . esc_attr( (string) wp_json_encode( $config ) ) . '">'
			. wp_nonce_field( self::nonce_action( $post_id ), self::NONCE, false, false );
		$html   .= Ui::guidance( __( 'The sheet around the template\'s text: its paper, background, a veil that keeps the text legible and up to 8 placed images. Every language of the template shares it.', 'rooster-lms' ) );
		$refused = get_transient( self::refused_key( $post_id ) );
		if ( is_string( $refused ) && '' !== $refused ) {
			delete_transient( self::refused_key( $post_id ) );
			$html .= Ui::notice( $refused, 'warning' );
		}
		$html .= '<div class="rooster-lms-cert-design__layout">'
			. self::preview_part( $d )
			. '<div class="rooster-lms-cert-design__settings">'
			. self::paper_part( $d )
			. self::background_part( $d, $checks['background'] )
			. self::veil_part( $d )
			. self::elements_part( $d, $checks['elements'] )
			. self::starters_part()
			. '</div></div></div>';
		echo wp_kses( $html, Kses::admin() );
	}

	private static function paper_part( CertificateDesign $d ): string {
		$size  = self::ID . '-paper';
		$html  = '<fieldset class="rooster-lms-fieldset"><legend>' . esc_html__( 'Paper', 'rooster-lms' ) . '</legend>';
		$html .= Ui::field(
			__( 'Size', 'rooster-lms' ),
			self::select(
				$size,
				self::FIELD . '[paper]',
				array(
					'a4'     => __( 'A4 (210 × 297 mm)', 'rooster-lms' ),
					'letter' => __( 'US Letter (8.5 × 11 in)', 'rooster-lms' ),
				),
				$d->paper
			),
			array( 'for' => $size )
		);
		$html .= Ui::field(
			__( 'Orientation', 'rooster-lms' ),
			self::radios(
				self::FIELD . '[orientation]',
				array(
					'landscape' => __( 'Landscape', 'rooster-lms' ),
					'portrait'  => __( 'Portrait', 'rooster-lms' ),
				),
				$d->orientation
			)
		);
		return $html . '<p class="rooster-lms-field__help" data-rl-cert-required>' . esc_html( self::required_text( $d->paper, $d->orientation ) ) . '</p></fieldset>';
	}

	private static function required_text( string $paper, string $orientation ): string {
		$sheet = ImageRules::config()['sheets'][ $paper . '-' . $orientation ] ?? null;
		if ( ! is_array( $sheet ) ) {
			return '';
		}
		$px = static fn( array $pair ): string => number_format_i18n( (int) $pair[0] ) . ' × ' . number_format_i18n( (int) $pair[1] );
		/* translators: 1: the sheet, for example A4 landscape; 2: the pixels for print, for example 3,508 by 2,480; 3: the fewest pixels, for example 1,754 by 1,240. */
		return sprintf( __( 'On %1$s a full-page image prints sharp from %2$s px (300 dpi). Under %3$s px (150 dpi) it cannot be the background.', 'rooster-lms' ), (string) $sheet['label'], $px( (array) $sheet['print'] ), $px( (array) $sheet['minimum'] ) );
	}

	private static function background_part( CertificateDesign $d, ?array $check ): string {
		$color = self::ID . '-bg-color';
		$fit   = self::ID . '-bg-fit';
		$html  = '<fieldset class="rooster-lms-fieldset"><legend>' . esc_html__( 'Background', 'rooster-lms' ) . '</legend>';
		$html .= Ui::field(
			__( 'Colour', 'rooster-lms' ),
			'<input type="color" id="' . esc_attr( $color ) . '" name="' . esc_attr( self::FIELD . '[bg][color]' ) . '" value="' . esc_attr( '' !== $d->bg_color ? $d->bg_color : '#ffffff' ) . '"' . ( '' === $d->bg_color ? ' disabled' : '' ) . ' /> '
				. Ui::check( '<input type="checkbox" data-rl-cert-none="' . esc_attr( $color ) . '"' . checked( '' === $d->bg_color, true, false ) . ' />', esc_html__( 'No colour', 'rooster-lms' ) ),
			array( 'for' => $color )
		);
		$art   = array( '' => array( __( 'None', 'rooster-lms' ), '' ) );
		foreach ( Artwork::slugs() as $slug ) {
			$art[ $slug ] = array( Artwork::label( $slug ), Artwork::url( $slug ) );
		}
		$html .= '<div class="rooster-lms-field">'
			. '<p class="rooster-lms-field__label" id="' . esc_attr( self::ID . '-art-label' ) . '">' . esc_html__( 'Artwork', 'rooster-lms' ) . '</p>'
			. self::pictures( self::FIELD . '[bg][art]', $art, $d->bg_art, self::ID . '-art-label' )
			. Ui::guidance( __( 'Backgrounds that come with Rooster LMS, drawn as vectors: they print sharp on any paper. An image of your own replaces the artwork.', 'rooster-lms' ) )
			. '</div>';
		$html .= self::image_group( self::FIELD . '[bg][image]', self::ID . '-bg-image', __( 'Image', 'rooster-lms' ), $d->bg_image, self::check_html( $check, 'bg' ) );
		$html .= '<div data-rl-cert-refused' . ( null !== $check && 'refused' === ( $check['level'] ?? '' ) ? '' : ' hidden' ) . '>'
			. Ui::notice( __( 'This image is too coarse for the background: the saved background stays until you choose a sharper one.', 'rooster-lms' ), 'warning' ) . '</div>';
		$html .= Ui::field(
			__( 'How the image fills the sheet', 'rooster-lms' ),
			self::select(
				$fit,
				self::FIELD . '[bg][fit]',
				array(
					'cover'   => __( 'Fill the sheet (may crop)', 'rooster-lms' ),
					'contain' => __( 'Show it whole', 'rooster-lms' ),
					'stretch' => __( 'Stretch to the sheet', 'rooster-lms' ),
				),
				$d->bg_fit
			),
			array( 'for' => $fit )
		);
		return $html . '</fieldset>';
	}

	private static function veil_part( CertificateDesign $d ): string {
		$strength = self::ID . '-veil-strength';
		$html     = '<fieldset class="rooster-lms-fieldset"><legend>' . esc_html__( 'Veil', 'rooster-lms' ) . '</legend>';
		$html    .= Ui::guidance( __( 'A white or dark layer over the background image that keeps the text legible. It prints as it shows.', 'rooster-lms' ) );
		$html    .= '<div class="rooster-lms-cert-design__inline">';
		$html    .= Ui::field(
			__( 'Tone', 'rooster-lms' ),
			self::radios(
				self::FIELD . '[veil][tone]',
				array(
					'white' => __( 'White', 'rooster-lms' ),
					'dark'  => __( 'Dark', 'rooster-lms' ),
				),
				$d->veil_tone
			)
		);
		$html    .= Ui::field(
			__( 'Strength', 'rooster-lms' ),
			Ui::with_unit( '<input type="number" class="' . esc_attr( Ui::input_class( 'rooster-lms-input rooster-lms-cert-design__number', array( 'short' => true ) ) ) . '" id="' . esc_attr( $strength ) . '" name="' . esc_attr( self::FIELD . '[veil][strength]' ) . '" min="0" max="' . (int) CertificateDesign::VEIL_MAX . '" step="5" value="' . (int) $d->veil_strength . '" />', '%' ),
			array( 'for' => $strength )
		);
		return $html . '</div></fieldset>';
	}

	private static function elements_part( CertificateDesign $d, array $checks ): string {
		$html  = '<fieldset class="rooster-lms-fieldset"><legend>' . esc_html__( 'Placed images', 'rooster-lms' ) . '</legend>';
		$html .= Ui::guidance( __( 'Logos and signatures on the sheet, up to 8; a later one prints on top. Drag them on the preview, or set where their centre is (in % of the sheet) and their width in mm.', 'rooster-lms' ) );
		$html .= '<ol class="rooster-lms-cert-design__elements" data-rl-cert-elements>';
		$count = count( $d->elements );
		foreach ( $d->elements as $i => $element ) {
			$html .= self::element_row( (string) $i, $element, self::check_html( $checks[ (string) $element['id'] ] ?? null, 'element' ), (int) $i + 1, $count );
		}
		$full  = $count >= CertificateDesign::ELEMENTS_MAX;
		$html .= '</ol><p class="rooster-lms-cert-design__buttons">' . Ui::button(
			__( 'Add an image', 'rooster-lms' ),
			'secondary',
			array(
				'data-rl-cert-add' => true,
				'disabled'         => $full,
				'aria-describedby' => self::ID . '-full',
			)
		) . '<span class="rooster-lms-field__help" id="' . esc_attr( self::ID . '-full' ) . '" data-rl-cert-full' . ( $full ? '' : ' hidden' ) . '>' . esc_html__( 'All 8 places are used: remove one to add another.', 'rooster-lms' ) . '</span></p>';
		$blank = array(
			'id'      => '__ID__',
			'source'  => 'org_logo',
			'image'   => 0,
			'x'       => self::START['x'],
			'y'       => self::START['y'],
			'w'       => self::START['w'],
			'anchor'  => self::START['anchor'],
			'caption' => array(
				'name' => '',
				'role' => '',
			),
		);
		return $html . '<template data-rl-cert-element-template>' . self::element_row( '__INDEX__', $blank, self::check_html( null, 'element' ), 0, 0 ) . '</template></fieldset>';
	}

	private static function element_row( string $index, array $element, string $check, int $n, int $count ): string {
		$id     = (string) $element['id'];
		$base   = self::FIELD . '[elements][' . $index . ']';
		$dom    = self::ID . '-' . $id;
		$source = (string) $element['source'];
		$fixed  = 'image' === $source;
		$labels = self::sources();
		$number = static function ( string $key, string $label, float $value, string $unit, float $min, float $max, string $step ) use ( $base, $dom ): string {
			$field = $dom . '-' . $key;
			return Ui::field(
				$label,
				Ui::with_unit( '<input type="number" class="' . esc_attr( Ui::input_class( 'rooster-lms-input rooster-lms-cert-design__number', array( 'short' => true ) ) ) . '" id="' . esc_attr( $field ) . '" name="' . esc_attr( $base . '[' . $key . ']' ) . '" data-rl-cert-key="' . esc_attr( $key ) . '" min="' . esc_attr( (string) $min ) . '" max="' . esc_attr( (string) $max ) . '" step="' . esc_attr( $step ) . '" value="' . esc_attr( (string) $value ) . '" />', $unit ),
				array( 'for' => $field )
			);
		};
		$text   = static function ( string $key, string $label, string $value ) use ( $base, $dom ): string {
			$field = $dom . '-' . $key;
			return Ui::field( $label, '<input type="text" class="' . esc_attr( Ui::input_class() ) . '" id="' . esc_attr( $field ) . '" name="' . esc_attr( $base . '[caption][' . $key . ']' ) . '" data-rl-cert-key="' . esc_attr( $key ) . '" maxlength="' . (int) CertificateDesign::CAPTION_MAX . '" value="' . esc_attr( $value ) . '" />', array( 'for' => $field ) );
		};
		/* translators: 1: the image's place in the list, 2: its source ("The organisation's logo"). */
		$name  = $n > 0 ? sprintf( __( 'Image %1$d: %2$s', 'rooster-lms' ), $n, $labels[ $source ] ?? $source ) : '';
		$html  = '<li class="rooster-lms-cert-design__element" data-rl-cert-el="' . esc_attr( $id ) . '"><fieldset class="rooster-lms-fieldset"><legend data-rl-cert-el-name>' . esc_html( $name ) . '</legend>'
			. '<input type="hidden" name="' . esc_attr( $base . '[id]' ) . '" value="' . esc_attr( $id ) . '" data-rl-cert-key="id" />'
			. '<input type="hidden" name="' . esc_attr( $base . '[anchor]' ) . '" value="' . esc_attr( (string) $element['anchor'] ) . '" data-rl-cert-key="anchor" />';
		$html .= Ui::field( __( 'Source', 'rooster-lms' ), self::select( $dom . '-source', $base . '[source]', $labels, $source, array( 'data-rl-cert-key' => 'source' ) ), array( 'for' => $dom . '-source' ) );
		$html .= '<div data-rl-cert-for-image' . ( $fixed ? '' : ' hidden' ) . '>'
			. self::image_group( $base . '[image]', $dom . '-image', __( 'Image of this template', 'rooster-lms' ), (int) $element['image'], $check, 'image' )
			. '<div class="rooster-lms-cert-design__inline">'
			. $text( 'name', __( 'Name under it (optional)', 'rooster-lms' ), (string) ( $element['caption']['name'] ?? '' ) )
			. $text( 'role', __( 'Role under it (optional)', 'rooster-lms' ), (string) ( $element['caption']['role'] ?? '' ) )
			. '</div></div>';
		$html .= '<div class="rooster-lms-cert-design__inline">'
			. $number( 'x', __( 'Across (centre)', 'rooster-lms' ), (float) $element['x'], '%', 0, 100, 'any' )
			. $number( 'y', __( 'Down (centre)', 'rooster-lms' ), (float) $element['y'], '%', 0, 100, 'any' )
			. $number( 'w', __( 'Width', 'rooster-lms' ), (float) $element['w'], 'mm', CertificateDesign::WIDTH_MIN, CertificateDesign::WIDTH_MAX, 'any' )
			. '</div>';
		$html .= '<p class="rooster-lms-cert-design__tools">'
			. Ui::button(
				__( 'Move up', 'rooster-lms' ),
				'outline',
				array(
					'size'            => 'sm',
					'data-rl-cert-up' => true,
					'disabled'        => $n <= 1,
				)
			)
			. Ui::button(
				__( 'Move down', 'rooster-lms' ),
				'outline',
				array(
					'size'              => 'sm',
					'data-rl-cert-down' => true,
					'disabled'          => $n <= 0 || $n >= $count,
				)
			)
			. Ui::button(
				__( 'Remove', 'rooster-lms' ),
				'ghost',
				array(
					'size'                => 'sm',
					'data-rl-cert-remove' => true,
				)
			) . '</p>';
		return $html . '</fieldset></li>';
	}

	private static function image_group( string $name, string $id, string $label, int $value, string $check, string $key = '' ): string {
		$src = $value > 0 ? wp_get_attachment_image_url( $value, 'medium' ) : false;
		return '<div class="rooster-lms-cert-design__image" role="group" aria-labelledby="' . esc_attr( $id . '-label' ) . '" data-rl-cert-image>'
			. '<span class="rooster-lms-field__label" id="' . esc_attr( $id . '-label' ) . '">' . esc_html( $label ) . '</span>'
			. '<input type="hidden" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . (int) $value . '"' . ( '' !== $key ? ' data-rl-cert-key="' . esc_attr( $key ) . '"' : '' ) . ' />'
			. '<img alt="" class="rooster-lms-cert-design__thumb"' . ( is_string( $src ) ? '' : ' hidden' ) . ' src="' . esc_url( is_string( $src ) ? $src : '' ) . '" />'
			. '<span class="rooster-lms-cert-design__buttons">'
			. Ui::button(
				__( 'Choose image', 'rooster-lms' ),
				'secondary',
				array(
					'size'              => 'sm',
					'data-rl-cert-pick' => true,
				)
			)
			. Ui::button(
				__( 'Remove image', 'rooster-lms' ),
				'ghost',
				array(
					'size'               => 'sm',
					'data-rl-cert-clear' => true,
					'hidden'             => $value <= 0,
				)
			) . '</span>' . $check . '</div>';
	}

	private static function check_html( ?array $check, string $slot ): string {
		$level = is_array( $check ) ? (string) ( $check['level'] ?? '' ) : '';
		$html  = '<div class="rooster-lms-cert-design__check' . ( '' !== $level ? ' is-' . esc_attr( $level ) : '' ) . '" data-rl-cert-check="' . esc_attr( $slot ) . '" aria-live="polite"' . ( '' === $level ? ' hidden' : '' ) . '>';
		if ( '' !== $level ) {
			$html .= '<span class="rooster-lms-cert-design__check-level">' . esc_html( self::strings()['levels'][ $level ] ?? $level ) . '</span>';
			if ( (int) ( $check['dpi'] ?? 0 ) > 0 ) {
				/* translators: %d: dots per inch. */
				$html .= ' ' . esc_html( sprintf( __( '%d dpi at this size', 'rooster-lms' ), (int) $check['dpi'] ) );
			}
			foreach ( (array) ( $check['notes'] ?? array() ) as $note ) {
				$html .= '<span class="rooster-lms-cert-design__check-note">' . esc_html( (string) $note ) . '</span>';
			}
		}
		return $html . '</div>';
	}

	private static function starters_part(): string {
		$starters = self::starters();
		if ( array() === $starters ) {
			return '';
		}
		$choices = array();
		foreach ( $starters as $starter ) {
			$choices[ $starter['slug'] ] = array( $starter['title'], Artwork::card_url( $starter['slug'] ) );
		}
		$label = self::ID . '-starter-label';
		return '<fieldset class="rooster-lms-fieldset"><legend id="' . esc_attr( $label ) . '">' . esc_html__( 'Start from a design', 'rooster-lms' ) . '</legend>'
			. Ui::guidance( __( 'Takes the paper, background, veil and placed images of the design you choose; you are then asked whether its text should replace the template\'s.', 'rooster-lms' ) )
			. self::pictures( self::ID . '-starter', $choices, (string) array_key_first( $choices ), $label, array( 'data-rl-cert-starter' => true ) )
			. '<p class="rooster-lms-field">' . Ui::button( __( 'Apply the design', 'rooster-lms' ), 'secondary', array( 'data-rl-cert-starter-apply' => true ) ) . '</p>'
			. '</fieldset>';
	}

	private static function preview_part( CertificateDesign $d ): string {
		$label = self::ID . '-preview-label';
		return '<div class="rooster-lms-cert-design__preview">'
			. '<p class="rooster-lms-field__label" id="' . esc_attr( $label ) . '">' . esc_html__( 'Preview, with sample values', 'rooster-lms' ) . '</p>'
			. '<div class="rooster-lms-cert-design__stage" data-rl-cert-stage data-rl-cert-sheet="' . esc_attr( $d->paper . '-' . $d->orientation ) . '" role="group" aria-labelledby="' . esc_attr( $label ) . '">'
			. '<div class="rooster-lms-cert-design__overlay" data-rl-cert-overlay>'
			. '<span class="rooster-lms-cert-design__guide" data-rl-cert-guide="x" hidden></span>'
			. '<span class="rooster-lms-cert-design__guide" data-rl-cert-guide="y" hidden></span>'
			. '</div></div>'
			. '<p class="rooster-lms-field__help" id="' . esc_attr( self::ID . '-move-help' ) . '">' . esc_html__( 'Drag a placed image on the preview, or select it and use the arrow keys: 1 mm, with Shift 5 mm. Dragged, it snaps to 5 mm and to the sheet\'s centre lines.', 'rooster-lms' ) . '</p>'
			. '<p class="screen-reader-text" role="status" data-rl-cert-status></p>'
			. '</div>';
	}

	public function dialog(): void {
		static $printed = false;
		if ( $printed ) {
			return;
		}
		$printed = true;
		echo wp_kses(
			Ui::dialog(
				self::DIALOG,
				__( 'Replace the text too?', 'rooster-lms' ),
				'<p>' . esc_html__( 'The design you applied comes with its own text. Replacing the template\'s text with it loses your current text; the editor\'s Undo brings it back.', 'rooster-lms' ) . '</p>',
				__( 'Replace the text', 'rooster-lms' ),
				'primary'
			),
			Kses::admin()
		);
	}

	private static function sources(): array {
		return array(
			'org_logo'        => __( 'The organisation\'s logo', 'rooster-lms' ),
			'org_signature_1' => __( 'The organisation\'s signature 1', 'rooster-lms' ),
			'org_signature_2' => __( 'The organisation\'s signature 2', 'rooster-lms' ),
			'site_logo'       => __( 'The site\'s logo', 'rooster-lms' ),
			'image'           => __( 'An image of this template', 'rooster-lms' ),
		);
	}

	private static function starters(): array {
		$class = '\\RoosterLMS\\Certificates\\Starters';
		if ( ! class_exists( $class ) || ! method_exists( $class, 'all' ) ) {
			return array();
		}
		$out = array();
		foreach ( (array) $class::all() as $starter ) {
			if ( ! is_array( $starter ) || '' === (string) ( $starter['slug'] ?? '' ) ) {
				continue;
			}
			$design = $starter['design'] ?? array();
			$out[]  = array(
				'slug'   => (string) $starter['slug'],
				'title'  => (string) ( $starter['title'] ?? $starter['slug'] ),
				'design' => $design instanceof CertificateDesign ? $design->to_array() : CertificateDesign::from( $design )->to_array(),
				'body'   => (string) ( $starter['body'] ?? '' ),
			);
		}
		return $out;
	}

	private static function strings(): array {
		return array(
			/* translators: 1: the image's place in the list, 2: its source ("The organisation's logo"). */
			'name'     => __( 'Image %1$d: %2$s', 'rooster-lms' ),
			/* translators: 1: the image's name ("Image 1: The organisation's logo"), 2: across ("30.3 %"), 3: down ("50 %"). */
			'handle'   => __( 'Move %1$s, now %2$s across and %3$s down', 'rooster-lms' ),
			/* translators: 1: the image's name, 2: across ("30.3 %"), 3: down ("50 %"). */
			'moved'    => __( '%1$s is now %2$s across and %3$s down.', 'rooster-lms' ),
			/* translators: %s: the image's name. */
			'added'    => __( '%s added.', 'rooster-lms' ),
			/* translators: %s: the image's name. */
			'removed'  => __( '%s removed.', 'rooster-lms' ),
			/* translators: %s: the image's name. */
			'raised'   => __( '%s moved up: it prints under the next one.', 'rooster-lms' ),
			/* translators: %s: the image's name. */
			'lowered'  => __( '%s moved down: it prints over the one before.', 'rooster-lms' ),
			/* translators: %s: the design's title. */
			'applied'  => __( 'The design "%s" is applied.', 'rooster-lms' ),
			/* translators: %d: dots per inch. */
			'dpi'      => __( '%d dpi at this size', 'rooster-lms' ),
			/* translators: 1: the sheet, for example A4 landscape; 2: the pixels for print, for example 3,508 by 2,480; 3: the fewest pixels, for example 1,754 by 1,240. */
			'required' => __( 'On %1$s a full-page image prints sharp from %2$s px (300 dpi). Under %3$s px (150 dpi) it cannot be the background.', 'rooster-lms' ),
			'choose'   => __( 'Choose an image', 'rooster-lms' ),
			'frame'    => __( 'The certificate as it prints, with sample values', 'rooster-lms' ),
			'failed'   => __( 'The preview could not be updated. Your changes are kept; save to see them.', 'rooster-lms' ),
			'levels'   => array(
				'print'   => __( 'Print quality', 'rooster-lms' ),
				'soft'    => __( 'Soft in print', 'rooster-lms' ),
				'refused' => __( 'Too coarse to print', 'rooster-lms' ),
			),
		);
	}

	private static function select( string $id, string $name, array $choices, string $current, array $attrs = array() ): string {
		$html = '<select class="' . esc_attr( Ui::select_class() ) . '" id="' . esc_attr( $id ) . '"' . ( '' !== $name ? ' name="' . esc_attr( $name ) . '"' : '' ) . Ui::attrs( $attrs ) . '>';
		foreach ( $choices as $value => $label ) {
			$html .= '<option value="' . esc_attr( (string) $value ) . '"' . selected( $current, (string) $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return $html . '</select>';
	}

	private static function pictures( string $name, array $choices, string $current, string $labelled_by, array $attrs = array() ): string {
		$html = '';
		foreach ( $choices as $value => $choice ) {
			list( $label, $src ) = $choice;
			$html               .= '<label class="rooster-lms-cert-design__picture">'
				. '<input type="radio" class="rooster-lms-cert-design__picture-input" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '"' . checked( $current, (string) $value, false ) . Ui::attrs( $attrs ) . ' />'
				. ( '' !== $src ? '<img class="rooster-lms-cert-design__picture-img" src="' . esc_url( $src ) . '" alt="" />' : '<span class="rooster-lms-cert-design__picture-img is-none" aria-hidden="true"></span>' )
				. '<span class="rooster-lms-cert-design__picture-label">' . esc_html( $label ) . '</span>'
				. '</label>';
		}
		return '<div class="rooster-lms-cert-design__pictures" role="radiogroup" aria-labelledby="' . esc_attr( $labelled_by ) . '">' . $html . '</div>';
	}

	private static function radios( string $name, array $choices, string $current ): string {
		$html = '';
		foreach ( $choices as $value => $label ) {
			$html .= Ui::check( '<input type="radio" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '"' . checked( $current, (string) $value, false ) . ' />', esc_html( $label ) );
		}
		return '<span class="rooster-lms-cert-design__choices">' . Ui::checks( $html, array( 'inline' => true ) ) . '</span>';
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
		$posted                  = Request::posted_array( self::FIELD );
		$posted['v']             = CertificateDesign::VERSION;
		$posted['elements']      = is_array( $posted['elements'] ?? null ) ? array_values( $posted['elements'] ) : array();
		list( $design, $reason ) = ImageRules::guard( CertificateDesign::from( $posted ), Services::cert_templates()->design_of( $post_id ) );
		if ( '' !== $reason ) {
			set_transient( self::refused_key( $post_id ), $reason, 10 * MINUTE_IN_SECONDS );
		}
		Services::cert_templates()->set_design( $post_id, $design );
	}
}
