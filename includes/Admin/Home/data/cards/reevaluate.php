<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'quizzes'  => array(
			'title'    => __( 'Quizzes', 'rooster-lms' ),
			'desc'     => __( 'The quizzes you may edit; open one to re-evaluate earlier results after its pass mark or rules changed', 'rooster-lms' ),
			'keywords' => 'quizzes choose quiz κουίζ επιλογή',
			'listed'   => false,
		),
		'rules'    => array(
			'title'    => __( 'Current rules', 'rooster-lms' ),
			'desc'     => __( 'The quiz\'s mode, pass mark and completion rule that a re-evaluation applies to earlier attempts', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'graded'   => array(
			'title'    => __( 'Earlier attempts were graded with', 'rooster-lms' ),
			'desc'     => __( 'The modes and pass marks the submitted attempts were graded with, and how many attempts each', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'pending'  => array(
			'title'    => __( 'What a re-evaluation would change now', 'rooster-lms' ),
			'desc'     => __( 'What the current rules would change for earlier attempts; a pass or a completion is never taken back', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'preview'  => array(
			'title'    => __( 'Preview', 'rooster-lms' ),
			'desc'     => __( 'The run that works out the new results, with how many attempts and lessons change', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'applying' => array(
			'title'    => __( 'Applying the re-evaluation', 'rooster-lms' ),
			'desc'     => __( 'The run that gives the previewed attempts their new results, with its progress and counts', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'changes'  => array(
			'title'    => __( 'Attempts that change', 'rooster-lms' ),
			'desc'     => __( 'The attempts whose result changes and the lessons that would complete under the current rules', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'apply'    => array(
			'title'    => __( 'Apply', 'rooster-lms' ),
			'desc'     => __( 'Give the previewed attempts their new results, and choose whether their learners are notified', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'history'  => array(
			'title'    => __( 'History', 'rooster-lms' ),
			'desc'     => __( 'The re-evaluations applied to this quiz, newest first, with the attempts checked and changed', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
	),
);
