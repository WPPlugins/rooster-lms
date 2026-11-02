<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'list' => array(
			'title'    => __( 'Courses by category', 'rooster-lms' ),
			'desc'     => __( 'Reorder courses inside each category, open a course to reorder its lessons, add lessons, quizzes and sections in place', 'rooster-lms' ),
			'keywords' => 'course list tree category order reorder drag curriculum lessons quick edit duplicate translate trash μαθήματα κατηγορίες σειρά αντιγραφή',
		),
		'curriculum' => array(
			'title'    => __( 'The curriculum under a course', 'rooster-lms' ),
			'desc'     => __( 'Open a course row to see its sections, lessons and quizzes, reorder them by drag or add one in place', 'rooster-lms' ),
			'keywords' => 'curriculum under course expand sections lessons quizzes reorder drag add in place διάρθρωση κάτω από το μάθημα',
			'anchor'   => 'rooster-lms-courses-tree',
			'optional' => true,
		),
	),
);
