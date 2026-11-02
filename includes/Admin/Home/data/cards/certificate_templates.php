<?php

defined( 'ABSPATH' ) || exit;

return array(
	'tabs'  => array(
		'courses' => array(
			'title'    => __( 'Courses', 'rooster-lms' ),
			'desc'     => __( 'The templates courses issue on completion, in every language, with the courses using each one', 'rooster-lms' ),
			'keywords' => 'course certificate templates completion design placeholders πρότυπα πιστοποιητικών μαθήματα',
		),
		'events'  => array(
			'title'    => __( 'Live events', 'rooster-lms' ),
			'desc'     => __( 'The templates live sessions issue as certificates of attendance, with the sessions using each one', 'rooster-lms' ),
			'keywords' => 'attendance certificate templates live events design placeholders πρότυπα βεβαιώσεων παρακολούθησης ζωντανές εκδηλώσεις',
		),
	),
	'cards' => array(
		'list'        => array(
			'tab'      => 'courses',
			'title'    => __( 'Course templates', 'rooster-lms' ),
			'desc'     => __( 'Search the course certificate templates by view, open one in the editor, trash, restore or delete it', 'rooster-lms' ),
			'keywords' => 'templates list published drafts trash restore delete languages used by courses πρότυπα λίστα κάδος',
		),
		'events_list' => array(
			'tab'      => 'events',
			'title'    => __( 'Attendance templates', 'rooster-lms' ),
			'desc'     => __( 'Search the attendance certificate templates by view, open one in the editor, trash, restore or delete it', 'rooster-lms' ),
			'keywords' => 'attendance templates list published drafts trash restore delete languages used by sessions πρότυπα παρακολούθησης κάδος',
		),
	),
);
