<?php

defined( 'ABSPATH' ) || exit;

return array(
	'tabs'  => array(
		'levels' => array(
			'title'    => __( 'Levels', 'rooster-lms' ),
			'desc'     => __( 'The course levels learners filter the catalogue by, such as Beginner, Intermediate and Advanced', 'rooster-lms' ),
			'keywords' => 'levels beginner intermediate advanced επίπεδα',
		),
		'badges' => array(
			'title'    => __( 'Badges', 'rooster-lms' ),
			'desc'     => __( 'The badges courses show on their cards for a time, such as Hot, New and Special', 'rooster-lms' ),
			'keywords' => 'badges hot new special colour icon σήματα',
		),
	),
	'cards' => array(
		'levels' => array(
			'tab'      => 'levels',
			'title'    => __( 'Course levels', 'rooster-lms' ),
			'desc'     => __( 'Reorder, rename and archive the levels, and see how many courses use each one', 'rooster-lms' ),
			'keywords' => 'levels order rename archive restore delete courses επίπεδα μαθημάτων',
		),
		'badges' => array(
			'tab'      => 'badges',
			'title'    => __( 'Course badges', 'rooster-lms' ),
			'desc'     => __( 'Reorder, rename, colour and archive the badges, and see how many courses use each one', 'rooster-lms' ),
			'keywords' => 'badges order rename colour icon archive restore delete σήματα μαθημάτων χρώμα',
		),
	),
);
