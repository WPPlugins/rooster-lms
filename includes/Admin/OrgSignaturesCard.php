<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Certificates\ImageRules;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\OrgSignatures;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class OrgSignaturesCard {

	public const ACTION = 'rooster_lms_org_signatures';

	public const FORM_ID = 'rooster-lms-org-signatures-form';

	public const TYPICAL_MM = 50;

	public static function image_field( int $slot ): string {
		return 'signature_' . $slot . '_image';
	}

	public static function render( Org $org ): void {
		$stored = NameFields::edits_stored();
		$lang   = NameFields::language();
		$rows   = OrgSignatures::stored( $org->id );
		$texts  = self::texts( $org, $rows, $stored ? '' : $lang );
		Card::open( OrgsPage::PAGE, 'signatures' );
		$html = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="' . esc_attr( self::FORM_ID ) . '">' . OrgHandlers::hidden_fields( self::ACTION, $org->id, 'branding' );
		foreach ( OrgSignatures::SLOTS as $slot ) {
			$html .= self::slot( $slot, $rows[ $slot ], $texts, $stored );
		}
		echo wp_kses( $html . '</form>', Kses::admin() );
		OrgsPage::footer_submit( __( 'Save signatures', 'rooster-lms' ), self::FORM_ID );
		Card::close();
	}

	private static function texts( Org $org, array $rows, string $lang ): array {
		$defaults = array();
		foreach ( $rows as $slot => $row ) {
			$defaults[ OrgSignatures::field( $slot, 'name' ) ] = $row['name'];
			$defaults[ OrgSignatures::field( $slot, 'role' ) ] = $row['role'];
		}
		return '' === $lang ? $defaults : Services::strings()->translate_fields( TextObject::ORG, $org->id, $defaults, $lang );
	}

	private static function slot( int $slot, array $row, array $texts, bool $stored ): string {
		$input   = 'rooster-lms-signature-' . $slot . '-image';
		$image   = $row['image'] > 0 && wp_attachment_is_image( $row['image'] ) ? $row['image'] : 0;
		$none    = __( 'No signature image', 'rooster-lms' );
		$preview = $image > 0 ? (string) wp_get_attachment_image( $image, 'medium', false, array( 'alt' => '' ) ) : '';
		$picker  = '<div class="rooster-lms-logo-preview" data-rooster-lms-logo-preview="' . esc_attr( $input ) . '" data-none="' . esc_attr( $none ) . '">'
			. ( '' !== $preview ? $preview : '<span class="rooster-lms-logo-none">' . esc_html( $none ) . '</span>' ) . '</div>'
			. '<input type="hidden" id="' . esc_attr( $input ) . '" name="' . esc_attr( self::image_field( $slot ) ) . '" value="' . esc_attr( $image > 0 ? (string) $image : '' ) . '" />'
			. '<p class="rooster-lms-logo-actions">' . Ui::media_buttons( $input, $image > 0 ) . '</p>';
		$help    = array( __( 'A scan of the signature: a PNG or WebP with a transparent background, about 600 pixels wide or more.', 'rooster-lms' ) );
		if ( ! $stored ) {
			$help[] = __( 'One image for every language.', 'rooster-lms' );
		}
		$help[] = self::quality( $image );
		$body   = Field::row(
			__( 'Image', 'rooster-lms' ),
			$picker,
			implode( ' ', array_filter( $help ) ),
			array(
				'id'      => 'rooster-lms-signature-' . $slot . '-image-row',
				'help_id' => $input . '-help',
			)
		);
		foreach ( array(
			'name' => array( __( 'Name', 'rooster-lms' ), __( 'Printed under the signature, for example "Dr A. Papadopoulou".', 'rooster-lms' ) ),
			'role' => array( _x( 'Role', 'the title of a certificate\'s signatory', 'rooster-lms' ), __( 'Printed under the name, for example "Director of studies".', 'rooster-lms' ) ),
		) as $part => $labels ) {
			$field = OrgSignatures::field( $slot, $part );
			$id    = 'rooster-lms-' . str_replace( '_', '-', $field );
			$help  = $labels[1];
			if ( ! $stored && '' !== ( $texts[ $field ] ?? '' ) && ( $texts[ $field ] ?? '' ) === $row[ $part ] ) {
				/* translators: %s: language name, e.g. "English". */
				$help .= ' ' . sprintf( __( 'Shown in %s until this language has its own.', 'rooster-lms' ), Names::native_name( Names::default_language() ) );
			}
			$body .= Field::row(
				$labels[0],
				'<input type="text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $field ) . '" class="regular-text" maxlength="' . (int) OrgSignatures::MAX_LENGTH . '" value="' . esc_attr( $texts[ $field ] ?? '' ) . '" aria-describedby="' . esc_attr( $id . '-help' ) . '" />',
				$help,
				array( 'for' => $id )
			);
		}
		/* translators: %d: 1 or 2. */
		$title = sprintf( __( 'Signature %d', 'rooster-lms' ), $slot );
		$desc = 1 === $slot
			? __( 'The main signatory, printed where a certificate template places the organisation\'s first signature.', 'rooster-lms' )
			: __( 'A second signatory, such as a chair or an examiner, printed where a template places the second signature.', 'rooster-lms' );
		$id   = 'rooster-lms-signature-' . $slot;
		if ( Ui::kit_markup() && class_exists( '\\Rooster\\Admin\\Ui' ) ) {
			return \Rooster\Admin\Ui::card(
				$title,
				$body,
				array(
					'id'          => $id,
					'level'       => 3,
					'class'       => 'is-sub rooster-lms-org-signature',
					'description' => $desc,
				)
			);
		}
		return '<div class="rooster-lms-org-signature" id="' . esc_attr( $id ) . '"><h3>' . esc_html( $title ) . '</h3><p class="description">' . esc_html( $desc ) . '</p>' . $body . '</div>';
	}

	private static function quality( int $image ): string {
		if ( $image <= 0 ) {
			return '';
		}
		$check = ImageRules::check( $image, (float) self::TYPICAL_MM, ImageRules::ROLE_ELEMENT );
		$notes = array_map( 'strval', $check['notes'] );
		if ( array() === $notes ) {
			/* translators: 1: millimetres, 2: dots per inch. */
			return ImageRules::LEVEL_PRINT === $check['level'] ? sprintf( __( 'At %1$d mm wide it prints at %2$d dpi: print quality.', 'rooster-lms' ), self::TYPICAL_MM, $check['dpi'] ) : '';
		}
		/* translators: %d: millimetres. */
		return sprintf( __( 'At %d mm wide:', 'rooster-lms' ), self::TYPICAL_MM ) . ' ' . implode( ' ', $notes );
	}
}
