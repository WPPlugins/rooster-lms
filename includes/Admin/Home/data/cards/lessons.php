<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'list'    => array(
			'title'    => __( 'Lessons', 'rooster-lms' ),
			'desc'     => __( 'Every lesson by lesson category with the courses it is in, its type, status, languages and learners; filter, search, open, duplicate or trash it', 'rooster-lms' ),
			'keywords' => 'lessons list tree categories courses chips filter search duplicate trash bulk ενότητες λίστα κατηγορίες μαθήματα αντίγραφο κάδος',
			'listed'   => false,
		),
		'courses' => array(
			'title'    => __( 'Courses', 'rooster-lms' ),
			'desc'     => __( 'Drag a lesson onto a course to add it there, or a course chip onto another course to move the lesson', 'rooster-lms' ),
			'keywords' => 'courses drag drop add move lesson placement μαθήματα σύρετε προσθήκη μετακίνηση',
			'pin'      => false,
		),
	),
);
