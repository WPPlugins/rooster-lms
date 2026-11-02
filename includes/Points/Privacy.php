<?php

namespace RoosterLMS\Points;

use RoosterLMS\Privacy\UserTable;

defined( 'ABSPATH' ) || exit;

final class Privacy {

	public static function registry( $tables ) {
		if ( ! is_array( $tables ) ) {
			return $tables;
		}
		$label   = __( 'Rooster LMS: points', 'rooster-lms' );
		$entries = array(
			new UserTable(
				'points_ledger',
				'user_id',
				'points',
				$label,
				array(
					'event'       => __( 'Earned for (1 registration, 2 course enrolment, 3 lesson, 4 quiz passed, 5 quiz with 100%, 6 assignment, 7 course completed, 8 certificate, 9 group joined, 10 friendship, 11 and 12 your link, 13 spent, 14 adjustment)', 'rooster-lms' ),
					'object_type' => __( 'Object type (1 user, 2 course, 3 lesson or quiz, 4 group, 5 certificate, 9 imported)', 'rooster-lms' ),
					'object_id'   => __( 'Object', 'rooster-lms' ),
					'points'      => _x( 'Points', 'gamification', 'rooster-lms' ),
					'created_at'  => __( 'Date', 'rooster-lms' ),
				),
				'id'
			),
			new UserTable(
				'points_totals',
				'user_id',
				'points-total',
				__( 'Rooster LMS: points total', 'rooster-lms' ),
				array(
					'total'      => __( 'Total points', 'rooster-lms' ),
					'updated_at' => __( 'Last changed', 'rooster-lms' ),
				),
				'user_id'
			),
		);
		$last = end( $tables );
		if ( $last instanceof UserTable && 'people' === $last->table ) {
			array_splice( $tables, count( $tables ) - 1, 0, $entries );
			return $tables;
		}
		return array_merge( $tables, $entries );
	}
}
