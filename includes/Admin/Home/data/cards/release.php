<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'quizzes'     => array(
			'title'    => __( 'Results not released yet', 'rooster-lms' ),
			'desc'     => __( 'Quizzes whose results wait for the end of an exam window, with the next release and how many are due', 'rooster-lms' ),
			'keywords' => 'withheld results exam window release due ανακοίνωση αποτελεσμάτων',
			'listed'   => false,
		),
		'run'         => array(
			'title'    => __( 'Release run', 'rooster-lms' ),
			'desc'     => __( 'The run that releases the chosen results, with its progress and counts', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'scopes'      => array(
			'title'    => __( 'Where results are waiting', 'rooster-lms' ),
			'desc'     => __( 'The organisations and cohorts holding results of this quiz not released yet; preview one of them', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'preview'     => array(
			'title'    => __( 'Preview', 'rooster-lms' ),
			'desc'     => __( 'The stored results of the chosen scope as staff see them now: passed, failed, essays and scores', 'rooster-lms' ),
			'anchor'   => 'rooster-lms-release-preview',
			'optional' => true,
			'pin'      => false,
		),
		'release_now' => array(
			'title'    => __( 'Release now', 'rooster-lms' ),
			'desc'     => __( 'Publish the chosen scope\'s results before the end of the class period; learners see them at once', 'rooster-lms' ),
			'anchor'   => 'rooster-lms-release-now',
			'optional' => true,
			'pin'      => false,
		),
	),
);
