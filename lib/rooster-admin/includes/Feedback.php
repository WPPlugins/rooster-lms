<?php

namespace Rooster\Admin;

defined( 'ABSPATH' ) || exit;

final class Feedback {

	public const ROUTE = '/feedback';

	public const FILTER = 'rooster/admin/feedback_sender';

	public const DIALOG_ID = 'rooster-admin-feedback';

	public const MAX_MESSAGE = 8000;

	public static function categories(): array {
		return array(
			'idea'    => __( 'An idea', 'rooster-lms' ),
			'problem' => __( 'Something is broken', 'rooster-lms' ),
			'praise'  => __( 'Something you like', 'rooster-lms' ),
			'other'   => __( 'Something else', 'rooster-lms' ),
		);
	}

	public static function sender( string $product ): ?callable {
		$sender = apply_filters( 'rooster/admin/feedback_sender', null, $product );
		return is_callable( $sender ) ? $sender : null;
	}

	public static function can_send( array $product ): bool {
		return current_user_can( (string) ( $product['home']['capability'] ?? 'manage_options' ) );
	}

	public static function applies( array $product ): bool {
		return self::can_send( $product ) && null !== self::sender( (string) $product['slug'] );
	}

	public static function button(): string {
		$label = __( 'Send feedback or an idea', 'rooster-lms' );
		return '<li class="rooster-admin-topbar__item"><button type="button" class="rooster-admin-iconlink is-feedback" data-ra-feedback="" aria-label="' . esc_attr( $label ) . '" data-ra-tip="' . esc_attr( $label ) . '">' . Icons::ui( 'bulb' ) . '</button></li>';
	}

	public static function screen(): string {
		$page = (string) ( $GLOBALS['plugin_page'] ?? '' );
		if ( '' === $page && function_exists( 'get_current_screen' ) ) {
			$screen = get_current_screen();
			$page   = null !== $screen ? (string) $screen->id : '';
		}
		return self::clean_screen( $page );
	}

	public static function clean_screen( string $slug ): string {
		$slug = strtolower( trim( $slug ) );
		return 1 === preg_match( '/^[a-z0-9][a-z0-9_:.-]{0,63}$/', $slug ) ? $slug : '';
	}

	public static function dialog( array $product ): string {
		$id    = self::DIALOG_ID;
		$name  = (string) $product['name'];
		$host  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$user  = wp_get_current_user();
		$email = '' !== (string) $user->user_email ? (string) $user->user_email : (string) get_option( 'admin_email' );
		$html  = '<dialog class="rooster-admin-dialog rooster-admin-feedback" id="' . esc_attr( $id ) . '" aria-labelledby="' . esc_attr( $id ) . '-title">'
			. '<div class="rooster-admin-dialog__header rooster-admin-feedback__head"><h2 id="' . esc_attr( $id ) . '-title">' . esc_html__( 'Send feedback', 'rooster-lms' ) . '</h2>'
			. '<button type="button" class="rooster-admin-dialog__x" data-ra-dialog-close="" aria-label="' . esc_attr__( 'Close', 'rooster-lms' ) . '">' . Icons::ui( 'close', 16 ) . '</button></div>'
			. '<div class="rooster-admin-dialog__body rooster-admin-feedback__body">'
			/* translators: %s: the product's name. */
			. '<p class="rooster-admin-feedback__lead">' . esc_html( sprintf( __( 'We read every message. Tell us what would make %s better, or what went wrong.', 'rooster-lms' ), $name ) ) . '</p>'
			. '<fieldset class="rooster-admin-feedback__cats"><legend>' . esc_html__( 'What kind of feedback is this?', 'rooster-lms' ) . '</legend>';
		$first = true;
		foreach ( self::categories() as $code => $label ) {
			$html .= '<label class="rooster-admin-feedback__cat"><input type="radio" name="rooster_admin_feedback_cat" value="' . esc_attr( $code ) . '"' . ( $first ? ' checked' : '' ) . ' /><span>' . esc_html( $label ) . '</span></label>';
			$first = false;
		}
		$html .= '</fieldset>'
			. '<p class="rooster-admin-feedback__field"><label class="rooster-admin-feedback__label" for="' . esc_attr( $id ) . '-msg">' . esc_html__( 'Your message', 'rooster-lms' ) . '</label>'
			. '<textarea class="rooster-admin-textarea" id="' . esc_attr( $id ) . '-msg" rows="6" maxlength="' . (int) self::MAX_MESSAGE . '" placeholder="' . esc_attr__( 'The more specific, the more we can do with it.', 'rooster-lms' ) . '"></textarea></p>'
			. '<div class="rooster-admin-feedback__rating"><span id="' . esc_attr( $id ) . '-rating">' . esc_html__( 'How is it going so far?', 'rooster-lms' ) . '</span>'
			. '<span class="rooster-admin-feedback__stars" role="group" aria-labelledby="' . esc_attr( $id ) . '-rating">';
		for ( $i = 1; $i <= 5; $i++ ) {
			/* translators: %d: star rating from 1 to 5. */
			$html .= '<button type="button" class="rooster-admin-feedback__star" data-v="' . (int) $i . '" aria-pressed="false" aria-label="' . esc_attr( sprintf( __( '%d out of 5', 'rooster-lms' ), $i ) ) . '">' . Icons::ui( 'star', 20 ) . '</button>';
		}
		$html .= '</span><em class="rooster-admin-feedback__optional">' . esc_html__( 'optional', 'rooster-lms' ) . '</em></div>'
			. '<div class="rooster-admin-feedback__identity">'
			/* translators: %s: this site's host name, e.g. shop.example.com */
			. '<p class="rooster-admin-feedback__from">' . sprintf( esc_html__( 'From: %s', 'rooster-lms' ), '<code>' . esc_html( $host ) . '</code>' ) . '</p>'
			. '<p class="rooster-admin-feedback__field"><label class="rooster-admin-feedback__label" for="' . esc_attr( $id ) . '-email">' . esc_html__( 'Reply to', 'rooster-lms' ) . '</label>'
			. '<input class="rooster-admin-input" type="email" id="' . esc_attr( $id ) . '-email" value="' . esc_attr( $email ) . '" autocomplete="email" /></p>'
			. '<label class="rooster-admin-feedback__anon"><input type="checkbox" id="' . esc_attr( $id ) . '-anon" /><span>' . esc_html__( 'Send anonymously: we will not be able to reply', 'rooster-lms' ) . '</span></label></div>'
			/* translators: %s: the product's name. */
			. '<p class="rooster-admin-feedback__consent">' . esc_html( sprintf( __( 'Sending this transmits to rooster.systems: your message, the category and rating you chose, the reply address unless you send anonymously, the screen you were on, your site address, your language and the %s, WordPress and PHP versions. Pressing Send is how you agree to that. Nothing is sent if you close this window.', 'rooster-lms' ), $name ) ) . '</p>'
			. '</div>'
			. '<div class="rooster-admin-dialog__footer rooster-admin-feedback__foot"><span class="rooster-admin-feedback__status" role="status" aria-live="polite"></span>'
			. '<button type="button" class="rooster-admin-button" data-ra-dialog-close="">' . esc_html__( 'Cancel', 'rooster-lms' ) . '</button>'
			. '<button type="button" class="rooster-admin-button rooster-admin-button--primary" data-ra-feedback-send="">' . esc_html__( 'Send feedback', 'rooster-lms' ) . '</button></div>'
			. '<div class="rooster-admin-feedback__thanks" hidden><div class="rooster-admin-feedback__tick" aria-hidden="true">' . Icons::ui( 'check', 28 ) . '</div>'
			. '<h3>' . esc_html__( 'Thank you', 'rooster-lms' ) . '</h3>'
			. '<p>' . esc_html__( 'Your message is on its way to the Rooster team.', 'rooster-lms' ) . '</p>';
		if ( '' !== (string) $product['links']['review'] ) {
			/* translators: %s: the product's name. */
			$html .= '<p class="rooster-admin-feedback__review">' . esc_html( sprintf( __( 'Enjoying %s?', 'rooster-lms' ), $name ) ) . ' <a href="' . esc_url( (string) $product['links']['review'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'A review helps others find it.', 'rooster-lms' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'rooster-lms' ) . '</span></a></p>';
		}
		$html .= '<button type="button" class="rooster-admin-button rooster-admin-button--primary" data-ra-dialog-close="">' . esc_html__( 'Done', 'rooster-lms' ) . '</button></div>';
		return $html . '</dialog>';
	}

	public static function payload( array $product, array $input ) {
		$message = is_string( $input['message'] ?? null ) ? $input['message'] : '';
		$message = trim( (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) wp_check_invalid_utf8( $message ) ) );
		if ( mb_strlen( $message ) < 3 ) {
			return new \WP_Error( 'rooster_admin_feedback_short', __( 'Please add a short message first.', 'rooster-lms' ), array( 'status' => 400 ) );
		}
		$category = sanitize_key( is_string( $input['category'] ?? null ) ? $input['category'] : '' );
		$rating   = max( 0, min( 5, (int) ( is_scalar( $input['rating'] ?? null ) ? $input['rating'] : 0 ) ) );
		$email    = sanitize_email( is_string( $input['email'] ?? null ) ? $input['email'] : '' );
		if ( ! empty( $input['anonymous'] ) || ! is_email( $email ) ) {
			$email = '';
		}
		$slug    = (string) $product['slug'];
		$version = (string) $product['version'];
		return array(
			'product'          => $slug,
			'category'         => array_key_exists( $category, self::categories() ) ? $category : 'other',
			'message'          => mb_substr( $message, 0, self::MAX_MESSAGE ),
			'rating'           => $rating > 0 ? $rating : null,
			'contact_email'    => $email,
			'plugin_version'   => $version,
			'locale'           => get_user_locale(),
			'environment_type' => wp_get_environment_type(),
			'context'          => array(
				'product' => $slug,
				'page'    => self::clean_screen( is_string( $input['screen'] ?? null ) ? $input['screen'] : '' ),
				'version' => $version,
				'wp'      => (string) get_bloginfo( 'version' ),
				'php'     => PHP_VERSION,
			),
		);
	}

	public static function submit( Registry $registry, string $slug, array $input ) {
		$product = $registry->product( $slug );
		if ( null === $product ) {
			return new \WP_Error( 'rooster_admin_product', __( 'Unknown product.', 'rooster-lms' ), array( 'status' => 400 ) );
		}
		$sender = self::sender( $slug );
		if ( null === $sender ) {
			return new \WP_Error( 'rooster_admin_feedback_none', __( 'This product takes no feedback here.', 'rooster-lms' ), array( 'status' => 404 ) );
		}
		if ( ! self::can_send( $product ) ) {
			return new \WP_Error( 'rest_forbidden', __( 'You are not allowed to send feedback.', 'rooster-lms' ), array( 'status' => rest_authorization_required_code() ) );
		}
		$payload = self::payload( $product, $input );
		if ( is_wp_error( $payload ) ) {
			return $payload;
		}
		$result = call_user_func( $sender, $payload, $slug );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$ok     = is_array( $result ) && ! empty( $result['ok'] );
		$queued = is_array( $result ) && ! empty( $result['queued'] );
		if ( ! $ok && ! $queued ) {
			return new \WP_Error( 'rooster_admin_feedback_refused', __( 'rooster.systems did not accept this message. Please try again later.', 'rooster-lms' ), array( 'status' => 502 ) );
		}
		return array(
			'message' => __( 'Thank you', 'rooster-lms' ),
			'queued'  => $queued && ! $ok,
		);
	}
}
