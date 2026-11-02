<?php

namespace RoosterLMS\Registration\Front;

use RoosterLMS\Account\AccountUrls;
use RoosterLMS\Consent\ConsentSource;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Notify\Notifier;
use RoosterLMS\Orgs\NameUtils;
use RoosterLMS\Orgs\VerifiedEmail;
use RoosterLMS\Registration\RegistrationForm;

defined( 'ABSPATH' ) || exit;

final class Registrar {

	public static function confirm( string $token, string $password = '', bool $reset = false ): string {
		if ( PendingReader::expired( $token ) ) {
			return Urls::outcome_url( 'expired' );
		}
		$found = Services::registration_pending()->find( $token );
		if ( null === $found ) {
			return Urls::outcome_url( 'expired' );
		}
		if ( ! self::allowed( $found ) ) {
			return Urls::outcome_url( 'closed' );
		}
		if ( false !== email_exists( $found['email'] ) ) {
			Services::registration_pending()->consume( $token );
			return add_query_arg( Urls::STATUS_ARG, 'exists', wp_login_url() );
		}
		$hash = (string) ( $found['payload']['password_hash'] ?? '' );
		if ( '' !== $hash && ! $reset && ( '' === $password || ! wp_check_password( $password, $hash ) ) ) {
			return ConfirmPage::url( $token, 'password' );
		}
		$pending = Services::registration_pending()->consume( $token );
		if ( null === $pending ) {
			return Urls::outcome_url( 'expired' );
		}
		$payload = $pending['payload'];
		if ( $reset ) {
			$payload['password_hash'] = '';
		}
		$user_id = self::create( $pending['email'], $payload, true );
		if ( $user_id <= 0 ) {
			return Urls::outcome_url( 'error' );
		}
		$form   = Submission::form( $pending['form_id'] );
		$result = self::finish( $user_id, $payload, $form, $pending['flow_id'], true, $reset ? '' : $password );
		return '' !== $result['redirect'] ? $result['redirect'] : Urls::outcome_url( $result['status'] );
	}

	public static function allowed( array $pending ): bool {
		$extras = is_array( $pending['payload']['extras'] ?? null ) ? $pending['payload']['extras'] : array();
		return (bool) apply_filters( 'rooster_lms_registration_confirm_allowed', (bool) get_option( 'users_can_register' ), (string) $pending['email'], $extras );
	}

	public static function create( string $email, array $payload, bool $verified = false ): int {
		if ( false !== email_exists( $email ) ) {
			return 0;
		}
		$mark = static function ( $user_id ): void {
			VerifiedEmail::mark( (int) $user_id );
		};
		if ( $verified ) {
			add_action( 'user_register', $mark, 0, 1 );
		}
		$first = (string) ( $payload['first_name'] ?? '' );
		$last  = (string) ( $payload['last_name'] ?? '' );
		$hash  = (string) ( $payload['password_hash'] ?? '' );
		$swap  = static function ( $data ) use ( $hash ) {
			if ( is_array( $data ) && '' !== $hash ) {
				$data['user_pass'] = $hash;
			}
			return $data;
		};
		add_filter( 'wp_pre_insert_user_data', $swap, 1 );
		try {
			$user_id = wp_insert_user(
				array(
					'user_login'   => NameUtils::username( $email, $first, $last ),
					'user_email'   => $email,
					'user_pass'    => wp_generate_password( 32, true, true ),
					'first_name'   => $first,
					'last_name'    => $last,
					'display_name' => '' !== trim( $first . ' ' . $last ) ? trim( $first . ' ' . $last ) : strtok( $email, '@' ),
					'role'         => (string) get_option( 'default_role', 'subscriber' ),
				)
			);
		} finally {
			remove_filter( 'wp_pre_insert_user_data', $swap, 1 );
			remove_action( 'user_register', $mark, 0 );
		}
		if ( is_wp_error( $user_id ) || (int) $user_id <= 0 ) {
			return 0;
		}
		$user_id = (int) $user_id;
		Notifier::mark_new_user( $user_id );
		Services::people()->sync( $user_id );
		$consents = is_array( $payload['consents'] ?? null ) ? $payload['consents'] : array();
		$at       = (string) ( $payload['consented_at'] ?? '' );
		$at       = '' !== $at ? $at : \RoosterLMS\Core\Clock::now();
		Services::people()->record_registration(
			$user_id,
			(string) ( $payload['phone'] ?? '' ),
			true === ( $consents['privacy'] ?? null ) ? $at : null,
			(int) ( $payload['privacy_page'] ?? 0 ),
			true === ( $consents['terms'] ?? null ) ? $at : null,
			(int) ( $payload['terms_page'] ?? 0 )
		);
		wp_new_user_notification( $user_id, null, 'admin' );
		return $user_id;
	}

	public static function finish( int $user_id, array $payload, RegistrationForm $form, int $flow_id, bool $verified, string $password = '' ): array {
		$offers = $payload['consents']['offers'] ?? null;
		if ( is_bool( $offers ) ) {
			Services::consent()->set_offers( $user_id, $offers, ConsentSource::REGISTRATION, Actor::learner( $user_id ) );
		}
		$data = array(
			'phone'        => (string) ( $payload['phone'] ?? '' ),
			'organisation' => (string) ( $payload['organisation'] ?? '' ),
			'job_role'     => (string) ( $payload['job_role'] ?? '' ),
			'lang'         => (string) ( $payload['lang'] ?? '' ),
			'variant'      => (string) ( $payload['variant'] ?? '' ),
			'consents'     => is_array( $payload['consents'] ?? null ) ? $payload['consents'] : array(),
			'extras'       => is_array( $payload['extras'] ?? null ) ? $payload['extras'] : array(),
			'verified'     => $verified,
		);
		do_action( 'rooster_lms_registered', $user_id, $form->id, $flow_id, $data );

		$user   = get_userdata( $user_id );
		$chosen = '' !== (string) ( $payload['password_hash'] ?? '' );
		if ( ! $chosen && $user instanceof \WP_User ) {
			Mails::set_password( $user, $data['lang'] );
		}
		$login = (bool) apply_filters( 'rooster_lms_registration_login', $chosen && '' !== $password, $user_id, $data );
		$signed = $login && $user instanceof \WP_User && '' !== $password && ! is_wp_error(
			wp_signon(
				array(
					'user_login'    => $user->user_login,
					'user_password' => $password,
					'remember'      => false,
				),
				is_ssl()
			)
		);
		if ( $signed ) {
			$status = Submission::CREATED;
			$url    = '' !== $form->redirect ? $form->redirect : ( AccountUrls::has_page() ? AccountUrls::url() : home_url( '/' ) );
		} elseif ( $chosen ) {
			$status = 'created_login';
			$url    = add_query_arg( Urls::STATUS_ARG, 'created_login', wp_login_url() );
		} else {
			return array(
				'status'   => Submission::LINK_SENT,
				'message'  => RegisterBlock::status_text( Submission::LINK_SENT ),
				'redirect' => '',
			);
		}
		$data['signed_in'] = $signed;
		$url = apply_filters( 'rooster_lms_registration_redirect', $url, $user_id, $form->id, $flow_id, $data );
		$url = wp_validate_redirect( is_string( $url ) ? $url : '', home_url( '/' ) );
		return array(
			'status'   => Submission::CREATED,
			'message'  => RegisterBlock::status_text( $status ),
			'redirect' => $url,
		);
	}
}
