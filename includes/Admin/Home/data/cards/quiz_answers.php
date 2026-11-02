<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'quizzes'    => array(
			'title'    => __( 'Quizzes', 'rooster-lms' ),
			'desc'     => __( 'The quizzes you may edit; open one to see what its learners answered', 'rooster-lms' ),
			'keywords' => 'quizzes choose quiz κουίζ επιλογή',
			'listed'   => false,
		),
		'placements' => array(
			'title'    => __( 'Courses', 'rooster-lms' ),
			'desc'     => __( 'The courses that place this quiz; open one of them to see its answers', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'filters'    => array(
			'title'    => __( 'Filters', 'rooster-lms' ),
			'desc'     => __( 'Choose the organisation, the cohort, one learner, the view and whether every attempt counts', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'answers'    => array(
			'title'    => __( 'Each answer with its learners', 'rooster-lms' ),
			'desc'     => __( 'Every question with each answer given, whether it is right, how many learners gave it and who', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'learners'   => array(
			'title'    => __( 'Each learner with their answers', 'rooster-lms' ),
			'desc'     => __( 'Every learner\'s answer to every question with its result, points, attempt and date', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
	),
);
