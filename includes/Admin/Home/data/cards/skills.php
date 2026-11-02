<?php

defined( 'ABSPATH' ) || exit;

return array(
	'tabs'  => array(
		'skills'     => array(
			'title'    => __( 'Skills', 'rooster-lms' ),
			'desc'     => __( 'The skills framework as a tree: drag to reorder or nest, edit, archive or delete a skill', 'rooster-lms' ),
			'keywords' => 'skills tree framework nest reorder δεξιότητες δέντρο',
		),
		'categories' => array(
			'title'    => __( 'Question categories', 'rooster-lms' ),
			'desc'     => __( 'Give each question category a default skill, or make one skill per category at once', 'rooster-lms' ),
			'keywords' => 'question categories default skill seed κατηγορίες ερωτήσεων δεξιότητα',
		),
		'import'     => array(
			'title'    => __( 'Import and export', 'rooster-lms' ),
			'desc'     => __( 'Download the skills as a CSV file, or add and update skills from one', 'rooster-lms' ),
			'keywords' => 'skills csv import export upload download δεξιότητες εισαγωγή εξαγωγή',
		),
	),
	'cards' => array(
		'tree'            => array(
			'tab'      => 'skills',
			'title'    => __( 'Skills framework', 'rooster-lms' ),
			'desc'     => __( 'Every skill with its code, framework, level, default time, mastery line and the questions using it', 'rooster-lms' ),
			'keywords' => 'skills tree code framework level time mastery prerequisites δεξιότητες προαπαιτούμενα',
		),
		'categories'      => array(
			'tab'      => 'categories',
			'title'    => __( 'Default skills of the question categories', 'rooster-lms' ),
			'desc'     => __( 'The skill each category gives its questions that have no skill of their own', 'rooster-lms' ),
			'keywords' => 'question categories default skill κατηγορίες ερωτήσεων',
		),
		'from_categories' => array(
			'tab'      => 'categories',
			'title'    => __( 'Create skills from my question categories', 'rooster-lms' ),
			'desc'     => __( 'Make one skill for each question category without one, with an Undo', 'rooster-lms' ),
			'keywords' => 'create skills categories seed undo δεξιότητες από κατηγορίες',
		),
		'export'          => array(
			'tab'      => 'import',
			'title'    => __( 'Export', 'rooster-lms' ),
			'desc'     => __( 'Download every skill with its parent, codes and prerequisites as a CSV file', 'rooster-lms' ),
			'keywords' => 'export download csv skills εξαγωγή δεξιοτήτων',
		),
		'import'          => array(
			'tab'      => 'import',
			'title'    => __( 'Import', 'rooster-lms' ),
			'desc'     => __( 'Upload a CSV file of skills: rows with a known uuid update, the others are added', 'rooster-lms' ),
			'keywords' => 'import upload csv skills εισαγωγή δεξιοτήτων',
		),
	),
);
