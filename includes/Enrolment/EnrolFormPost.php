<?php

namespace RoosterLMS\Enrolment;

use RoosterLMS\Admin\Request as Posted;
use RoosterLMS\Blocks\Learner;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Commerce\WooCommerce\BuyButton;
use RoosterLMS\Content\EnrolPolicy;
use RoosterLMS\Core\Leads;
use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Learn\LessonNav;
use RoosterLMS\Orgs\NameUtils;
use RoosterLMS\Registration\Front\Fields;
use RoosterLMS\Registration\Front\Mails;
use RoosterLMS\Registration\Front\RateLimiter;
use RoosterLMS\Registration\Front\RegisterError;
use RoosterLMS\Registration\Front\Registrar;
use RoosterLMS\Registration\Front\Submission;
use RoosterLMS\Registration\RegistrationForm;
use RoosterLMS\Routing\Urls;

defined( 'ABSPATH' ) || exit;

final class EnrolFormPost {

	public const FIELD = 'rooster_lms_enrol_form';

	public const NONCE       = 'rooster_lms_enrol_form';
	public const NONCE_FIELD = 'rooster_lms_enrol_nonce';

	public const STATUS_ARG = 'rl_enrol';

	public const SENT = 'sent';

	public const COURSE_ARG = 'rl_course';

	public const EXTRA = 'enrol_course';

	public const NAME_MAX = 121;

	private static ?array $state = null;

	public static function register(): void {
		if ( false !== has_action( 'wp_loaded', array( self::class, 'handle' ) ) ) {
			return;
		}
		add_action( 'wp_loaded', array( self::class, 'handle' ), 20 );
		add_action( 'rooster_lms_registered', array( self::class, 'registered' ), 10, 4 );
		add_filter( 'removable_query_args', array( self::class, 'removable_query_args' ) );
	}

	public static function handle(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method || ! Request::has( self::FIELD ) || is_admin() || wp_doing_ajax() ) {
			return;
		}
		nocache_headers();
		if ( ! Posted::posted_nonce_valid( self::NONCE_FIELD, self::NONCE ) ) {
			self::$state = array(
				'anchor' => '',
				'notice' => RegisterError::message_of( RegisterError::EXPIRED_FORM ),
				'errors' => array(),
				'values' => self::blank(),
			);
			return;
		}
		$post = array(
			'course' => Posted::posted_int( 'course' ),
			'name'   => Posted::posted_text( 'name', self::NAME_MAX + 20 ),
			'email'  => Posted::posted_text( 'email', 120 ),
			'terms'  => Posted::posted_flag( 'terms' ),
			'anchor' => sanitize_html_class( Posted::posted_key( 'anchor' ) ),
			'lang'   => Posted::posted_key( 'lang' ),
			'trap'   => Posted::posted_text( Submission::HONEYPOT, 200 ),
		);
		foreach ( \RoosterLMS\Events\Notify::CAPTCHA_FIELDS as $name ) {
			if ( Posted::posted_has( $name ) ) {
				$post['captcha'][ $name ] = Posted::posted_text( $name, 4000 );
			}
		}
		$origin = isset( $_SERVER['HTTP_ORIGIN'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_ORIGIN'] ) ) : '';
		$result = self::process( $post, $origin );
		if ( isset( $result['redirect'] ) ) {
			wp_safe_redirect( $result['redirect'] );
			exit;
		}
		self::$state = $result['state'];
	}

	public static function process( array $post, string $origin = '' ): array {
		$user_id = get_current_user_id();
		$values  = array(
			'course' => max( 0, (int) ( $post['course'] ?? 0 ) ),
			'name'   => trim( (string) ( $post['name'] ?? '' ) ),
			'email'  => strtolower( trim( sanitize_email( (string) ( $post['email'] ?? '' ) ) ) ),
			'terms'  => ! empty( $post['terms'] ),
		);
		$user    = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( $user instanceof \WP_User ) {
			$values['email'] = strtolower( (string) $user->user_email );
		}
		$anchor = (string) ( $post['anchor'] ?? '' );
		$refuse = static fn( string $notice, array $errors = array() ): array => array(
			'state' => array(
				'anchor' => $anchor,
				'notice' => $notice,
				'errors' => $errors,
				'values' => $values,
			),
		);
		$home   = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( '' !== $origin && strtolower( (string) wp_parse_url( $origin, PHP_URL_HOST ) ) !== $home ) {
			return $refuse( RegisterError::message_of( RegisterError::EXPIRED_FORM ) );
		}
		$course = $values['course'] > 0 ? Services::course_repo()->get( $values['course'] ) : null;
		$errors = self::errors( $values, $course, $user_id );
		if ( array() !== $errors ) {
			return $refuse( RegisterError::message_of( RegisterError::INVALID ), $errors );
		}
		$course_id        = (int) $values['course'];
		[ $first, $last ] = self::split_name( $values['name'] );
		if ( '' !== trim( (string) ( $post['trap'] ?? '' ) ) ) {
			return array( 'redirect' => self::sent_url( $anchor ) );
		}
		try {
			if ( null !== $course && EnrolPolicy::PURCHASE === $course->enrol_policy ) {
				return self::buy( $course_id, $user_id, $first, $last, $values['email'], $refuse );
			}
			if ( $user_id > 0 ) {
				return self::enrol( $course_id, $user_id, $refuse );
			}
			return self::join( $course_id, $first, $last, $values['email'], (string) ( $post['lang'] ?? '' ), is_array( $post['captcha'] ?? null ) ? $post['captcha'] : array(), $anchor, $refuse );
		} catch ( DomainError | DbError $e ) {
			unset( $e );
			return $refuse( __( 'Your enrolment could not be completed. Please try again.', 'rooster-lms' ) );
		}
	}

	public static function errors( array $values, ?\RoosterLMS\Content\Course $course, int $user_id ): array {
		$messages = Submission::messages();
		$errors   = array();
		if ( null === $course || ! $course->is_active() || ! in_array( $course->enrol_policy, array( EnrolPolicy::OPEN, EnrolPolicy::PURCHASE ), true )
			|| ! Services::gate()->can_view_course( $user_id, $course->id )->allowed ) {
			$errors['course'] = __( 'Choose a course from the list.', 'rooster-lms' );
		}
		if ( '' === $values['name'] ) {
			$errors['name'] = __( 'Fill in this field.', 'rooster-lms' );
		} else {
			[ $first, $last ] = self::split_name( $values['name'] );
			$ok               = mb_strlen( $values['name'] ) <= self::NAME_MAX && mb_strlen( $first ) <= 60 && NameUtils::is_valid_name( $first )
				&& ( '' === $last || ( mb_strlen( $last ) <= 60 && NameUtils::is_valid_name( $last ) ) );
			if ( ! $ok ) {
				$errors['name'] = $messages['first_name'];
			}
		}
		if ( $user_id <= 0 ) {
			if ( '' === $values['email'] ) {
				$errors['email'] = __( 'Fill in this field.', 'rooster-lms' );
			} elseif ( strlen( $values['email'] ) > 100 || ! is_email( $values['email'] ) || ! NameUtils::is_valid_email( $values['email'] ) ) {
				$errors['email'] = $messages['email'];
			}
		}
		if ( ! $values['terms'] ) {
			$errors['terms'] = __( 'Please accept the terms and the privacy policy.', 'rooster-lms' );
		}
		return $errors;
	}

	public static function split_name( string $name ): array {
		$name = trim( (string) preg_replace( '/\s+/u', ' ', $name ) );
		$at   = mb_strrpos( $name, ' ' );
		if ( false === $at ) {
			return array( $name, '' );
		}
		return array( mb_substr( $name, 0, $at ), mb_substr( $name, $at + 1 ) );
	}

	private static function buy( int $course_id, int $user_id, string $first, string $last, string $email, callable $refuse ): array {
		if ( ! function_exists( 'WC' ) || ! function_exists( 'wc_get_product' ) || ! class_exists( BuyButton::class ) ) {
			return $refuse( __( 'This course is not on sale at the moment.', 'rooster-lms' ) );
		}
		if ( BuyButton::holds_course( $user_id, $course_id ) ) {
			return array( 'redirect' => self::course_url( $course_id, $user_id ) );
		}
		$offer   = BuyButton::offer( $course_id );
		$product = null === $offer ? null : wc_get_product( $offer->variation_id > 0 ? $offer->variation_id : $offer->product_id );
		if ( ! $product instanceof \WC_Product || ! $product->is_purchasable() ) {
			return $refuse( __( 'This course is not on sale at the moment.', 'rooster-lms' ) );
		}
		if ( 0 === Services::capacity()->remaining( $course_id ) ) {
			return $refuse( __( 'No places left.', 'rooster-lms' ) );
		}
		$customer = WC()->customer;
		if ( $customer instanceof \WC_Customer ) {
			$session = WC()->session;
			if ( $user_id <= 0 && $session instanceof \WC_Session_Handler && ! $session->has_session() ) {
				$session->set_customer_session_cookie( true );
			}
			$customer->set_billing_first_name( $first );
			$customer->set_billing_last_name( $last );
			if ( $user_id <= 0 || '' === (string) $customer->get_billing_email() ) {
				$customer->set_billing_email( $email );
			}
			$customer->save();
		}
		return array( 'redirect' => BuyButton::buy_url( $product ) );
	}

	private static function enrol( int $course_id, int $user_id, callable $refuse ): array {
		if ( Learner::is_enrolled( $user_id, $course_id ) ) {
			return array( 'redirect' => self::course_url( $course_id, $user_id ) );
		}
		if ( 0 === Services::capacity()->remaining( $course_id ) ) {
			return $refuse( __( 'No places left.', 'rooster-lms' ) );
		}
		$decision = Services::gate()->can_enrol( $user_id, $course_id );
		if ( ! $decision->allowed ) {
			return $refuse(
				AccessReason::LOCKED_PREREQUISITE === $decision->reason
					? __( 'Complete the required courses first.', 'rooster-lms' )
					: __( 'This course is not open for enrolment.', 'rooster-lms' )
			);
		}
		Services::grants()->grant( 0, $user_id, $course_id, GrantSource::SELF, Actor::learner( $user_id ) );
		$first = Learner::outline( $course_id )->first();
		$url   = null === $first ? self::course_url( $course_id, $user_id ) : Urls::item_url( $course_id, $first->id );
		return array( 'redirect' => add_query_arg( LessonNav::SAID, 'enrolled', $url ) );
	}

	private static function join( int $course_id, string $first, string $last, string $email, string $lang, array $captcha, string $anchor, callable $refuse ): array {
		if ( ! get_option( 'users_can_register' ) ) {
			return $refuse( RegisterError::message_of( RegisterError::CLOSED ) );
		}
		if ( 0 === Services::capacity()->remaining( $course_id ) ) {
			return $refuse( __( 'No places left.', 'rooster-lms' ) );
		}
		$form = Services::registration_forms()->default_form();
		$verdict = apply_filters( 'rooster_lms_registration_captcha_verify', true, $captcha + array( 'email' => $email ), $form );
		if ( true !== $verdict ) {
			return $refuse( $verdict instanceof \WP_Error && '' !== $verdict->get_error_message() ? sanitize_text_field( $verdict->get_error_message() ) : RegisterError::message_of( RegisterError::CAPTCHA ) );
		}
		$limits = RateLimiter::limits();
		if ( ! RateLimiter::hit(
			array(
				'ip:' . RateLimiter::client_ip() => $limits['ip'],
				'email:' . $email                => $limits['email'],
			)
		) ) {
			return $refuse( RegisterError::message_of( RegisterError::RATE_LIMITED ) );
		}
		$user = get_user_by( 'email', $email );
		if ( $user instanceof \WP_User ) {
			Mails::existing( $user );
			return array( 'redirect' => self::sent_url( $anchor ) );
		}
		$lang    = Language::normalize( $lang );
		$lang    = '' !== $lang ? $lang : Switcher::current();
		$payload = self::payload( $first, $last, $lang, $course_id );
		if ( RegistrationForm::CONFIRM_EMAIL === $form->confirm ) {
			$token = Services::registration_pending()->create( $email, $payload, $form );
			Leads::registration( 0, $email );
			Mails::confirm( $email, $token, $first, $lang );
			return array( 'redirect' => self::sent_url( $anchor ) );
		}
		$new = Registrar::create( $email, $payload );
		if ( $new > 0 ) {
			Registrar::finish( $new, $payload, $form, 0, false );
			Leads::registration( $new, $email );
		}
		return array( 'redirect' => self::sent_url( $anchor ) );
	}

	public static function payload( string $first, string $last, string $lang, int $course_id ): array {
		return array(
			'first_name'    => $first,
			'last_name'     => $last,
			'password_hash' => '',
			'phone'         => '',
			'organisation'  => '',
			'job_role'      => '',
			'consents'      => array(
				'privacy' => true,
				'terms'   => true,
				'offers'  => null,
			),
			'consented_at'  => \RoosterLMS\Core\Clock::now(),
			'privacy_page'  => Fields::privacy_page_id(),
			'terms_page'    => Fields::terms_page_id(),
			'lang'          => $lang,
			'variant'       => '',
			'extras'        => array( self::EXTRA => $course_id ),
		);
	}

	public static function registered( $user_id, $form_id = 0, $flow_id = 0, $data = array() ): void {
		unset( $form_id, $flow_id );
		$user_id   = (int) $user_id;
		$course_id = is_array( $data ) && is_array( $data['extras'] ?? null ) ? (int) ( $data['extras'][ self::EXTRA ] ?? 0 ) : 0;
		if ( $user_id <= 0 || $course_id <= 0 ) {
			return;
		}
		try {
			$course = Services::course_repo()->get( $course_id );
			if ( null === $course || EnrolPolicy::OPEN !== $course->enrol_policy || Learner::is_enrolled( $user_id, $course_id ) ) {
				return;
			}
			if ( Services::gate()->can_enrol( $user_id, $course_id )->allowed ) {
				Services::grants()->grant( 0, $user_id, $course_id, GrantSource::SELF, Actor::learner( $user_id ) );
			}
		} catch ( DomainError | DbError $e ) {
			unset( $e );
		}
	}

	public static function state(): ?array {
		return self::$state;
	}

	public static function reset(): void {
		self::$state = null;
	}

	public static function removable_query_args( $args ): array {
		return array_values( array_unique( array_merge( (array) $args, array( self::STATUS_ARG ) ) ) );
	}

	public static function action_url( string $anchor ): string {
		return Request::url( array( self::FIELD => '1' ), array( self::STATUS_ARG, LessonNav::SAID ) ) . ( '' !== $anchor ? '#' . rawurlencode( $anchor ) : '' );
	}

	private static function sent_url( string $anchor ): string {
		return Request::url( array( self::STATUS_ARG => self::SENT ), array( self::FIELD, LessonNav::SAID ) ) . ( '' !== $anchor ? '#' . rawurlencode( $anchor ) : '' );
	}

	private static function course_url( int $course_id, int $user_id ): string {
		$url = $user_id > 0 ? Urls::first_item_url( $course_id, $user_id ) : '';
		if ( '' === $url ) {
			$first = Learner::outline( $course_id )->first();
			$url   = null === $first ? '' : Urls::item_url( $course_id, $first->id );
		}
		if ( '' === $url ) {
			$course = Services::course_repo()->get( $course_id );
			$url    = null === $course ? '' : (string) get_permalink( $course->home_post_id );
		}
		return '' !== $url ? $url : home_url( '/' );
	}

	private static function blank(): array {
		return array(
			'course' => 0,
			'name'   => '',
			'email'  => '',
			'terms'  => false,
		);
	}
}
