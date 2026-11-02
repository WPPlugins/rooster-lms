<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'list'       => array(
			'title'    => __( 'All cohorts', 'rooster-lms' ),
			'desc'     => __( 'Course intakes with their class period and programme cohorts created by study programmes, in every organisation', 'rooster-lms' ),
			'keywords' => 'cohorts intakes programme cohorts active archived class period ομάδες σειρές περίοδος μαθημάτων',
			'listed'   => false,
		),
		'choose_org' => array(
			'args'     => array( 'action' => 'new' ),
			'title'    => __( 'Organisation', 'rooster-lms' ),
			'desc'     => __( 'Choose the active organisation whose learners take the course of the new intake together', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'add_cohort' => array(
			'args'     => array( 'action' => 'new' ),
			'title'    => __( 'Add a cohort', 'rooster-lms' ),
			'desc'     => __( 'A course with its class period; results held until an exam window ends are published at its end', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'details'    => array(
			'title'    => __( 'Name and class period', 'rooster-lms' ),
			'desc'     => __( 'Rename the cohort and change its class period in its organisation\'s time zone', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'archive'    => array(
			'title'    => __( 'Archive', 'rooster-lms' ),
			'desc'     => __( 'Archive the cohort: new attempts ignore it and its held results are still released at its end', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'restore'    => array(
			'title'    => __( 'Restore', 'rooster-lms' ),
			'desc'     => __( 'Restore the archived cohort, so new attempts of its learners count for it again', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'not_found'  => array(
			'title'    => __( 'Cohort not found', 'rooster-lms' ),
			'desc'     => __( 'The cohort asked for does not exist or is outside the organisations you manage', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
	),
);
