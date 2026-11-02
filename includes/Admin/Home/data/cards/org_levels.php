<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'list'               => array(
			'title'    => __( 'Organisations and their levels', 'rooster-lms' ),
			'desc'     => __( 'Each organisation\'s levels or unit types; open one to edit them or to apply a structure template', 'rooster-lms' ),
			'keywords' => 'levels unit types organisations mode depth types apply template επίπεδα τύποι μονάδων οργανισμοί πρότυπο',
		),
		'template_map'       => array(
			'title'    => __( 'Apply a template', 'rooster-lms' ),
			'desc'     => __( 'Choose which of the template\'s types each level, type or unit that does not fit becomes', 'rooster-lms' ),
			'anchor'   => 'rooster-lms-template-map',
			'optional' => true,
			'pin'      => false,
		),
		'levels'             => array(
			'title'    => __( 'Levels', 'rooster-lms' ),
			'desc'     => __( 'Name the levels of the structure, choose what their units may have and apply a structure template', 'rooster-lms' ),
			'anchor'   => 'rooster-lms-levels',
			'optional' => true,
			'pin'      => false,
		),
		'types'              => array(
			'title'    => __( 'Unit types', 'rooster-lms' ),
			'desc'     => __( 'Name the unit types, what each may contain and have, and the words for units, cohorts and managers', 'rooster-lms' ),
			'anchor'   => 'rooster-lms-types',
			'optional' => true,
			'pin'      => false,
		),
		'structure_settings' => array(
			'title'    => __( 'Structure settings', 'rooster-lms' ),
			'desc'     => __( 'Let members be placed at several units, or let them belong to other organisations as well', 'rooster-lms' ),
			'anchor'   => 'rooster-lms-structure-settings',
			'optional' => true,
			'pin'      => false,
		),
		'not_found'          => array(
			'title'    => __( 'Organisation not found', 'rooster-lms' ),
			'desc'     => __( 'The organisation asked for does not exist, was deleted or is outside your organisations', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
	),
);
