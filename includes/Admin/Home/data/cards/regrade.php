<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'quizzes'       => array(
			'title'    => __( 'Quizzes', 'rooster-lms' ),
			'desc'     => __( 'The quizzes you may edit; open one to regrade the answers graded with an older answer key', 'rooster-lms' ),
			'keywords' => 'quizzes choose quiz κουίζ επιλογή',
			'listed'   => false,
		),
		'questions'     => array(
			'title'    => __( 'Changed questions', 'rooster-lms' ),
			'desc'     => __( 'Questions answered on an older version of their answer key; tick the ones to preview a regrade for', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'preview'       => array(
			'title'    => __( 'Preview', 'rooster-lms' ),
			'desc'     => __( 'The run that works out the new scores, with how many attempts change and how', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'applying'      => array(
			'title'    => __( 'Applying the regrade', 'rooster-lms' ),
			'desc'     => __( 'The run that gives the previewed attempts their new scores, with its progress and counts', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'changed'       => array(
			'title'    => __( 'Changed', 'rooster-lms' ),
			'desc'     => __( 'The attempts whose score or result changes, with the score and result before and after', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'kept'          => array(
			'title'    => __( 'Keep their grades', 'rooster-lms' ),
			'desc'     => __( 'Answers that cannot be regraded on the current version, per question with the reasons in words', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'kept_attempts' => array(
			'title'    => __( 'Attempts that keep their grades', 'rooster-lms' ),
			'desc'     => __( 'The attempts whose answers only keep their grades: they are listed here and never changed', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'apply'         => array(
			'title'    => __( 'Apply', 'rooster-lms' ),
			'desc'     => __( 'Give the previewed attempts their new scores and results, and choose whether their learners are notified', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'history'       => array(
			'title'    => __( 'History', 'rooster-lms' ),
			'desc'     => __( 'The regrades applied to this quiz, newest first, with the attempts checked and changed', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
	),
);
