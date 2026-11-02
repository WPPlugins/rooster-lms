<?php

namespace RoosterLMS\Registration\Front;

defined( 'ABSPATH' ) || exit;

final class RegisterError extends \RuntimeException {

	public const CLOSED = 'rooster_lms_registration_closed';

	public const INVALID = 'rooster_lms_registration_invalid';

	public const EXPIRED_FORM = 'rooster_lms_registration_expired_form';

	public const CAPTCHA = 'rooster_lms_registration_captcha';

	public const RATE_LIMITED = 'rooster_lms_rate_limited';

	public const LOGGED_IN = 'rooster_lms_registration_logged_in';

	public function __construct( public readonly string $error_code, public readonly array $fields = array(), string $text = '' ) {
		parent::__construct( '' !== $text ? $text : self::message_of( $error_code ) );
	}

	public static function raise( string $error_code, array $fields = array(), string $text = '' ): never {
		$exception = new self( $error_code, $fields, $text );
		throw $exception;
	}

	public function status(): int {
		return match ( $this->error_code ) {
			self::RATE_LIMITED => 429,
			self::CLOSED, self::EXPIRED_FORM, self::LOGGED_IN => 403,
			default => 400,
		};
	}

	public static function message_of( string $code ): string {
		return match ( $code ) {
			self::CLOSED => __( 'Registration is closed on this site.', 'rooster-lms' ),
			self::EXPIRED_FORM => __( 'This form has expired. Reload the page and try again.', 'rooster-lms' ),
			self::CAPTCHA => __( 'Please confirm that you are not a robot.', 'rooster-lms' ),
			self::RATE_LIMITED => __( 'Too many tries. Wait an hour and try again.', 'rooster-lms' ),
			self::LOGGED_IN => __( 'You are already logged in.', 'rooster-lms' ),
			default => __( 'Please check the fields marked below.', 'rooster-lms' ),
		};
	}

	public function to_wp_error(): \WP_Error {
		return new \WP_Error(
			$this->error_code,
			$this->getMessage(),
			array(
				'status' => $this->status(),
				'fields' => (object) $this->fields,
			)
		);
	}
}
