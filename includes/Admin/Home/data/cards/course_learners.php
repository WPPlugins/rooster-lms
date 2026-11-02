<?php

defined( 'ABSPATH' ) || exit;

return array(
	'tabs'  => array(
		'learners' => array(
			'title'    => __( 'Learners', 'rooster-lms' ),
			'desc'     => __( 'The course\'s learners with their progress, last activity and certificates; add, import, remove and export them', 'rooster-lms' ),
			'keywords' => 'learners students enrolled progress certificate remove import export μαθητές εκπαιδευόμενοι πρόοδος',
			'pin'      => false,
		),
		'grades'     => array(
			'title'    => __( 'Grades', 'rooster-lms' ),
			'desc'     => __( 'The course\'s gradebook: each learner\'s scores and letters in every quiz and assignment, filtered and exported', 'rooster-lms' ),
			'keywords' => 'grades gradebook scores letters quizzes assignments export csv βαθμοί βαθμολόγιο',
			'pin'      => false,
		),
		'statistics' => array(
			'title'    => __( 'Statistics', 'rooster-lms' ),
			'desc'     => __( 'The course\'s enrolments, completions, certificates, reviews and progress over a period, with charts per month', 'rooster-lms' ),
			'keywords' => 'statistics enrolments completions completion rate certificates reviews rating progress chart period στατιστικά εγγραφές ολοκληρώσεις',
			'pin'      => false,
		),
	),
	'cards' => array(
		'choose'  => array(
			'title'    => __( 'Course', 'rooster-lms' ),
			'desc'     => __( 'Open a course\'s learners from its row in the Courses list or from the Designer', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'run'     => array(
			'tab'      => 'learners',
			'args'     => array( 'run' => '0' ),
			'title'    => __( 'Import run', 'rooster-lms' ),
			'desc'     => __( 'The progress of the enrolment of an imported list, running in the background as Bulk enrol does', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'summary' => array(
			'tab'      => 'learners',
			'title'    => __( 'Summary', 'rooster-lms' ),
			'desc'     => __( 'How many learners the course has, how many completed it, are under way or have not started, and the certificates issued', 'rooster-lms' ),
			'keywords' => 'learners completed in progress not started certificates totals σύνολα ολοκλήρωσαν',
			'pin'      => false,
		),
		'list'    => array(
			'tab'      => 'learners',
			'title'    => __( 'Learners', 'rooster-lms' ),
			'desc'     => __( 'Each learner\'s organisations, enrolment, last activity, progress, status and certificate; filter, search, sort, remove or export', 'rooster-lms' ),
			'keywords' => 'learners list progress status organisation search remove export csv excel λίστα εκπαιδευόμενων εξαγωγή',
			'pin'      => false,
		),
		'period'  => array(
			'tab'   => 'statistics',
			'title' => __( 'Period', 'rooster-lms' ),
			'desc'  => __( 'All time, the last 12 months, the last 30 days or your own dates', 'rooster-lms' ),
			'pin'   => false,
		),
		'figures' => array(
			'tab'      => 'statistics',
			'title'    => __( 'Figures', 'rooster-lms' ),
			'desc'     => __( 'Enrolments, completions, completion rate, certificates, reviews, lessons and the average progress of the period', 'rooster-lms' ),
			'keywords' => 'enrolments completions rate certificates reviews rating lessons average progress revenue εγγραφές ολοκληρώσεις',
			'pin'      => false,
		),
		'charts'  => array(
			'tab'      => 'statistics',
			'title'    => __( 'Over time', 'rooster-lms' ),
			'desc'     => __( 'Enrolments and completions per day, week or month of the period', 'rooster-lms' ),
			'keywords' => 'chart enrolments completions per month γράφημα',
			'pin'      => false,
		),
		'grades'  => array(
			'tab'      => 'grades',
			'title'    => __( 'Grades', 'rooster-lms' ),
			'desc'     => __( 'Learners by quizzes and assignments with scores and letters, filtered by organisation and cohort', 'rooster-lms' ),
			'keywords' => 'grades grid scores letters learners organisation cohort export csv βαθμοί πλέγμα',
			'pin'      => false,
		),
		'learner' => array(
			'tab'      => 'learners',
			'args'     => array( 'learner' => '0' ),
			'title'    => __( 'Progress of a learner', 'rooster-lms' ),
			'desc'     => __( 'Every lesson, quiz and assignment of the course with the learner\'s status, completion date, score, attempts and time', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
	),
);
