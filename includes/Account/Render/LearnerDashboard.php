<?php

namespace RoosterLMS\Account\Render;

use RoosterLMS\Account\AccountSummary;
use RoosterLMS\Account\AccountUrls;
use RoosterLMS\Account\AccountViewer;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Certificates\CertificateCode;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Progress\ProgressStatus;
use RoosterLMS\Reports\MyCoursesQuery;
use RoosterLMS\Routing\Urls;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class LearnerDashboard {

	public static function render( AccountViewer $viewer ): string {
		$user_id = $viewer->id();
		$lang    = Switcher::current();
		$counts  = AccountSummary::counts( $user_id );
		$certs   = AccountSummary::certificates( $user_id );
		$ending  = $counts['enrolled'] > 0 ? AccountSummary::ending( $user_id ) : array();
		$going   = $counts['in_progress'] > 0 ? Services::my_courses()->page( $user_id, new MyCoursesQuery( ProgressStatus::IN_PROGRESS, 1, 3, $lang ) )->rows : array();
		$ids     = array_values( array_unique( array_filter( array_merge( array_keys( $ending ), array_map( static fn( $c ): int => $c->course_id, $certs['latest'] ) ) ) ) );
		$titles  = array() === $ids ? array() : Services::posts()->titles( ObjectType::COURSE, $ids, $lang );

		$html  = '<div class="rooster-lms-stats rooster-lms-account-page__tiles">'
			. Ui::stat( Format::number( $counts['enrolled'] ), __( 'Enrolled courses', 'rooster-lms' ), 'enrolled' )
			. Ui::stat( Format::number( $counts['in_progress'] ), __( 'In progress', 'rooster-lms' ), 'in_progress' )
			. Ui::stat( Format::number( $counts['completed'] ), __( 'Completed', 'rooster-lms' ), 'completed' )
			. Ui::stat( Format::number( $certs['total'] ), __( 'Certificates', 'rooster-lms' ), 'certificates' )
			. '</div>';
		$html .= '<div class="rooster-lms-account-page__cards">';
		$html .= self::card( 'continue', __( 'Continue learning', 'rooster-lms' ), self::continue_list( $going, $counts['enrolled'], $user_id ), AccountUrls::url( 'courses', $viewer->is_staff() ? 'learner' : '' ), __( 'All my courses', 'rooster-lms' ) );
		$html .= self::live_card( $user_id );
		if ( array() !== $ending ) {
			$html .= self::card( 'ending', __( 'Access ending soon', 'rooster-lms' ), self::ending_list( $ending, $titles, $lang ) );
		}
		$html .= self::card( 'certificates', __( 'Latest certificates', 'rooster-lms' ), self::certificate_list( $certs['latest'], $titles ), $certs['total'] > 0 ? AccountUrls::url( 'certificates', $viewer->is_staff() ? 'learner' : '' ) : '', __( 'All my certificates', 'rooster-lms' ) );
		$news  = Announcements::latest( $viewer, 3 );
		if ( '' !== $news ) {
			$html .= self::card( 'announcements', __( 'Announcements', 'rooster-lms' ), $news, AccountUrls::url( 'announcements', $viewer->is_staff() ? 'learner' : '' ), __( 'All announcements', 'rooster-lms' ) );
		}
		return $html . '</div>';
	}

	public static function card( string $key, string $title, string $body, string $more_url = '', string $more_text = '' ): string {
		return '<div class="rooster-lms-card rooster-lms-account-page__card" data-card="' . esc_attr( $key ) . '">'
			. '<div class="rooster-lms-card__header"><h3 class="rooster-lms-card__title">' . esc_html( $title ) . '</h3>'
			. ( '' !== $more_url && '' !== $more_text ? '<a class="rooster-lms-account-page__more" href="' . esc_url( $more_url ) . '">' . esc_html( $more_text ) . '</a>' : '' )
			. '</div><div class="rooster-lms-card__body">' . $body . '</div></div>';
	}

	public static function live_card( int $user_id ): string {
		$upcoming = \RoosterLMS\Blocks\LiveData::upcoming( $user_id, 5 );
		$rows     = \RoosterLMS\Blocks\Render\LiveSessions::rows( $upcoming );
		return '' === $rows ? '' : self::card( 'live', __( 'Upcoming live sessions', 'rooster-lms' ), \RoosterLMS\Blocks\LiveMarkup::list( $rows, 'list', '' ) . \RoosterLMS\Attendance\TicketView::account_html( $user_id, $upcoming ), \RoosterLMS\Account\AccountUrls::url( 'calendar' ), __( 'My calendar', 'rooster-lms' ) );
	}

	private static function continue_list( array $rows, int $enrolled, int $user_id = 0 ): string {
		if ( array() === $rows ) {
			return Markup::notice( $enrolled > 0 ? __( 'No course in progress. Start one of your courses from My courses.', 'rooster-lms' ) : __( 'You are not enrolled in any course yet.', 'rooster-lms' ) );
		}
		$html = '';
		foreach ( $rows as $row ) {
			$title = '' !== $row->url ? '<a href="' . esc_url( $row->url ) . '">' . esc_html( $row->title ) . '</a>' : esc_html( $row->title );
			$html .= '<li class="rooster-lms-account-page__course" data-course="' . esc_attr( (string) $row->course_id ) . '"><p class="rooster-lms-account-page__course-title">' . $title . \RoosterLMS\Blocks\Render\MyCourses::offering_meta( Services::gate()->offering_of( $user_id, $row->course_id ) ) . '</p>'
				. ( null === $row->scope ? Markup::bar( $row->percent ) : ( $row->scope->counts() ? Markup::bar( $row->scope->percent() ) . '<p class="rooster-lms-progress__note">' . esc_html( \RoosterLMS\Progress\ScopedView::note() ) . '</p>' : '' ) )
				. ( '' !== $row->url ? Ui::button(
					__( 'Continue', 'rooster-lms' ),
					'primary',
					array(
						'href' => $row->url,
						'size' => 'sm',
					)
				) : '' ) . '</li>';
		}
		return '<ul class="rooster-lms-account-page__list">' . $html . '</ul>';
	}

	private static function ending_list( array $ending, array $titles, string $lang ): string {
		$html = '';
		foreach ( $ending as $course_id => $until ) {
			$title = (string) ( $titles[ $course_id ]['title'] ?? '' );
			$url   = ( $titles[ $course_id ]['post_id'] ?? 0 ) > 0 ? Urls::course_url( $course_id, $lang ) : '';
			$name  = '' !== $url ? '<a href="' . esc_url( $url ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title );
			$html .= '<li data-course="' . esc_attr( (string) $course_id ) . '">' . $name . ' ' . Ui::badge(
				sprintf(
					/* translators: %s: a date. */
					__( 'until %s', 'rooster-lms' ),
					Format::date( $until )
				),
				'warning sm'
			) . '</li>';
		}
		return '<ul class="rooster-lms-account-page__list rooster-lms-account-page__list--plain">' . $html . '</ul>';
	}

	private static function certificate_list( array $certs, array $titles ): string {
		if ( array() === $certs ) {
			return Ui::empty_state( __( 'No certificates yet', 'rooster-lms' ), __( 'A course that gives a certificate adds it here when you complete it.', 'rooster-lms' ) );
		}
		$renderer = Services::certificate_renderer();
		$renderer->prime_sources( $certs );
		$html     = '';
		foreach ( $certs as $c ) {
			$title = $c->is_attendance() ? $renderer->event_title( $c, Switcher::current() ) : (string) ( $titles[ $c->course_id ]['title'] ?? '' );
			$html .= '<li data-certificate="' . esc_attr( (string) $c->id ) . '" data-kind="' . esc_attr( (string) $c->kind->value ) . '"><a href="' . esc_url( $renderer->print_url( $c ) ) . '">' . esc_html( $title ) . '</a>'
				. ' <span class="rooster-lms-account-page__muted">' . esc_html( Format::date( $c->issued_at ) ) . ' · <code>' . esc_html( CertificateCode::display( $c->code ) ) . '</code></span></li>';
		}
		return '<ul class="rooster-lms-account-page__list rooster-lms-account-page__list--plain">' . $html . '</ul>';
	}
}
