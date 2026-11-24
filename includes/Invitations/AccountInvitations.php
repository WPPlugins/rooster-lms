<?php

namespace RoosterLMS\Invitations;

use RoosterLMS\Account\AccountViewer;
use RoosterLMS\Account\Section;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Core\Clock;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Live\Lesson\Links;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class AccountInvitations {

	public const SLUG = 'invitations';

	public static function add( $sections ) {
		if ( ! is_array( $sections ) ) {
			return $sections;
		}
		$sections[] = new Section(
			self::SLUG,
			__( 'My invitations', 'rooster-lms' ),
			'communication',
			'learner',
			30,
			static fn(): bool => InvitationService::used(),
			self::render( ... ),
			self::awaiting( ... ),
			'megaphone'
		);
		return $sections;
	}

	public static function awaiting( AccountViewer $viewer ): int {
		$now = Clock::now();
		$n   = 0;
		foreach ( InvitationRepository::for_user( $viewer->id() ) as $row ) {
			if ( RsvpAnswer::NONE->value !== (int) $row['answer'] || array() === RsvpAnswer::offered( (int) $row['rsvp'] ) ) {
				continue;
			}
			$closes = RsvpService::closes_at_row( $row );
			if ( '' === $closes || $closes >= $now ) {
				++$n;
			}
		}
		return $n;
	}

	public static function render( AccountViewer $viewer ): string {
		$rows     = InvitationRepository::for_user( $viewer->id() );
		$interest = self::interest( $viewer->id() );
		if ( array() === $rows ) {
			return Markup::notice( __( 'You have no invitations.', 'rooster-lms' ) ) . $interest;
		}
		$lang    = Switcher::current();
		$units   = array_values( array_unique( array_filter( array_map( static fn( array $r ): int => (int) $r['unit_id'], $rows ) ) ) );
		$courses = array_values( array_unique( array_map( static fn( array $r ): int => (int) $r['course_id'], $rows ) ) );
		$utitles = array() === $units ? array() : Services::posts()->titles( ObjectType::UNIT, $units, $lang );
		$ctitles = Services::posts()->titles( ObjectType::COURSE, $courses, $lang );
		$now     = Clock::now();
		$html    = '<div class="rooster-lms-account-page__invitations">';
		foreach ( $rows as $row ) {
			$unit   = (int) $row['unit_id'];
			$course = (int) $row['course_id'];
			$title  = $unit > 0 ? (string) ( $utitles[ $unit ]['title'] ?? '' ) : (string) ( $ctitles[ $course ]['title'] ?? '' );
			$title   = '' === $title && $course <= 0 ? (string) ( $row['cohort_name'] ?? '' ) : $title;
			$join    = YesAction::JOIN_COHORT->value === (int) ( $row['yes_action'] ?? 0 );
			$answer  = RsvpAnswer::tryFrom( (int) $row['answer'] ) ?? RsvpAnswer::NONE;
			$offered = RsvpAnswer::offered( (int) $row['rsvp'] );
			$inv     = InvitationRepository::get( (int) $row['invitation_id'] );
			$closes  = null === $inv ? '' : RsvpService::closes_at( $inv );
			$open    = array() !== $offered && ( '' === $closes || $closes >= $now );
			$url     = $unit > 0 ? Links::unit( $unit, $course ) : '';
			$body    = '';
			if ( null !== $row['starts_at'] ) {
				$body .= '<p class="rooster-lms-account-page__when">' . esc_html( Format::date( (string) $row['starts_at'], (string) get_option( 'date_format', 'j F Y' ) . ' ' . (string) get_option( 'time_format', 'H:i' ) ) ) . '</p>';
			}
			/* translators: %s: the answer (Yes, No, Maybe, No answer). */
			$body .= '<p><strong>' . esc_html( sprintf( __( 'Your answer: %s', 'rooster-lms' ), $answer->label() ) ) . '</strong></p>';
			if ( $open ) {
				$options = '';
				foreach ( $offered as $choice ) {
					$options .= '<option value="' . esc_attr( $choice->slug() ) . '"' . selected( $choice->slug(), $answer->slug(), false ) . '>' . esc_html( $choice->button() ) . '</option>';
				}
				$body .= '<form class="rooster-lms-account-page__form" method="post" data-rl-rest="' . esc_attr( 'invitations/' . (int) $row['invitation_id'] . '/answer' ) . '" data-rl-method="POST" novalidate>'
					. '<input type="hidden" name="invitee" value="' . esc_attr( (string) (int) $row['id'] ) . '" />'
					. '<p class="rooster-lms-field"><label>' . esc_html( $join ? __( 'Do you want to join?', 'rooster-lms' ) : __( 'Will you attend?', 'rooster-lms' ) ) . ' <select name="answer">' . $options . '</select></label></p>'
					. '<p class="rooster-lms-account-page__form-msg" role="status" aria-live="polite"></p>'
					. '<p>' . Ui::button( __( 'Save my answer', 'rooster-lms' ), 'primary', array( 'type' => 'submit' ) ) . '</p></form>';
			}
			$head  = '' !== $url ? '<a href="' . esc_url( $url ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title );
			$html .= '<section class="rooster-lms-card rooster-lms-account-page__card" data-card="invitation"><div class="rooster-lms-card__header"><h3 class="rooster-lms-card__title">' . $head . '</h3></div><div class="rooster-lms-card__body">' . $body . '</div></section>';
		}
		return $html . '</div>' . $interest;
	}

	private static function interest( int $user_id ): string {
		$courses = Interest::courses_of( $user_id );
		if ( array() === $courses ) {
			return '';
		}
		$titles = Services::posts()->titles( ObjectType::COURSE, $courses, Switcher::current() );
		$items  = '';
		foreach ( $courses as $course ) {
			$title  = (string) ( $titles[ $course ]['title'] ?? '' );
			$items .= '<li><span>' . esc_html( '' !== $title ? $title : __( 'A course', 'rooster-lms' ) ) . '</span> <a href="' . esc_url( Interest::stop_url( $course, '', $user_id ) ) . '" rel="nofollow">' . esc_html__( 'Stop these notices', 'rooster-lms' ) . '</a></li>';
		}
		return '<section class="rooster-lms-card rooster-lms-account-page__card" data-card="interest"><div class="rooster-lms-card__header"><h3 class="rooster-lms-card__title">' . esc_html__( 'Courses you asked to hear about', 'rooster-lms' ) . '</h3></div><div class="rooster-lms-card__body"><p>' . esc_html__( 'We e-mail you when these courses send their next invitation.', 'rooster-lms' ) . '</p><ul class="rooster-lms-account-page__interest">' . $items . '</ul></div></section>';
	}
}
