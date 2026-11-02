<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'page'     => array(
			'title'    => __( 'Registration page', 'rooster-lms' ),
			'desc'     => __( 'Choose the page with the register block and send WordPress\'s own registration there', 'rooster-lms' ),
			'keywords' => 'registration page register block takeover wp-login sign up σελίδα εγγραφής εγγραφή',
		),
		'forms'    => array(
			'title'    => __( 'Registration forms', 'rooster-lms' ),
			'desc'     => __( 'The default form and your other forms with their fields, confirmation and shortcode, ready to edit', 'rooster-lms' ),
			'keywords' => 'registration forms fields consents confirmation shortcode archive φόρμες εγγραφής πεδία συγκαταθέσεις',
		),
		'form'     => array(
			'args'     => array( 'new' => '1' ),
			'title'    => __( 'Registration form', 'rooster-lms' ),
			'desc'     => __( 'The form\'s name, how a new account is confirmed and where the visitor goes after registering', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'fields'   => array(
			'args'     => array( 'new' => '1' ),
			'title'    => __( 'Fields', 'rooster-lms' ),
			'desc'     => __( 'Choose which fields the register form shows, which are required and in what order', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'consents' => array(
			'args'     => array( 'new' => '1' ),
			'title'    => __( 'Consents', 'rooster-lms' ),
			'desc'     => __( 'Choose the privacy, terms and offers consents the register form asks for and which are required', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
	),
);
