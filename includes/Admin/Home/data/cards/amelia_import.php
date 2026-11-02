<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'choices' => array(
			'title'    => __( 'Choices', 'rooster-lms' ),
			'desc'     => __( 'Choose how Amelia\'s monthly events, instalments, tags, statuses, customers and time zone come over', 'rooster-lms' ),
			'keywords' => 'amelia choices grouping months instalments tags statuses customers time zone επιλογές',
		),
		'courses' => array(
			'title'    => __( 'Courses the import makes', 'rooster-lms' ),
			'desc'     => __( 'Move an event to another course, give it a course of its own, or leave it out', 'rooster-lms' ),
			'keywords' => 'amelia events courses grouping series μαθήματα',
			'optional' => true,
		),
		'preview' => array(
			'title'    => __( 'Preview', 'rooster-lms' ),
			'desc'     => __( 'The counts of each step, the points to check and the orphans left out, then the start', 'rooster-lms' ),
			'keywords' => 'amelia preview start import προεπισκόπηση',
			'optional' => true,
		),
		'pages'   => array(
			'title'    => __( 'Amelia shortcodes in pages and templates', 'rooster-lms' ),
			'desc'     => __( 'Replace every Amelia events shortcode with the next lesson block of the course its event became', 'rooster-lms' ),
			'keywords' => 'amelia shortcodes pages templates next lesson block tagdiv σελίδες σύντομοι κώδικες πρότυπα επόμενη ενότητα',
			'optional' => true,
		),
	),
);
