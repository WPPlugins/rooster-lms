<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'list'       => array(
			'title'    => __( 'Units with a seat pool', 'rooster-lms' ),
			'desc'     => __( 'A pool caps the current learners of its unit and the units below; each learner counts against every pool above', 'rooster-lms' ),
			'keywords' => 'seat pools seats learners free full clear nested θέσεις όριο ελεύθερες πλήρες',
		),
		'choose_org' => array(
			'args'     => array( 'action' => 'new' ),
			'title'    => __( 'Organisation', 'rooster-lms' ),
			'desc'     => __( 'Choose the active organisation whose unit gets a seat pool of its own', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'add_pool'   => array(
			'args'     => array( 'action' => 'new' ),
			'title'    => __( 'Add a seat pool', 'rooster-lms' ),
			'desc'     => __( 'Choose a unit whose level or type allows a pool and set how many current learners it may have', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'figures'    => array(
			'title'    => __( 'Seats and learners', 'rooster-lms' ),
			'desc'     => __( 'The unit\'s seats, its current learners, the free seats and the pool it nests in', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'pool'       => array(
			'title'    => __( 'Seat pool', 'rooster-lms' ),
			'desc'     => __( 'Change the most current learners of the unit and the units below it, or clear its pool', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'not_found'  => array(
			'title'    => __( 'Seat pool not found', 'rooster-lms' ),
			'desc'     => __( 'The unit asked for does not exist, is archived or is outside the organisations you manage', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
	),
);
