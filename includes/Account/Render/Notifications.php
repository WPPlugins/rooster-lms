<?php

namespace RoosterLMS\Account\Render;

use RoosterLMS\Account\AccountViewer;
use RoosterLMS\Account\Section;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Rest\AccountNotificationsController;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class Notifications {

	public const SLUG = 'notifications';

	public static function add( $sections ) {
		if ( ! is_array( $sections ) ) {
			return $sections;
		}
		$sections[] = new Section(
			self::SLUG,
			__( 'Notifications', 'rooster-lms' ),
			'account',
			'both',
			20,
			static fn(): bool => true,
			self::render( ... ),
			null,
			'message'
		);
		return $sections;
	}

	public static function render( AccountViewer $viewer ): string {
		$state = AccountNotificationsController::state( $viewer->id() );
		$html  = '<div class="rooster-lms-account-page__settings" data-rl-notifications>';
		$html .= self::card(
			'offers',
			__( 'New lessons', 'rooster-lms' ),
			'<p class="rooster-lms-field__help">' . esc_html__( 'When a new lesson or a new edition of a course you attended opens, we can tell you by e-mail. You can stop these e-mails at any time, here or from the link in each message.', 'rooster-lms' ) . '</p>'
			. self::form(
				self::toggle( 'offers', __( 'New lessons related to mine', 'rooster-lms' ), (bool) $state['offers'] ),
				__( 'Save', 'rooster-lms' )
			)
		);
		$html .= self::card(
			'service',
			__( 'About my lessons', 'rooster-lms' ),
			'<p class="rooster-lms-field__help">' . esc_html__( 'Messages about the live lessons you have joined.', 'rooster-lms' ) . '</p>'
			. self::form(
				self::toggle( 'reminders', __( 'Reminders before a live lesson', 'rooster-lms' ), (bool) $state['reminders'] )
				. self::toggle( 'changes', __( 'Changes of time and cancellations', 'rooster-lms' ), (bool) $state['changes'] )
				. self::toggle( 'recordings', __( 'A recording is available', 'rooster-lms' ), (bool) $state['recordings'] ),
				__( 'Save', 'rooster-lms' )
			)
		);
		return $html . '</div><noscript>' . Markup::notice( __( 'Saving these settings needs JavaScript.', 'rooster-lms' ) ) . '</noscript>';
	}

	private static function card( string $key, string $title, string $body ): string {
		return '<section class="rooster-lms-card rooster-lms-account-page__card" data-card="' . esc_attr( 'notify-' . $key ) . '" aria-labelledby="rooster-lms-notify-' . esc_attr( $key ) . '">'
			. '<div class="rooster-lms-card__header"><h3 class="rooster-lms-card__title" id="rooster-lms-notify-' . esc_attr( $key ) . '">' . esc_html( $title ) . '</h3></div>'
			. '<div class="rooster-lms-card__body">' . $body . '</div></section>';
	}

	private static function toggle( string $name, string $label, bool $checked ): string {
		return '<p class="rooster-lms-field"><label class="rooster-lms-toggle"><input class="rooster-lms-toggle__input" type="checkbox" role="switch" name="' . esc_attr( $name ) . '" value="1"' . ( $checked ? ' checked' : '' ) . '> <span class="rooster-lms-toggle__label">' . esc_html( $label ) . '</span></label></p>';
	}

	private static function form( string $fields, string $label ): string {
		return '<form class="rooster-lms-account-page__form" method="post" data-rl-rest="account/notifications" data-rl-method="POST" novalidate>'
			. $fields
			. '<p class="rooster-lms-account-page__form-msg" role="status" aria-live="polite"></p>'
			. '<p>' . Ui::button( $label, 'primary', array( 'type' => 'submit' ) ) . '</p></form>';
	}
}
