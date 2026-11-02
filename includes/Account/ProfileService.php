<?php

namespace RoosterLMS\Account;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Providers;
use RoosterLMS\Orgs\NameUtils;

defined( 'ABSPATH' ) || exit;

final class ProfileService {

	public const PASSWORD_TRIES = 5;

	public const PASSWORD_MIN = 8;

	public static function profile( int $user_id, ?\WP_User $user = null ): array {
		$user = null !== $user && (int) $user->ID === $user_id ? $user : self::user( $user_id );
		return array(
			'first_name'      => (string) $user->first_name,
			'last_name'       => (string) $user->last_name,
			'display_name'    => (string) $user->display_name,
			'email'           => (string) $user->user_email,
			'email_locked'    => self::email_locked( $user_id ),
			'locale'          => (string) $user->locale,
			'display_choices' => self::display_choices( $user ),
			'languages'       => self::languages(),
			'sessions'        => self::other_sessions( $user_id ),
		);
	}

	public static function messages(): array {
		return array(
			'name'           => __( 'Enter a valid name (letters, spaces, hyphens and apostrophes).', 'rooster-lms' ),
			'display_name'   => __( 'Choose one of the names offered.', 'rooster-lms' ),
			'email'          => __( 'Enter a valid e-mail address.', 'rooster-lms' ),
			'email_taken'    => __( 'Another account already uses this e-mail address.', 'rooster-lms' ),
			'email_locked'   => __( 'Your organisation manages your e-mail address. Ask your manager to change it.', 'rooster-lms' ),
			'password_wrong' => __( 'Your current password is not correct.', 'rooster-lms' ),
			'password_match' => __( 'The new passwords do not match.', 'rooster-lms' ),
			'password_weak'  => __( 'Choose a password of at least 8 characters with letters and numbers, not your name or e-mail address.', 'rooster-lms' ),
			'too_many'       => __( 'Too many tries. Wait an hour and try again.', 'rooster-lms' ),
			'language'       => __( 'Choose one of the languages offered.', 'rooster-lms' ),
			'request'        => __( 'Choose what to ask for.', 'rooster-lms' ),
			'duplicate'      => __( 'You have already asked for this. Check your e-mail to confirm it.', 'rooster-lms' ),
		);
	}

	public static function email_locked( int $user_id ): bool {
		return null !== Services::member_repo()->current_for_user( $user_id );
	}

	public static function update( int $user_id, array $data ): array {
		$user   = self::user( $user_id );
		$change = array( 'ID' => $user_id );
		foreach ( array( 'first_name', 'last_name' ) as $key ) {
			if ( ! array_key_exists( $key, $data ) ) {
				continue;
			}
			$value = trim( sanitize_text_field( (string) $data[ $key ] ) );
			if ( '' !== $value && ( mb_strlen( $value ) > 60 || ! NameUtils::is_valid_name( $value ) ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'name' ) );
			}
			$change[ $key ] = $value;
		}
		if ( array_key_exists( 'display_name', $data ) ) {
			$value   = trim( sanitize_text_field( (string) $data['display_name'] ) );
			$preview = clone $user;
			foreach ( array( 'first_name', 'last_name' ) as $key ) {
				if ( isset( $change[ $key ] ) ) {
					$preview->$key = $change[ $key ];
				}
			}
			if ( ! in_array( $value, self::display_choices( $preview ), true ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'display_name' ) );
			}
			$change['display_name'] = $value;
		}
		if ( array_key_exists( 'email', $data ) && strtolower( trim( (string) $data['email'] ) ) !== strtolower( (string) $user->user_email ) ) {
			if ( self::email_locked( $user_id ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'email_locked' ) );
			}
			$email = sanitize_email( (string) $data['email'] );
			if ( '' === $email || ! is_email( $email ) || ! NameUtils::is_valid_email( $email ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'email' ) );
			}
			if ( ! wp_check_password( (string) ( $data['current_password'] ?? '' ), (string) $user->user_pass, $user_id ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'password_wrong' ) );
			}
			$owner = email_exists( $email );
			if ( false !== $owner && (int) $owner !== $user_id ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'email_taken' ) );
			}
			$change['user_email'] = $email;
		}
		if ( array_key_exists( 'locale', $data ) ) {
			$locale = (string) $data['locale'];
			if ( '' !== $locale && ! isset( self::languages()[ $locale ] ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'language' ) );
			}
			$change['locale'] = $locale;
		}
		if ( count( $change ) > 1 ) {
			$result = wp_update_user( $change );
			if ( is_wp_error( $result ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'email' ) );
			}
			clean_user_cache( $user_id );
			Services::people()->sync( $user_id );
		}
		return self::profile( $user_id );
	}

	public static function change_password( int $user_id, string $current, string $password, string $repeat ): void {
		$user = self::user( $user_id );
		$key  = 'rooster_lms_pw_tries_' . $user_id;
		$used = (int) get_transient( $key );
		if ( $used >= self::PASSWORD_TRIES ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'too_many' ) );
		}
		set_transient( $key, $used + 1, HOUR_IN_SECONDS );
		if ( ! wp_check_password( $current, (string) $user->user_pass, $user_id ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'password_wrong' ) );
		}
		if ( $password !== $repeat ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'password_match' ) );
		}
		if ( ! self::strong( $password, $user ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'password_weak' ) );
		}
		$result = wp_update_user(
			array(
				'ID'        => $user_id,
				'user_pass' => $password,
			)
		);
		if ( is_wp_error( $result ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'password_weak' ) );
		}
	}

	public static function strong( string $password, \WP_User $user ): bool {
		$length = mb_strlen( $password );
		if ( $length < self::PASSWORD_MIN ) {
			return false;
		}
		if ( $length < 16 && ( 1 !== preg_match( '/\p{L}/u', $password ) || 1 !== preg_match( '/\d/', $password ) ) ) {
			return false;
		}
		$lower = mb_strtolower( $password );
		foreach ( array( (string) $user->user_login, (string) strtok( (string) $user->user_email, '@' ), (string) $user->first_name, (string) $user->last_name ) as $word ) {
			$word = mb_strtolower( trim( $word ) );
			if ( mb_strlen( $word ) >= 3 && str_contains( $lower, $word ) ) {
				return false;
			}
		}
		return true;
	}

	public static function other_sessions( int $user_id ): int {
		$all   = \WP_Session_Tokens::get_instance( $user_id )->get_all();
		$token = wp_get_session_token();
		return max( 0, count( $all ) - ( '' !== $token && null !== \WP_Session_Tokens::get_instance( $user_id )->get( $token ) ? 1 : 0 ) );
	}

	public static function end_other_sessions( int $user_id ): int {
		$before = self::other_sessions( $user_id );
		$token  = wp_get_session_token();
		$tokens = \WP_Session_Tokens::get_instance( $user_id );
		if ( '' !== $token ) {
			$tokens->destroy_others( $token );
		} else {
			$tokens->destroy_all();
		}
		return $before;
	}

	public static function data_request( int $user_id, string $type ): int {
		$user   = self::user( $user_id );
		$action = match ( $type ) {
			'export' => 'export_personal_data',
			'erase' => 'remove_personal_data',
			default => '',
		};
		if ( '' === $action ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'request' ) );
		}
		$id = wp_create_user_request( (string) $user->user_email, $action );
		if ( is_wp_error( $id ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'duplicate' ) );
		}
		wp_send_user_request( (int) $id );
		return (int) $id;
	}

	public static function display_choices( \WP_User $user ): array {
		$first = trim( (string) $user->first_name );
		$last  = trim( (string) $user->last_name );
		$out   = array( (string) $user->display_name, (string) $user->nickname, (string) $user->user_login );
		if ( '' !== $first ) {
			$out[] = $first;
		}
		if ( '' !== $last ) {
			$out[] = $last;
		}
		if ( '' !== $first && '' !== $last ) {
			$out[] = $first . ' ' . $last;
			$out[] = $last . ' ' . $first;
		}
		return array_values( array_unique( array_filter( array_map( 'trim', $out ), static fn( string $v ): bool => '' !== $v ) ) );
	}

	public static function languages(): array {
		$locales = array( 'en_US' );
		foreach ( Providers::current()->languages() as $lang ) {
			$locales[] = (string) Providers::current()->locale( (string) $lang );
		}
		$locales = array_merge( $locales, get_available_languages() );
		$out     = array();
		foreach ( array_unique( array_filter( $locales ) ) as $locale ) {
			if ( 1 !== preg_match( '/^[a-zA-Z]{2,3}(?:_[a-zA-Z0-9]{2,8})*$/', (string) $locale ) ) {
				continue;
			}
			$name           = class_exists( '\Locale' ) ? (string) \Locale::getDisplayName( (string) $locale, (string) $locale ) : '';
			$out[ $locale ] = '' !== $name ? $name : Language::normalize( (string) $locale );
		}
		asort( $out, SORT_NATURAL | SORT_FLAG_CASE );
		return $out;
	}

	private static function user( int $user_id ): \WP_User {
		$user = Users::get( $user_id );
		if ( null === $user ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $user;
	}
}
