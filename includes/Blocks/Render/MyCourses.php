<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Learner;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\PathMarkup;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Progress\ProgressStatus;
use RoosterLMS\Progress\ScopedView;
use RoosterLMS\Reports\MyCoursesQuery;

defined( 'ABSPATH' ) || exit;

final class MyCourses {

	private const TABS = array( 'all', 'in_progress', 'completed' );

	public static function attributes( array $attributes ): array {
		$tab = isset( $attributes['defaultTab'] ) && is_string( $attributes['defaultTab'] ) ? $attributes['defaultTab'] : 'all';
		return array(
			'perPage'    => max( 1, min( 100, isset( $attributes['perPage'] ) ? (int) $attributes['perPage'] : 12 ) ),
			'showTabs'   => ! isset( $attributes['showTabs'] ) || (bool) $attributes['showTabs'],
			'defaultTab' => in_array( $tab, self::TABS, true ) ? $tab : 'all',
		);
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$show_orgs  = ! empty( $attributes['showOrgs'] );
		$attributes = self::attributes( $attributes );
		$user_id    = get_current_user_id();
		if ( $user_id <= 0 ) {
			return '<div ' . Markup::wrapper( 'my-courses', $block ) . '>' . Markup::login_prompt( __( 'Log in to see your courses.', 'rooster-lms' ) ) . '</div>';
		}
		Interactivity::no_page_cache();
		$tab = $attributes['defaultTab'];
		if ( $attributes['showTabs'] ) {
			$requested = Request::key( 'rl_tab' );
			$tab       = in_array( $requested, self::TABS, true ) ? $requested : $tab;
		}
		$status = 'all' === $tab ? null : ProgressStatus::from_slug( $tab );
		$page   = max( 1, Request::int( 'rl_page' ) );
		$result = Services::my_courses()->page( $user_id, new MyCoursesQuery( $status, $page, $attributes['perPage'], Switcher::current() ) );

		$html = '';
		if ( $attributes['showTabs'] ) {
			$html .= self::tabs( $tab );
		}
		if ( array() === $result->rows ) {
			$html .= Markup::notice(
				match ( $tab ) {
					'in_progress' => __( 'You have no courses in progress.', 'rooster-lms' ),
					'completed' => __( 'You have not completed a course yet.', 'rooster-lms' ),
					default => __( 'You are not enrolled in any course yet.', 'rooster-lms' ),
				}
			);
		} else {
			$lang = Switcher::current();
			$with = array();
			foreach ( $result->rows as $row ) {
				if ( $row->prereq_count > 0 ) {
					$with[] = $row->course_id;
				}
			}
			$paths = array() === $with ? array() : Services::prerequisite_paths()->for_courses( $user_id, $with, $lang );
			$going = array();
			foreach ( $result->rows as $row ) {
				if ( ProgressStatus::IN_PROGRESS === $row->status ) {
					$going[] = $row->course_id;
				}
			}
			$releases = Learner::withheld_releases( $user_id, $going );
			$seen     = $show_orgs ? self::seen_by( $user_id, $result->rows, $lang ) : array();
			$n        = PathMarkup::instance();
			$rows     = '';
			$gate     = Services::gate();
			foreach ( $result->rows as $row ) {
				$lock = '';
				$desc = '';
				if ( isset( $paths[ $row->course_id ] ) && $paths[ $row->course_id ]->locked ) {
					$lock_id = 'rooster-lms-lock-' . $n . '-' . $row->course_id;
					$lock    = PathMarkup::compact( $paths[ $row->course_id ], $lang, 'row', $lock_id, $row->url );
					$desc    = '' !== $lock ? ' aria-describedby="' . esc_attr( $lock_id ) . '"' : '';
				}
				$title = '' !== $row->url
					? '<a href="' . esc_url( $row->url ) . '"' . $desc . '>' . esc_html( $row->title ) . '</a>'
					: '<span>' . esc_html( $row->title ) . '</span>';
				$meta  = '<span class="rooster-lms-my-courses__status">' . esc_html( $row->status->label() ) . '</span>';
				if ( ProgressStatus::COMPLETED === $row->status && null !== $row->completed_at ) {
					$meta .= ' <span class="rooster-lms-my-courses__date">' . esc_html(
						sprintf(
							/* translators: %s: a date. */
							__( 'Completed on %s', 'rooster-lms' ),
							Format::date( $row->completed_at )
						)
					) . '</span>';
				}
				if ( isset( $releases[ $row->course_id ] ) ) {
					$meta .= ' <span class="rooster-lms-badge rooster-lms-my-courses__results" data-release="' . esc_attr( $releases[ $row->course_id ] ) . '">' . esc_html(
						sprintf(
							/* translators: %s: date the quiz results are published. */
							__( 'Results on %s', 'rooster-lms' ),
							Format::date( $releases[ $row->course_id ] )
						)
					) . '</span>';
				}
				$meta .= self::offering_meta( $gate->offering_of( $user_id, $row->course_id ) );
				$bar   = null === $row->scope ? Markup::bar( $row->percent ) : ( $row->scope->counts() ? Markup::bar( $row->scope->percent() ) . '<p class="rooster-lms-progress__note">' . esc_html( ScopedView::note() ) . '</p>' : '' );
				$rows .= '<li class="rooster-lms-my-courses__item" data-course="' . esc_attr( (string) $row->course_id ) . '"'
					. ' data-status="' . esc_attr( \RoosterLMS\UI\States::word( $row->status->slug() ) ) . '" data-percent="' . esc_attr( (string) $row->percent ) . '"'
					. ( null === $row->scope ? '' : ' data-scope-percent="' . esc_attr( (string) $row->scope->percent() ) . '"' ) . '>'
					. '<h3 class="rooster-lms-my-courses__title">' . $title . '</h3>'
					. $bar
					. '<p class="rooster-lms-my-courses__meta">' . $meta . '</p>' . ( $seen[ $row->course_id ] ?? '' ) . $lock . '</li>';
			}
			$html .= '<ul class="rooster-lms-my-courses__list">' . $rows . '</ul>' . Markup::pager( $page, $result->pages );
		}
		if ( 1 === $page && ( 'all' === $tab || $tab === $attributes['defaultTab'] ) ) {
			$html .= self::requested( $user_id ) . self::past( Services::my_courses()->past( $user_id, Switcher::current() ) );
		}
		return '<div ' . Markup::wrapper( 'my-courses', $block, array( 'data-tab' => $tab ) ) . '>' . $html . '</div>';
	}

	private static function requested( int $user_id ): string {
		$pending = \RoosterLMS\Enrolment\EnrolRequests::used() ? \RoosterLMS\Enrolment\EnrolRequests::pending_of( $user_id ) : array();
		if ( array() === $pending ) {
			return '';
		}
		$lang   = Switcher::current();
		$titles = Services::posts()->titles( \RoosterLMS\Content\ObjectType::COURSE, array_keys( $pending ), $lang );
		$items  = '';
		foreach ( $pending as $course_id => $row ) {
			$name  = trim( wp_strip_all_tags( (string) ( $titles[ $course_id ]['title'] ?? '' ) ) );
			$url   = \RoosterLMS\Routing\Urls::course_url( (int) $course_id, $lang );
			$title = '' !== $url ? '<a href="' . esc_url( $url ) . '">' . esc_html( $name ) . '</a>' : '<span>' . esc_html( $name ) . '</span>';
			/* translators: %s: a date. */
			$meta   = '<span class="rooster-lms-my-courses__status">' . esc_html( \RoosterLMS\Enrolment\RequestStatus::PENDING->label() ) . '</span> <span class="rooster-lms-my-courses__date">' . esc_html( sprintf( __( 'Asked on %s', 'rooster-lms' ), Format::date( (string) $row['requested_at'] ) ) ) . '</span>';
			$items .= '<li class="rooster-lms-my-courses__item is-requested" data-course="' . esc_attr( (string) $course_id ) . '" data-status="requested">'
				. '<h3 class="rooster-lms-my-courses__title">' . $title . '</h3>'
				. '<p class="rooster-lms-my-courses__meta">' . $meta . '</p></li>';
		}
		\RoosterLMS\UI\Assets::enqueue_part( \RoosterLMS\UI\Assets::UI_ACCORDION );
		return '<details class="rooster-lms-my-courses__past rooster-lms-acc" data-group="requested" data-count="' . esc_attr( (string) count( $pending ) ) . '" open><summary>'
			/* translators: %s: number of courses. */
			. esc_html( sprintf( __( 'Waiting for approval (%s)', 'rooster-lms' ), Format::number( count( $pending ) ) ) )
			. '</summary><p class="rooster-lms-my-courses__past-note">' . esc_html__( 'Courses you asked to join: you get the answer by e-mail, and the course opens here once your request is approved.', 'rooster-lms' ) . '</p>'
			. '<ul class="rooster-lms-my-courses__list">' . $items . '</ul></details>';
	}

	private static function past( array $rows ): string {
		if ( array() === $rows ) {
			return '';
		}
		$items = '';
		foreach ( $rows as $row ) {
			$title = '' !== $row->url
				? '<a href="' . esc_url( $row->url ) . '">' . esc_html( $row->title ) . '</a>'
				: '<span>' . esc_html( $row->title ) . '</span>';
			$meta  = '<span class="rooster-lms-my-courses__status">' . esc_html( $row->status->label() ) . '</span>';
			if ( ProgressStatus::COMPLETED === $row->status && null !== $row->completed_at ) {
				/* translators: %s: a date. */
				$meta .= ' <span class="rooster-lms-my-courses__date">' . esc_html( sprintf( __( 'Completed on %s', 'rooster-lms' ), Format::date( $row->completed_at ) ) ) . '</span>';
			}
			if ( null !== $row->ended_at ) {
				/* translators: %s: a date. */
				$meta .= ' <span class="rooster-lms-my-courses__date">' . esc_html( sprintf( __( 'Ended on %s', 'rooster-lms' ), Format::date( $row->ended_at ) ) ) . '</span>';
			}
			$items .= '<li class="rooster-lms-my-courses__item is-past" data-course="' . esc_attr( (string) $row->course_id ) . '" data-status="past" data-percent="' . esc_attr( (string) $row->percent ) . '">'
				. '<h3 class="rooster-lms-my-courses__title">' . $title . '</h3>'
				. '<p class="rooster-lms-my-courses__meta">' . $meta . '</p></li>';
		}
		\RoosterLMS\UI\Assets::enqueue_part( \RoosterLMS\UI\Assets::UI_ACCORDION );
		$n = count( $rows );
		return '<details class="rooster-lms-my-courses__past rooster-lms-acc" data-count="' . esc_attr( (string) $n ) . '"><summary>'
			/* translators: %s: number of courses. */
			. esc_html( sprintf( __( 'Past courses (%s)', 'rooster-lms' ), Format::number( $n ) ) )
			. '</summary><p class="rooster-lms-my-courses__past-note">' . esc_html__( 'Courses whose enrolment has ended: your progress and results stay, the content is no longer open.', 'rooster-lms' ) . '</p>'
			. '<ul class="rooster-lms-my-courses__list">' . $items . '</ul></details>';
	}

	private static function seen_by( int $user_id, array $rows, string $lang ): array {
		$memberships = Services::member_repo()->memberships_of( $user_id );
		if ( count( $memberships ) < 2 || array() === $rows ) {
			return array();
		}
		$granting = \RoosterLMS\Rest\MeOrganisationsController::granting(
			$user_id,
			array_map( static fn( \RoosterLMS\Orgs\Membership $m ): int => $m->org_id, $memberships ),
			array_map( static fn( \RoosterLMS\Reports\MyCoursesRow $r ): int => $r->course_id, $rows )
		);
		if ( array() === $granting ) {
			return array();
		}
		$ids   = array_values( array_unique( array_merge( ...array_values( $granting ) ) ) );
		$orgs  = Services::org_repo()->get_many( $ids );
		$names = Services::org_repo()->names( array_keys( $orgs ), $lang );
		$out   = array();
		foreach ( $granting as $course_id => $org_ids ) {
			$list = array();
			foreach ( $org_ids as $org_id ) {
				$org = $orgs[ $org_id ] ?? null;
				if ( null !== $org ) {
					$list[] = $names[ $org_id ] ?? $org->name;
				}
			}
			if ( array() === $list ) {
				continue;
			}
			$out[ (int) $course_id ] = '<p class="rooster-lms-my-courses__orgs" data-orgs="' . esc_attr( implode( ',', $org_ids ) ) . '">' . esc_html(
				sprintf(
					/* translators: %s: the names of organisations, separated by commas. */
					__( 'Organisations that see this course: %s', 'rooster-lms' ),
					wp_sprintf( '%l', $list )
				)
			) . '</p>';
		}
		return $out;
	}

	public static function offering_meta( ?array $offering ): string {
		if ( null === $offering || \RoosterLMS\Orgs\OfferingEnrolment::ACTIVE !== $offering['status'] ) {
			return '';
		}
		$html = '' !== $offering['name'] ? ' <span class="rooster-lms-my-courses__offering" data-offering="' . esc_attr( (string) $offering['offering_id'] ) . '">' . esc_html( $offering['name'] ) . '</span>' : '';
		if ( \RoosterLMS\Orgs\Offering::OPEN !== $offering['state'] ) {
			$html .= ' <span class="rooster-lms-badge rooster-lms-my-courses__ended" data-ended="1">' . esc_html__( 'Ended, read only', 'rooster-lms' ) . '</span>';
		}
		return $html;
	}

	private static function tabs( string $current ): string {
		$labels = array(
			'all'         => __( 'All', 'rooster-lms' ),
			'in_progress' => __( 'In progress', 'rooster-lms' ),
			'completed'   => __( 'Completed', 'rooster-lms' ),
		);
		$links  = '';
		foreach ( $labels as $slug => $label ) {
			$url    = Request::url( array( 'rl_tab' => $slug ), array( 'rl_page' ) );
			$links .= '<li><a href="' . esc_url( $url ) . '"' . ( $slug === $current ? ' aria-current="page" class="is-active"' : '' ) . '>' . esc_html( $label ) . '</a></li>';
		}
		return '<nav class="rooster-lms-tabs" aria-label="' . esc_attr__( 'Filter courses', 'rooster-lms' ) . '"><ul>' . $links . '</ul></nav>';
	}
}
