<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'migration' => array(
			'title'    => __( 'Migration', 'rooster-lms' ),
			'desc'     => __( 'Bring everything over from another LMS in one step, follow its progress and open its report', 'rooster-lms' ),
			'keywords' => 'migration migrate one click masterstudy progress report μεταφορά',
		),
		'advanced'  => array(
			'title'    => __( 'Advanced', 'rooster-lms' ),
			'desc'     => __( 'Run a completed migration again, and see every source with its detailed preview and the Elementor report', 'rooster-lms' ),
			'keywords' => 'advanced run again sources detailed preview elementor widgets προχωρημένη εισαγωγή πηγές προεπισκόπηση',
			'anchor'   => 'rooster-lms-import-advanced',
			'optional' => true,
		),
		'history'   => array(
			'title'    => __( 'History and undo', 'rooster-lms' ),
			'desc'     => __( 'Every import and undo run, newest first, and the undo of the newest migration of each source', 'rooster-lms' ),
			'keywords' => 'history runs undo revert ιστορικό αναίρεση',
			'anchor'   => 'rooster-lms-import-history',
			'optional' => true,
		),
		'sources'   => array(
			'title'    => __( 'Sources', 'rooster-lms' ),
			'desc'     => __( 'Every import source with what was found on this site and a link to its detailed preview', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'elementor' => array(
			'title'    => __( 'Elementor pages', 'rooster-lms' ),
			'desc'     => __( 'The MasterStudy widgets of Elementor pages, templates and headers, and what the import makes of them', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'preview'   => array(
			'title'    => __( 'Preview', 'rooster-lms' ),
			'desc'     => __( 'The rows of each step of the chosen source and the checks that keep the import from starting', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'start'     => array(
			'title'    => __( 'Start the import', 'rooster-lms' ),
			'desc'     => __( 'Choose the options of the import and start it in the background; back up the database first', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'run'       => array(
			'title'    => __( 'Run', 'rooster-lms' ),
			'desc'     => __( 'The run\'s status, progress and counts, with pause, resume and cancel while it is in progress', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'findings'  => array(
			'title'    => __( 'Findings', 'rooster-lms' ),
			'desc'     => __( 'What the import found per check, then each finding with its object IDs and codes', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'undo'      => array(
			'title'    => __( 'Undo this import', 'rooster-lms' ),
			'desc'     => __( 'Remove what the import created and put back what it changed; only the newest import of a source', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
	),
);
