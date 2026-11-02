<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'select'  => array(
			'title'    => __( 'Who and which courses', 'rooster-lms' ),
			'desc'     => __( 'Choose the learners by organisation, job role, unit or WordPress role, and the courses to change', 'rooster-lms' ),
			'keywords' => 'bulk enrol unenrol learners courses categories organisations roles μαζική εγγραφή απεγγραφή',
		),
		'preview' => array(
			'args'     => array( 'preview' => '1' ),
			'title'    => __( 'Preview', 'rooster-lms' ),
			'desc'     => __( 'What the change would do, counted before anything is written, then start it in the background', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'run'     => array(
			'args'     => array( 'run' => '0' ),
			'title'    => __( 'Bulk run', 'rooster-lms' ),
			'desc'     => __( 'The progress of an enrolment or removal running in the background, one run per organisation', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
	),
);
