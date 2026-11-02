<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'masters'   => array(
			'title'    => __( 'Master templates', 'rooster-lms' ),
			'desc'     => __( 'Grids of courses and lessons by job role that organisations copy; rename, archive or delete them', 'rooster-lms' ),
			'keywords' => 'master templates access grid matrix rename archive delete πρότυπα πρόσβασης κύρια πρότυπα',
		),
		'add'       => array(
			'title'    => __( 'Add a master template', 'rooster-lms' ),
			'desc'     => __( 'Start an empty master template, then tick the courses and lessons each job role gets', 'rooster-lms' ),
			'keywords' => 'add master template new access grid νέο πρότυπο πρόσβασης',
		),
		'instances' => array(
			'title'    => __( 'Templates of organisations', 'rooster-lms' ),
			'desc'     => __( 'Each organisation makes one of its own templates active on its Programme tab; edit their grids here', 'rooster-lms' ),
			'keywords' => 'organisations templates instances active programme πρότυπα οργανισμών πρόγραμμα',
		),
		'name'      => array(
			'title'    => __( 'Name', 'rooster-lms' ),
			'desc'     => __( 'Rename the template in the language shown; its grid is shared by all languages', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'grid'      => array(
			'title'    => __( 'Access grid', 'rooster-lms' ),
			'desc'     => __( 'Tick the whole courses or the lessons each job role gets, then save the changes of every page', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
	),
);
