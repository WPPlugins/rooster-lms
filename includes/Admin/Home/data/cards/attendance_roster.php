<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'lessons'    => array(
			'title' => __( 'Live lessons', 'rooster-lms' ),
			'desc'  => __( 'The live lessons of the last 60 days and the next 30 whose attendance you may take', 'rooster-lms' ),
			'pin'   => false,
		),
		'roster'     => array(
			'title'    => __( 'Roster', 'rooster-lms' ),
			'desc'     => __( 'Mark each learner present, late, absent or excused, show the check-in QR code or download the CSV', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'door'       => array(
			'title'    => __( 'How to check people in at the door', 'rooster-lms' ),
			'desc'     => __( 'Log in on a phone, open the door page of this date and scan the attendees\' tickets', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'completion' => array(
			'title'    => __( 'Completion', 'rooster-lms' ),
			'desc'     => __( 'Choose whether attending is required to complete a live lesson of this course', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
	),
);
