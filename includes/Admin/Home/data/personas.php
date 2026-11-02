<?php

defined( 'ABSPATH' ) || exit;

return array(
	'owner'        => array(
		'label'    => __( 'Owner / director', 'rooster-lms' ),
		'sentence' => __( 'Is the training working, who is behind, and what does it cost?', 'rooster-lms' ),
		'all'      => false,
	),
	'author'       => array(
		'label'    => __( 'Course author / instructor', 'rooster-lms' ),
		'sentence' => __( 'Write the course, its lessons and quizzes, and run the live sessions.', 'rooster-lms' ),
		'all'      => false,
	),
	'manager'      => array(
		'label'    => __( 'Training manager', 'rooster-lms' ),
		'sentence' => __( 'Run the organisations: members, job roles, catalogues and their progress.', 'rooster-lms' ),
		'all'      => false,
	),
	'unit_manager' => array(
		'label'    => __( 'Unit manager (a site, a school, a department…)', 'rooster-lms' ),
		'sentence' => __( 'Run one part of an organisation, such as a site, a school or a department: its people, their courses and their progress.', 'rooster-lms' ),
		'all'      => false,
	),
	'admissions'   => array(
		'label'    => __( 'Admissions and enrolment', 'rooster-lms' ),
		'sentence' => __( 'Who may take which course, from when, and who applied.', 'rooster-lms' ),
		'all'      => false,
	),
	'assessor'     => array(
		'label'    => __( 'Assessor / grader', 'rooster-lms' ),
		'sentence' => __( 'Grade the answers, release the results and check the attempts.', 'rooster-lms' ),
		'all'      => false,
	),
	'developer'    => array(
		'label'    => __( 'Developer / integrator', 'rooster-lms' ),
		'sentence' => __( 'Connect it, import into it, secure it and keep it running.', 'rooster-lms' ),
		'all'      => false,
	),
);
