<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'list'    => array(
			'title'    => __( 'All audiences', 'rooster-lms' ),
			'desc'     => __( 'Sets of job roles; a course addressed to one reaches the learners with those roles in each catalogue', 'rooster-lms' ),
			'keywords' => 'audiences list job roles active archived restore delete κοινό ομάδες κοινού',
			'listed'   => false,
		),
		'add'     => array(
			'title'    => __( 'Add an audience', 'rooster-lms' ),
			'desc'     => __( 'Add an audience with its name in the language shown, its slug and its job roles', 'rooster-lms' ),
			'keywords' => 'add audience new job roles νέο κοινό προσθήκη',
		),
		'details' => array(
			'title'    => __( 'Name and job roles', 'rooster-lms' ),
			'desc'     => __( 'Rename the audience in the language shown and choose the job roles it groups', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'courses' => array(
			'title'    => __( 'Courses addressed to this audience', 'rooster-lms' ),
			'desc'     => __( 'Learners with one of its job roles get these courses; a change removing many assignments asks first', 'rooster-lms' ),
			'anchor'   => 'rooster-lms-audience-courses',
			'optional' => true,
			'pin'      => false,
		),
		'archive' => array(
			'title'    => __( 'Archive or delete', 'rooster-lms' ),
			'desc'     => __( 'Archive the audience so no other course is addressed to it, restore it, or delete it', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
	),
);
