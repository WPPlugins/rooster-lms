<?php

namespace RoosterLMS\H5P;

use RoosterLMS\Privacy\UserTable;

defined( 'ABSPATH' ) || exit;

final class Privacy {

	public const GROUP = 'h5p';

	public function register(): void {
		add_filter( 'rooster_lms_user_data_tables', array( $this, 'tables' ) );
	}

	public function tables( $tables ) {
		if ( ! is_array( $tables ) ) {
			return $tables;
		}
		$label    = __( 'Rooster LMS: interactive content', 'rooster-lms' );
		$ours     = array(
			new UserTable(
				'h5p_results',
				'user_id',
				self::GROUP,
				$label,
				array(
					'unit_id'      => __( 'Unit', 'rooster-lms' ),
					'cycle'        => __( 'Cycle', 'rooster-lms' ),
					'content_id'   => __( 'Content', 'rooster-lms' ),
					'attempt_no'   => __( 'Try', 'rooster-lms' ),
					'score'        => __( 'Score', 'rooster-lms' ),
					'max_score'    => __( 'Highest possible score', 'rooster-lms' ),
					'completed'    => __( 'Completed (1 yes)', 'rooster-lms' ),
					'success'      => __( 'Passed (1 yes, 0 no, empty = not reported)', 'rooster-lms' ),
					'duration_sec' => __( 'Time spent (seconds)', 'rooster-lms' ),
					'finished_at'  => __( 'Finished on', 'rooster-lms' ),
				),
				'id'
			),
			new UserTable(
				'h5p_user_data',
				'user_id',
				self::GROUP,
				$label,
				array(
					'content_id' => __( 'Content', 'rooster-lms' ),
					'unit_id'    => __( 'Unit', 'rooster-lms' ),
					'cycle'      => __( 'Cycle', 'rooster-lms' ),
					'data_type'  => __( 'Saved state (type)', 'rooster-lms' ),
					'data'       => __( 'Saved state (the answers in progress, as the content type stores them)', 'rooster-lms' ),
					'updated_at' => __( 'Saved on', 'rooster-lms' ),
				),
				'content_id,sub_content_id,data_type,unit_id,cycle'
			),
		);
		$out      = array();
		$inserted = false;
		foreach ( $tables as $table ) {
			if ( ! $inserted && $table instanceof UserTable && 'people' === $table->table ) {
				array_push( $out, ...$ours );
				$inserted = true;
			}
			$out[] = $table;
		}
		if ( ! $inserted ) {
			array_push( $out, ...$ours );
		}
		return $out;
	}
}
