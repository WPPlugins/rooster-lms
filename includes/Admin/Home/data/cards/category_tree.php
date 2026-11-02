<?php

defined( 'ABSPATH' ) || exit;

return array(
	'tabs'  => array(
		'course' => array( 'use' => 'category_tree' ),
		'lesson' => array( 'use' => 'category_tree_lessons' ),
	),
	'cards' => array(
		'course_tree'  => array(
			'tab'      => 'course',
			'title'    => __( 'Course categories', 'rooster-lms' ),
			'desc'     => __( 'Drag a course category before, after or into another, or use its row\'s buttons; every language follows', 'rooster-lms' ),
			'keywords' => 'course categories tree drag drop nest order subcategories courses order κατηγορίες μαθημάτων δέντρο σειρά',
			'listed'   => false,
		),
		'lesson_tree'  => array(
			'tab'      => 'lesson',
			'title'    => __( 'Lesson categories', 'rooster-lms' ),
			'desc'     => __( 'Drag a lesson category before, after or into another, or use its row\'s buttons; every language follows', 'rooster-lms' ),
			'keywords' => 'lesson categories tree drag drop nest order subcategories κατηγορίες ενοτήτων δέντρο',
			'listed'   => false,
		),
		'rebuild'      => array(
			'title'    => __( 'Rebuild', 'rooster-lms' ),
			'desc'     => __( 'Read every category and filing from WordPress again and recalculate the counts in the background', 'rooster-lms' ),
			'keywords' => 'rebuild recalculate counts background repair categories filings ανακατασκευή',
		),
		'mirror_check' => array(
			'title'    => __( 'Mirror check', 'rooster-lms' ),
			'desc'     => __( 'Compare the category tree and filings with the terms of every language, and re-mirror the differences', 'rooster-lms' ),
			'keywords' => 'mirror check translations languages terms re-mirror wpml polylang έλεγχος μεταφράσεων',
		),
		'counts_check' => array(
			'title'    => __( 'Counts check', 'rooster-lms' ),
			'desc'     => __( 'Recount the courses and lessons of every category from their filings and repair the stored counts', 'rooster-lms' ),
			'keywords' => 'counts check recount repair stored counts mismatches έλεγχος πλήθους',
		),
	),
);
