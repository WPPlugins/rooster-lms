<?php

namespace RoosterLMS\MA;

use RoosterLMS\Privacy\UserTable;

defined( 'ABSPATH' ) || exit;

final class QModule {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_filter( 'rooster_lms_user_data_tables', array( self::class, 'user_tables' ) );
		add_action( 'rooster_lms_user_purging', array( \RoosterLMS\Assessment\SubmissionFiles::class, 'purge_user' ) );
	}

	public static function user_tables( $tables ) {
		if ( ! is_array( $tables ) ) {
			return $tables;
		}
		$entry = new UserTable(
			'submissions',
			'user_id',
			'assignments',
			__( 'Rooster LMS: assignments', 'rooster-lms' ),
			array(
				'id'           => __( 'Submission', 'rooster-lms' ),
				'course_id'    => __( 'Course', 'rooster-lms' ),
				'item_id'      => __( 'Curriculum item', 'rooster-lms' ),
				'cycle'        => __( 'Cycle', 'rooster-lms' ),
				'try_no'       => __( 'Try', 'rooster-lms' ),
				'status'       => __( 'Status (1 draft, 2 waiting for grading, 3 passed, 4 not passed)', 'rooster-lms' ),
				'body'         => __( 'Answer', 'rooster-lms' ),
				'files'        => __( 'Files of the answer (attachment IDs)', 'rooster-lms' ),
				'feedback'     => __( 'Feedback', 'rooster-lms' ),
				'score'        => __( 'Score', 'rooster-lms' ),
				'submitted_at' => __( 'Handed in', 'rooster-lms' ),
				'graded_at'    => __( 'Graded', 'rooster-lms' ),
			),
			'id'
		);
		$last  = end( $tables );
		if ( $last instanceof UserTable && 'people' === $last->table ) {
			array_splice( $tables, count( $tables ) - 1, 0, array( $entry ) );
			return $tables;
		}
		$tables[] = $entry;
		return $tables;
	}
}
