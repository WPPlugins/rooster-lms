<?php

defined( 'ABSPATH' ) || exit;

return array(
	'tabs'  => array(
		'queue'       => array(
			'title'    => __( 'Quizzes', 'rooster-lms' ),
			'desc'     => __( 'The quiz attempts with essay answers waiting for a grade in your courses, oldest first', 'rooster-lms' ),
			'keywords' => 'quizzes essays queue κουίζ εκθέσεις',
		),
		'assignments' => array(
			'title'    => _x( 'Assignments', 'homework', 'rooster-lms' ),
			'desc'     => __( 'The assignments learners handed in, waiting for a grade, with their answers and files', 'rooster-lms' ),
			'keywords' => 'assignments homework submissions files grade εργασίες υποβολές',
		),
	),
	'cards' => array(
		'queue'  => array(
			'tab'      => 'queue',
			'title'    => __( 'Waiting for a grade', 'rooster-lms' ),
			'desc'     => __( 'The attempts with essay answers waiting for a grade in your courses, oldest first', 'rooster-lms' ),
			'keywords' => 'queue essays waiting grade marking ουρά εκθέσεις βαθμολόγηση',
		),
		'review' => array(
			'tab'      => 'queue',
			'title'    => __( 'Answers', 'rooster-lms' ),
			'desc'     => __( 'The attempt as the learner answered it, with the scores so far and the correct answers', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'essays' => array(
			'tab'      => 'queue',
			'title'    => __( 'Grade the essays', 'rooster-lms' ),
			'desc'     => __( 'Give each essay its points and optional written feedback; an essay left without points waits', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'assignments'      => array(
			'tab'      => 'assignments',
			'title'    => __( 'Assignments to grade', 'rooster-lms' ),
			'desc'     => __( 'The handed-in assignments of your courses, waiting or all, oldest first, with their files', 'rooster-lms' ),
			'keywords' => 'assignments queue waiting handed in files grade εργασίες ουρά',
		),
		'answer'           => array(
			'tab'      => 'assignments',
			'title'    => __( 'Answer', 'rooster-lms' ),
			'desc'     => __( 'The learner\'s written answer and files, opened through an access-checked link', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'assignment_grade' => array(
			'tab'      => 'assignments',
			'title'    => __( 'Grade the assignment', 'rooster-lms' ),
			'desc'     => __( 'Passed or not, or by the score and the pass mark, with feedback to the learner', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
	),
);
