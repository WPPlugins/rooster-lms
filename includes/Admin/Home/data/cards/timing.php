<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'quizzes'    => array(
			'title'    => __( 'Quizzes', 'rooster-lms' ),
			'desc'     => __( 'The quizzes you may edit; open one shown one question at a time to see how long learners take', 'rooster-lms' ),
			'keywords' => 'quizzes choose quiz κουίζ επιλογή',
			'listed'   => false,
		),
		'placements' => array(
			'title'    => __( 'Courses', 'rooster-lms' ),
			'desc'     => __( 'The courses that place this quiz; open one of them to see its timing report', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'filters'    => array(
			'title'    => __( 'Filters', 'rooster-lms' ),
			'desc'     => __( 'Choose the organisation, the cohort and the rows of the report, and whether every attempt counts', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'questions'  => array(
			'title'    => __( 'Per question', 'rooster-lms' ),
			'desc'     => __( 'Response times per question, split by correct, partly correct, wrong and timed-out answers', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'cohorts'    => array(
			'title'    => __( 'Per cohort', 'rooster-lms' ),
			'desc'     => __( 'Response times per question for each cohort of the organisation, with a cohort filter', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'learners'   => array(
			'title'    => __( 'Per learner', 'rooster-lms' ),
			'desc'     => __( 'Each learner\'s answers, share correct, mean times and timeouts, from the best or every attempt', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'answers'    => array(
			'title'    => __( 'Every answer', 'rooster-lms' ),
			'desc'     => __( 'Every timed answer of the learners with its question, outcome and time, filterable by outcome', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
	),
);
