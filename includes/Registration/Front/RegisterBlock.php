<?php

namespace RoosterLMS\Registration\Front;

use RoosterLMS\Account\AccountUrls;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Consent\ConsentService;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Registration\RegistrationForm;

defined( 'ABSPATH' ) || exit;

final class RegisterBlock {

	public const NAME = 'register';

	public const SHORTCODE = 'rooster_lms_register';

	public const VARIANT_ARG = 'rl_variant';

	public const ORGANISATION = 'organisation';

	public static array $view_modules = array();

	public static function attributes( array $attributes ): array {
		$variant = sanitize_key( (string) ( $attributes['variant'] ?? '' ) );
		return array(
			'formId'  => max( 0, (int) ( $attributes['formId'] ?? 0 ) ),
			'variant' => in_array( $variant, array( '', 'organisation' ), true ) ? $variant : '',
		);
	}

	public static function shortcode( $atts ): string {
		$atts       = shortcode_atts(
			array(
				'form'    => 0,
				'variant' => '',
			),
			is_array( $atts ) ? $atts : array(),
			self::SHORTCODE
		);
		$attributes = array(
			'formId'  => absint( $atts['form'] ),
			'variant' => sanitize_key( (string) $atts['variant'] ),
		);
		if ( \WP_Block_Type_Registry::get_instance()->is_registered( 'rooster-lms/' . self::NAME ) ) {
			return render_block(
				array(
					'blockName'    => 'rooster-lms/' . self::NAME,
					'attrs'        => $attributes,
					'innerHTML'    => '',
					'innerContent' => array(),
					'innerBlocks'  => array(),
				)
			);
		}
		return self::render( $attributes );
	}

	public static function render( array $attributes = array(), string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$attrs = self::attributes( $attributes );
		if ( '' === $attrs['variant'] && self::ORGANISATION === \RoosterLMS\Blocks\Request::key( self::VARIANT_ARG ) ) {
			$attrs['variant'] = self::ORGANISATION;
		}
		$preview = defined( 'REST_REQUEST' ) && REST_REQUEST && current_user_can( 'edit_posts' );
		$open    = '<div ' . Markup::wrapper( self::NAME, $block ) . '>';
		if ( is_user_logged_in() && ! $preview ) {
			$user = wp_get_current_user();
			/* translators: %s: the user's display name. */
			$line = sprintf( __( 'You are logged in as %s.', 'rooster-lms' ), (string) $user->display_name );
			return $open . '<p class="rooster-lms-register__member">' . esc_html( $line ) . ' <a class="rooster-lms-register__account-link" href="' . esc_url( AccountUrls::url() ) . '">' . esc_html__( 'Go to my account', 'rooster-lms' ) . '</a></p></div>';
		}
		if ( ! get_option( 'users_can_register' ) ) {
			$html = '<p class="rooster-lms-notice rooster-lms-register__closed" role="status">' . esc_html( RegisterError::message_of( RegisterError::CLOSED ) ) . '</p>';
			if ( current_user_can( 'manage_options' ) ) {
				$html .= '<p class="rooster-lms-register__hint">' . esc_html__( 'Administrators: turn on "Anyone can register" in Settings → General to open this form.', 'rooster-lms' ) . '</p>';
			}
			return $open . $html . '</div>';
		}
		$form   = Submission::form( $attrs['formId'] );
		$status = self::status();
		$html   = '';
		if ( '' !== $status ) {
			$text  = self::status_text( $status );
			$good  = in_array( $status, array( Submission::SENT, Submission::LINK_SENT, Submission::CREATED, 'created_login' ), true );
			$html .= '' === $text ? '' : '<p class="rooster-lms-notice rooster-lms-notice--' . ( $good ? 'success' : 'error' ) . ' rooster-lms-register__outcome" role="' . ( $good ? 'status' : 'alert' ) . '">' . esc_html( $text ) . '</p>';
			if ( in_array( $status, array( Submission::SENT, 'expired' ), true ) ) {
				self::enqueue();
				return $open . $html . self::resend_form( $form ) . '</div>';
			}
			if ( in_array( $status, array( 'exists', 'created_login' ), true ) ) {
				return $open . $html . '<p class="rooster-lms-register__actions"><a class="rooster-lms-button wp-element-button" href="' . esc_url( AccountUrls::login_url() ) . '">' . esc_html__( 'Log in', 'rooster-lms' ) . '</a></p></div>';
			}
		}
		self::enqueue();
		return $open . $html . self::form( $form, $attrs['variant'], $preview ) . '</div>';
	}

	public static function popup(): string {
		if ( is_user_logged_in() || ! get_option( 'users_can_register' ) ) {
			return '';
		}
		$attrs = self::page_attributes();
		return '<div ' . Markup::wrapper( self::NAME, null ) . '>' . self::form( Submission::form( $attrs['formId'] ), $attrs['variant'] ) . '</div>';
	}

	public static function page_attributes(): array {
		$page    = Urls::page_id();
		$content = $page > 0 ? (string) get_post_field( 'post_content', $page ) : '';
		$find    = static function ( array $blocks ) use ( &$find ): ?array {
			foreach ( $blocks as $block ) {
				if ( 'rooster-lms/register' === ( $block['blockName'] ?? '' ) ) {
					return is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
				}
				$inner = $find( is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array() );
				if ( null !== $inner ) {
					return $inner;
				}
			}
			return null;
		};
		$attrs = '' !== $content ? $find( parse_blocks( $content ) ) : null;
		if ( null === $attrs && 1 === preg_match( '/\\[' . self::SHORTCODE . '(\\s[^\\]]*)?\\]/', $content, $match ) ) {
			$parsed = shortcode_parse_atts( trim( (string) ( $match[1] ?? '' ) ) );
			$parsed = is_array( $parsed ) ? $parsed : array();
			$attrs  = array(
				'formId'  => (int) ( $parsed['form'] ?? 0 ),
				'variant' => (string) ( $parsed['variant'] ?? '' ),
			);
		}
		return self::attributes( $attrs ?? array() );
	}

	public static function popup_assets(): array {
		$type    = \WP_Block_Type_Registry::get_instance()->get_registered( 'rooster-lms/' . self::NAME );
		$handles = null !== $type && is_array( $type->style_handles ) ? array_map( 'strval', $type->style_handles ) : array();
		$asset   = ROOSTER_LMS_DIR . 'build/blocks/register/view.asset.php';
		$version = is_readable( $asset ) ? (string) ( ( include $asset )['version'] ?? ROOSTER_LMS_VERSION ) : ROOSTER_LMS_VERSION;
		return array(
			'styles' => \RoosterLMS\UI\Assets::style_chain( $handles ),
			'module' => (string) add_query_arg( 'ver', $version, plugins_url( 'build/blocks/register/view.js', ROOSTER_LMS_FILE ) ),
		);
	}

	public static function status_text( string $status ): string {
		return match ( $status ) {
			Submission::SENT => __( 'Check your e-mail: we have sent you a link to confirm your registration. If you do not see it, look in your spam folder.', 'rooster-lms' ),
			Submission::LINK_SENT => __( 'Your account is ready. Check your e-mail for the link to set your password.', 'rooster-lms' ),
			Submission::CREATED => __( 'Your account is ready.', 'rooster-lms' ),
			'created_login' => __( 'Your account is ready. Log in with your e-mail address and password.', 'rooster-lms' ),
			'expired' => __( 'This link has expired or has already been used. If you have not confirmed your registration yet, enter your e-mail address to get a new link. If you have, log in.', 'rooster-lms' ),
			'exists' => __( 'Your account is ready. Log in to continue.', 'rooster-lms' ),
			'error' => __( 'Your account could not be created. Please try again.', 'rooster-lms' ),
			'closed' => RegisterError::message_of( RegisterError::CLOSED ),
			'invalid' => RegisterError::message_of( RegisterError::INVALID ),
			'captcha' => RegisterError::message_of( RegisterError::CAPTCHA ),
			'expired_form' => RegisterError::message_of( RegisterError::EXPIRED_FORM ),
			'rate_limited' => RegisterError::message_of( RegisterError::RATE_LIMITED ),
			'logged_in' => RegisterError::message_of( RegisterError::LOGGED_IN ),
			default => '',
		};
	}

	public static function form( RegistrationForm $form, string $variant, bool $preview = false ): string {
		$uid    = 'rl-register-' . wp_unique_id();
		$fields = '';
		foreach ( $form->fields as $field ) {
			if ( $field['shown'] ) {
				$fields .= self::field( $field, $form, $uid );
			}
		}
		$extra = apply_filters( 'rooster_lms_registration_extra_fields', '', $form, $variant );
		$captcha = apply_filters( 'rooster_lms_registration_captcha', '', $form );
		$login   = AccountUrls::login_url();
		return '<form class="rooster-lms-register__form rooster-lms-stack" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-rl-register="form" data-rest="' . esc_url( rest_url( 'rooster-lms/v1/register' ) ) . '" data-form="' . esc_attr( (string) $form->id ) . '"'
			. ' novalidate data-rl-required="' . esc_attr__( 'Fill in this field.', 'rooster-lms' ) . '">'
			. self::hidden( $form, $variant )
			. $fields
			. ( is_string( $extra ) ? wp_kses( $extra, self::allowed_html() ) : '' )
			. self::consents( $form, $uid )
			. ( is_string( $captcha ) && '' !== $captcha ? '<div class="rooster-lms-register__captcha">' . wp_kses( $captcha, self::allowed_html() ) . '</div>' : '' )
			. '<p class="rooster-lms-register__actions"><button type="submit" class="rooster-lms-button wp-element-button"' . ( $preview ? ' disabled' : '' ) . '>' . esc_html__( 'Create my account', 'rooster-lms' ) . '</button></p>'
			. '<p class="rooster-lms-register__status" role="status" aria-live="polite" hidden></p>'
			. '<p class="rooster-lms-register__login">' . esc_html__( 'Already have an account?', 'rooster-lms' ) . ' <a class="rooster-lms-register__login-link" href="' . esc_url( $login ) . '">' . esc_html__( 'Log in', 'rooster-lms' ) . '</a></p>'
			. '</form>';
	}

	public static function resend_form( RegistrationForm $form ): string {
		$id = 'rl-register-' . wp_unique_id() . '-email';
		return '<form class="rooster-lms-register__form rooster-lms-register__resend rooster-lms-stack" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-rl-register="resend" data-rest="' . esc_url( rest_url( 'rooster-lms/v1/register' ) ) . '" novalidate data-rl-required="' . esc_attr__( 'Fill in this field.', 'rooster-lms' ) . '">'
			. self::hidden( $form, '' )
			. '<input type="hidden" name="resend" value="1">'
			. '<p class="rooster-lms-field"><label class="rooster-lms-register__label" for="' . esc_attr( $id ) . '">' . esc_html__( 'E-mail address', 'rooster-lms' ) . '</label>'
			. '<input class="rooster-lms-register__input" type="email" id="' . esc_attr( $id ) . '" name="email" required maxlength="100" autocomplete="email" aria-describedby="' . esc_attr( $id ) . '-error">'
			. '<span class="rooster-lms-field__error" id="' . esc_attr( $id ) . '-error" data-rl-error="email" hidden></span></p>'
			. '<p class="rooster-lms-register__actions"><button type="submit" class="rooster-lms-button rooster-lms-button--secondary wp-element-button">' . esc_html__( 'Send the link again', 'rooster-lms' ) . '</button></p>'
			. '<p class="rooster-lms-register__status" role="status" aria-live="polite" hidden></p>'
			. '</form>';
	}

	public static function allowed_html(): array {
		$common = array(
			'class'            => true,
			'id'               => true,
			'hidden'           => true,
			'aria-describedby' => true,
			'aria-hidden'      => true,
			'aria-live'        => true,
			'role'             => true,
			'data-*'           => true,
		);
		return array(
			'div'    => $common,
			'p'      => $common,
			'span'   => $common,
			'strong' => $common,
			'small'  => $common,
			'a'      => $common + array(
				'href'   => true,
				'target' => true,
				'rel'    => true,
			),
			'label'  => $common + array( 'for' => true ),
			'input'  => $common + array(
				'type'         => true,
				'name'         => true,
				'value'        => true,
				'required'     => true,
				'maxlength'    => true,
				'autocomplete' => true,
				'readonly'     => true,
				'checked'      => true,
				'placeholder'  => true,
				'inputmode'    => true,
				'pattern'      => true,
			),
			'select' => $common + array(
				'name'     => true,
				'required' => true,
			),
			'option' => array(
				'value'    => true,
				'selected' => true,
			),
		);
	}

	private static function hidden( RegistrationForm $form, string $variant ): string {
		return '<input type="hidden" name="action" value="' . esc_attr( Submission::ACTION ) . '">'
			. '<input type="hidden" name="form_id" value="' . esc_attr( (string) $form->id ) . '">'
			. ( '' !== $variant ? '<input type="hidden" name="variant" value="' . esc_attr( $variant ) . '">' : '' )
			. '<input type="hidden" name="lang" value="' . esc_attr( Switcher::current() ) . '">'
			. '<input type="hidden" name="' . esc_attr( Submission::NONCE_FIELD ) . '" value="' . esc_attr( wp_create_nonce( Submission::NONCE ) ) . '">'
			. '<div class="rooster-lms-register__hp" aria-hidden="true"><label class="rooster-lms-register__hp-label">' . esc_html__( 'Leave this field empty', 'rooster-lms' ) . ' <input class="rooster-lms-register__hp-input" type="text" name="' . esc_attr( Submission::HONEYPOT ) . '" value="" tabindex="-1" autocomplete="off"></label></div>';
	}

	private static function field( array $field, RegistrationForm $form, string $uid ): string {
		$key      = $field['key'];
		$id       = $uid . '-' . $key;
		$required = $field['required'];
		$label    = '<label class="rooster-lms-register__label" for="' . esc_attr( $id ) . '">' . esc_html( Fields::label( $key ) )
			. ( $required ? '' : ' <span class="rooster-lms-field__optional">' . esc_html__( '(optional)', 'rooster-lms' ) . '</span>' ) . '</label>';
		$error    = '<span class="rooster-lms-field__error" id="' . esc_attr( $id ) . '-error" data-rl-error="' . esc_attr( $key ) . '" hidden></span>';
		$describe = $id . '-error';
		if ( 'registration_type' === $key ) {
			$types = Fields::types( $form );
			if ( array() === $types ) {
				return '';
			}
			$chosen  = Fields::preselected( $types );
			$options = '<option value="0">' . esc_html( $required ? __( 'Choose…', 'rooster-lms' ) : __( 'Standard registration', 'rooster-lms' ) ) . '</option>';
			foreach ( $types as $type ) {
				$options .= '<option value="' . esc_attr( (string) $type['id'] ) . '"' . selected( $chosen, $type['id'], false ) . '>' . esc_html( $type['label'] ) . '</option>';
			}
			return '<p class="rooster-lms-field rooster-lms-field--registration-type">' . $label
				. '<select class="rooster-lms-register__select" id="' . esc_attr( $id ) . '" name="registration_type"' . ( $required ? ' required' : '' ) . ' aria-describedby="' . esc_attr( $describe ) . '">' . $options . '</select>' . $error . '</p>';
		}
		list( $type, $autocomplete ) = Fields::input( $key );
		$hint                        = '';
		if ( 'password' === $key ) {
			$hint      = '<span class="rooster-lms-field__hint" id="' . esc_attr( $id ) . '-hint">' . esc_html( $required ? __( 'At least 8 characters, with letters and numbers.', 'rooster-lms' ) : __( 'At least 8 characters, with letters and numbers. If you leave it empty, we will e-mail you a link to set it.', 'rooster-lms' ) ) . '</span>';
			$describe .= ' ' . $id . '-hint';
		}
		$max = 'email' === $key ? 100 : ( 'password' === $key ? 200 : ( 'phone' === $key ? 30 : Fields::MAX_TEXT ) );
		return '<p class="rooster-lms-field rooster-lms-field--' . esc_attr( str_replace( '_', '-', $key ) ) . '">' . $label
			. '<input class="rooster-lms-register__input" type="' . esc_attr( $type ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $key ) . '" maxlength="' . esc_attr( (string) $max ) . '" autocomplete="' . esc_attr( $autocomplete ) . '"' . ( $required ? ' required' : '' ) . ( 'password' === $key && $required ? ' minlength="8"' : '' ) . ' aria-describedby="' . esc_attr( $describe ) . '">'
			. $hint . $error . '</p>';
	}

	private static function consents( RegistrationForm $form, string $uid ): string {
		$html = '';
		foreach ( $form->consents as $key => $def ) {
			if ( ! $def['shown'] ) {
				continue;
			}
			$id   = $uid . '-consent-' . $key;
			$text = match ( $key ) {
				/* translators: %s: the link "privacy policy". */
				'privacy' => sprintf( esc_html__( 'I have read the %s.', 'rooster-lms' ), self::link( Fields::privacy_url(), __( 'privacy policy', 'rooster-lms' ) ) ),
				/* translators: %s: the link "terms and conditions". */
				'terms' => sprintf( esc_html__( 'I accept the %s.', 'rooster-lms' ), self::link( Fields::terms_url(), __( 'terms and conditions', 'rooster-lms' ) ) ),
				default => esc_html__( 'Tell me about related lessons and courses.', 'rooster-lms' ) . '<br>' . esc_html__( 'I can unsubscribe at any time.', 'rooster-lms' ),
			};
			$checked = 'offers' === $key && ConsentService::soft_optin();
			$html   .= '<p class="rooster-lms-field rooster-lms-field--consent rooster-lms-field--consent-' . esc_attr( $key ) . '">'
				. '<input class="rooster-lms-register__check" type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( 'consent_' . $key ) . '" value="1"' . ( $def['required'] ? ' required' : '' ) . ( $checked ? ' checked' : '' ) . ' aria-describedby="' . esc_attr( $id ) . '-error">'
				. ' <label class="rooster-lms-register__consent-label" for="' . esc_attr( $id ) . '">' . $text . '</label>'
				. '<span class="rooster-lms-field__error" id="' . esc_attr( $id ) . '-error" data-rl-error="' . esc_attr( 'consent_' . $key ) . '" hidden></span></p>';
		}
		return $html;
	}

	private static function link( string $url, string $text ): string {
		return '' === $url ? esc_html( $text ) : '<a class="rooster-lms-register__link" href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $text ) . '</a>';
	}

	private static function status(): string {
		return \RoosterLMS\Blocks\Request::key( Urls::STATUS_ARG );
	}

	private static function enqueue(): void {
		foreach ( self::$view_modules as $id ) {
			wp_enqueue_script_module( $id );
		}
	}
}
