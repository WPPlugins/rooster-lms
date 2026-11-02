<?php

namespace RoosterLMS\Import\Tutor;

use RoosterLMS\Data\Db;
use RoosterLMS\Import\Lms\Checker;
use RoosterLMS\Import\Lms\RawReader;

defined( 'ABSPATH' ) || exit;

final class CheckerRows {

	public static function rows( TutorSource $source ): array {
		global $wpdb;
		unset( $source );
		$options  = array();
		$out      = array();
		$ledger   = static fn( string $type ): int => (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE source_lms = %s AND source_type = %s', Db::table( 'import_map' ), Schema::SOURCE, $type );
		$posts    = static fn( string $type ): int => (int) Db::value( "SELECT COUNT(*) FROM %i WHERE post_type = %s AND post_status NOT IN ('auto-draft', 'inherit', 'trash')", $wpdb->posts, $type );
		$comments = static fn( string $type ): int => (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE comment_type = %s', $wpdb->comments, $type );

		$out[] = Checker::row( 'courses', count( Reader::course_groups( $options ) ), $ledger( 'course' ) );
		$units = Reader::unit_groups( $options );
		$out[] = Checker::row( 'curriculum_units', count( $units ), $ledger( 'unit' ) );
		$kinds = array_count_values( array_column( $units, 'kind' ) );
		$out[] = Checker::row( 'quizzes', (int) ( $kinds['quiz'] ?? 0 ), $ledger( 'quiz' ) );
		$out[] = Checker::row( 'assignments', (int) ( $kinds['assignment'] ?? 0 ), $ledger( 'assignment' ) );
		$out[] = Checker::row( 'live_sessions', (int) ( $kinds['zoom'] ?? 0 ) + (int) ( $kinds['meet'] ?? 0 ), $ledger( 'live' ) );
		$out[] = Checker::row( 'enrolments', $posts( Schema::ENROLLED ), $ledger( 'enrolment' ) );
		$out[] = Checker::row( 'announcements', $posts( Schema::ANNOUNCEMENT ), $ledger( 'announcement' ) );
		$out[] = Checker::row( 'bundles', $posts( Schema::BUNDLE ), $ledger( 'bundle' ) );
		$out[] = Checker::row( 'reviews', $comments( Schema::C_RATING ), $ledger( 'review' ) );
		$out[] = Checker::row( 'qa_messages', $comments( Schema::C_QA ), $ledger( 'discussion' ) );
		$out[] = Checker::row( 'submissions', $comments( Schema::C_SUBMISSION ), $ledger( 'submission' ) );
		$out[] = Checker::row( 'wishlist', (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE meta_key = %s', $wpdb->usermeta, Schema::U_WISHLIST ), $ledger( 'wishlist' ) );
		if ( RawReader::has_table( Schema::T_ATTEMPTS ) ) {
			$out[] = Checker::row( 'quiz_attempts', RawReader::count( Schema::T_ATTEMPTS ), $ledger( 'attempt' ) );
		}
		if ( RawReader::has_table( Schema::T_QUESTIONS ) ) {
			$quiz_posts = array();
			foreach ( $units as $row ) {
				if ( 'quiz' === $row['kind'] ) {
					$quiz_posts = array_merge( $quiz_posts, $row['group']->ids() );
				}
			}
			list( $questions ) = Steps\QuizzesStep::questions( $quiz_posts );
			$out[]             = Checker::row( 'questions', array_sum( array_map( 'count', $questions ) ), $ledger( 'question' ) );
		}
		if ( RawReader::has_table( Schema::T_ORDERS ) ) {
			$out[] = Checker::row( 'orders', RawReader::count( Schema::T_ORDERS ), (int) Db::value( "SELECT COUNT(*) FROM %i WHERE source_lms = %s AND source_type = 'order' AND source_key LIKE %s", Db::table( 'import_map' ), Schema::SOURCE, 'o:%' ) );
		}
		$learners = (int) Db::value( 'SELECT COUNT(DISTINCT user_id) FROM ( SELECT user_id FROM %i WHERE meta_key LIKE %s UNION SELECT user_id FROM %i WHERE comment_type = %s ) x', $wpdb->usermeta, $wpdb->esc_like( Schema::U_COMPLETED_LESSON ) . '%', $wpdb->comments, Schema::C_COMPLETED );
		$out[]    = Checker::row( 'learners_with_progress', $learners, $ledger( 'learner' ) );
		$links = Reader::content_bank( Reader::course_posts( $options ) );
		if ( array() !== $links ) {
			$placed = 0;
			$units2 = Reader::objects( \RoosterLMS\Content\ObjectType::UNIT, array_column( $links, 'content' ) );
			$course = Reader::objects( \RoosterLMS\Content\ObjectType::COURSE, array_column( $links, 'course' ) );
			$items  = Reader::items( array_values( $course ) );
			foreach ( $links as $link ) {
				$placed += isset( $units2[ $link['content'] ], $course[ $link['course'] ], $items[ $course[ $link['course'] ] . ':' . $units2[ $link['content'] ] ] ) ? 1 : 0;
			}
			$out[] = Checker::row( 'content_bank_placed', count( $links ), $placed );
		}
		$dupes = (int) Db::value( 'SELECT COALESCE(SUM(n - 1), 0) FROM ( SELECT COUNT(*) AS n FROM %i WHERE comment_type = %s GROUP BY user_id, comment_post_ID HAVING n > 1 ) d', $wpdb->comments, Schema::C_COMPLETED );
		$out[] = array(
			'check'    => 'duplicate_completions',
			'expected' => $dupes,
			'actual'   => $dupes,
			'ok'       => 0 === $dupes ? 'yes' : 'warn',
		);
		return $out;
	}
}
