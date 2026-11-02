<?php

namespace RoosterLMS\Chat;

defined( 'ABSPATH' ) || exit;

final class Insights {

	public const PRODUCT = 'rooster-lms';

	public static function skills( $sections, $context = '' ): array {
		unset( $context );
		$sections                  = is_array( $sections ) ? $sections : array();
		$lines                     = array(
			'- "summary / how is the learning site doing / monthly report" → call `rooster_lms_overview` for the period, then the tool of each figure that needs explaining; name the period you used',
			'- "how many enrolled, in which courses, which course gained the most learners, which organisations enrolled the most people" → call `rooster_lms_enrolments` (group_by course | organisation | month | week | source) for the period',
			'- "who enrolled but never started / inactive for N days / about to lose access / failed an exam twice / behind their cohort" → call `rooster_lms_learners` with status not_started, inactive_days, expiring_days, failed_attempts or behind_cohort; for one person\'s record `rooster_lms_learner` with the learner_id',
			'- "completion rate per course / how long do learners take to finish" → call `rooster_lms_course_completion` (period = enrolment dates; default all time), then `rooster_lms_drop_points` for the courses worth a closer look',
			'- "where do learners stop / which lesson or quiz loses the most learners" → call `rooster_lms_drop_points` with the course_id (or let it pick the three biggest courses) and read biggest_drop',
			'- "which quizzes have the highest failure rate / which questions are most often answered wrongly" → call `rooster_lms_quiz_results` for the period, then again with quiz_id and questions = true for the worst quiz',
			'- "certificates issued this month, per course / who earned a certificate this week" → call `rooster_lms_certificates` for the period',
			'- "attendance per session / sessions with empty seats / who registered and did not attend" → call `rooster_lms_live_sessions` for the period (upcoming = true for the dates ahead), then with occurrence_id for one date\'s roster',
			'- "courses without lessons, price or category / drafts for more than N days / courses with no enrolments" → call `rooster_lms_catalogue_health` (draft_days)',
			'- "which courses earn the most / which offers never sold / revenue this month against last month" → call `rooster_lms_revenue` (group_by course | offer); it compares with the period before by itself',
			'- "organisations with the most learners / how is organisation X doing / cohorts behind schedule" → call `rooster_lms_organisations`, then with org_id for one organisation, then `rooster_lms_learners` with behind_cohort and that org_id',
			'- Learners come back pseudonymised as Learner #N: keep that name, never guess at a real one. Periods are the site\'s calendar; every answer says the period and today\'s date it used. A course named in words: pass it as `course`; the tools answer with course_id for the next call.',
		);
		$own                       = isset( $sections[ self::PRODUCT ] ) ? trim( (string) $sections[ self::PRODUCT ] ) : '';
		$sections[ self::PRODUCT ] = ( '' !== $own ? $own . "\n" : '' ) . implode( "\n", $lines );
		return $sections;
	}

	public static function suggestions( $groups, $context = '' ): array {
		$groups = is_array( $groups ) ? array_values( $groups ) : array();
		$own    = self::question_families();
		$first  = self::context_family( (string) $context );
		if ( '' !== $first && isset( $own[ $first ] ) ) {
			$own = array( $first => $own[ $first ] ) + $own;
		}
		foreach ( $own as $family ) {
			$groups[] = array(
				'product'   => self::PRODUCT,
				'label'     => $family['label'],
				'questions' => $family['questions'],
			);
		}
		return $groups;
	}

	public static function question_families(): array {
		$families = array(
			'learners'     => array(
				'label'     => __( 'Learners and enrolments', 'rooster-lms' ),
				'questions' => array(
					__( 'How many learners enrolled this month, and in which courses?', 'rooster-lms' ),
					__( 'Which course gained the most learners this quarter?', 'rooster-lms' ),
					__( 'Which organisations enrolled the most people this year?', 'rooster-lms' ),
					__( 'Who enrolled this month but never started?', 'rooster-lms' ),
				),
			),
			'completion'   => array(
				'label'     => __( 'Completions and drop-off', 'rooster-lms' ),
				'questions' => array(
					__( 'What is the completion rate per course?', 'rooster-lms' ),
					__( 'Where do learners stop most often?', 'rooster-lms' ),
					__( 'Which lesson or quiz loses the most learners?', 'rooster-lms' ),
					__( 'How long does a learner take to finish each course?', 'rooster-lms' ),
				),
			),
			'quizzes'      => array(
				'label'     => __( 'Quizzes and grades', 'rooster-lms' ),
				'questions' => array(
					__( 'Which quizzes have the highest failure rate?', 'rooster-lms' ),
					__( 'Which quiz questions are most often answered wrongly?', 'rooster-lms' ),
					__( 'Which learners failed an exam twice?', 'rooster-lms' ),
				),
			),
			'risk'         => array(
				'label'     => __( 'Learners at risk', 'rooster-lms' ),
				'questions' => array(
					__( 'Who has been inactive for 30 days with a course unfinished?', 'rooster-lms' ),
					__( 'Which learners are about to lose access in the next 14 days?', 'rooster-lms' ),
					__( 'Who is behind their cohort\'s schedule?', 'rooster-lms' ),
				),
			),
			'catalogue'    => array(
				'label'     => __( 'Courses and the catalogue', 'rooster-lms' ),
				'questions' => array(
					__( 'Which courses have no lessons, no price or no category?', 'rooster-lms' ),
					__( 'Which courses have been drafts for more than 60 days?', 'rooster-lms' ),
					__( 'Which courses have no enrolments at all?', 'rooster-lms' ),
				),
			),
			'live'         => array(
				'label'     => __( 'Live sessions and attendance', 'rooster-lms' ),
				'questions' => array(
					__( 'What was the attendance per live session this month?', 'rooster-lms' ),
					__( 'Which sessions had empty seats?', 'rooster-lms' ),
					__( 'Who registered for a session and did not attend?', 'rooster-lms' ),
				),
			),
			'certificates' => array(
				'label'     => __( 'Certificates', 'rooster-lms' ),
				'questions' => array(
					__( 'How many certificates were issued this month, per course?', 'rooster-lms' ),
					__( 'Which learners earned a certificate in the last 7 days?', 'rooster-lms' ),
				),
			),
			'orgs'         => array(
				'label'     => __( 'Organisations and cohorts', 'rooster-lms' ),
				'questions' => array(
					__( 'Which organisations have the most learners?', 'rooster-lms' ),
					__( 'How are the organisations doing on completions?', 'rooster-lms' ),
				),
			),
		);
		if ( Insights\Revenue::available() ) {
			$families['revenue'] = array(
				'label'     => __( 'Revenue and offers', 'rooster-lms' ),
				'questions' => array(
					__( 'Which courses earn the most?', 'rooster-lms' ),
					__( 'Which offers never sold?', 'rooster-lms' ),
					__( 'Revenue per course this month against last month?', 'rooster-lms' ),
				),
			);
		}
		return $families;
	}

	public static function context_family( string $context ): string {
		if ( '' === $context || 0 !== strpos( $context, self::PRODUCT . '/' ) ) {
			return '';
		}
		$section = substr( $context, strlen( self::PRODUCT ) + 1 );
		foreach ( array(
			'live'         => array( 'live', 'event', 'session', 'calendar', 'venue' ),
			'quizzes'      => array( 'assess', 'quiz', 'grad', 'exam' ),
			'certificates' => array( 'cert' ),
			'revenue'      => array( 'sell', 'sale', 'commerce', 'shop', 'plan', 'offer' ),
			'orgs'         => array( 'org', 'structure', 'member', 'cohort' ),
			'completion'   => array( 'report', 'progress', 'analytic' ),
			'learners'     => array( 'learner', 'enrol', 'people', 'student', 'account' ),
			'catalogue'    => array( 'content', 'course', 'lesson', 'material', 'catalog' ),
		) as $family => $words ) {
			foreach ( $words as $word ) {
				if ( false !== strpos( $section, $word ) ) {
					return $family;
				}
			}
		}
		return '';
	}
}
