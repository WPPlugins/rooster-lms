<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'add'       => array(
			'title'    => __( 'Add a job role', 'rooster-lms' ),
			'desc'     => __( 'Add a job role to the site\'s list with its name in the language shown and its slug', 'rooster-lms' ),
			'keywords' => 'add job role new position specialty slug νέα ειδικότητα προσθήκη',
			'icon'     => 'add',
		),
		'list'      => array(
			'title'    => __( 'All job roles', 'rooster-lms' ),
			'desc'     => __( 'Each organisation uses some of these job roles; the access matrix and audiences assign courses by them', 'rooster-lms' ),
			'keywords' => 'job roles registry order archive restore delete ειδικότητες σειρά αρχειοθέτηση διαγραφή',
		),
		'details'   => array(
			'title'    => __( 'Name and slug', 'rooster-lms' ),
			'desc'     => __( 'Rename the job role in the language shown; its slug, used by staff imports, stays', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'audiences' => array(
			'title'    => __( 'Audiences with this role', 'rooster-lms' ),
			'desc'     => __( 'The audiences whose job roles include this one; their courses reach the learners holding it', 'rooster-lms' ),
			'anchor'   => 'rooster-lms-job-role-audiences',
			'optional' => true,
			'pin'      => false,
		),
		'archive'   => array(
			'title'    => __( 'Archive or delete', 'rooster-lms' ),
			'desc'     => __( 'Archive the job role so members keep it, restore it, or delete it when nothing uses it', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
	),
);
