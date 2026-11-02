<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'list'    => array(
			'title'    => __( 'Quizzes and question banks', 'rooster-lms' ),
			'desc'     => __( 'Every quiz with its courses, mode, questions, required answers, grade scale, attempts, status and languages; duplicate, trash or restore', 'rooster-lms' ),
			'keywords' => 'quizzes list tree courses chips mode bank questions required grade scale attempts duplicate copy trash restore κουίζ λίστα τράπεζα ερωτήσεων αντιγραφή κάδος',
			'listed'   => false,
		),
		'courses' => array(
			'title'    => __( 'Courses', 'rooster-lms' ),
			'desc'     => __( 'Drag a quiz onto a course to add it at the end of the course', 'rooster-lms' ),
			'keywords' => 'add quiz to course drag drop placement curriculum προσθήκη κουίζ σε μάθημα',
			'pin'      => false,
		),
	),
);
