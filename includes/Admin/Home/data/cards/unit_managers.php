<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'list'        => array(
			'title'    => __( 'Unit roles', 'rooster-lms' ),
			'desc'     => __( 'Managers, instructors and reporters of every organisation\'s units; a role also covers the units below its unit', 'rooster-lms' ),
			'keywords' => 'unit roles managers instructors reporters current history revoke διαχειριστές μονάδων ρόλοι ιστορικό ανάκληση',
		),
		'choose_org'  => array(
			'args'     => array( 'action' => 'new' ),
			'title'    => __( 'Organisation', 'rooster-lms' ),
			'desc'     => __( 'Choose the active organisation of the unit whose manager, instructor or reporter you appoint', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'choose_unit' => array(
			'args'     => array( 'action' => 'new' ),
			'title'    => __( 'Unit', 'rooster-lms' ),
			'desc'     => __( 'Choose the unit the roles are given on; they also cover every unit below it', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'give_roles'  => array(
			'args'     => array( 'action' => 'new' ),
			'title'    => __( 'Give roles', 'rooster-lms' ),
			'desc'     => __( 'Give a member of the organisation the manager, instructor or reporter role here, from and until a day', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'assignment'  => array(
			'title'    => __( 'Role assignment', 'rooster-lms' ),
			'desc'     => __( 'The person, the organisation and the unit of these roles, and whether they are in force', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'roles'       => array(
			'title'    => __( 'Roles and days', 'rooster-lms' ),
			'desc'     => __( 'Change the roles held on the unit and the days they start and end; the assignment stays one', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'revoke'      => array(
			'title'    => __( 'Revoke', 'rooster-lms' ),
			'desc'     => __( 'End these roles now; the assignment is kept as history and the person stays a member', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'not_found'   => array(
			'title'    => __( 'Role assignment not found', 'rooster-lms' ),
			'desc'     => __( 'The role assignment asked for does not exist or is outside the organisations you manage', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
	),
);
