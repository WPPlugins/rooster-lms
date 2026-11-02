<?php

namespace RoosterLMS\Chat\Insights;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;

defined( 'ABSPATH' ) || exit;

final class Overview extends Report {

	public static function name(): string {
		return 'overview';
	}

	public static function label(): string {
		return __( 'Learning overview', 'rooster-lms' );
	}

	public static function description(): string {
		return 'The e-learning site at a glance for a period: published courses, learners with an active enrolment, new enrolments, course completions, certificates issued, quiz attempts, live sessions ahead in the next 30 days, organisations and their members, learners inactive for 30 days with a course unfinished, and course revenue when WooCommerce sells courses. Start here for a summary or a monthly report, then drill down with the other rooster_lms_ tools.';
	}

	public static function properties(): array {
		return array();
	}

	public function run( array $input ): array {
		$period = $this->period( $input );
		$out    = $this->head( $period );
		$now    = self::now();

		$out['courses'] = array(
			'published' => (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE state = 1', Db::table( 'courses' ) ),
			'public'    => (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE state = 1 AND visibility = 1', Db::table( 'courses' ) ),
			'drafts'    => (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE state = 4', Db::table( 'courses' ) ),
		);

		$out['learners'] = array(
			'with_active_enrolment' => (int) Db::value( 'SELECT COUNT(DISTINCT user_id) FROM %i WHERE status = 1', Db::table( 'enrolments' ) ),
			'inactive_30_days'      => (int) Db::value(
				'SELECT COUNT(*) FROM %i e JOIN %i p ON p.user_id = e.user_id AND p.course_id = e.course_id AND p.cycle = e.cycle WHERE e.status = 1 AND p.status <> 2 AND COALESCE(p.last_activity_at, e.enrolled_at) < %s',
				Db::table( 'enrolments' ),
				Db::table( 'progress' ),
				self::days_from_now( -30 )
			),
		);

		$out['in_period'] = array(
			'enrolments'    => (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM %i WHERE 1 = 1', Db::table( 'enrolments' ) )->add( self::between( 'enrolled_at', $period ) ) ),
			'completions'   => (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM %i WHERE status = 2', Db::table( 'progress' ) )->add( self::between( 'completed_at', $period ) ) ),
			'certificates'  => (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM %i WHERE revoked_at IS NULL', Db::table( 'certificates' ) )->add( self::between( 'issued_at', $period ) ) ),
			'quiz_attempts' => (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM %i WHERE status IN (2, 3, 4)', Db::table( 'attempts' ) )->add( self::between( 'submitted_at', $period ) ) ),
		);

		$out['live_sessions'] = array(
			'occurrences_next_30_days' => (int) Db::value(
				'SELECT COUNT(*) FROM %i o JOIN %i s ON s.id = o.session_id WHERE o.state = 1 AND s.state = 1 AND o.starts_at BETWEEN %s AND %s',
				Db::table( 'live_occurrences' ),
				Db::table( 'live_sessions' ),
				$now,
				self::days_from_now( 30 )
			),
		);

		$out['organisations'] = array(
			'active'          => (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE status = 1', Db::table( 'orgs' ) ),
			'current_members' => (int) Db::value( 'SELECT COUNT(DISTINCT user_id) FROM %i WHERE left_at IS NULL', Db::table( 'org_members' ) ),
		);

		if ( Revenue::available() ) {
			$out['revenue'] = Revenue::totals( $period );
		}

		$out['next'] = 'For details call rooster_lms_enrolments, rooster_lms_course_completion, rooster_lms_learners, rooster_lms_quiz_results, rooster_lms_live_sessions, rooster_lms_certificates, rooster_lms_catalogue_health, rooster_lms_revenue or rooster_lms_organisations with the same period.';
		return $out;
	}
}
