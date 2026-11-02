<?php

defined( 'ABSPATH' ) || exit;

return array(
	'tabs'  => array(
		'plans'       => array(
			'title'    => __( 'Plans', 'rooster-lms' ),
			'desc'     => __( 'List the plans with their seats, term, price and assignments, and order them for the plans grid', 'rooster-lms' ),
			'keywords' => 'plans list seats term price status order πακέτα συνδρομής λίστα',
			'arg'      => 'view',
		),
		'assignments' => array(
			'title'    => __( 'Assignments', 'rooster-lms' ),
			'desc'     => __( 'See every open plan assignment, and assign, extend or cancel a person\'s individual plan', 'rooster-lms' ),
			'keywords' => 'assignments open plans organisations people extend cancel assign person individual plan αναθέσεις πακέτων',
			'arg'      => 'view',
		),
	),
	'cards' => array(
		'list'          => array(
			'tab'      => 'plans',
			'title'    => __( 'All plans', 'rooster-lms' ),
			'desc'     => __( 'Edit, archive, restore or delete plans, and drag them into the order of the plans grid', 'rooster-lms' ),
			'keywords' => 'plans list order drag up down archive restore delete hidden active archived λίστα σειρά αρχειοθέτηση',
		),
		'assignments'   => array(
			'tab'      => 'assignments',
			'title'    => __( 'Open assignments', 'rooster-lms' ),
			'desc'     => __( 'Every open plan of organisations and people with its end, and a person\'s Extend and Cancel', 'rooster-lms' ),
			'keywords' => 'open assignments organisations people end date extend cancel αναθέσεις λήξη',
		),
		'assign_person' => array(
			'tab'      => 'assignments',
			'title'    => __( 'Assign an individual plan to a person', 'rooster-lms' ),
			'desc'     => __( 'Give a person an individual plan for one term from today or until a date you choose', 'rooster-lms' ),
			'keywords' => 'assign individual plan person user learner end date ανάθεση ατομικού πακέτου',
		),
		'new'           => array(
			'title'    => __( 'Name and kind', 'rooster-lms' ),
			'desc'     => __( 'Name the new plan and choose whether organisations or individual people get it', 'rooster-lms' ),
			'keywords' => 'new plan add name kind organisations individuals νέο πακέτο',
			'args'     => array( 'action' => 'new' ),
			'pin'      => false,
		),
		'texts'         => array(
			'title' => __( 'Texts', 'rooster-lms' ),
			'desc'  => __( 'The plan\'s name, its short line and its features come from its text post in each language', 'rooster-lms' ),
			'args'  => array( 'action' => 'edit' ),
			'pin'   => false,
		),
		'status_term'   => array(
			'title' => __( 'Status and term', 'rooster-lms' ),
			'desc'  => __( 'Whether the plan shows in the plans grid, whom it is for and how long an assignment lasts', 'rooster-lms' ),
			'args'  => array( 'action' => 'edit' ),
			'pin'   => false,
		),
		'organisation'  => array(
			'title' => __( 'Organisation plans', 'rooster-lms' ),
			'desc'  => __( 'The seats and the master access template an organisation gets with this plan', 'rooster-lms' ),
			'args'  => array( 'action' => 'edit' ),
			'pin'   => false,
		),
		'individual'    => array(
			'title' => __( 'Individual plans', 'rooster-lms' ),
			'desc'  => __( 'The courses and categories a person gets with this plan until the end of the term', 'rooster-lms' ),
			'args'  => array( 'action' => 'edit' ),
			'pin'   => false,
		),
		'price'         => array(
			'title' => __( 'Price and button', 'rooster-lms' ),
			'desc'  => __( 'The price on the plan\'s card and what its button does: apply, buy, contact or open a link', 'rooster-lms' ),
			'args'  => array( 'action' => 'edit' ),
			'pin'   => false,
		),
		'badge'         => array(
			'title' => __( 'Badge and special offer', 'rooster-lms' ),
			'desc'  => __( 'The badge on the plan\'s card, its own words, and an earlier price with the end of the offer', 'rooster-lms' ),
			'args'  => array( 'action' => 'edit' ),
			'pin'   => false,
		),
		'not_found'     => array(
			'title'    => __( 'Plan not found', 'rooster-lms' ),
			'desc'     => __( 'The plan asked for does not exist, or it was deleted permanently', 'rooster-lms' ),
			'args'     => array( 'action' => 'edit' ),
			'optional' => true,
			'pin'      => false,
		),
	),
);
