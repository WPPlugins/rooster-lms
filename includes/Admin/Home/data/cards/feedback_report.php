<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'filters'     => array(
			'title'    => __( 'Filters', 'rooster-lms' ),
			'desc'     => __( 'Choose the organisation, course, chapter, form, cohort and dates of the feedback answers below', 'rooster-lms' ),
			'keywords' => 'filters organisation course chapter form cohort dates φίλτρα',
			'listed'   => false,
		),
		'answers'     => array(
			'title'    => __( 'Answers', 'rooster-lms' ),
			'desc'     => __( 'Per chapter and question: how many answered, the mean rating and the distribution of the choices', 'rooster-lms' ),
			'keywords' => 'answers ratings mean distribution export απαντήσεις βαθμολογίες',
		),
		'calibration' => array(
			'title'    => __( 'How learners think they did, and how they did', 'rooster-lms' ),
			'desc'     => __( 'Per chapter the learners\' own estimate of how well they did beside their released quiz scores', 'rooster-lms' ),
			'keywords' => 'calibration self-assessment estimate quiz score αυτοαξιολόγηση',
			'optional' => true,
		),
		'comments'    => array(
			'title'    => __( 'Comments', 'rooster-lms' ),
			'desc'     => __( 'The written comments of the feedback answers with their chapter and question; confidential ones without names', 'rooster-lms' ),
			'keywords' => 'comments free text σχόλια',
		),
	),
);
