<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'list'    => array(
			'title'    => __( 'All venues', 'rooster-lms' ),
			'desc'     => __( 'Every active or archived venue with its address, capacity and time zone, ready to edit or archive', 'rooster-lms' ),
			'keywords' => 'venues places rooms address city capacity time zone archive χώροι αίθουσες διεύθυνση χωρητικότητα',
		),
		'details' => array(
			'args'     => array( 'action' => 'edit' ),
			'title'    => __( 'Venue details', 'rooster-lms' ),
			'desc'     => __( 'The name, address, map link, capacity and time zone that courses and live sessions show', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'uses'    => array(
			'args'     => array( 'action' => 'edit' ),
			'title'    => __( 'Used by', 'rooster-lms' ),
			'desc'     => __( 'The courses held at the venue and its active live sessions, newest first, linked to their editors', 'rooster-lms' ),
			'anchor'   => 'rooster-lms-venue-uses',
			'optional' => true,
			'pin'      => false,
		),
	),
);
