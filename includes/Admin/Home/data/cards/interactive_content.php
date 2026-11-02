<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'list'    => array(
			'title'    => __( 'Interactive contents and where they are used', 'rooster-lms' ),
			'desc'     => __( 'Every interactive content with its type, language, the units and lessons using it, its results and author; duplicate, export, archive or delete', 'rooster-lms' ),
			'keywords' => 'interactive content h5p list contents type language used units lessons results author duplicate export archive restore delete διαδραστικό περιεχόμενο λίστα τύπος γλώσσα εξαγωγή αντιγραφή αρχειοθέτηση διαγραφή',
		),
		'import'  => array(
			'title'    => __( 'Import', 'rooster-lms' ),
			'desc'     => __( 'Upload a .h5p package as a new content, or bring over the contents of the official H5P plugin', 'rooster-lms' ),
			'keywords' => 'import h5p package upload file plugin migrate move εισαγωγή πακέτο αρχείο h5p μεταφορά',
		),
		'upgrade' => array(
			'title'    => __( 'Upgrade contents', 'rooster-lms' ),
			'desc'     => __( 'Move the contents of a content type to a newer version installed beside it', 'rooster-lms' ),
			'keywords' => 'upgrade content type newer version library move αναβάθμιση νεότερη έκδοση τύπος περιεχομένου',
			'optional' => true,
			'pin'      => false,
		),
	),
);
