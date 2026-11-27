<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\Context;
use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Content\CatalogueQuery;
use RoosterLMS\Content\EnrolPolicy;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\EnrolFormPost;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Registration\Front\Fields;
use RoosterLMS\Registration\Front\RegisterBlock;
use RoosterLMS\Registration\Front\Submission;

defined( 'ABSPATH' ) || exit;

final class EnrolForm {

	public const NAME = 'enrol-form';

	private static int $printed = 0;

	public static function attributes( array $attributes ): array {
		$list = $attributes['courses'] ?? array();
		$list = is_array( $list ) ? $list : ( is_string( $list ) ? explode( ',', $list ) : array() );
		$ids  = array_values( array_unique( array_filter( array_map( static fn( $id ): int => is_numeric( $id ) ? (int) $id : 0, $list ), static fn( int $id ): bool => $id > 0 ) ) );
		return array(
			'courses'    => array_slice( $ids, 0, 48 ),
			'coursePost' => max( 0, (int) ( $attributes['coursePost'] ?? 0 ) ),
		);
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$a       = self::attributes( $attributes );
		$user_id = get_current_user_id();
		++self::$printed;
		$anchor = 'rl-enrol' . ( self::$printed > 1 ? '-' . self::$printed : '' );
		if ( $user_id > 0 ) {
			Interactivity::no_page_cache();
		}
		$state = EnrolFormPost::state();
		$state = null !== $state && in_array( $state['anchor'], array( '', $anchor ), true ) ? $state : null;
		if ( null === $state && EnrolFormPost::SENT === Request::key( EnrolFormPost::STATUS_ARG ) ) {
			return '<div ' . Markup::wrapper( self::NAME, $block ) . '>' . self::sent( $anchor ) . '</div>';
		}
		$choices = self::choices( $a['courses'], $user_id );
		if ( array() === $choices ) {
			$preview = defined( 'REST_REQUEST' ) && REST_REQUEST && current_user_can( 'edit_posts' );
			return $preview ? '<div ' . Markup::wrapper( self::NAME, $block ) . '>' . Markup::notice( __( 'No course can be joined free or bought here yet.', 'rooster-lms' ) ) . '</div>' : '';
		}
		$chosen = self::chosen( $choices, $state, $a, $block );
		return '<div ' . Markup::wrapper( self::NAME, $block ) . '>' . self::form( $choices, $chosen, $state, $anchor, $user_id ) . '</div>';
	}

	public static function choices( array $ids, int $user_id ): array {
		$rows = Services::course_catalogue()->page(
			$user_id,
			new CatalogueQuery(
				page: 1,
				per_page: array() !== $ids ? count( $ids ) : 100,
				orderby: 'title',
				lang: Switcher::current(),
				course_ids: $ids
			)
		)->rows;
		if ( array() === $rows ) {
			return array();
		}
		$places = Services::capacity()->remaining_many( array_map( static fn( $row ): int => (int) $row->course_id, $rows ) );
		$open   = (bool) get_option( 'users_can_register' );
		$out    = array();
		foreach ( $rows as $row ) {
			$policy = EnrolPolicy::tryFrom( (int) $row->enrol_policy );
			if ( $row->archived || ( EnrolPolicy::OPEN !== $policy && EnrolPolicy::PURCHASE !== $policy ) ) {
				continue;
			}
			$free  = EnrolPolicy::OPEN === $policy;
			$price = $free ? __( 'Free', 'rooster-lms' ) : self::price( (int) $row->offer_product );
			if ( '' === $price ) {
				continue;
			}
			$note = '';
			if ( $user_id > 0 && EnrolmentStatus::ACTIVE === $row->enrolment_status ) {
				$note = _x( 'enrolled', 'a course the learner has, in the enrol form', 'rooster-lms' );
			} elseif ( 0 === ( $places[ (int) $row->course_id ] ?? null ) ) {
				$note = __( 'no places left', 'rooster-lms' );
			} elseif ( $free && $user_id <= 0 && ! $open ) {
				$note = __( 'log in to enrol', 'rooster-lms' );
			}
			$out[] = array(
				'id'    => (int) $row->course_id,
				'title' => (string) $row->title,
				'slug'  => (string) get_post_field( 'post_name', (int) $row->post_id ),
				'free'  => $free,
				'price' => $price,
				'note'  => $note,
			);
		}
		return $out;
	}

	public static function price( int $product_id ): string {
		if ( $product_id <= 0 || ! function_exists( 'wc_get_product' ) || ! function_exists( 'wc_price' ) ) {
			return '';
		}
		$product = wc_get_product( $product_id );
		if ( ! $product instanceof \WC_Product || ! $product->is_purchasable() ) {
			return '';
		}
		$amount = function_exists( 'wc_get_price_to_display' ) ? wc_get_price_to_display( $product ) : $product->get_price();
		return trim( html_entity_decode( wp_strip_all_tags( (string) wc_price( (float) $amount ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	private static function chosen( array $choices, ?array $state, array $a, ?\WP_Block $block ): array {
		$id   = 0;
		$slug = '';
		if ( null !== $state ) {
			$id = (int) $state['values']['course'];
		} else {
			$asked = Request::slug( EnrolFormPost::COURSE_ARG );
			if ( '' !== $asked ) {
				$id   = 1 === preg_match( '/^\d+$/', $asked ) ? (int) $asked : 0;
				$slug = $id > 0 ? '' : $asked;
			} else {
				$id = Context::course_id( array( 'coursePost' => $a['coursePost'] ), $block );
			}
		}
		$open = array_values( array_filter( $choices, static fn( array $c ): bool => '' === $c['note'] ) );
		foreach ( $open as $choice ) {
			if ( ( $id > 0 && $choice['id'] === $id ) || ( '' !== $slug && $choice['slug'] === $slug ) ) {
				return $choice;
			}
		}
		return $open[0] ?? $choices[0];
	}

	private static function form( array $choices, array $chosen, ?array $state, string $anchor, int $user_id ): string {
		$errors = null !== $state ? (array) $state['errors'] : array();
		$values = null !== $state ? (array) $state['values'] : array();
		$user   = $user_id > 0 ? get_userdata( $user_id ) : false;
		$member = $user instanceof \WP_User;
		$name   = (string) ( $values['name'] ?? '' );
		$email  = (string) ( $values['email'] ?? '' );
		if ( $member ) {
			$email = (string) $user->user_email;
			if ( null === $state ) {
				$full = trim( $user->first_name . ' ' . $user->last_name );
				$name = '' !== $full ? $full : (string) $user->display_name;
			}
		}
		$first = '';
		foreach ( array( 'course', 'name', 'email', 'terms' ) as $key ) {
			if ( isset( $errors[ $key ] ) ) {
				$first = $key;
				break;
			}
		}
		$options = '';
		foreach ( $choices as $choice ) {
			$label = '' === $choice['note'] ? $choice['title'] : sprintf(
				/* translators: 1: course title, 2: why it cannot be chosen (enrolled, no places left, log in to enrol). */
				_x( '%1$s (%2$s)', 'a course the enrol form lists but cannot take', 'rooster-lms' ),
				$choice['title'],
				$choice['note']
			);
			$options .= '<option value="' . esc_attr( (string) $choice['id'] ) . '" data-slug="' . esc_attr( $choice['slug'] ) . '" data-price="' . esc_attr( $choice['price'] ) . '" data-free="' . ( $choice['free'] ? '1' : '0' ) . '"'
				. selected( $choice['id'], $chosen['id'], false ) . disabled( '' !== $choice['note'], true, false ) . '>' . esc_html( $label ) . '</option>';
		}
		$id      = static fn( string $field ): string => $anchor . '-' . $field;
		$invalid = static fn( string $field ): string => ( isset( $errors[ $field ] ) ? ' aria-invalid="true"' : '' ) . ( $first === $field ? ' autofocus' : '' );
		$error   = static fn( string $field ): string => '<span class="rooster-lms-field__error" id="' . esc_attr( $id( $field ) . '-error' ) . '" data-rl-error="' . esc_attr( $field ) . '"' . ( isset( $errors[ $field ] ) ? '>' . esc_html( (string) $errors[ $field ] ) : ' hidden>' ) . '</span>';
		$html    = '<form class="rooster-lms-enrol-form__form" id="' . esc_attr( $anchor ) . '" method="post" action="' . esc_url( EnrolFormPost::action_url( $anchor ) ) . '" novalidate data-rl-enrol'
			. ' data-free="' . ( $chosen['free'] ? '1' : '0' ) . '"'
			. ' data-rl-required="' . esc_attr__( 'Fill in this field.', 'rooster-lms' ) . '"'
			. ' data-rl-email="' . esc_attr( Submission::messages()['email'] ) . '"'
			. ' data-rl-terms="' . esc_attr__( 'Please accept the terms and the privacy policy.', 'rooster-lms' ) . '">'
			. wp_nonce_field( EnrolFormPost::NONCE, EnrolFormPost::NONCE_FIELD, false, false )
			. '<input type="hidden" name="anchor" value="' . esc_attr( $anchor ) . '">'
			. '<input type="hidden" name="lang" value="' . esc_attr( Switcher::current() ) . '">';
		if ( ! $member ) {
			$html .= '<p class="rooster-lms-enrol-form__hp" aria-hidden="true"><label class="rooster-lms-enrol-form__hp-label">' . esc_html__( 'Leave this field empty', 'rooster-lms' ) . ' <input class="rooster-lms-enrol-form__hp-input" type="text" name="' . esc_attr( Submission::HONEYPOT ) . '" value="" tabindex="-1" autocomplete="off"></label></p>';
		}
		$html .= '<p class="rooster-lms-field rooster-lms-enrol-form__course"><label class="rooster-lms-field__label" for="' . esc_attr( $id( 'course' ) ) . '">' . esc_html__( 'Course', 'rooster-lms' ) . '</label>'
			. '<select class="rooster-lms-select" id="' . esc_attr( $id( 'course' ) ) . '" name="course" required aria-describedby="' . esc_attr( $id( 'course' ) . '-error' ) . '"' . $invalid( 'course' ) . '>' . $options . '</select>'
			. $error( 'course' ) . '</p>';
		$html .= '<p class="rooster-lms-field rooster-lms-enrol-form__name"><label class="rooster-lms-field__label" for="' . esc_attr( $id( 'name' ) ) . '">' . esc_html_x( 'Name', 'the full name in the enrol form, as on the certificate', 'rooster-lms' ) . '</label>'
			. '<input class="rooster-lms-input" type="text" id="' . esc_attr( $id( 'name' ) ) . '" name="name" value="' . esc_attr( $name ) . '" required maxlength="' . esc_attr( (string) EnrolFormPost::NAME_MAX ) . '" autocomplete="name" aria-describedby="' . esc_attr( $id( 'name' ) . '-hint ' . $id( 'name' ) . '-error' ) . '"' . $invalid( 'name' ) . '>'
			. '<span class="rooster-lms-field__help" id="' . esc_attr( $id( 'name' ) . '-hint' ) . '">' . esc_html__( 'As it should stand on the certificate.', 'rooster-lms' ) . '</span>'
			. $error( 'name' ) . '</p>';
		$html .= '<p class="rooster-lms-field rooster-lms-enrol-form__email"><label class="rooster-lms-field__label" for="' . esc_attr( $id( 'email' ) ) . '">' . esc_html__( 'E-mail', 'rooster-lms' ) . '</label>'
			. '<input class="rooster-lms-input" type="email" id="' . esc_attr( $id( 'email' ) ) . '" name="email" value="' . esc_attr( $email ) . '" required maxlength="100" autocomplete="email" inputmode="email" aria-describedby="' . esc_attr( $id( 'email' ) . '-error' ) . '"' . ( $member ? ' readonly' : '' ) . $invalid( 'email' ) . '>'
			. $error( 'email' ) . '</p>';
		$html .= '<p class="rooster-lms-field rooster-lms-field--consent rooster-lms-enrol-form__terms"><label class="rooster-lms-check" for="' . esc_attr( $id( 'terms' ) ) . '">'
			. '<input class="rooster-lms-check__input" type="checkbox" id="' . esc_attr( $id( 'terms' ) ) . '" name="terms" value="1" required aria-describedby="' . esc_attr( $id( 'terms' ) . '-error' ) . '"' . ( ! empty( $values['terms'] ) ? ' checked' : '' ) . $invalid( 'terms' ) . '>'
			. '<span class="rooster-lms-check__text">' . sprintf(
				/* translators: 1: the link "terms", 2: the link "privacy policy". */
				esc_html__( 'I accept the %1$s and the %2$s.', 'rooster-lms' ),
				self::link( Fields::terms_url(), __( 'terms', 'rooster-lms' ) ),
				self::link( Fields::privacy_url(), __( 'privacy policy', 'rooster-lms' ) )
			) . '</span></label>'
			. $error( 'terms' ) . '</p>';
		if ( ! $member && in_array( true, array_column( $choices, 'free' ), true ) ) {
			$captcha = apply_filters( 'rooster_lms_registration_captcha', '', Services::registration_forms()->default_form() );
			$html   .= is_string( $captcha ) && '' !== $captcha ? '<div class="rooster-lms-enrol-form__captcha">' . wp_kses( $captcha, RegisterBlock::allowed_html() ) . '</div>' : '';
		}
		$html  .= '<p class="rooster-lms-enrol-form__total"><span class="rooster-lms-enrol-form__total-label">' . esc_html__( 'To pay', 'rooster-lms' ) . '</span>'
			. ' <span class="rooster-lms-enrol-form__amount" data-rl-amount aria-live="polite">' . esc_html( $chosen['price'] ) . '</span></p>';
		$notice = null !== $state ? (string) $state['notice'] : '';
		if ( '' !== $notice ) {
			$html .= Markup::notice_html( esc_html( $notice ), 'destructive', array( 'role' => 'alert' ) );
		}
		$html .= '<p class="rooster-lms-enrol-form__actions"><button type="submit" class="rooster-lms-button wp-element-button rooster-lms-button--block rooster-lms-enrol-form__submit">'
			. '<span class="rooster-lms-enrol-form__paid">' . esc_html__( 'Go to payment', 'rooster-lms' ) . self::arrow() . '</span>'
			. '<span class="rooster-lms-enrol-form__free">' . esc_html__( 'Enrol free', 'rooster-lms' ) . '</span>'
			. '</button></p>';
		return $html . '</form>';
	}

	private static function sent( string $anchor ): string {
		return '<div class="rooster-lms-enrol-form__sent" id="' . esc_attr( $anchor ) . '" role="status" tabindex="-1">'
			. '<p class="rooster-lms-enrol-form__sent-title">' . esc_html__( 'Check your inbox.', 'rooster-lms' ) . '</p>'
			. '<p class="rooster-lms-enrol-form__sent-text">' . esc_html__( 'We have sent you an e-mail with the next step. If you do not see it, look in your spam folder.', 'rooster-lms' ) . '</p>'
			. '</div>';
	}

	private static function link( string $url, string $text ): string {
		return '' === $url ? esc_html( $text ) : '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $text ) . '</a>';
	}

	private static function arrow(): string {
		if ( function_exists( 'rooster_icon' ) && \RoosterLMS\UI\Theme::declares( 'C11' ) ) {
			$icon = (string) rooster_icon(
				'arrow-right',
				array(
					'width'  => 20,
					'height' => 20,
				)
			);
			if ( '' !== $icon ) {
				return '<span class="rooster-lms-enrol-form__arrow" aria-hidden="true">' . $icon . '</span>';
			}
		}
		return '<span class="rooster-lms-enrol-form__arrow" aria-hidden="true"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg></span>';
	}
}
