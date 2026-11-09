<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\OrgView;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\ApparentRoot;
use RoosterLMS\Orgs\OrgBranding as Branding;
use RoosterLMS\Orgs\OrgSignatures;

defined( 'ABSPATH' ) || exit;

final class OrgBranding {

	private const DEFAULT_COLOR = '#1e3a5f';

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$ctx = OrgView::open( 'org-branding', $attributes, $block );
		if ( is_string( $ctx ) ) {
			return $ctx;
		}
		$org       = $ctx->org;
		$languages = self::languages();
		$default   = Branding::default_language();
		$lang      = Strings::edit_language( Switcher::current() );
		$stored    = Strings::writes_stored( $lang );
		$main_logo = null !== $org->logo_id && $org->logo_id > 0 ? $org->logo_id : 0;
		$color     = '' !== $org->brand_color ? $org->brand_color : '';
		$name_lock = ! current_user_can( 'rooster_lms_manage_orgs' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability.
		$lang_attr = ' lang="' . esc_attr( $lang ) . '" dir="auto"';

		$texts   = array( 'name' => $org->name ) + Branding::default_texts( $org );
		$logo_id = $main_logo;
		$own     = $main_logo;
		if ( ! $stored ) {
			$texts   = Services::strings()->translate_fields( TextObject::ORG, $org->id, $texts, $lang );
			$own     = (int) ( Branding::texts( $org, $lang )['logo_id'] ?? 0 );
			$own     = $own > 0 && wp_attachment_is_image( $own ) ? $own : 0;
			$logo_id = $own > 0 ? $own : $main_logo;
		}
		/* translators: %s: the site's default language, e.g. "Ελληνικά". */
		$inherited = $stored || $own > 0 ? '' : sprintf( __( 'Uses the logo of %s.', 'rooster-lms' ), Names::native_name( $default ) );

		$html  = '<h3>' . esc_html__( 'Branding', 'rooster-lms' ) . '</h3>'
			. '<p>' . esc_html__( 'The e-mails your members receive carry your logo, colour and footer.', 'rooster-lms' ) . '</p>';
		$html .= self::logo_card( $logo_id, $own, $stored ? '' : $lang, __( 'Logo (PNG, JPEG or WebP, at most 1 MB)', 'rooster-lms' ), $inherited );
		$html .= '<form method="post" class="rooster-lms-org-branding__form" data-wp-on--submit="actions.saveBranding">'
			. '<input type="hidden" name="brand_lang" value="' . esc_attr( $lang ) . '">'
			. '<input type="hidden" name="logo_id" value="' . esc_attr( (string) $own ) . '">'
			. '<label class="rooster-lms-field"><span class="rooster-lms-field__label">' . esc_html__( 'Organisation name', 'rooster-lms' ) . '</span> <input class="rooster-lms-input" type="text" name="org_name" maxlength="190"' . $lang_attr . ' value="' . esc_attr( $texts['name'] ) . '"' . ( $name_lock ? ' readonly title="' . esc_attr__( 'Only site administrators can rename the organisation.', 'rooster-lms' ) . '"' : '' ) . '></label> '
			. '<label class="rooster-lms-field"><span class="rooster-lms-field__label">' . esc_html__( 'Name in e-mails', 'rooster-lms' ) . '</span> <input class="rooster-lms-input" type="text" name="display_name" maxlength="190"' . $lang_attr . ' value="' . esc_attr( $texts['display_name'] ) . '" placeholder="' . esc_attr( $texts['name'] ) . '"></label> '
			. '<label class="rooster-lms-field rooster-lms-org-branding__swatch"><span class="rooster-lms-field__label">' . esc_html__( 'Colour', 'rooster-lms' ) . '</span> <input type="color" name="color" value="' . esc_attr( '' !== $color ? $color : self::DEFAULT_COLOR ) . '" data-empty="' . ( '' === $color ? '1' : '0' ) . '"></label> '
			. '<label class="rooster-lms-field"><span class="rooster-lms-field__label">' . esc_html__( 'Sender name', 'rooster-lms' ) . '</span> <input class="rooster-lms-input" type="text" name="sender_name" maxlength="190"' . $lang_attr . ' value="' . esc_attr( $texts['sender_name'] ) . '"></label> '
			. '<label class="rooster-lms-field rooster-lms-org-branding__footer"><span class="rooster-lms-field__label">' . esc_html__( 'E-mail footer', 'rooster-lms' ) . '</span> <textarea class="rooster-lms-textarea" name="footer" rows="4" maxlength="2000"' . $lang_attr . '>' . esc_textarea( $texts['email_footer'] ) . '</textarea></label> '
			. self::translation_note( $languages, $lang )
			. '<div class="rooster-lms-org-branding__actions"><button type="submit" class="rooster-lms-button wp-element-button" data-wp-bind--disabled="context.busy">' . esc_html__( 'Save branding', 'rooster-lms' ) . '</button> '
			. OrgView::button( 'actions.previewBranding', __( 'Preview a welcome e-mail', 'rooster-lms' ), '', false )
			. '</div></form>';
		if ( ! ( ApparentRoot::unit_in( $org->id ) > 0 && ApparentRoot::hides() ) ) {
			$html .= self::signatures( $org, $lang, $stored );
		}
		$html .= self::preview_dialog();
		return OrgView::wrap(
			'org-branding',
			$block,
			$ctx,
			$html,
			array(
				'userId'    => get_current_user_id(),
				'lang'      => Switcher::current(),
				'brandLang' => $stored ? '' : $lang,
				'preview'   => array(
					'subject' => '',
				),
				'labels'    => array(
					'previewEmpty' => __( 'The preview could not be shown. Please try again.', 'rooster-lms' ),
				),
			)
		);
	}

	private static function logo_card( int $logo_id, int $own, string $lang, string $label, string $note ): string {
		$logo = $logo_id > 0 ? (string) wp_get_attachment_image( $logo_id, 'medium', false, array( 'alt' => '' ) ) : '';
		$text = '' === $logo ? __( 'No logo yet.', 'rooster-lms' ) : $note;
		return '<div class="rooster-lms-org-branding__logo" data-logo="' . esc_attr( (string) $logo_id ) . '">'
			. '<div class="rooster-lms-org-branding__current">' . $logo . ( '' !== $text ? '<span class="rooster-lms-org-branding__inherited">' . esc_html( $text ) . '</span>' : '' ) . '</div>'
			. '<form method="post" enctype="multipart/form-data" class="rooster-lms-org-branding__upload" data-wp-on--submit="actions.uploadLogo">'
			. ( '' !== $lang ? '<input type="hidden" name="brand_lang" value="' . esc_attr( $lang ) . '">' : '' )
			. '<label class="rooster-lms-field"><span class="rooster-lms-field__label">' . esc_html( $label ) . '</span> <input class="rooster-lms-input" type="file" name="file" accept="image/png,image/jpeg,image/webp"></label> '
			. '<button type="submit" class="rooster-lms-button rooster-lms-button--secondary" data-wp-bind--disabled="context.busy">' . esc_html__( 'Upload logo', 'rooster-lms' ) . '</button>'
			. ( $own > 0 ? ' <button type="button" class="rooster-lms-button rooster-lms-button--destructive" data-lang="' . esc_attr( $lang ) . '" data-wp-on--click="actions.removeLogo" data-wp-bind--disabled="context.busy">' . esc_html__( 'Remove logo', 'rooster-lms' ) . '</button>' : '' )
			. '</form></div>';
	}

	private static function signatures( \RoosterLMS\Orgs\Org $org, string $lang, bool $stored ): string {
		$form = wp_unique_id( 'rooster-lms-org-signatures-' );
		$attr = ' lang="' . esc_attr( $lang ) . '" dir="auto"';
		$rows = OrgSignatures::stored( $org->id );
		$html = '<section class="rooster-lms-org-branding__signatures" aria-labelledby="' . esc_attr( $form ) . '-title">'
			. '<h4 id="' . esc_attr( $form ) . '-title">' . esc_html__( 'Certificate signatures', 'rooster-lms' ) . '</h4>'
			. '<p class="rooster-lms-field__help">' . esc_html__( 'Printed on certificates whose template places the organisation\'s signature. Use a PNG or WebP with a transparent background, about 600 pixels wide or more.', 'rooster-lms' ) . '</p>';
		foreach ( OrgSignatures::SLOTS as $slot ) {
			$image = $rows[ $slot ]['image'] > 0 && wp_attachment_is_image( $rows[ $slot ]['image'] ) ? $rows[ $slot ]['image'] : 0;
			$texts = Branding::signature_texts( $org, $slot, $stored ? '' : $lang );
			$title = $form . '-' . $slot;
			$shown = $image > 0 ? (string) wp_get_attachment_image( $image, 'medium', false, array( 'alt' => '' ) ) : '';
			$html .= '<div class="rooster-lms-org-branding__logo rooster-lms-org-branding__signature" role="group" aria-labelledby="' . esc_attr( $title ) . '">'
				/* translators: %d: 1 or 2. */
				. '<div class="rooster-lms-org-branding__current"><strong id="' . esc_attr( $title ) . '">' . esc_html( sprintf( __( 'Signature %d', 'rooster-lms' ), $slot ) ) . '</strong>'
				. ( '' !== $shown ? $shown : '<span class="rooster-lms-org-branding__inherited">' . esc_html__( 'No signature image yet.', 'rooster-lms' ) . '</span>' ) . '</div>'
				. '<form method="post" enctype="multipart/form-data" class="rooster-lms-org-branding__upload" data-slot="' . esc_attr( (string) $slot ) . '" data-wp-on--submit="actions.uploadSignature">'
				. '<label class="rooster-lms-field"><span class="rooster-lms-field__label">' . esc_html__( 'Signature image (PNG or WebP, at most 2 MB)', 'rooster-lms' ) . '</span> <input class="rooster-lms-input" type="file" name="file" accept="image/png,image/webp,image/jpeg"></label> '
				. '<button type="submit" class="rooster-lms-button rooster-lms-button--secondary" data-wp-bind--disabled="context.busy">' . esc_html__( 'Upload image', 'rooster-lms' ) . '</button>'
				. ( $image > 0 ? ' <button type="button" class="rooster-lms-button rooster-lms-button--destructive" data-slot="' . esc_attr( (string) $slot ) . '" data-wp-on--click="actions.removeSignatureImage" data-wp-bind--disabled="context.busy">' . esc_html__( 'Remove image', 'rooster-lms' ) . '</button>' : '' )
				. '</form>'
				. '<div class="rooster-lms-org-branding__signature-fields">'
				. '<label class="rooster-lms-field"><span class="rooster-lms-field__label">' . esc_html__( 'Name', 'rooster-lms' ) . '</span> <input class="rooster-lms-input" type="text" form="' . esc_attr( $form ) . '" name="' . esc_attr( OrgSignatures::field( $slot, 'name' ) ) . '" maxlength="' . (int) OrgSignatures::MAX_LENGTH . '"' . $attr . ' value="' . esc_attr( $texts['name'] ) . '"></label> '
				. '<label class="rooster-lms-field"><span class="rooster-lms-field__label">' . esc_html( _x( 'Role', 'the title of a certificate\'s signatory', 'rooster-lms' ) ) . '</span> <input class="rooster-lms-input" type="text" form="' . esc_attr( $form ) . '" name="' . esc_attr( OrgSignatures::field( $slot, 'role' ) ) . '" maxlength="' . (int) OrgSignatures::MAX_LENGTH . '"' . $attr . ' value="' . esc_attr( $texts['role'] ) . '"></label>'
				. '</div></div>';
		}
		return $html . '<form method="post" id="' . esc_attr( $form ) . '" class="rooster-lms-org-branding__signature-texts" data-wp-on--submit="actions.saveSignatures">'
			. '<input type="hidden" name="brand_lang" value="' . esc_attr( $lang ) . '">'
			. ( $stored ? '' : '<p class="rooster-lms-field__help">' . esc_html__( 'The names and roles are saved in this language; each image is one for every language.', 'rooster-lms' ) . '</p>' )
			. '<div class="rooster-lms-org-branding__actions"><button type="submit" class="rooster-lms-button wp-element-button" data-wp-bind--disabled="context.busy">' . esc_html__( 'Save names and roles', 'rooster-lms' ) . '</button></div>'
			. '</form></section>';
	}

	private static function translation_note( array $languages, string $lang ): string {
		if ( count( $languages ) < 2 ) {
			return '';
		}
		/* translators: %s: language name in that language, e.g. "English". */
		$note = sprintf( __( 'Editing: %s. These fields show and save the texts and logo of this language; to edit another language, switch the site\'s language.', 'rooster-lms' ), Names::native_name( $lang ) );
		return '<p class="rooster-lms-field__help rooster-lms-org-branding__note">' . esc_html( $note ) . '</p>';
	}

	private static function languages(): array {
		$out = array( Branding::default_language() );
		foreach ( Providers::current()->languages() as $code ) {
			$code = Language::normalize( (string) $code );
			if ( '' !== $code && ! in_array( $code, $out, true ) ) {
				$out[] = $code;
			}
		}
		return array_values( array_filter( $out ) );
	}

	private static function preview_dialog(): string {
		$id = wp_unique_id( 'rooster-lms-mail-preview-' );
		return '<dialog class="rooster-lms rooster-lms-dialog rooster-lms-org-branding__preview" aria-labelledby="' . esc_attr( $id ) . '-title" data-rl-mail-dialog>'
			. '<form method="dialog">'
			. '<div class="rooster-lms-dialog__header"><h2 id="' . esc_attr( $id ) . '-title">' . esc_html__( 'E-mail preview', 'rooster-lms' ) . '</h2></div>'
			. '<div class="rooster-lms-dialog__body">'
			. '<p class="rooster-lms-org-branding__subject"><strong>' . esc_html__( 'Subject:', 'rooster-lms' ) . '</strong> <span data-wp-text="context.preview.subject"></span></p>'
			. '<div class="rooster-lms-org-branding__mail" data-rl-mail></div>'
			. '<p class="rooster-lms-org__hint">' . esc_html__( 'Previews are never sent.', 'rooster-lms' ) . '</p>'
			. '</div>'
			. '<div class="rooster-lms-dialog__footer"><button type="submit" class="rooster-lms-button rooster-lms-button--outline" value="close" autofocus>' . esc_html__( 'Close', 'rooster-lms' ) . '</button></div>'
			. '</form></dialog>';
	}
}
