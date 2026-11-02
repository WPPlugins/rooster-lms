<?php

defined( 'ABSPATH' ) || exit;

return array(
	'tabs'  => array(
		'courses' => array(
			'title'    => __( 'Courses', 'rooster-lms' ),
			'desc'     => __( 'The certificates learners earned by completing courses, with the back-fill of a course that issued none', 'rooster-lms' ),
			'keywords' => 'courses completion certificates issued revoke restore back-fill πιστοποιητικά μαθήματα ολοκλήρωση',
		),
		'events'  => array(
			'title'    => __( 'Live events', 'rooster-lms' ),
			'desc'     => __( 'The certificates of attendance learners earned at live sessions, by event and date, revoke or restore them', 'rooster-lms' ),
			'keywords' => 'live events attendance certificates issued occurrence series revoke restore βεβαιώσεις παρακολούθησης ζωντανές εκδηλώσεις',
		),
	),
	'cards' => array(
		'run'         => array(
			'tab'      => 'courses',
			'args'     => array( 'run' => '0' ),
			'title'    => __( 'Back-fill run', 'rooster-lms' ),
			'desc'     => __( 'The progress of the run that issues the missing certificates of one course in the background', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'backfill'    => array(
			'tab'      => 'courses',
			'args'     => array( 'course' => '0' ),
			'title'    => __( 'Missing certificates', 'rooster-lms' ),
			'desc'     => __( 'Issue a certificate to every learner who completed the chosen course without getting one', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'list'        => array(
			'tab'      => 'courses',
			'title'    => __( 'Certificates', 'rooster-lms' ),
			'desc'     => __( 'Every issued course certificate with its code, learner, course and status; filter, search, revoke or restore', 'rooster-lms' ),
			'keywords' => 'certificates issued code verify revoke restore course learner πιστοποιητικά βεβαιώσεις ανάκληση',
			'listed'   => false,
		),
		'events_list' => array(
			'tab'      => 'events',
			'title'    => __( 'Certificates of attendance', 'rooster-lms' ),
			'desc'     => __( 'Every certificate of attendance with its code, learner, event, dates and status; filter by event, revoke or restore', 'rooster-lms' ),
			'keywords' => 'attendance certificates issued code event date series revoke restore learner βεβαιώσεις παρακολούθησης εκδήλωση ανάκληση',
		),
		'verify'        => array(
			'tab'      => 'courses',
			'title'    => __( 'Verification page', 'rooster-lms' ),
			'desc'     => __( 'Create the page where anyone checks a certificate by its code, or add the verification form to your page', 'rooster-lms' ),
			'keywords' => 'verify verification page code check certificate shortcode block elementor επαλήθευση σελίδα κωδικός',
		),
		'events_verify' => array(
			'tab'      => 'events',
			'title'    => __( 'Verification page', 'rooster-lms' ),
			'desc'     => __( 'Create the page where anyone checks a certificate by its code, or add the verification form to your page', 'rooster-lms' ),
			'keywords' => 'verify verification page code check attendance certificate shortcode block elementor επαλήθευση σελίδα κωδικός βεβαίωση',
			'listed'   => false,
		),
	),
);
