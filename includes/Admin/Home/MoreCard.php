<?php

namespace RoosterLMS\Admin\Home;

defined( 'ABSPATH' ) || exit;

final class MoreCard {

	public const ANCHOR = 'rooster-lms-more';

	public const ROOSTER_ONE_URL = 'https://rooster.systems/';

	public static function rooster_one_active(): bool {
		return class_exists( '\AIEO_Merchant_Chat' ) || defined( 'AIEO_VERSION' );
	}

	public static function html(): string {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return '';
		}
		$url    = self::url();
		$active = self::rooster_one_active();
		$steps  = array(
			$active ? __( 'Rooster One is active on this site. Make sure its Pro plan is on: the workflow engine runs for Rooster One Pro.', 'rooster-lms' ) : __( 'Install and activate Rooster One, then start its Pro plan: the workflow engine runs for Rooster One Pro.', 'rooster-lms' ),
			__( 'In Rooster One, open Workflows and create a workflow with a Rooster LMS trigger, such as "Course completed", "Quiz failed" or "RSVP yes".', 'rooster-lms' ),
			__( 'Add its steps: waits, e-mails, web push, coupons, A/B tests or Rooster LMS actions such as enrol or invite.', 'rooster-lms' ),
		);
		$kit    = \RoosterLMS\UI\Ui::kit_markup() && function_exists( 'rooster_admin_card_open_html' );
		$html   = ( $kit ? rooster_admin_card_open_html(
			'',
			__( 'What else you can add', 'rooster-lms' ),
			array(
				'dom_id' => self::ANCHOR,
				'icon'   => 'plus',
			)
		) : '<section class="rooster-lms-proadds rooster-lms-more" id="' . esc_attr( self::ANCHOR ) . '" aria-labelledby="rooster-lms-more-title">'
			. '<h2 id="rooster-lms-more-title">' . esc_html__( 'What else you can add', 'rooster-lms' ) . '</h2>' )
			. '<div class="rooster-lms-more__item" data-rl-more="rooster-one"><h3 class="rooster-lms-trial__subhead">' . esc_html__( 'Rooster One automations', 'rooster-lms' ) . '</h3>'
			. '<p class="rooster-lms-trial__lead"><strong>' . esc_html__( 'Install Rooster One (Pro) to build automations on Rooster LMS events.', 'rooster-lms' ) . '</strong> '
			. esc_html__( 'Rooster LMS sends its own notifications, reminders, invitations and RSVP. Rooster One adds multi-step workflows on enrolments, completions, failed quizzes, inactive learners, certificates, cohorts and RSVP answers, with waits, A/B tests, holdout groups, the best send hour, web push, coupons and open and click tracking.', 'rooster-lms' ) . '</p><ol class="rooster-lms-more__steps">';
		foreach ( $steps as $step ) {
			$html .= '<li>' . esc_html( $step ) . '</li>';
		}
		$html .= '</ol><p class="rooster-lms-more__note">' . esc_html__( 'The Rooster LMS triggers and actions appear in Rooster One with its Rooster LMS bridge, coming in a Rooster One release; Rooster LMS already sends the events.', 'rooster-lms' ) . '</p>';
		if ( '' !== $url ) {
			$html .= '<p class="rooster-lms-trial__actions"><a class="' . esc_attr( \RoosterLMS\UI\Ui::button_class( 'outline' ) ) . '" href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Rooster One on rooster.systems', 'rooster-lms' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'rooster-lms' ) . '</span></a></p>';
		}
		return $html . '</div>' . ( $kit ? rooster_admin_card_close_html() : '</section>' );
	}

	public static function url(): string {
		$url = apply_filters( 'rooster_lms_rooster_one_url', self::ROOSTER_ONE_URL );
		return is_string( $url ) ? esc_url_raw( $url ) : '';
	}
}
