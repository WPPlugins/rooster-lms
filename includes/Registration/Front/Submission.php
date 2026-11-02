<?php

namespace RoosterLMS\Registration\Front;

use RoosterLMS\Account\ProfileService;
use RoosterLMS\Core\Leads;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\NameUtils;
use RoosterLMS\Registration\FormService;
use RoosterLMS\Registration\RegistrationForm;
use RoosterLMS\Admin\Request as AdminRequest;

defined( 'ABSPATH' ) || exit;

final class Submission {

	public const NONCE = 'rooster_lms_register';

	public const NONCE_FIELD = '_rl_nonce';

	public const HONEYPOT = 'rl_website';

	public const ACTION = 'rooster_lms_register';

	public const SENT = 'sent';

	public const CREATED = 'created';

	public const LINK_SENT = 'link_sent';

	public static function submit( array $params ): array {
		$form = self::open_checks( $params );
		if ( '' !== trim( (string) ( $params[ self::HONEYPOT ] ?? '' ) ) ) {
			return self::sent();
		}
		self::captcha( $params, $form );
		$email = strtolower( trim( sanitize_email( (string) ( $params['email'] ?? '' ) ) ) );
		self::limit( $email );
		$clean = self::validate( $form, $params );
		$user  = get_user_by( 'email', $clean['email'] );
		if ( $user instanceof \WP_User ) {
			Mails::existing( $user );
			return self::sent();
		}
		if ( RegistrationForm::CONFIRM_EMAIL === $form->confirm ) {
			$token = Services::registration_pending()->create( $clean['email'], $clean['payload'], $form, $clean['flow_id'] );
			Leads::registration( 0, $clean['email'] );
			Mails::confirm( $clean['email'], $token, (string) $clean['payload']['first_name'], (string) $clean['payload']['lang'] );
			return self::sent();
		}
		$user_id = Registrar::create( $clean['email'], $clean['payload'] );
		if ( $user_id <= 0 ) {
			return self::sent();
		}
		$result = Registrar::finish( $user_id, $clean['payload'], $form, $clean['flow_id'], false, (string) ( $params['password'] ?? '' ) );
		Leads::registration( $user_id, $clean['email'] );
		return $result;
	}

	public static function resend( array $params ): array {
		self::open_checks( $params );
		if ( '' !== trim( (string) ( $params[ self::HONEYPOT ] ?? '' ) ) ) {
			return self::sent();
		}
		$email = strtolower( trim( sanitize_email( (string) ( $params['email'] ?? '' ) ) ) );
		self::limit( $email );
		if ( '' === $email || ! NameUtils::is_valid_email( $email ) ) {
			RegisterError::raise( RegisterError::INVALID, array( 'email' => self::messages()['email'] ) );
		}
		$user = get_user_by( 'email', $email );
		if ( $user instanceof \WP_User ) {
			Mails::existing( $user );
			return self::sent();
		}
		$pending = PendingReader::renew( $email );
		if ( null !== $pending ) {
			Mails::confirm( $email, $pending['token'], (string) ( $pending['payload']['first_name'] ?? '' ), (string) ( $pending['payload']['lang'] ?? '' ) );
		}
		return self::sent();
	}

	public static function validate( RegistrationForm $form, array $params ): array {
		$messages = self::messages();
		$errors   = array();
		$values   = array();
		foreach ( FormService::FIELD_KEYS as $key ) {
			$values[ $key ] = '';
		}
		$flow_id = 0;
		foreach ( $form->fields as $field ) {
			if ( ! $field['shown'] ) {
				continue;
			}
			$key = $field['key'];
			if ( 'registration_type' === $key ) {
				$types = Fields::types( $form );
				if ( array() === $types ) {
					continue;
				}
				$chosen = absint( $params['registration_type'] ?? 0 );
				if ( $chosen > 0 && ! in_array( $chosen, array_column( $types, 'id' ), true ) ) {
					$errors[ $key ] = $messages['registration_type'];
				} elseif ( 0 === $chosen && $field['required'] ) {
					$errors[ $key ] = $messages['required'];
				}
				$flow_id = $chosen;
				continue;
			}
			$raw = $params[ $key ] ?? '';
			$raw = is_scalar( $raw ) ? (string) $raw : '';
			if ( 'password' === $key ) {
				$values[ $key ] = $raw;
				if ( '' === $raw ) {
					if ( $field['required'] ) {
						$errors[ $key ] = $messages['required'];
					}
					continue;
				}
				$probe             = new \WP_User();
				$probe->user_login = '';
				$probe->user_email = (string) ( $params['email'] ?? '' );
				$probe->first_name = (string) ( $params['first_name'] ?? '' );
				$probe->last_name  = (string) ( $params['last_name'] ?? '' );
				if ( strlen( $raw ) > 200 || ! ProfileService::strong( $raw, $probe ) ) {
					$errors[ $key ] = $messages['password'];
				}
				continue;
			}
			$value          = trim( sanitize_text_field( $raw ) );
			$values[ $key ] = $value;
			if ( '' === $value ) {
				if ( $field['required'] ) {
					$errors[ $key ] = $messages['required'];
				}
				continue;
			}
			$ok = match ( $key ) {
				'first_name', 'last_name' => mb_strlen( $value ) <= 60 && NameUtils::is_valid_name( $value ),
				'email' => strlen( $value ) <= 100 && is_email( $value ) && NameUtils::is_valid_email( $value ),
				'phone' => 1 === preg_match( '/^\+?[0-9 ().\-]{5,30}$/', $value ),
				default => mb_strlen( $value ) <= Fields::MAX_TEXT,
			};
			if ( ! $ok ) {
				$errors[ $key ] = $messages[ $key ] ?? $messages['text'];
			}
		}
		$consents = array();
		foreach ( FormService::CONSENT_KEYS as $key ) {
			$def = $form->consents[ $key ] ?? array(
				'shown'    => false,
				'required' => false,
			);
			if ( ! $def['shown'] ) {
				$consents[ $key ] = null;
				continue;
			}
			$given            = ! empty( $params[ 'consent_' . $key ] ) && '0' !== (string) $params[ 'consent_' . $key ];
			$consents[ $key ] = $given;
			if ( $def['required'] && ! $given ) {
				$errors[ 'consent_' . $key ] = 'terms' === $key ? $messages['terms'] : $messages['privacy'];
			}
		}
		$variant = sanitize_key( (string) ( $params['variant'] ?? '' ) );
		$more = apply_filters(
			'rooster_lms_registration_validate',
			array(
				'errors' => array(),
				'extras' => array(),
			),
			$params,
			$form,
			$variant
		);
		foreach ( (array) ( $more['errors'] ?? array() ) as $name => $text ) {
			$errors[ sanitize_key( (string) $name ) ] = sanitize_text_field( (string) $text );
		}
		if ( array() !== $errors ) {
			RegisterError::raise( RegisterError::INVALID, $errors );
		}
		$email = strtolower( $values['email'] );
		return array(
			'email'   => $email,
			'flow_id' => $flow_id,
			'payload' => array(
				'first_name'    => $values['first_name'],
				'last_name'     => $values['last_name'],
				'password_hash' => '' !== $values['password'] ? wp_hash_password( $values['password'] ) : '',
				'phone'         => $values['phone'],
				'organisation'  => $values['organisation'],
				'job_role'      => $values['job_role'],
				'consents'      => $consents,
				'consented_at'  => \RoosterLMS\Core\Clock::now(),
				'privacy_page'  => true === ( $consents['privacy'] ?? null ) ? Fields::privacy_page_id() : 0,
				'terms_page'    => true === ( $consents['terms'] ?? null ) ? Fields::terms_page_id() : 0,
				'lang'          => self::lang( $params ),
				'variant'       => $variant,
				'extras'        => is_array( $more['extras'] ?? null ) ? $more['extras'] : array(),
			),
		);
	}

	public static function form( int $form_id ): RegistrationForm {
		$forms = Services::registration_forms();
		$form  = $form_id > 0 ? $forms->get( $form_id ) : null;
		return null !== $form && RegistrationForm::ACTIVE === $form->state ? $form : $forms->default_form();
	}

	public static function messages(): array {
		return array(
			'required'          => __( 'This field is required.', 'rooster-lms' ),
			'first_name'        => __( 'Enter a valid name (letters, spaces, hyphens and apostrophes).', 'rooster-lms' ),
			'last_name'         => __( 'Enter a valid name (letters, spaces, hyphens and apostrophes).', 'rooster-lms' ),
			'email'             => __( 'Enter a valid e-mail address.', 'rooster-lms' ),
			'password'          => __( 'Choose a password of at least 8 characters with letters and numbers, not your name or e-mail address.', 'rooster-lms' ),
			'phone'             => __( 'Enter a valid phone number.', 'rooster-lms' ),
			'text'              => __( 'Use at most 100 characters.', 'rooster-lms' ),
			'registration_type' => __( 'Choose a registration type from the list.', 'rooster-lms' ),
			'privacy'           => __( 'Please accept the privacy policy.', 'rooster-lms' ),
			'terms'             => __( 'Please accept the terms and conditions.', 'rooster-lms' ),
		);
	}

	public static function sent(): array {
		return array(
			'status'   => self::SENT,
			'message'  => RegisterBlock::status_text( self::SENT ),
			'redirect' => '',
		);
	}

	public const POSTED_FIELDS = array( 'form_id', 'variant', 'lang', 'resend', self::NONCE_FIELD, self::HONEYPOT, 'consent_privacy', 'consent_terms', 'consent_offers' );

	public static function posted(): array {
		$extra  = apply_filters( 'rooster_lms_registration_posted_fields', \RoosterLMS\Events\Notify::CAPTCHA_FIELDS );
		$names  = array_merge( FormService::FIELD_KEYS, self::POSTED_FIELDS, is_array( $extra ) ? $extra : array() );
		$params = array();
		foreach ( $names as $name ) {
			if ( ! is_string( $name ) || '' === $name || isset( $params[ $name ] ) || ! AdminRequest::posted_has( $name ) ) {
				continue;
			}
			$value = 'password' === $name ? AdminRequest::posted_password( $name ) : AdminRequest::posted_value( $name );
			if ( null !== $value ) {
				$params[ $name ] = $value;
			}
		}
		return $params;
	}

	public static function handle_post(): void {
		$params = AdminRequest::posted_nonce_valid( self::NONCE_FIELD, self::NONCE ) ? self::posted() : array();
		$back   = wp_get_referer();
		$back   = is_string( $back ) && '' !== $back ? remove_query_arg( Urls::STATUS_ARG, $back ) : Urls::outcome_url( '' );
		try {
			$result = ! empty( $params['resend'] ) ? self::resend( $params ) : self::submit( $params );
			$target = '' !== $result['redirect'] ? $result['redirect'] : add_query_arg( Urls::STATUS_ARG, $result['status'], $back );
		} catch ( RegisterError $e ) {
			$target = add_query_arg( Urls::STATUS_ARG, self::short_code( $e->error_code ), $back );
		}
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( $target ) );
		Urls::halt();
	}

	public static function short_code( string $code ): string {
		return str_replace( array( 'rooster_lms_registration_', 'rooster_lms_' ), '', $code );
	}

	private static function open_checks( array $params ): RegistrationForm {
		if ( get_current_user_id() > 0 ) {
			RegisterError::raise( RegisterError::LOGGED_IN );
		}
		if ( ! get_option( 'users_can_register' ) ) {
			RegisterError::raise( RegisterError::CLOSED );
		}
		$nonce = is_string( $params[ self::NONCE_FIELD ] ?? null ) ? sanitize_text_field( $params[ self::NONCE_FIELD ] ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE ) ) {
			RegisterError::raise( RegisterError::EXPIRED_FORM );
		}
		return self::form( absint( $params['form_id'] ?? 0 ) );
	}

	private static function captcha( array $params, RegistrationForm $form ): void {
		$verdict = apply_filters( 'rooster_lms_registration_captcha_verify', true, $params, $form );
		if ( true === $verdict ) {
			return;
		}
		RegisterError::raise( RegisterError::CAPTCHA, array(), $verdict instanceof \WP_Error ? sanitize_text_field( $verdict->get_error_message() ) : '' );
	}

	private static function limit( string $email ): void {
		$limits  = RateLimiter::limits();
		$buckets = array( 'ip:' . RateLimiter::client_ip() => $limits['ip'] );
		if ( '' !== $email ) {
			$buckets[ 'email:' . $email ] = $limits['email'];
		}
		if ( ! RateLimiter::hit( $buckets ) ) {
			RegisterError::raise( RegisterError::RATE_LIMITED );
		}
	}

	private static function lang( array $params ): string {
		$lang = Language::normalize( is_string( $params['lang'] ?? null ) ? (string) $params['lang'] : '' );
		return '' !== $lang ? $lang : Switcher::current();
	}
}
