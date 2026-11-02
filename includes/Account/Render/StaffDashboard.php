<?php

namespace RoosterLMS\Account\Render;

use RoosterLMS\Account\AccountUrls;
use RoosterLMS\Account\AccountViewer;
use RoosterLMS\Account\AnalyticsWindow;
use RoosterLMS\Account\OrgChoice;
use RoosterLMS\Account\Sections;
use RoosterLMS\Account\StaffSummary;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class StaffDashboard {

	public const CARD_ROWS = 5;

	public static function render( AccountViewer $viewer ): string {
		$site    = $viewer->is_site_wide();
		$orgs    = $site ? null : $viewer->report_org_ids();
		$courses = $viewer->staff_courses;
		$month   = AnalyticsWindow::make( 'this_month' );
		$tiles   = array(
			'learners'    => 0,
			'not_started' => 0,
			'in_progress' => 0,
			'completed'   => 0,
		);
		$status  = array();
		$members = array();
		if ( $site || array() !== $orgs ) {
			$status  = StaffSummary::org_status( $orgs );
			$members = StaffSummary::org_members( $orgs );
			foreach ( $members as $row ) {
				$tiles['learners'] += $row['learners'];
			}
			foreach ( $status as $row ) {
				foreach ( array( 'not_started', 'in_progress', 'completed' ) as $key ) {
					$tiles[ $key ] += $row[ $key ];
				}
			}
			$done = StaffSummary::completions( $orgs, null, $month );
		}
		$course_rows = array() !== $courses ? StaffSummary::course_status( array_slice( $courses, 0, 50 ) ) : array();
		if ( ! $site && array() === $orgs ) {
			foreach ( $course_rows as $row ) {
				$tiles['learners']    += $row['learners'];
				$tiles['in_progress'] += $row['in_progress'];
				$tiles['completed']   += $row['completions'];
				$tiles['not_started'] += max( 0, $row['learners'] - $row['in_progress'] - $row['completions'] );
			}
			$done = StaffSummary::completions( null, $courses, $month );
		}
		$html = '<div class="rooster-lms-stats rooster-lms-account-page__tiles">'
			. Ui::stat( Format::number( $tiles['learners'] ), __( 'Learners', 'rooster-lms' ), 'learners' )
			. Ui::stat( Format::number( $tiles['not_started'] ), __( 'Not started', 'rooster-lms' ), 'not_started' )
			. Ui::stat( Format::number( $tiles['in_progress'] ), __( 'In progress', 'rooster-lms' ), 'in_progress' )
			. Ui::stat( Format::number( $tiles['completed'] ), __( 'Completed', 'rooster-lms' ), 'completed' );
		if ( $viewer->grades() ) {
			$html .= Ui::stat( Format::number( (int) Sections::grading_badge_cached( $viewer ) ), __( 'To grade', 'rooster-lms' ), 'to_grade' );
		}
		$html .= Ui::stat( Format::number( (int) ( $done ?? 0 ) ), __( 'Completions this month', 'rooster-lms' ), 'completions_month' ) . '</div>';
		$html .= '<div class="rooster-lms-account-page__cards">';
		if ( array() !== $members ) {
			$html .= LearnerDashboard::card(
				'organisations',
				$site ? __( 'Organisations', 'rooster-lms' ) : __( 'My organisations', 'rooster-lms' ),
				self::org_list( $viewer, array_slice( $members, 0, self::CARD_ROWS, true ), $status ),
				Sections::has_portal( $viewer ) ? AccountUrls::url( 'organisation', 'staff', OrgChoice::link_args( $viewer ) ) : '',
				__( 'Organisation portal', 'rooster-lms' )
			);
		}
		if ( array() !== $course_rows ) {
			$html .= LearnerDashboard::card( 'courses', __( 'My courses', 'rooster-lms' ), self::course_list( array_slice( $course_rows, 0, self::CARD_ROWS * 2, true ) ), AccountUrls::url( 'students', 'staff', array( 'rl_view' => 'courses' ) ), __( 'Students', 'rooster-lms' ) );
		}
		$live  = LearnerDashboard::live_card( $viewer->id() );
		$html .= $live;
		if ( array() === $members && array() === $course_rows && '' === $live ) {
			$html .= Markup::notice( __( 'Your instructor tools are in the menu.', 'rooster-lms' ) );
		}
		return $html . '</div>';
	}

	private static function org_list( AccountViewer $viewer, array $members, array $status ): string {
		$orgs  = Services::org_repo()->get_many( array_keys( $members ) );
		$names = Services::org_repo()->names( array_keys( $orgs ), \RoosterLMS\I18n\Switcher::current() );
		$html  = '';
		foreach ( $members as $org_id => $row ) {
			$org = $orgs[ $org_id ] ?? null;
			if ( null === $org ) {
				continue;
			}
			$now     = $status[ $org_id ] ?? array(
				'assigned'  => 0,
				'completed' => 0,
			);
			$percent = $now['assigned'] > 0 ? (int) round( 100 * $now['completed'] / $now['assigned'] ) : 0;
			$args    = $viewer->is_site_wide() || OrgChoice::shows( $viewer ) ? array( 'rl_org' => $org_id ) : array();
			$html   .= '<li class="rooster-lms-account-page__org" data-org="' . esc_attr( (string) $org_id ) . '"><p class="rooster-lms-account-page__course-title"><a href="' . esc_url( AccountUrls::url( 'students', 'staff', $args ) ) . '">' . esc_html( $names[ $org_id ] ?? $org->name ) . '</a>'
				. ' <span class="rooster-lms-account-page__muted">' . esc_html(
					sprintf(
						/* translators: %s: number of members. */
						_n( '%s member', '%s members', $row['members'], 'rooster-lms' ),
						Format::number( $row['members'] )
					)
				) . '</span></p>' . Markup::bar( $percent ) . '</li>';
		}
		return '<ul class="rooster-lms-account-page__list">' . $html . '</ul>';
	}

	private static function course_list( array $rows ): string {
		$titles = Services::posts()->titles( ObjectType::COURSE, array_keys( $rows ), Switcher::current() );
		$html   = '';
		foreach ( $rows as $course_id => $row ) {
			$html .= '<li data-course="' . esc_attr( (string) $course_id ) . '"><a href="' . esc_url(
				AccountUrls::url(
					'students',
					'staff',
					array(
						'rl_view'   => 'courses',
						'rl_course' => $course_id,
					)
				)
			) . '">' . esc_html( (string) ( $titles[ $course_id ]['title'] ?? '#' . $course_id ) ) . '</a>'
				. ' <span class="rooster-lms-account-page__muted">' . esc_html(
					sprintf(
						/* translators: 1: number of learners, 2: number of completions. */
						__( '%1$s learners · %2$s completed', 'rooster-lms' ),
						Format::number( $row['learners'] ),
						Format::number( $row['completions'] )
					)
				) . '</span></li>';
		}
		return '<ul class="rooster-lms-account-page__list rooster-lms-account-page__list--plain">' . $html . '</ul>';
	}
}
