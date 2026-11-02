<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'groups' => array(
			'title'    => __( 'FAQ groups', 'rooster-lms' ),
			'desc'     => __( 'Arrange the groups as a tree, rename, nest, archive or delete them and pick one to see its FAQs', 'rooster-lms' ),
			'keywords' => 'faq groups tree nest order archive ομάδες συχνών ερωτήσεων δέντρο',
		),
		'faqs'   => array(
			'title'    => __( 'FAQs', 'rooster-lms' ),
			'desc'     => __( 'Edit the questions in place, the answers in a dialog, their order, status and translations', 'rooster-lms' ),
			'keywords' => 'faqs questions answers order publish draft archive delete translations used in συχνές ερωτήσεις απαντήσεις',
		),
		'uses'   => array(
			'args'     => array( 'action' => 'uses' ),
			'title'    => __( 'Used in', 'rooster-lms' ),
			'desc'     => __( 'The courses, lessons, categories, organisations, units and plans that show this FAQ or group', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
	),
);
