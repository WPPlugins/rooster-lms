<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'course' => array(
			'title'    => __( 'Course', 'rooster-lms' ),
			'desc'     => __( 'Choose the course whose learners and grades the gradebook shows', 'rooster-lms' ),
			'keywords' => 'course choose μάθημα',
			'listed'   => false,
		),
		'grid'   => array(
			'title'    => __( 'Grades', 'rooster-lms' ),
			'desc'     => __( 'Learners by quizzes and assignments with scores and letters, filtered by organisation and cohort', 'rooster-lms' ),
			'keywords' => 'grades grid scores letters learners organisation cohort export csv βαθμοί πλέγμα',
			'listed'   => false,
		),
	),
);
