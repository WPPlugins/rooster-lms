<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'requests' => array(
			'title'    => __( 'Personal data requests', 'rooster-lms' ),
			'desc'     => __( 'Export or erase a person\'s data with WordPress\'s tools, which include every Rooster LMS table', 'rooster-lms' ),
			'keywords' => 'gdpr personal data export erase erasure request προσωπικά δεδομένα εξαγωγή διαγραφή',
		),
		'deleted'  => array(
			'title'    => __( 'Deleted accounts', 'rooster-lms' ),
			'desc'     => __( 'The learning records deleted accounts left behind in each table, and the clean-up that removes them', 'rooster-lms' ),
			'keywords' => 'deleted accounts orphans clean up records users διαγραμμένοι λογαριασμοί καθαρισμός',
		),
	),
);
