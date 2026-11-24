<?php

namespace RoosterLMS\Account\Render;

use RoosterLMS\Account\AccountViewer;
use RoosterLMS\Account\Announcement;
use RoosterLMS\Account\AnnouncementRepository;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Core\Clock;
use RoosterLMS\Core\Settings;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\UI\Pager;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class Announcements {

	public const PER_PAGE = 50;

	public const PAGE_ARG = 'rl_mine_page';

	public const NEW_DAYS = 30;

	private static array $memo = array();

	private static function for_learner( AccountViewer $viewer ): array {
		if ( ! isset( self::$memo[ $viewer->id() ] ) ) {
			self::$memo[ $viewer->id() ] = $viewer->member || $viewer->enrolments > 0 ? AnnouncementRepository::for_learner( $viewer->id() ) : array();
		}
		return self::$memo[ $viewer->id() ];
	}

	public static function reset(): void {
		self::$memo = array();
	}

	public static function learner( AccountViewer $viewer ): string {
		\RoosterLMS\Admin\Home\Prefs::set( $viewer->id(), \RoosterLMS\Admin\Home\Prefs::ANNOUNCEMENTS_SEEN, Clock::now() );
		$list = self::for_learner( $viewer );
		if ( array() === $list ) {
			return Ui::empty_state( __( 'No announcements.', 'rooster-lms' ), __( 'News from your instructors and your organisation appears here.', 'rooster-lms' ) );
		}
		return self::items( $list, false );
	}

	public static function new_count( AccountViewer $viewer ): int {
		if ( self::opened_now( $viewer ) ) {
			return 0;
		}
		$window = gmdate( 'Y-m-d H:i:s', Clock::timestamp() - self::NEW_DAYS * DAY_IN_SECONDS );
		$seen   = \RoosterLMS\Admin\Home\Prefs::get( $viewer->id(), \RoosterLMS\Admin\Home\Prefs::ANNOUNCEMENTS_SEEN, '' );
		$seen   = is_string( $seen ) ? $seen : '';
		return AnnouncementRepository::count_new_for_learner( $viewer->id(), 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $seen ) ? max( $seen, $window ) : $window );
	}

	private static function opened_now( AccountViewer $viewer ): bool {
		if ( ! \RoosterLMS\Account\AccountUrls::is_account_request() || 'announcements' !== Request::key( \RoosterLMS\Account\AccountUrls::SECTION_ARG ) ) {
			return false;
		}
		return \RoosterLMS\Account\AccountMode::LEARNER === ( \RoosterLMS\Account\AccountMode::tryFrom( Request::key( \RoosterLMS\Account\AccountUrls::MODE_ARG ) ) ?? $viewer->mode() );
	}

	public static function latest( AccountViewer $viewer, int $count ): string {
		$list = array_slice( self::for_learner( $viewer ), 0, $count );
		return array() === $list ? '' : self::items( $list, false, true );
	}

	public static function staff( AccountViewer $viewer ): string {
		$html = '<div class="rooster-lms-card rooster-lms-account-page__card" data-card="compose"><div class="rooster-lms-card__header"><h3 class="rooster-lms-card__title">' . esc_html__( 'New announcement', 'rooster-lms' ) . '</h3></div>'
			. '<div class="rooster-lms-card__body">' . self::composer( $viewer ) . '</div></div>';
		$page  = max( 1, min( 1000000, Request::int( self::PAGE_ARG ) ) );
		$mine  = AnnouncementRepository::by_author( $viewer->id(), self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE );
		$total = 1 === $page && count( $mine ) < self::PER_PAGE ? count( $mine ) : AnnouncementRepository::count_by_author( $viewer->id() );
		if ( array() === $mine && $total > 0 && Pager::clamp( $page, self::PER_PAGE, $total ) < $page ) {
			$page = Pager::clamp( $page, self::PER_PAGE, $total );
			$mine = AnnouncementRepository::by_author( $viewer->id(), self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE );
		}
		$html .= '<h3 class="rooster-lms-account-page__subtitle">' . esc_html__( 'My announcements', 'rooster-lms' ) . '</h3>';
		return $html . ( array() === $mine ? Ui::empty_state( __( 'You have not written an announcement yet.', 'rooster-lms' ) ) : self::items( $mine, true ) . Pager::with_summary( $page, self::PER_PAGE, count( $mine ), $total, static fn( int $n ): string => add_query_arg( self::PAGE_ARG, $n ) ) );
	}

	private static function composer( AccountViewer $viewer ): string {
		$lang     = Switcher::current();
		$audience = array();
		$courses  = $viewer->staff_courses;
		if ( $viewer->scope->is_site_wide() ) {
			$courses = array_merge( $courses, Services::course_repo()->active_ids( 200 ) );
		}
		$courses = array_values( array_unique( array_map( 'intval', $courses ) ) );
		$titles  = array() === $courses ? array() : Services::posts()->titles( ObjectType::COURSE, $courses, $lang );
		foreach ( $courses as $course_id ) {
			/* translators: %s: course title. */
			$audience[ 'course:' . $course_id ] = sprintf( __( 'Learners of %s', 'rooster-lms' ), (string) ( $titles[ $course_id ]['title'] ?? '#' . $course_id ) );
		}
		$orgs  = $viewer->scope->is_site_wide() ? Services::org_repo()->names_page( 0, 200, $lang ) : array();
		$orgs += Services::org_repo()->names( $viewer->managed_org_ids(), $lang );
		foreach ( $orgs as $org_id => $name ) {
			/* translators: %s: organisation name. */
			$audience[ 'org:' . $org_id ] = sprintf( __( 'Everyone in %s', 'rooster-lms' ), $name );
		}
		if ( array() === $audience ) {
			return Markup::notice( __( 'You have no course or organisation to write to.', 'rooster-lms' ) );
		}
		$mail = true === Settings::get( 'notify_announcements' )
			? '<p class="rooster-lms-field"><label class="rooster-lms-toggle"><input class="rooster-lms-toggle__input" type="checkbox" role="switch" name="notify" value="1"> <span class="rooster-lms-toggle__label">' . esc_html__( 'Also send it by e-mail', 'rooster-lms' ) . '</span></label></p>'
			: '';
		return '<form class="rooster-lms-account-page__form" method="post" data-rl-rest="announcements" data-rl-method="POST" data-rl-reload novalidate>'
			. '<p class="rooster-lms-field">' . Markup::select( 'audience', __( 'To', 'rooster-lms' ), $audience, '', ' class="rooster-lms-select" id="rooster-lms-ann-audience" required' ) . '</p>'
			. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-ann-title">' . esc_html__( 'Title', 'rooster-lms' ) . '</label>'
			. '<input class="rooster-lms-input" type="text" id="rooster-lms-ann-title" name="title" maxlength="190" required></p>'
			. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-ann-body">' . esc_html__( 'Text', 'rooster-lms' ) . '</label>'
			. '<textarea class="rooster-lms-textarea" id="rooster-lms-ann-body" name="body" rows="6" required></textarea></p>'
			. $mail
			. '<p class="rooster-lms-account-page__form-msg" role="status" aria-live="polite"></p>'
			. '<p>' . Ui::button( __( 'Publish', 'rooster-lms' ), 'primary', array( 'type' => 'submit' ) ) . '</p></form>';
	}

	private static function items( array $announcements, bool $own, bool $compact = false ): string {
		$html = '';
		foreach ( $announcements as $a ) {
			$meta  = esc_html( Format::date( $a->published_at ) );
			$tools = '';
			if ( $own ) {
				$meta .= ' ' . ( Announcement::PUBLISHED === $a->status ? Ui::badge( __( 'Published', 'rooster-lms' ), 'success sm' ) : Ui::badge( __( 'Withdrawn', 'rooster-lms' ), 'secondary sm' ) );
				if ( $a->notify ) {
					$meta .= ' ' . Ui::badge( __( 'E-mailed', 'rooster-lms' ), 'info sm' );
				}
				if ( Announcement::PUBLISHED === $a->status ) {
					$tools = '<form class="rooster-lms-account-page__form rooster-lms-account-page__inline" method="post" data-rl-rest="announcements/' . (int) $a->id . '" data-rl-method="DELETE" data-rl-confirm="' . esc_attr__( 'Withdraw this announcement? Learners no longer see it.', 'rooster-lms' ) . '" data-rl-reload>'
						. '<span class="rooster-lms-account-page__form-msg" role="status" aria-live="polite"></span>'
						. Ui::button(
							__( 'Withdraw', 'rooster-lms' ),
							'ghost',
							array(
								'type' => 'submit',
								'size' => 'sm',
							)
						) . '</form>';
				}
			}
			$html .= '<li class="rooster-lms-account-page__announcement" data-announcement="' . esc_attr( (string) $a->id ) . '">'
				. '<p class="rooster-lms-account-page__course-title">' . esc_html( $a->title ) . '</p>'
				. '<p class="rooster-lms-account-page__muted">' . $meta . '</p>'
				. ( $compact ? '' : '<div class="rooster-lms-account-page__announcement-body">' . wp_kses( $a->body, Announcement::allowed_html() ) . '</div>' )
				. $tools . '</li>';
		}
		return '<ul class="rooster-lms-account-page__list rooster-lms-account-page__announcements">' . $html . '</ul>';
	}
}
