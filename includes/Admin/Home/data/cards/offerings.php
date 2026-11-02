<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'list'         => array(
			'title'    => __( 'Offerings of every organisation', 'rooster-lms' ),
			'desc'     => __( 'Each offering is one run of a course for an organisation, a cohort, a unit and a period', 'rooster-lms' ),
			'keywords' => 'offerings runs open closed archived course cohort period διεξαγωγές ανοιχτές κλειστές αρχειοθετημένες',
		),
		'choose_org'   => array(
			'args'     => array( 'action' => 'new' ),
			'title'    => __( 'Organisation', 'rooster-lms' ),
			'desc'     => __( 'Choose the active organisation the new run of a course is for', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'add_offering' => array(
			'args'     => array( 'action' => 'new' ),
			'title'    => __( 'Open an offering', 'rooster-lms' ),
			'desc'     => __( 'Start a run of a catalogue course with its cohort, unit, name and dates', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'state'        => array(
			'title'    => __( 'Status', 'rooster-lms' ),
			'desc'     => __( 'Close the offering so its learners keep it read only, open it again or archive it', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'details'      => array(
			'title'    => __( 'Name and dates', 'rooster-lms' ),
			'desc'     => __( 'Rename the offering and change its start and end in its organisation\'s time zone', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'not_found'    => array(
			'title'    => __( 'Offering not found', 'rooster-lms' ),
			'desc'     => __( 'The offering asked for does not exist or is outside the organisations you manage', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
	),
);
