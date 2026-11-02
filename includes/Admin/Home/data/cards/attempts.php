<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'quizzes'  => array(
			'title'    => __( 'Quizzes', 'rooster-lms' ),
			'desc'     => __( 'The quizzes you may edit, with their courses and attempts; open one to list and review its attempts', 'rooster-lms' ),
			'keywords' => 'quizzes choose quiz κουίζ επιλογή',
			'listed'   => false,
		),
		'attempts' => array(
			'title'    => __( 'Attempts', 'rooster-lms' ),
			'desc'     => __( 'Every attempt at this quiz, newest first: learner, course, score, result and the pass mark used', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'attempt'  => array(
			'title'    => __( 'Attempt', 'rooster-lms' ),
			'desc'     => __( 'The attempt as the learner answered it, with the scores, the feedback and the correct answers', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
	),
);
