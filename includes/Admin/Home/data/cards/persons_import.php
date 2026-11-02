<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'categories'  => array(
			'title' => __( 'What each category becomes', 'rooster-lms' ),
			'desc'  => __( 'Choose for each post category whether it becomes a committee, an owner of committees or nothing', 'rooster-lms' ),
			'pin'   => false,
		),
		'fields'      => array(
			'title'    => __( 'Fields and accounts', 'rooster-lms' ),
			'desc'     => __( 'Choose the fields of the headline and e-mail address, the excerpt rule, account suggestions and drafts', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'preview'     => array(
			'title' => __( 'Preview', 'rooster-lms' ),
			'desc'  => __( 'What the import would create, update and keep, in counts only, then the start of the import', 'rooster-lms' ),
			'pin'   => false,
		),
		'listings'    => array(
			'title'    => __( 'Pages that list these categories with a theme shortcode', 'rooster-lms' ),
			'desc'     => __( 'Replace each theme shortcode with the Committees block or the shortcode shown once the import has run', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'suggestions' => array(
			'title' => __( 'Suggested accounts', 'rooster-lms' ),
			'desc'  => __( 'Link imported persons to the user accounts suggested for them, one by one or all at once', 'rooster-lms' ),
			'pin'   => false,
		),
	),
);
