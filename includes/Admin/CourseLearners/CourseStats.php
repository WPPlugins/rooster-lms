<?php

namespace RoosterLMS\Admin\CourseLearners;

use RoosterLMS\Account\AnalyticsWindow;
use RoosterLMS\Admin\Tables\CourseLearnersTable;
use RoosterLMS\Certificates\CertificateKind;
use RoosterLMS\Community\ReviewState;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlName;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\Enrolment\GrantSource;
use RoosterLMS\I18n\Format;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class CourseStats {

	public static function periods(): array {
		return array(
			'all'    => __( 'All time', 'rooster-lms' ),
			'12m'    => __( 'The last 12 months', 'rooster-lms' ),
			'30d'    => __( 'The last 30 days', 'rooster-lms' ),
			'custom' => __( 'Custom dates', 'rooster-lms' ),
		);
	}

	public static function period( string $period, string $from = '', string $to = '' ): array {
		$period = isset( self::periods()[ $period ] ) ? $period : 'all';
		$window = null;
		if ( '30d' === $period ) {
			$window = AnalyticsWindow::make( 'last_30' );
		} elseif ( '12m' === $period ) {
			$today  = ( new \DateTimeImmutable( '@' . Clock::timestamp() ) )->setTimezone( wp_timezone() );
			$window = AnalyticsWindow::make( 'custom', $today->modify( 'first day of this month' )->modify( '-11 months' )->format( 'Y-m-d' ), $today->format( 'Y-m-d' ) );
		} elseif ( 'custom' === $period ) {
			$window = AnalyticsWindow::make( 'custom', $from, $to );
			if ( 'custom' !== $window->preset ) {
				$period = 'all';
				$window = null;
			}
		}
		return array(
			'period' => $period,
			'start'  => null === $window ? null : $window->start_utc(),
			'end'    => null === $window ? null : $window->end_utc(),
			'window' => $window,
		);
	}

	public static function chart_window( array $period, ?string $first_at ): AnalyticsWindow {
		if ( null !== $period['window'] ) {
			return $period['window'];
		}
		$tz    = wp_timezone();
		$today = ( new \DateTimeImmutable( '@' . Clock::timestamp() ) )->setTimezone( $tz );
		$first = null === $first_at ? $today->modify( '-11 months' ) : ( new \DateTimeImmutable( $first_at, new \DateTimeZone( 'UTC' ) ) )->setTimezone( $tz );
		return AnalyticsWindow::make( 'custom', $first->modify( 'first day of this month' )->format( 'Y-m-d' ), $today->format( 'Y-m-d' ) );
	}

	public static function tiles( int $course_id, ?string $start, ?string $end ): array {
		global $wpdb;
		$range       = static function ( string $column ) use ( $start, $end ): SqlPart {
			return null === $start || null === $end ? SqlPart::of( '' ) : SqlPart::of( ' AND ' . SqlName::column( $column ) )->add( SqlPart::of( ' >= %s AND ', $start ) )->add( $column )->add( SqlPart::of( ' < %s', $end ) );
		};
		$sql         = SqlPart::of( '( SELECT COUNT(*) FROM %i ev WHERE ev.course_id = %d AND ev.verb = %d AND ev.value <> %d', Db::table( 'events' ), $course_id, Verb::ENROLLED->value, GrantSource::STAFF->value )->add( $range( 'ev.occurred_at' )->add( ' ) AS enrolments, ' ) )->add( SqlPart::of( '( SELECT COUNT(*) FROM %i ev WHERE ev.course_id = %d AND ev.verb = %d', Db::table( 'events' ), $course_id, Verb::COMPLETED->value ) )->add( $range( 'ev.occurred_at' )->add( ' ) AS completions, ' ) )->add( SqlPart::of( '( SELECT COUNT(*) FROM %i c WHERE c.course_id = %d AND c.kind = %d AND c.revoked_at IS NULL', Db::table( 'certificates' ), $course_id, CertificateKind::COURSE->value ) )->add( $range( 'c.issued_at' )->add( ' ) AS certificates, ' ) )->add( SqlPart::of( '( SELECT COUNT(*) FROM %i r WHERE r.course_id = %d AND r.state = %d', Db::table( 'course_reviews' ), $course_id, ReviewState::APPROVED->value ) )->add( $range( 'r.created_at' )->add( ' ) AS reviews, ' ) )->add( SqlPart::of( '( SELECT AVG(r.rating) FROM %i r WHERE r.course_id = %d AND r.state = %d', Db::table( 'course_reviews' ), $course_id, ReviewState::APPROVED->value ) )->add( $range( 'r.created_at' )->add( ' ) AS rating, ' ) )->add( SqlPart::of( '( SELECT COUNT(*) FROM %i i WHERE i.course_id = %d AND i.state = 1 ) AS lessons, ', Db::table( 'items' ), $course_id ) )->add( SqlPart::of( '( SELECT AVG(p.percent) FROM %i e JOIN %i p ON p.user_id = e.user_id AND p.course_id = e.course_id AND p.cycle = e.cycle WHERE e.course_id = %d AND e.status = %d', Db::table( 'enrolments' ), Db::table( 'progress' ), $course_id, EnrolmentStatus::ACTIVE->value ) )->add( CourseLearnersTable::counted_sql() )->add( ' ) AS progress, ' )->add( SqlPart::of( '( SELECT MIN(ev.occurred_at) FROM %i ev WHERE ev.course_id = %d AND ev.verb = %d ) AS first_at', Db::table( 'events' ), $course_id, Verb::ENROLLED->value ) );
		$row         = (array) Db::row( SqlPart::of( 'SELECT ' )->add( $sql ) );
		$enrolments  = (int) ( $row['enrolments'] ?? 0 );
		$completions = (int) ( $row['completions'] ?? 0 );
		return array(
			'enrolments'   => $enrolments,
			'completions'  => $completions,
			'rate'         => $enrolments > 0 ? (int) min( 100, round( 100 * $completions / $enrolments ) ) : 0,
			'certificates' => (int) ( $row['certificates'] ?? 0 ),
			'reviews'      => (int) ( $row['reviews'] ?? 0 ),
			'rating'       => null === ( $row['rating'] ?? null ) ? null : round( (float) $row['rating'], 1 ),
			'lessons'      => (int) ( $row['lessons'] ?? 0 ),
			'progress'     => null === ( $row['progress'] ?? null ) ? null : (int) round( (float) $row['progress'] ),
			'first_at'     => null === ( $row['first_at'] ?? null ) ? null : (string) $row['first_at'],
		);
	}

	public static function series( int $course_id, AnalyticsWindow $window ): array {
		$keys = $window->buckets();
		$enr  = array_fill_keys( $keys, 0 );
		$done = array_fill_keys( $keys, 0 );
		$rows = Db::rows(

				'SELECT ev.verb, LEFT(ev.occurred_at, %d) AS t, COUNT(*) AS n FROM %i ev
				WHERE ev.course_id = %d AND ev.occurred_at >= %s AND ev.occurred_at < %s
					AND ( ( ev.verb = %d AND ev.value <> %d ) OR ev.verb = %d )
				GROUP BY ev.verb, t',
				$window->sql_length(),
				Db::table( 'events' ),
				$course_id,
				$window->start_utc(),
				$window->end_utc(),
				Verb::ENROLLED->value,
				GrantSource::STAFF->value,
				Verb::COMPLETED->value

		);
		foreach ( $rows as $row ) {
			$key = $window->bucket_of( (string) $row['t'] );
			if ( Verb::ENROLLED->value === (int) $row['verb'] && isset( $enr[ $key ] ) ) {
				$enr[ $key ] += (int) $row['n'];
			} elseif ( Verb::COMPLETED->value === (int) $row['verb'] && isset( $done[ $key ] ) ) {
				$done[ $key ] += (int) $row['n'];
			}
		}
		return array(
			'labels'      => array_map( array( $window, 'label' ), $keys ),
			'enrolments'  => array_values( $enr ),
			'completions' => array_values( $done ),
			'bucket'      => $window->bucket(),
		);
	}

	public static function tile_list( int $course_id, array $figures, array $period ): array {
		$rating = null === $figures['rating'] ? '—' : number_format_i18n( (float) $figures['rating'], 1 );
		$tiles  = array(
			array(
				'key'   => 'enrolments',
				'label' => __( 'Enrolments', 'rooster-lms' ),
				'value' => Format::number( (int) $figures['enrolments'] ),
				'hint'  => '',
			),
			array(
				'key'   => 'completions',
				'label' => __( 'Completions', 'rooster-lms' ),
				'value' => Format::number( (int) $figures['completions'] ),
				'hint'  => '',
			),
			array(
				'key'   => 'rate',
				'label' => __( 'Completion rate', 'rooster-lms' ),
				'value' => Format::percent( (int) $figures['rate'] ),
				'hint'  => __( 'Completions per enrolment in the period', 'rooster-lms' ),
			),
			array(
				'key'   => 'certificates',
				'label' => __( 'Certificates', 'rooster-lms' ),
				'value' => Format::number( (int) $figures['certificates'] ),
				'hint'  => '',
			),
			array(
				'key'   => 'reviews',
				'label' => __( 'Reviews', 'rooster-lms' ),
				'value' => Format::number( (int) $figures['reviews'] ),
				/* translators: %s: the average rating, e.g. 4.5. */
				'hint'  => null === $figures['rating'] ? __( 'Approved reviews and their average rating', 'rooster-lms' ) : sprintf( __( 'Rated %s out of 5', 'rooster-lms' ), $rating ),
			),
			array(
				'key'   => 'lessons',
				'label' => __( 'Lessons', 'rooster-lms' ),
				'value' => Format::number( (int) $figures['lessons'] ),
				'hint'  => __( 'Lessons, quizzes and assignments in the curriculum', 'rooster-lms' ),
			),
			array(
				'key'   => 'progress',
				'label' => __( 'Average progress', 'rooster-lms' ),
				'value' => null === $figures['progress'] ? '—' : Format::percent( (int) $figures['progress'] ),
				'hint'  => __( 'Of the current learners', 'rooster-lms' ),
			),
		);
		$filtered = apply_filters(
			'rooster_lms_course_stats_tiles',
			$tiles,
			$course_id,
			array(
				'period' => $period['period'],
				'start'  => $period['start'],
				'end'    => $period['end'],
			)
		);
		$out      = array();
		foreach ( is_array( $filtered ) ? $filtered : $tiles as $tile ) {
			if ( is_array( $tile ) && is_scalar( $tile['key'] ?? null ) && is_scalar( $tile['label'] ?? null ) && is_scalar( $tile['value'] ?? null ) ) {
				$out[] = array(
					'key'   => sanitize_key( (string) $tile['key'] ),
					'label' => (string) $tile['label'],
					'value' => (string) $tile['value'],
					'hint'  => is_scalar( $tile['hint'] ?? null ) ? (string) $tile['hint'] : '',
				);
			}
		}
		return $out;
	}
}
