<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'quizzes'   => array(
			'title'    => __( 'Quizzes', 'rooster-lms' ),
			'desc'     => __( 'The quizzes you may edit, with their courses and questions; open one to see the versions of its questions', 'rooster-lms' ),
			'keywords' => 'quizzes choose quiz κουίζ επιλογή',
			'listed'   => false,
		),
		'questions' => array(
			'title'    => __( 'Questions', 'rooster-lms' ),
			'desc'     => __( 'Each question with its current version, wording edits, earlier answers and attempts in progress', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'question'  => array(
			'title'    => __( 'Versions of the question', 'rooster-lms' ),
			'desc'     => __( 'Every version of one question, newest first: who saved it, what changed and how learners saw it', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
	),
);
