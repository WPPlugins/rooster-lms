<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'organisation' => array(
			'title'    => __( 'Organisation', 'rooster-lms' ),
			'desc'     => __( 'Choose the organisation whose learners and course progress the report below shows', 'rooster-lms' ),
			'keywords' => 'organisation filter picker hotel company οργανισμός φίλτρο',
			'optional' => true,
		),
		'totals'       => array(
			'title'    => __( 'Totals', 'rooster-lms' ),
			'desc'     => __( 'How many course places of the organisation are assigned, not started, in progress and completed', 'rooster-lms' ),
			'keywords' => 'totals counts assigned not started in progress completed σύνολα ολοκληρώθηκαν',
			'optional' => true,
		),
		'progress'     => array(
			'title'    => __( 'Learners\' progress', 'rooster-lms' ),
			'desc'     => __( 'Each learner\'s course status and progress: filter by course, status or name, sort, export and start new cycles', 'rooster-lms' ),
			'keywords' => 'learners progress status completion cycle export csv excel εκπαιδευόμενοι πρόοδος κύκλος εξαγωγή',
		),
	),
);
