<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'list'       => array(
			'title'    => __( 'Units of every organisation', 'rooster-lms' ),
			'desc'     => __( 'Search and filter the units of every organisation, then open, archive, restore or delete one', 'rooster-lms' ),
			'keywords' => 'units list hotels departments classes active archived restore delete μονάδες λίστα ξενοδοχεία τμήματα αρχειοθετημένες',
		),
		'builder'    => array(
			'args'     => array( 'builder' => '1' ),
			'title'    => __( 'Choose the organisation', 'rooster-lms' ),
			'desc'     => __( 'Choose the organisation whose units, levels and managers you want to shape in the structure builder', 'rooster-lms' ),
			'keywords' => 'structure builder organisation choose δομή οργανισμός',
			'pin'      => false,
		),
		'choose_org' => array(
			'args'     => array( 'action' => 'new' ),
			'title'    => __( 'Organisation', 'rooster-lms' ),
			'desc'     => __( 'Choose the active organisation the new unit belongs to, then where in its structure it goes', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'parent'     => array(
			'args'     => array( 'action' => 'new' ),
			'title'    => __( 'Where the unit goes', 'rooster-lms' ),
			'desc'     => __( 'Choose the organisation itself or the unit the new unit is added under', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'add_unit'   => array(
			'args'     => array( 'action' => 'new' ),
			'title'    => __( 'Add a unit', 'rooster-lms' ),
			'desc'     => __( 'Add a unit under the organisation or one of its units, with its name, address and seat pool', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'details'    => array(
			'title'    => __( 'Name and address', 'rooster-lms' ),
			'desc'     => __( 'Rename the unit in the language shown and change its address', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'move'       => array(
			'title'    => __( 'Move', 'rooster-lms' ),
			'desc'     => __( 'Move the unit under another unit or the organisation itself, at the place you choose', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'archive'    => array(
			'title'    => __( 'Archive or delete', 'rooster-lms' ),
			'desc'     => __( 'Archive the unit when no active unit is below it, or delete it when nothing uses it', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'archived'   => array(
			'title'    => __( 'Restore or delete', 'rooster-lms' ),
			'desc'     => __( 'Restore the archived unit under an active parent, or delete it permanently when nothing uses it', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'not_found'  => array(
			'title'    => __( 'Unit not found', 'rooster-lms' ),
			'desc'     => __( 'The unit asked for does not exist, is the organisation itself or is outside your organisations', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
	),
);
