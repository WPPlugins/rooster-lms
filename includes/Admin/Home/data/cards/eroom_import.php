<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'credentials' => array(
			'title'    => __( 'Zoom credentials', 'rooster-lms' ),
			'desc'     => __( 'Copy eRoom\'s Zoom credentials to Rooster once, so the imported Zoom sessions keep working', 'rooster-lms' ),
			'keywords' => 'eroom zoom credentials api copy διαπιστευτήρια',
		),
		'choices'     => array(
			'title'    => __( 'Where the meetings go', 'rooster-lms' ),
			'desc'     => __( 'Choose what each eRoom meeting becomes: a session of its own, a live course or a lesson', 'rooster-lms' ),
			'keywords' => 'eroom meetings place groups courses live lessons συναντήσεις',
		),
		'preview'     => array(
			'title'    => __( 'Preview', 'rooster-lms' ),
			'desc'     => __( 'The counts of each step of the eRoom import and its checks, then the start of the import', 'rooster-lms' ),
			'keywords' => 'eroom preview start import προεπισκόπηση',
		),
		'pages'       => array(
			'title'    => __( 'eRoom shortcodes and widgets in pages', 'rooster-lms' ),
			'desc'     => __( 'Replace eRoom\'s shortcodes and Elementor widgets in pages with Rooster\'s live session blocks, with exact undo', 'rooster-lms' ),
			'keywords' => 'eroom shortcodes widgets elementor wpbakery pages replace σελίδες σύντομοι κώδικες αντικατάσταση',
		),
	),
);
