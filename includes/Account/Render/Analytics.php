<?php

namespace RoosterLMS\Account\Render;

use RoosterLMS\Account\AccountViewer;
use RoosterLMS\Account\AnalyticsQuery;
use RoosterLMS\Account\AnalyticsScope;
use RoosterLMS\Account\AnalyticsWindow;
use RoosterLMS\Account\Charts;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Ledger\Verb;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class Analytics {

	public const MAX_COURSES = 100;

	public static function render( AccountViewer $viewer ): string {
		$scope = AnalyticsScope::for_viewer( $viewer, Request::int( 'rl_org' ), Request::int( 'rl_course' ), Request::key( 'rl_view' ) );
		if ( null === $scope ) {
			return Markup::notice( __( 'You have no learners to report on.', 'rooster-lms' ) );
		}
		$window  = AnalyticsWindow::make( Request::key( 'rl_range' ), Request::key( 'rl_from' ), Request::key( 'rl_to' ) );
		$revenue = self::revenue_source();
		$tabs    = array(
			'engagement' => __( 'Engagement', 'rooster-lms' ),
			'learners'   => __( 'Learners', 'rooster-lms' ),
		);
		if ( null !== $revenue ) {
			$tabs['revenue'] = __( 'Revenue', 'rooster-lms' );
		}
		$tab    = Request::key( 'rl_atab' );
		$tab    = isset( $tabs[ $tab ] ) ? $tab : 'engagement';
		$data   = self::data( $scope, $window );
		$lang   = Switcher::current();
		$ids    = array_slice( $data['all_courses'], 0, self::MAX_COURSES );
		$titles = array() === $ids ? array() : Services::posts()->titles( ObjectType::COURSE, $ids, $lang );
		$names  = array();
		foreach ( $ids as $course_id ) {
			$names[ $course_id ] = (string) ( $titles[ $course_id ]['title'] ?? '' );
		}
		asort( $names, SORT_NATURAL | SORT_FLAG_CASE );

		$html  = ScopeForm::render( $viewer, $scope, $names, $window );
		$html .= self::tabs( $tabs, $tab );
		$html .= '<div class="rooster-lms-account-page__panel" data-rl-tab="' . esc_attr( $tab ) . '">';
		if ( 'revenue' === $tab && null !== $revenue ) {
			$html .= (string) $revenue( $scope->to_array(), $window->to_array() );
		} elseif ( 'learners' === $tab ) {
			$html .= self::learners( $scope, $window, $data, $titles );
		} else {
			$html .= self::engagement( $window, $data, array_intersect_key( $names, array_flip( $data['course_list'] ) ) );
		}
		$html .= self::panels( $scope, $window, $tab );
		return $html . '</div>';
	}

	public static function data( AnalyticsScope $scope, AnalyticsWindow $window ): array {
		$all   = AnalyticsQuery::status_now( $scope->with_course( 0 ) );
		$every = AnalyticsQuery::courses( $scope->with_course( 0 ), array_keys( $all ) );
		usort( $every, static fn( int $a, int $b ): int => array( -( $all[ $a ]['assigned'] ?? 0 ), $a ) <=> array( -( $all[ $b ]['assigned'] ?? 0 ), $b ) );
		$courses = $scope->course_id > 0 ? ( in_array( $scope->course_id, $every, true ) ? array( $scope->course_id ) : array() ) : $every;
		$status  = array_intersect_key( $all, array_flip( $courses ) );
		return array(
			'status'       => $status,
			'course_list'  => $courses,
			'all_courses'  => $every,
			'events'       => AnalyticsQuery::events( $scope, $window, $courses ),
			'certificates' => AnalyticsQuery::certificates( $scope, $window, $courses ),
		);
	}

	public static function figures( AnalyticsScope $scope, AnalyticsWindow $window ): array {
		$data   = self::data( $scope, $window );
		$kpis   = self::kpis( $data );
		$series = array();
		foreach ( AnalyticsQuery::VERBS as $key => $verb ) {
			$series[ $key ] = AnalyticsQuery::series( $data['events'], $verb, $window );
		}
		return array(
			'scope'   => $scope->to_array(),
			'window'  => $window->to_array(),
			'kpis'    => $kpis,
			'series'  => $series,
			'status'  => self::status_totals( $data['status'] ),
			'courses' => array_values( self::per_course( $data ) ),
		);
	}

	private static function tabs( array $tabs, string $tab ): string {
		$items = '';
		foreach ( $tabs as $slug => $label ) {
			$url    = Request::url( array( 'rl_atab' => $slug ), array( 'rl_page' ) );
			$items .= '<li><a href="' . esc_url( $url ) . '"' . ( $slug === $tab ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a></li>';
		}
		return '<nav class="rooster-lms-tabs rooster-lms-account-page__tabs" aria-label="' . esc_attr__( 'Analytics', 'rooster-lms' ) . '"><ul>' . $items . '</ul></nav>';
	}

	private static function kpis( array $data ): array {
		$out = array(
			'enrolled'        => 0,
			'started'         => 0,
			'completed'       => 0,
			'certificates'    => array_sum( $data['certificates'] ),
			'completion_rate' => 0,
		);
		foreach ( $data['events'] as $row ) {
			foreach ( AnalyticsQuery::VERBS as $key => $verb ) {
				if ( $row['verb'] === $verb->value ) {
					$out[ $key ] += (int) $row['n'];
				}
			}
		}
		$now                    = self::status_totals( $data['status'] );
		$out['completion_rate'] = $now['assigned'] > 0 ? (int) round( 100 * $now['completed'] / $now['assigned'] ) : 0;
		return $out;
	}

	private static function status_totals( array $status ): array {
		$out = array(
			'assigned'    => 0,
			'not_started' => 0,
			'in_progress' => 0,
			'completed'   => 0,
		);
		foreach ( $status as $row ) {
			foreach ( $out as $key => $value ) {
				$out[ $key ] = $value + (int) ( $row[ $key ] ?? 0 );
			}
		}
		return $out;
	}

	private static function per_course( array $data ): array {
		$out = array();
		foreach ( array_slice( $data['course_list'], 0, self::MAX_COURSES ) as $course_id ) {
			$now               = $data['status'][ $course_id ] ?? array();
			$out[ $course_id ] = array(
				'course_id'           => $course_id,
				'assigned'            => (int) ( $now['assigned'] ?? 0 ),
				'not_started'         => (int) ( $now['not_started'] ?? 0 ),
				'in_progress'         => (int) ( $now['in_progress'] ?? 0 ),
				'completed'           => (int) ( $now['completed'] ?? 0 ),
				'enrolled_window'     => 0,
				'completed_window'    => 0,
				'certificates_window' => (int) ( $data['certificates'][ $course_id ] ?? 0 ),
			);
		}
		foreach ( $data['events'] as $row ) {
			if ( ! isset( $out[ $row['course_id'] ] ) ) {
				continue;
			}
			if ( Verb::ENROLLED->value === $row['verb'] ) {
				$out[ $row['course_id'] ]['enrolled_window'] += (int) $row['n'];
			} elseif ( Verb::COMPLETED->value === $row['verb'] ) {
				$out[ $row['course_id'] ]['completed_window'] += (int) $row['n'];
			}
		}
		return $out;
	}

	private static function engagement( AnalyticsWindow $window, array $data, array $names ): string {
		$kpis   = self::kpis( $data );
		$html   = '<div class="rooster-lms-stats rooster-lms-account-page__tiles">'
			. Ui::stat( Format::number( $kpis['enrolled'] ), __( 'Enrolments', 'rooster-lms' ), 'enrolled' )
			. Ui::stat( Format::number( $kpis['started'] ), __( 'Started', 'rooster-lms' ), 'started' )
			. Ui::stat( Format::number( $kpis['completed'] ), __( 'Completed', 'rooster-lms' ), 'completed' )
			. Ui::stat( Format::number( $kpis['certificates'] ), __( 'Certificates', 'rooster-lms' ), 'certificates' )
			. Ui::stat( Format::percent( $kpis['completion_rate'] ), __( 'Completion rate', 'rooster-lms' ), 'completion_rate' )
			. '</div>';
		$labels = array_map( array( $window, 'label' ), $window->buckets() );
		$enrol  = array_values( AnalyticsQuery::series( $data['events'], Verb::ENROLLED, $window ) );
		$done   = array_values( AnalyticsQuery::series( $data['events'], Verb::COMPLETED, $window ) );
		$now    = self::status_totals( $data['status'] );
		$html  .= '<div class="rooster-lms-account-page__charts">'
			. '<div class="rooster-lms-card rooster-lms-account-page__chart-card"><div class="rooster-lms-card__body">' . Charts::line(
				__( 'Enrolments and completions', 'rooster-lms' ),
				$labels,
				array(
					array(
						'label'  => __( 'Enrolments', 'rooster-lms' ),
						'values' => $enrol,
					),
					array(
						'label'  => __( 'Completions', 'rooster-lms' ),
						'values' => $done,
					),
				)
			) . '</div></div>'
			. '<div class="rooster-lms-card rooster-lms-account-page__chart-card"><div class="rooster-lms-card__body">' . Charts::donut(
				__( 'Status now', 'rooster-lms' ),
				array(
					array(
						'label' => __( 'Not started', 'rooster-lms' ),
						'value' => $now['not_started'],
						'tone'  => 'muted',
					),
					array(
						'label' => __( 'In progress', 'rooster-lms' ),
						'value' => $now['in_progress'],
						'tone'  => '1',
					),
					array(
						'label' => __( 'Completed', 'rooster-lms' ),
						'value' => $now['completed'],
						'tone'  => '3',
					),
				)
			) . '</div></div></div>';
		$rows   = self::per_course( $data );
		if ( array() === $rows ) {
			return $html . Ui::empty_state( __( 'No courses in this scope yet.', 'rooster-lms' ) );
		}
		$body = '';
		foreach ( $names as $course_id => $title ) {
			$row = $rows[ $course_id ] ?? null;
			if ( null === $row ) {
				continue;
			}
			$body .= '<tr data-course="' . esc_attr( (string) $course_id ) . '"><th scope="row">' . esc_html( '' !== $title ? $title : '#' . $course_id ) . '</th>';
			foreach ( array( 'assigned', 'not_started', 'in_progress', 'completed', 'enrolled_window', 'completed_window', 'certificates_window' ) as $key ) {
				$body .= '<td>' . esc_html( Format::number( $row[ $key ] ) ) . '</td>';
			}
			$body .= '</tr>';
		}
		$head = array(
			__( 'Course', 'rooster-lms' ),
			new Column( 'assigned', __( 'Learners', 'rooster-lms' ), false, 'end' ),
			new Column( 'not_started', __( 'Not started', 'rooster-lms' ), false, 'end' ),
			new Column( 'in_progress', __( 'In progress', 'rooster-lms' ), false, 'end' ),
			new Column( 'completed', __( 'Completed', 'rooster-lms' ), false, 'end' ),
			new Column( 'enrolled_window', __( 'Enrolled in the period', 'rooster-lms' ), false, 'end' ),
			new Column( 'completed_window', __( 'Completed in the period', 'rooster-lms' ), false, 'end' ),
			new Column( 'certificates_window', __( 'Certificates in the period', 'rooster-lms' ), false, 'end' ),
		);
		return $html . '<h3 class="rooster-lms-account-page__subtitle">' . esc_html__( 'By course', 'rooster-lms' ) . '</h3>'
			. DataTable::bare( $head, $body, 'rooster-lms-account-page__courses', __( 'By course', 'rooster-lms' ) );
	}

	private static function learners( AnalyticsScope $scope, AnalyticsWindow $window, array $data, array $titles ): string {
		$members = AnalyticsQuery::new_members( $scope, $window );
		$active  = AnalyticsQuery::active_learners( $scope, $window, $data['course_list'] );
		$recent  = AnalyticsQuery::recent_completions( $scope, $window, $data['course_list'] );
		$kpis    = self::kpis( $data );
		$joined  = null === $members ? $kpis['enrolled'] : array_sum( array_map( static fn( array $r ): int => $r['n'], $members ) );
		$html    = '<div class="rooster-lms-stats rooster-lms-account-page__tiles">'
			. Ui::stat( Format::number( $joined ), null === $members ? __( 'New enrolments', 'rooster-lms' ) : __( 'New learners', 'rooster-lms' ), 'new' )
			. Ui::stat( Format::number( $active ), __( 'Active learners', 'rooster-lms' ), 'active' )
			. Ui::stat( Format::number( $kpis['completed'] ), __( 'Completions', 'rooster-lms' ), 'completed' )
			. '</div>';
		if ( null !== $members ) {
			$series = array_fill_keys( $window->buckets(), 0 );
			foreach ( $members as $row ) {
				$key = $window->bucket_of( $row['t'] );
				if ( isset( $series[ $key ] ) ) {
					$series[ $key ] += $row['n'];
				}
			}
			$html .= '<div class="rooster-lms-card"><div class="rooster-lms-card__body">' . Charts::line(
				__( 'New learners', 'rooster-lms' ),
				array_map( array( $window, 'label' ), $window->buckets() ),
				array(
					array(
						'label'  => __( 'New learners', 'rooster-lms' ),
						'values' => array_values( $series ),
					),
				)
			) . '</div></div>';
		}
		$html .= '<h3 class="rooster-lms-account-page__subtitle">' . esc_html__( 'Latest completions', 'rooster-lms' ) . '</h3>';
		if ( array() === $recent ) {
			return $html . Ui::empty_state( __( 'No completions in this period.', 'rooster-lms' ) );
		}
		$missing = array_values( array_diff( array_unique( array_map( static fn( array $r ): int => $r['course_id'], $recent ) ), array_keys( $titles ) ) );
		if ( array() !== $missing ) {
			$titles += Services::posts()->titles( ObjectType::COURSE, $missing, Switcher::current() );
		}
		$body = '';
		foreach ( $recent as $row ) {
			$body .= '<tr data-user="' . esc_attr( (string) $row['user_id'] ) . '"><th scope="row">' . esc_html( '' !== $row['name'] ? $row['name'] : '#' . $row['user_id'] ) . '</th>'
				. '<td>' . esc_html( (string) ( $titles[ $row['course_id'] ]['title'] ?? '#' . $row['course_id'] ) ) . '</td>'
				. '<td>' . esc_html( Format::date( $row['occurred_at'] ) ) . '</td></tr>';
		}
		return $html . DataTable::bare( array( __( 'Learner', 'rooster-lms' ), __( 'Course', 'rooster-lms' ), __( 'Completed', 'rooster-lms' ) ), $body, 'rooster-lms-account-page__recent', __( 'Latest completions', 'rooster-lms' ) );
	}

	private static function panels( AnalyticsScope $scope, AnalyticsWindow $window, string $tab ): string {
		$panels = apply_filters( 'rooster_lms_account_analytics_panels', array(), $scope->to_array(), $window->to_array(), $tab );
		$html   = '';
		foreach ( is_array( $panels ) ? $panels : array() as $panel ) {
			if ( ! is_array( $panel ) || ! isset( $panel['title'], $panel['html'] ) || ( $panel['tab'] ?? 'engagement' ) !== $tab ) {
				continue;
			}
			$html .= '<div class="rooster-lms-card rooster-lms-account-page__card"><div class="rooster-lms-card__header"><h3 class="rooster-lms-card__title">' . esc_html( (string) $panel['title'] ) . '</h3></div>'
				. '<div class="rooster-lms-card__body">' . wp_kses_post( (string) $panel['html'] ) . '</div></div>';
		}
		return $html;
	}

	public static function revenue_source(): ?callable {
		$source = apply_filters( 'rooster_lms_account_revenue_source', null );
		return is_callable( $source ) ? $source : null;
	}
}
