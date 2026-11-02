<?php

defined( 'ABSPATH' ) || exit;

return array(
	'tabs'  => array(
		'distribution' => array(
			'title'    => __( 'Points distribution', 'rooster-lms' ),
			'desc'     => __( 'How many points each event earns, such as a lesson completed or a quiz passed, and which are on', 'rooster-lms' ),
			'keywords' => 'points distribution rules events κατανομή πόντων κανόνες',
		),
		'ledger'       => array(
			'title'    => __( 'Ledger', 'rooster-lms' ),
			'desc'     => __( 'Every award, spending and adjustment of points, the top learners and manual adjustments', 'rooster-lms' ),
			'keywords' => 'ledger history adjust top learners leaderboard ιστορικό πόντων',
		),
		'settings'     => array(
			'title'    => __( 'Settings', 'rooster-lms' ),
			'desc'     => __( 'Switch points on or off, name them and choose what the leaderboard shows', 'rooster-lms' ),
			'keywords' => 'points settings on off label leaderboard names ρυθμίσεις πόντων',
		),
	),
	'cards' => array(
		'rules'    => array(
			'tab'      => 'distribution',
			'title'    => __( 'Points per event', 'rooster-lms' ),
			'desc'     => __( 'Set the points of each event and switch events on or off, then save them together', 'rooster-lms' ),
			'keywords' => 'points per event registration enrolment lesson quiz assignment course certificate group πόντοι ανά γεγονός',
		),
		'ledger'   => array(
			'tab'      => 'ledger',
			'title'    => __( 'Points ledger', 'rooster-lms' ),
			'desc'     => __( 'Every award, spending and adjustment, newest first, by event and learner', 'rooster-lms' ),
			'keywords' => 'ledger awards history filter learner event βιβλίο πόντων',
		),
		'adjust'   => array(
			'tab'      => 'ledger',
			'title'    => __( 'Adjust points', 'rooster-lms' ),
			'desc'     => __( 'Give a learner points or take some away; the ledger records the adjustment', 'rooster-lms' ),
			'keywords' => 'adjust add remove points manual προσαρμογή πόντων',
		),
		'top'      => array(
			'tab'      => 'ledger',
			'title'    => __( 'Top learners', 'rooster-lms' ),
			'desc'     => __( 'The learners with the most points, in the order the leaderboard ranks them', 'rooster-lms' ),
			'keywords' => 'top learners leaderboard ranking κατάταξη',
		),
		'settings' => array(
			'tab'      => 'settings',
			'title'    => __( 'Points settings', 'rooster-lms' ),
			'desc'     => __( 'Points on or off, their name and the names or initials on the leaderboard', 'rooster-lms' ),
			'keywords' => 'enable points label name leaderboard initials ενεργοποίηση πόντων όνομα',
		),
	),
);
