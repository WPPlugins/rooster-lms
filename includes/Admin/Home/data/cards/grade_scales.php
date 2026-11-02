<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'scales' => array(
			'title'    => __( 'All grade scales', 'rooster-lms' ),
			'desc'     => __( 'The scales with their bands, the default one and how many courses use each', 'rooster-lms' ),
			'keywords' => 'grade scales bands default archive delete κλίμακες βαθμολογίας',
			'listed'   => false,
		),
		'editor' => array(
			'args'     => array( 'action' => 'edit' ),
			'title'    => __( 'Grade scale', 'rooster-lms' ),
			'desc'     => __( 'The scale\'s name, whether it is the default, its bands and a preview of a score\'s letter', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
	),
);
