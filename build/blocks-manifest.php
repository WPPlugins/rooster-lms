<?php
defined( 'ABSPATH' ) || exit;
return array(
	'account' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/account',
		'version' => '0.6.0',
		'title' => 'Account',
		'category' => 'rooster-lms',
		'icon' => 'admin-users',
		'description' => 'The learner\'s and instructor\'s account: dashboard, courses, certificates, quizzes, announcements, students, grading, analytics, the organisation portal and settings.',
		'keywords' => array(
			'account',
			'profile',
			'dashboard',
			'instructor',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'defaultSection' => array(
				'type' => 'string',
				'default' => 'dashboard'
			),
			'align' => array(
				'type' => 'string',
				'default' => 'wide'
			)
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-badge',
			'rooster-lms-ui-card',
			'rooster-lms-ui-form',
			'rooster-lms-ui-dialog',
			'rooster-lms-ui-toggle',
			'rooster-lms-account'
		)
	),
	'account-menu' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/account-menu',
		'version' => '0.6.0',
		'title' => 'Account menu',
		'category' => 'rooster-lms',
		'icon' => 'admin-users',
		'description' => 'For the header: "Hey, name" opens the account menu (learning area, instructor area, administration); visitors get Log in.',
		'keywords' => array(
			'account',
			'menu',
			'header',
			'login',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'showButtonText' => array(
				'type' => 'boolean',
				'default' => true
			),
			'loginLabel' => array(
				'type' => 'string',
				'default' => ''
			)
		),
		'supports' => array(
			'html' => false
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'rooster-lms-front-account'
		)
	),
	'assignment' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/assignment',
		'version' => '1.0.0',
		'title' => 'Assignment',
		'category' => 'rooster-lms',
		'icon' => 'portfolio',
		'description' => 'The learner hands in the assignment of the current lesson: answer, files, audio or video recordings, then the grade and feedback.',
		'keywords' => array(
			'assignment',
			'homework',
			'upload',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'lessonPost' => array(
				'type' => 'number',
				'default' => 0
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false
		),
		'editorScript' => 'file:./index.js',
		'viewScript' => 'file:./view.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-form',
			'rooster-lms-ui-notice',
			'rooster-lms-ui-dialog'
		)
	),
	'breadcrumbs' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/breadcrumbs',
		'version' => '0.1.0',
		'title' => 'Course breadcrumbs',
		'category' => 'rooster-lms',
		'icon' => 'arrow-right-alt2',
		'description' => 'The path to the current course, lesson or category, or to any post, product, page or term you pick: home, courses, categories. The first step\'s words and address can be your own (e.g. Academy).',
		'keywords' => array(
			'breadcrumbs',
			'navigation',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'showHome' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showArchive' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showCurrent' => array(
				'type' => 'boolean',
				'default' => true
			),
			'postId' => array(
				'type' => 'number',
				'default' => 0
			),
			'taxonomy' => array(
				'type' => 'string',
				'default' => ''
			),
			'termId' => array(
				'type' => 'number',
				'default' => 0
			),
			'homeLabel' => array(
				'type' => 'string',
				'default' => ''
			),
			'homeUrl' => array(
				'type' => 'string',
				'default' => ''
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base'
		)
	),
	'catalogue-masthead' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/catalogue-masthead',
		'version' => '0.1.0',
		'title' => 'Catalogue masthead',
		'category' => 'rooster-lms',
		'icon' => 'cover-image',
		'description' => 'The course catalogue\'s cover: its title as the page\'s main heading, a lead paragraph, the term\'s facts (dates, enrolment, languages, places) and a wide photograph. The words and the photograph are the site\'s: edit them here and every catalogue masthead shows them. On a course category\'s page it shows that category.',
		'keywords' => array(
			'masthead',
			'cover',
			'catalogue',
			'courses',
			'term',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'headingLevel' => array(
				'type' => 'number',
				'default' => 1
			),
			'showLead' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showFacts' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showImage' => array(
				'type' => 'boolean',
				'default' => true
			)
		),
		'supports' => array(
			'html' => false
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base'
		)
	),
	'category-grid' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/category-grid',
		'version' => '0.1.0',
		'title' => 'Category grid',
		'category' => 'rooster-lms',
		'icon' => 'screenoptions',
		'description' => 'Course or lesson categories as tiles with their image, icon, colour and number of courses.',
		'keywords' => array(
			'categories',
			'catalogue',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'taxonomy' => array(
				'type' => 'string',
				'enum' => array(
					'course',
					'lesson'
				),
				'default' => 'course'
			),
			'parentTerm' => array(
				'type' => 'number',
				'default' => 0
			),
			'include' => array(
				'type' => 'array',
				'items' => array(
					'type' => 'number'
				),
				'default' => array(

				)
			),
			'depth' => array(
				'type' => 'number',
				'default' => 1
			),
			'columns' => array(
				'type' => 'number',
				'default' => 3
			),
			'showCount' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showImage' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showDescription' => array(
				'type' => 'boolean',
				'default' => false
			),
			'hideEmpty' => array(
				'type' => 'boolean',
				'default' => false
			),
			'headingLevel' => array(
				'type' => 'number',
				'default' => 3
			),
			'singleCourseLink' => array(
				'type' => 'boolean',
				'default' => false
			),
			'showLessonCount' => array(
				'type' => 'boolean',
				'default' => false
			),
			'levelTargets' => array(
				'type' => 'array',
				'items' => array(
					'type' => 'object',
					'properties' => array(
						'level' => array(
							'type' => 'number'
						),
						'pageId' => array(
							'type' => 'number'
						)
					)
				),
				'default' => array(

				)
			),
			'parentFromUrl' => array(
				'type' => 'boolean',
				'default' => false
			),
			'tileStyle' => array(
				'type' => 'string',
				'enum' => array(
					'card',
					'spotlight',
					'overlay'
				),
				'default' => 'card'
			),
			'moreLabel' => array(
				'type' => 'string',
				'default' => ''
			),
			'align' => array(
				'type' => 'string',
				'default' => 'wide'
			)
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-notice'
		)
	),
	'category-list' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/category-list',
		'version' => '0.1.0',
		'title' => 'Category list',
		'category' => 'rooster-lms',
		'icon' => 'list-view',
		'description' => 'Course or lesson categories as a nested list, with the current category marked.',
		'keywords' => array(
			'categories',
			'tree',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'taxonomy' => array(
				'type' => 'string',
				'enum' => array(
					'course',
					'lesson'
				),
				'default' => 'course'
			),
			'parentTerm' => array(
				'type' => 'number',
				'default' => 0
			),
			'depth' => array(
				'type' => 'number',
				'default' => 0
			),
			'showCount' => array(
				'type' => 'boolean',
				'default' => true
			),
			'hideEmpty' => array(
				'type' => 'boolean',
				'default' => false
			),
			'align' => array(
				'type' => 'string',
				'default' => 'wide'
			)
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-notice'
		)
	),
	'certificate-preview' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/certificate-preview',
		'version' => '0.1.0',
		'title' => 'Certificate preview',
		'category' => 'rooster-lms',
		'icon' => 'awards',
		'description' => 'A course\'s certificate of completion as a specimen: the academy, the course with its sections, lessons and length, and «Your name here» where the learner\'s name goes. Prints nothing for a course that gives no certificate.',
		'keywords' => array(
			'certificate',
			'sample',
			'course',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'coursePost' => array(
				'type' => 'number',
				'default' => 0
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base'
		)
	),
	'certificate-verify' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/certificate-verify',
		'version' => '0.5.0',
		'title' => 'Certificate verification',
		'category' => 'rooster-lms',
		'icon' => 'yes-alt',
		'description' => 'Lets anyone check a certificate by its code.',
		'keywords' => array(
			'certificate',
			'verify',
			'verification',
			'code',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'align' => array(
				'type' => 'string',
				'default' => 'wide'
			)
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-form'
		)
	),
	'continue-learning' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/continue-learning',
		'version' => '0.1.0',
		'title' => 'Continue learning',
		'category' => 'rooster-lms',
		'icon' => 'controls-forward',
		'description' => 'One line for a signed-in learner: the course they opened last, how far they are, the next lesson with its length, and a button that resumes it. Prints nothing for a guest or a learner with no course in progress.',
		'keywords' => array(
			'resume',
			'next lesson',
			'progress',
			'learner',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'coursePost' => array(
				'type' => 'number',
				'default' => 0
			),
			'showProgress' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showMyCourses' => array(
				'type' => 'boolean',
				'default' => true
			)
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button'
		)
	),
	'course-actions' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/course-actions',
		'version' => '1.0.0',
		'title' => 'Course wishlist and share',
		'category' => 'rooster-lms',
		'icon' => 'share',
		'description' => 'Add the course to the wishlist (signed-in visitors) and share it.',
		'keywords' => array(
			'wishlist',
			'share',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'coursePost' => array(
				'type' => 'number',
				'default' => 0
			),
			'showWishlist' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showShare' => array(
				'type' => 'boolean',
				'default' => true
			),
			'align' => array(
				'type' => 'string'
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'spacing' => array(
				'margin' => true,
				'padding' => true
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-notice',
			'rooster-lms-course-page'
		)
	),
	'course-coming-soon' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/course-coming-soon',
		'version' => '1.0.0',
		'title' => 'Coming soon',
		'category' => 'rooster-lms',
		'icon' => 'clock',
		'description' => 'A coming-soon course\'s message, countdown, price and waitlist button; or a countdown to a date.',
		'keywords' => array(
			'coming soon',
			'countdown',
			'waitlist',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'coursePost' => array(
				'type' => 'number',
				'default' => 0
			),
			'show' => array(
				'type' => 'string',
				'enum' => array(
					'all',
					'countdown',
					'message',
					'waitlist'
				),
				'default' => 'all'
			),
			'until' => array(
				'type' => 'string',
				'default' => ''
			),
			'heading' => array(
				'type' => 'string',
				'default' => ''
			),
			'showHeading' => array(
				'type' => 'boolean',
				'default' => false
			),
			'headingLevel' => array(
				'type' => 'number',
				'default' => 2
			),
			'align' => array(
				'type' => 'string'
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'spacing' => array(
				'margin' => true,
				'padding' => true
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-form',
			'rooster-lms-ui-notice',
			'rooster-lms-course-page',
			'rooster-lms-course-parts'
		)
	),
	'course-details' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/course-details',
		'version' => '1.0.0',
		'title' => 'Course details',
		'category' => 'rooster-lms',
		'icon' => 'list-view',
		'description' => 'The duration, lectures, quizzes, level and certificate of the course, one row each.',
		'keywords' => array(
			'details',
			'duration',
			'level',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'coursePost' => array(
				'type' => 'number',
				'default' => 0
			),
			'heading' => array(
				'type' => 'string',
				'default' => ''
			),
			'showHeading' => array(
				'type' => 'boolean',
				'default' => true
			),
			'headingLevel' => array(
				'type' => 'number',
				'default' => 2
			),
			'align' => array(
				'type' => 'string'
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'spacing' => array(
				'margin' => true,
				'padding' => true
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-notice',
			'rooster-lms-course-page'
		)
	),
	'course-files' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/course-files',
		'version' => '1.0.0',
		'title' => 'Course files',
		'category' => 'rooster-lms',
		'icon' => 'download',
		'description' => 'The course\'s files: public ones for everyone, the others for enrolled learners.',
		'keywords' => array(
			'files',
			'materials',
			'download',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'coursePost' => array(
				'type' => 'number',
				'default' => 0
			),
			'showLocked' => array(
				'type' => 'boolean',
				'default' => true
			),
			'heading' => array(
				'type' => 'string',
				'default' => ''
			),
			'showHeading' => array(
				'type' => 'boolean',
				'default' => true
			),
			'headingLevel' => array(
				'type' => 'number',
				'default' => 2
			),
			'align' => array(
				'type' => 'string'
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'spacing' => array(
				'margin' => true,
				'padding' => true
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-badge',
			'rooster-lms-ui-notice',
			'rooster-lms-course-page',
			'rooster-lms-course-parts'
		)
	),
	'course-grid' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/course-grid',
		'version' => '0.1.0',
		'title' => 'Course grid',
		'category' => 'rooster-lms',
		'icon' => 'grid-view',
		'description' => 'Courses the visitor can see, optionally from one category, as cards or a list, with filters, a search, sorting and progress. In the Prospectus design: plates (a lead course with its lesson groups) or an index (course codes, a key of filters, departments).',
		'keywords' => array(
			'courses',
			'catalogue',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'viewScriptModule' => 'file:./view.js',
		'attributes' => array(
			'perPage' => array(
				'type' => 'number',
				'default' => 12
			),
			'columns' => array(
				'type' => 'number',
				'default' => 3
			),
			'layout' => array(
				'type' => 'string',
				'enum' => array(
					'grid',
					'carousel'
				),
				'default' => 'grid'
			),
			'cardStyle' => array(
				'type' => 'string',
				'enum' => array(
					'classic',
					'overlay',
					'feature',
					'plain'
				),
				'default' => 'classic'
			),
			'centerLastRow' => array(
				'type' => 'boolean',
				'default' => false
			),
			'orderBy' => array(
				'type' => 'string',
				'enum' => array(
					'newest',
					'oldest',
					'title',
					'category',
					'popularity',
					'featured',
					'rating',
					'arranged',
					'code'
				),
				'default' => 'newest'
			),
			'show' => array(
				'type' => 'string',
				'enum' => array(
					'all',
					'enrolled',
					'related',
					'saved'
				),
				'default' => 'all'
			),
			'showProgress' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showExcerpt' => array(
				'type' => 'boolean',
				'default' => true
			),
			'categoryTerm' => array(
				'type' => 'number',
				'default' => 0
			),
			'includeSubcategories' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showFilters' => array(
				'type' => 'boolean',
				'default' => false
			),
			'showSort' => array(
				'type' => 'boolean',
				'default' => false
			),
			'showSearch' => array(
				'type' => 'boolean',
				'default' => false
			),
			'filtersLayout' => array(
				'type' => 'string',
				'enum' => array(
					'top',
					'side',
					'sentence'
				),
				'default' => 'top'
			),
			'headingLevel' => array(
				'type' => 'number',
				'default' => 3
			),
			'align' => array(
				'type' => 'string',
				'default' => 'wide'
			),
			'showInstructor' => array(
				'type' => 'boolean',
				'default' => false
			),
			'showBadges' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showRating' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showWishlist' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showLevels' => array(
				'type' => 'boolean',
				'default' => false
			),
			'showHeading' => array(
				'type' => 'boolean',
				'default' => false
			),
			'heading' => array(
				'type' => 'string',
				'default' => ''
			),
			'view' => array(
				'type' => 'string',
				'enum' => array(
					'grid',
					'list'
				),
				'default' => 'grid'
			),
			'showViewSwitch' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showCategory' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showSummary' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showPager' => array(
				'type' => 'boolean',
				'default' => true
			),
			'intro' => array(
				'type' => 'string',
				'default' => ''
			),
			'filterGroups' => array(
				'type' => 'array',
				'items' => array(
					'type' => 'string',
					'enum' => array(
						'category',
						'levels',
						'format',
						'date',
						'location',
						'price',
						'rating',
						'instructor',
						'badge',
						'availability',
						'language',
						'duration'
					)
				),
				'default' => array(

				)
			),
			'listDensity' => array(
				'type' => 'string',
				'enum' => array(
					'detailed',
					'compact'
				),
				'default' => 'detailed'
			),
			'showLessonGroups' => array(
				'type' => 'boolean',
				'default' => true
			),
			'leadCourse' => array(
				'type' => 'boolean',
				'default' => false
			),
			'courses' => array(
				'type' => 'array',
				'items' => array(
					'type' => 'integer'
				),
				'default' => array(

				)
			),
			'kickers' => array(
				'type' => 'array',
				'items' => array(
					'type' => 'string'
				),
				'default' => array(

				)
			),
			'kickerAccent' => array(
				'type' => 'string',
				'enum' => array(
					'',
					'ends'
				),
				'default' => ''
			),
			'kickerLang' => array(
				'type' => 'string',
				'default' => ''
			),
			'metaPlace' => array(
				'type' => 'string',
				'enum' => array(
					'',
					'after',
					'inline',
					'end'
				),
				'default' => ''
			),
			'showStart' => array(
				'type' => 'boolean',
				'default' => true
			),
			'cardFrame' => array(
				'type' => 'string',
				'enum' => array(
					'',
					'ruled',
					'row'
				),
				'default' => ''
			),
			'showMetaLine' => array(
				'type' => 'boolean',
				'default' => false
			),
			'priceInFoot' => array(
				'type' => 'boolean',
				'default' => false
			),
			'catalogueUrl' => array(
				'type' => 'string',
				'default' => ''
			),
			'priceUpTo' => array(
				'type' => 'number',
				'default' => 0
			),
			'rowPicture' => array(
				'type' => 'boolean',
				'default' => false
			),
			'showTeachers' => array(
				'type' => 'boolean',
				'default' => false
			),
			'rowColumns' => array(
				'type' => 'boolean',
				'default' => false
			),
			'actionByAccess' => array(
				'type' => 'boolean',
				'default' => false
			),
			'plainCategory' => array(
				'type' => 'boolean',
				'default' => false
			),
			'plainCategoryFrom' => array(
				'type' => 'string',
				'default' => ''
			)
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-accordion',
			'rooster-lms-ui-button',
			'rooster-lms-ui-card',
			'rooster-lms-ui-form',
			'rooster-lms-ui-notice',
			'rooster-lms-ui-progress',
			'rooster-lms-dock',
			'rooster-lms-pager',
			'rooster-lms-path'
		)
	),
	'course-header' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/course-header',
		'version' => '1.0.0',
		'title' => 'Course facts',
		'category' => 'rooster-lms',
		'icon' => 'info-outline',
		'description' => 'The course\'s badge, featured mark, level, durations and rating stars.',
		'keywords' => array(
			'level',
			'badge',
			'rating',
			'duration',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'coursePost' => array(
				'type' => 'number',
				'default' => 0
			),
			'showBadge' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showFeatured' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showLevel' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showDurations' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showRating' => array(
				'type' => 'boolean',
				'default' => true
			),
			'align' => array(
				'type' => 'string'
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'spacing' => array(
				'margin' => true,
				'padding' => true
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-notice',
			'rooster-lms-course-page'
		)
	),
	'course-intro' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/course-intro',
		'version' => '1.0.0',
		'title' => 'Course intro video',
		'category' => 'rooster-lms',
		'icon' => 'format-video',
		'description' => 'The course\'s intro video, in place of its image when one is set; else the featured image.',
		'keywords' => array(
			'video',
			'intro',
			'image',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'coursePost' => array(
				'type' => 'number',
				'default' => 0
			),
			'fallbackImage' => array(
				'type' => 'boolean',
				'default' => true
			),
			'imageSize' => array(
				'type' => 'string',
				'enum' => array(
					'large',
					'medium_large',
					'full'
				),
				'default' => 'large'
			),
			'align' => array(
				'type' => 'string'
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'spacing' => array(
				'margin' => true,
				'padding' => true
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-notice',
			'rooster-lms-course-page'
		)
	),
	'course-meta' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/course-meta',
		'version' => '1.0.0',
		'title' => 'Course meta',
		'category' => 'rooster-lms',
		'icon' => 'admin-users',
		'description' => 'The line under the course title: the instructor, the learners enrolled and the rating.',
		'keywords' => array(
			'instructor',
			'learners',
			'rating',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'coursePost' => array(
				'type' => 'number',
				'default' => 0
			),
			'showInstructor' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showLearners' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showRating' => array(
				'type' => 'boolean',
				'default' => true
			),
			'align' => array(
				'type' => 'string'
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'spacing' => array(
				'margin' => true,
				'padding' => true
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-notice',
			'rooster-lms-course-page'
		)
	),
	'course-outline' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/course-outline',
		'version' => '0.1.0',
		'title' => 'Course outline',
		'category' => 'rooster-lms',
		'icon' => 'list-view',
		'description' => 'The sections and lessons of a course, with the learner\'s state.',
		'keywords' => array(
			'curriculum',
			'lessons',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'coursePost' => array(
				'type' => 'number',
				'default' => 0
			),
			'showProgress' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showMoreCourses' => array(
				'type' => 'boolean',
				'default' => true
			),
			'moreCoursesCount' => array(
				'type' => 'number',
				'default' => 5
			),
			'showInstructors' => array(
				'type' => 'boolean',
				'default' => false
			),
			'numbered' => array(
				'type' => 'boolean',
				'default' => false
			),
			'showDurations' => array(
				'type' => 'boolean',
				'default' => false
			),
			'showIcons' => array(
				'type' => 'boolean',
				'default' => false
			),
			'showSectionCounts' => array(
				'type' => 'boolean',
				'default' => false
			),
			'openFirst' => array(
				'type' => 'number',
				'default' => -1
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-accordion',
			'rooster-lms-ui-button',
			'rooster-lms-ui-badge',
			'rooster-lms-ui-notice',
			'rooster-lms-dock',
			'rooster-lms-path'
		)
	),
	'course-points' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/course-points',
		'version' => '1.0.0',
		'title' => 'Course points',
		'category' => 'rooster-lms',
		'icon' => 'yes-alt',
		'description' => 'What you\'ll learn, the requirements, who the course is for or what it includes.',
		'keywords' => array(
			'learn',
			'requirements',
			'audience',
			'includes',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'coursePost' => array(
				'type' => 'number',
				'default' => 0
			),
			'kind' => array(
				'type' => 'string',
				'enum' => array(
					'learn',
					'requirements',
					'audience',
					'includes'
				),
				'default' => 'learn'
			),
			'columns' => array(
				'type' => 'number',
				'default' => 1
			),
			'heading' => array(
				'type' => 'string',
				'default' => ''
			),
			'showHeading' => array(
				'type' => 'boolean',
				'default' => true
			),
			'headingLevel' => array(
				'type' => 'number',
				'default' => 2
			),
			'align' => array(
				'type' => 'string'
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'spacing' => array(
				'margin' => true,
				'padding' => true
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-notice',
			'rooster-lms-course-page',
			'rooster-lms-points'
		)
	),
	'course-reviews' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/course-reviews',
		'version' => '1.0.0',
		'title' => 'Course reviews',
		'category' => 'rooster-lms',
		'icon' => 'star-filled',
		'description' => 'The course\'s rating summary with stars and bars, and its reviews.',
		'keywords' => array(
			'reviews',
			'rating',
			'stars',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'coursePost' => array(
				'type' => 'number',
				'default' => 0
			),
			'show' => array(
				'type' => 'string',
				'enum' => array(
					'all',
					'summary',
					'list'
				),
				'default' => 'all'
			),
			'perPage' => array(
				'type' => 'number',
				'default' => 5
			),
			'heading' => array(
				'type' => 'string',
				'default' => ''
			),
			'showHeading' => array(
				'type' => 'boolean',
				'default' => true
			),
			'headingLevel' => array(
				'type' => 'number',
				'default' => 2
			),
			'align' => array(
				'type' => 'string'
			),
			'showEmpty' => array(
				'type' => 'boolean',
				'default' => false
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'spacing' => array(
				'margin' => true,
				'padding' => true
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-notice',
			'rooster-lms-course-page'
		)
	),
	'course-tab' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/course-tab',
		'version' => '1.0.0',
		'title' => 'Course tab',
		'category' => 'rooster-lms',
		'icon' => 'category',
		'description' => 'One tab of the course tabs: its name and the blocks it shows.',
		'keywords' => array(
			'tab',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'key' => array(
				'type' => 'string',
				'enum' => array(
					'description',
					'curriculum',
					'faq',
					'reviews',
					'announcement',
					'other'
				),
				'default' => 'other'
			),
			'label' => array(
				'type' => 'string',
				'default' => ''
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'reusable' => false
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'rooster-lms-ui-base',
			'rooster-lms-course-page'
		),
		'parent' => array(
			'rooster-lms/course-tabs'
		)
	),
	'course-tabs' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/course-tabs',
		'version' => '1.0.0',
		'title' => 'Course tabs',
		'category' => 'rooster-lms',
		'icon' => 'index-card',
		'description' => 'The course sections as tabs: Description, Curriculum, FAQ, Reviews; each tab holds the blocks it shows.',
		'keywords' => array(
			'tabs',
			'curriculum',
			'reviews',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'align' => array(
				'type' => 'string'
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'spacing' => array(
				'margin' => true,
				'padding' => true
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-notice',
			'rooster-lms-course-page'
		),
		'allowedBlocks' => array(
			'rooster-lms/course-tab'
		)
	),
	'course-text' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/course-text',
		'version' => '1.0.0',
		'title' => 'Course text',
		'category' => 'rooster-lms',
		'icon' => 'text-page',
		'description' => 'The course\'s about text, notice, certificate information or access on devices.',
		'keywords' => array(
			'about',
			'notice',
			'certificate',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'coursePost' => array(
				'type' => 'number',
				'default' => 0
			),
			'kind' => array(
				'type' => 'string',
				'enum' => array(
					'about',
					'notice',
					'certificate_info',
					'access_devices'
				),
				'default' => 'about'
			),
			'heading' => array(
				'type' => 'string',
				'default' => ''
			),
			'showHeading' => array(
				'type' => 'boolean',
				'default' => true
			),
			'headingLevel' => array(
				'type' => 'number',
				'default' => 2
			),
			'align' => array(
				'type' => 'string'
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'spacing' => array(
				'margin' => true,
				'padding' => true
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-notice',
			'rooster-lms-course-page'
		)
	),
	'enrol-button' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/enrol-button',
		'version' => '0.1.0',
		'title' => 'Enrol button',
		'category' => 'rooster-lms',
		'icon' => 'welcome-learn-more',
		'description' => 'Enrol, start, continue or review a course.',
		'keywords' => array(
			'enrol',
			'enroll',
			'start',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'coursePost' => array(
				'type' => 'number',
				'default' => 0
			),
			'enrolLabel' => array(
				'type' => 'string',
				'default' => ''
			),
			'startLabel' => array(
				'type' => 'string',
				'default' => ''
			),
			'continueLabel' => array(
				'type' => 'string',
				'default' => ''
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'interactivity' => true
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-notice',
			'rooster-lms-path'
		),
		'viewScriptModule' => 'file:./view.js'
	),
	'enrol-form' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/enrol-form',
		'version' => '1.0.0',
		'title' => 'Enrol form',
		'category' => 'rooster-lms',
		'icon' => 'welcome-write-blog',
		'description' => 'An enrol form for the academy: the course chosen in the form or by the link that led there, the name for the certificate, the e-mail address and the terms; the shop\'s checkout for a paid course, a free enrolment for a free one.',
		'keywords' => array(
			'enrol',
			'enroll',
			'register',
			'checkout',
			'course',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'courses' => array(
				'type' => 'array',
				'items' => array(
					'type' => 'integer'
				),
				'default' => array(

				)
			),
			'coursePost' => array(
				'type' => 'number',
				'default' => 0
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'color' => array(
				'text' => true,
				'background' => true,
				'link' => true
			),
			'spacing' => array(
				'padding' => true,
				'margin' => true
			)
		),
		'editorScript' => 'file:./index.js',
		'viewScriptModule' => 'file:./view.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-form',
			'rooster-lms-ui-notice'
		)
	),
	'events' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/events',
		'version' => '1.0.0',
		'title' => 'Upcoming events',
		'category' => 'rooster-lms',
		'icon' => 'calendar',
		'description' => 'A public showcase of upcoming live lessons: list, grid or month calendar, with filters, places, prices and the right call to action for each visitor.',
		'keywords' => array(
			'events',
			'live',
			'calendar',
			'upcoming',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'view' => array(
				'type' => 'string',
				'enum' => array(
					'list',
					'grid',
					'calendar'
				),
				'default' => 'grid'
			),
			'calendarViews' => array(
				'type' => 'array',
				'items' => array(
					'type' => 'string',
					'enum' => array(
						'month',
						'week',
						'day',
						'list'
					)
				),
				'default' => array(
					'month',
					'week',
					'list'
				)
			),
			'calendarView' => array(
				'type' => 'string',
				'enum' => array(
					'month',
					'week',
					'day',
					'list'
				),
				'default' => 'month'
			),
			'count' => array(
				'type' => 'number',
				'default' => 9
			),
			'categories' => array(
				'type' => 'string',
				'default' => ''
			),
			'courses' => array(
				'type' => 'string',
				'default' => ''
			),
			'delivery' => array(
				'type' => 'string',
				'enum' => array(
					'',
					'online',
					'in_person',
					'hybrid'
				),
				'default' => ''
			),
			'city' => array(
				'type' => 'string',
				'default' => ''
			),
			'trainer' => array(
				'type' => 'number',
				'default' => 0
			),
			'months' => array(
				'type' => 'number',
				'default' => 3
			),
			'group' => array(
				'type' => 'string',
				'enum' => array(
					'occurrence',
					'series'
				),
				'default' => 'occurrence'
			),
			'showFilters' => array(
				'type' => 'boolean',
				'default' => true
			),
			'applyOnChange' => array(
				'type' => 'boolean',
				'default' => false
			),
			'showPrice' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showPlaces' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showImage' => array(
				'type' => array(
					'boolean',
					'null'
				)
			),
			'showKind' => array(
				'type' => array(
					'boolean',
					'null'
				)
			),
			'showLabels' => array(
				'type' => array(
					'boolean',
					'null'
				)
			),
			'showMoreDates' => array(
				'type' => array(
					'boolean',
					'null'
				)
			),
			'showBar' => array(
				'type' => array(
					'boolean',
					'null'
				)
			),
			'showCalendar' => array(
				'type' => array(
					'boolean',
					'null'
				)
			),
			'showCourse' => array(
				'type' => array(
					'boolean',
					'null'
				)
			),
			'ctaText' => array(
				'type' => 'string',
				'default' => ''
			),
			'ctaStyle' => array(
				'type' => 'string',
				'enum' => array(
					'button',
					'link'
				),
				'default' => 'button'
			),
			'phoneLayout' => array(
				'type' => 'string',
				'enum' => array(
					'swipe',
					'stack'
				),
				'default' => 'swipe'
			),
			'cardStyle' => array(
				'type' => 'string',
				'enum' => array(
					'',
					'plain',
					'rows',
					'accordion'
				),
				'default' => ''
			),
			'cardFrame' => array(
				'type' => 'string',
				'enum' => array(
					'',
					'paper',
					'row'
				),
				'default' => ''
			),
			'joinDays' => array(
				'type' => 'boolean',
				'default' => false
			),
			'showPager' => array(
				'type' => 'boolean',
				'default' => true
			),
			'heading' => array(
				'type' => 'string',
				'default' => ''
			),
			'intro' => array(
				'type' => 'string',
				'default' => ''
			),
			'linkText' => array(
				'type' => 'string',
				'default' => ''
			),
			'linkUrl' => array(
				'type' => 'string',
				'default' => ''
			),
			'imageId' => array(
				'type' => 'number',
				'default' => 0
			),
			'showHeading' => array(
				'type' => 'boolean',
				'default' => true
			),
			'headingLevel' => array(
				'type' => 'number',
				'default' => 2
			),
			'align' => array(
				'type' => 'string',
				'default' => 'wide'
			)
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			)
		),
		'editorScript' => 'file:./index.js',
		'viewScriptModule' => 'file:./view.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-badge',
			'rooster-lms-ui-card',
			'rooster-lms-ui-form'
		)
	),
	'faq' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/faq',
		'version' => '1.0.0',
		'title' => 'FAQ',
		'category' => 'rooster-lms',
		'icon' => 'editor-help',
		'description' => 'Frequently asked questions of this course, a group or chosen questions, as an accordion, a list or sections.',
		'keywords' => array(
			'faq',
			'questions',
			'accordion',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'source' => array(
				'type' => 'string',
				'enum' => array(
					'course',
					'lesson',
					'site',
					'group',
					'ids'
				),
				'default' => 'course'
			),
			'coursePost' => array(
				'type' => 'number',
				'default' => 0
			),
			'groupId' => array(
				'type' => 'number',
				'default' => 0
			),
			'faqIds' => array(
				'type' => 'string',
				'default' => ''
			),
			'layout' => array(
				'type' => 'string',
				'enum' => array(
					'accordion',
					'list',
					'sectioned'
				),
				'default' => 'accordion'
			),
			'openFirst' => array(
				'type' => 'boolean',
				'default' => false
			),
			'heading' => array(
				'type' => 'string',
				'default' => ''
			),
			'showHeading' => array(
				'type' => 'boolean',
				'default' => true
			),
			'headingLevel' => array(
				'type' => 'number',
				'default' => 2
			),
			'align' => array(
				'type' => 'string'
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'spacing' => array(
				'margin' => true,
				'padding' => true
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'rooster-lms-ui-base',
			'rooster-lms-ui-accordion',
			'rooster-lms-ui-button',
			'rooster-lms-ui-notice',
			'rooster-lms-course-page',
			'rooster-lms-course-parts'
		)
	),
	'feedback' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/feedback',
		'version' => '0.6.0',
		'title' => 'Course feedback',
		'category' => 'rooster-lms',
		'icon' => 'star-half',
		'description' => 'The feedback questionnaires a learner can answer in a course: after each chapter and at the end of the course.',
		'keywords' => array(
			'feedback',
			'survey',
			'rating',
			'satisfaction',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'coursePost' => array(
				'type' => 'number',
				'default' => 0
			),
			'section' => array(
				'type' => 'number',
				'default' => -1
			),
			'display' => array(
				'type' => 'string',
				'enum' => array(
					'forms',
					'notice'
				),
				'default' => 'forms'
			),
			'align' => array(
				'type' => 'string',
				'default' => 'wide'
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'interactivity' => true
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-form',
			'rooster-lms-ui-notice'
		),
		'viewScriptModule' => 'file:./view.js'
	),
	'grading-queue' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/grading-queue',
		'version' => '0.5.0',
		'title' => 'Grading queue',
		'category' => 'rooster-lms',
		'icon' => 'edit',
		'description' => 'Essay answers waiting for a grade, for course staff and organisation managers and instructors.',
		'keywords' => array(
			'grading',
			'essay',
			'quiz',
			'instructor',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'orgId' => array(
				'type' => 'number',
				'default' => 0
			),
			'align' => array(
				'type' => 'string',
				'default' => 'wide'
			)
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'interactivity' => true
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-form'
		),
		'viewScriptModule' => 'file:./view.js'
	),
	'h5p' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/h5p',
		'version' => '0.1.0',
		'title' => 'Interactive content (H5P)',
		'category' => 'rooster-lms',
		'icon' => 'grid-view',
		'description' => 'An interactive content of the Rooster H5P engine: in a lesson, or the content of an interactive-content unit.',
		'keywords' => array(
			'h5p',
			'interactive',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'contentId' => array(
				'type' => 'number',
				'default' => 0
			),
			'countsForCompletion' => array(
				'type' => 'boolean',
				'default' => false
			),
			'lessonPost' => array(
				'type' => 'number',
				'default' => 0
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			)
		),
		'editorScript' => 'file:./index.js',
		'editorStyle' => 'file:./index.css'
	),
	'learning-path' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/learning-path',
		'version' => '0.1.0',
		'title' => 'Learning path',
		'category' => 'rooster-lms',
		'icon' => 'editor-ol',
		'description' => 'A set of courses taken in order and sold as one: the path\'s photograph, name and words, its courses as numbered steps with their level, lessons, length and price (or the learner\'s progress), the certificate check, and one price for the set beside the sum of its courses. A path is a one-off plan for individuals with two or more courses (Rooster LMS → Plans).',
		'keywords' => array(
			'path',
			'learning path',
			'programme',
			'bundle',
			'plan',
			'courses',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'plan' => array(
				'type' => 'number',
				'default' => 0
			),
			'headingLevel' => array(
				'type' => 'number',
				'default' => 2
			),
			'buttonLabel' => array(
				'type' => 'string',
				'default' => ''
			),
			'showImage' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showVerify' => array(
				'type' => 'boolean',
				'default' => true
			)
		),
		'supports' => array(
			'html' => false
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-notice',
			'rooster-lms-ui-progress'
		)
	),
	'lesson-media' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/lesson-media',
		'version' => '1.0.0',
		'title' => 'Lesson media',
		'category' => 'rooster-lms',
		'icon' => 'format-video',
		'description' => 'The video, audio or PDF of the current lesson with its progress: resume where the learner stopped, the required percent and the completion.',
		'keywords' => array(
			'video',
			'audio',
			'pdf',
			'player',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'lessonPost' => array(
				'type' => 'number',
				'default' => 0
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false
		),
		'editorScript' => 'file:./index.js',
		'viewScript' => 'file:./view.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-form',
			'rooster-lms-ui-notice',
			'rooster-lms-ui-progress'
		)
	),
	'lesson-qa' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/lesson-qa',
		'version' => '1.0.0',
		'title' => 'Lesson Q&A',
		'category' => 'rooster-lms',
		'icon' => 'format-chat',
		'description' => 'Questions and answers about the current lesson for the learners and staff of its course.',
		'keywords' => array(
			'questions',
			'answers',
			'discussion',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'lessonPost' => array(
				'type' => 'number',
				'default' => 0
			),
			'panel' => array(
				'type' => 'boolean',
				'default' => false
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false
		),
		'editorScript' => 'file:./index.js',
		'viewScript' => 'file:./view.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-badge',
			'rooster-lms-ui-card',
			'rooster-lms-ui-tabs',
			'rooster-lms-ui-form',
			'rooster-lms-ui-notice',
			'rooster-lms-ui-dialog'
		)
	),
	'live-lesson' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/live-lesson',
		'version' => '1.1.0',
		'title' => 'Live lesson',
		'category' => 'rooster-lms',
		'icon' => 'video-alt3',
		'description' => 'The live lesson page in its three phases: the countdown and Add to calendar, Join or the embedded stream with the materials shared live, then the recording and all materials; the trainer\'s Start, End, materials and recording.',
		'keywords' => array(
			'live',
			'lesson',
			'stream',
			'recording',
			'materials',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'lessonPost' => array(
				'type' => 'number',
				'default' => 0
			),
			'showMaterials' => array(
				'type' => 'boolean',
				'default' => true
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false
		),
		'editorScript' => 'file:./index.js',
		'viewScript' => 'file:./view.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-badge',
			'rooster-lms-ui-card',
			'rooster-lms-ui-form',
			'rooster-lms-ui-notice',
			'rooster-lms-live',
			'rooster-lms-ui-dialog'
		)
	),
	'live-session' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/live-session',
		'version' => '0.7.0',
		'title' => 'Live session',
		'category' => 'rooster-lms',
		'icon' => 'video-alt2',
		'description' => 'One live session with its time in the meeting\'s zone and the viewer\'s, a countdown and the Join button; or the viewer\'s next live session; or, as a one-line chip, the academy\'s next public live class.',
		'keywords' => array(
			'live',
			'zoom',
			'meeting',
			'webinar',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'sessionId' => array(
				'type' => 'number',
				'default' => 0
			),
			'show' => array(
				'type' => 'string',
				'enum' => array(
					'session',
					'next'
				),
				'default' => 'session'
			),
			'scope' => array(
				'type' => 'string',
				'enum' => array(
					'mine',
					'public'
				),
				'default' => 'mine'
			),
			'presentation' => array(
				'type' => 'string',
				'enum' => array(
					'card',
					'chip'
				),
				'default' => 'card'
			),
			'coursePost' => array(
				'type' => 'number',
				'default' => 0
			),
			'experience' => array(
				'type' => 'string',
				'enum' => array(
					'auto',
					'rooster',
					'eroom'
				),
				'default' => 'auto'
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-badge',
			'rooster-lms-ui-card',
			'rooster-lms-live'
		)
	),
	'live-sessions' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/live-sessions',
		'version' => '0.6.0',
		'title' => 'Upcoming live sessions',
		'category' => 'rooster-lms',
		'icon' => 'calendar-alt',
		'description' => 'The viewer\'s upcoming live sessions: theirs, a course\'s or an organisation\'s, with countdowns and Join buttons; or the next live lesson of a series (a course and its editions, or a category).',
		'keywords' => array(
			'live',
			'zoom',
			'meetings',
			'calendar',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'scope' => array(
				'type' => 'string',
				'enum' => array(
					'mine',
					'course',
					'org',
					'all'
				),
				'default' => 'mine'
			),
			'coursePost' => array(
				'type' => 'number',
				'default' => 0
			),
			'orgId' => array(
				'type' => 'number',
				'default' => 0
			),
			'count' => array(
				'type' => 'number',
				'default' => 5
			),
			'layout' => array(
				'type' => 'string',
				'enum' => array(
					'list',
					'grid'
				),
				'default' => 'list'
			),
			'align' => array(
				'type' => 'string',
				'default' => 'wide'
			),
			'mode' => array(
				'type' => 'string',
				'enum' => array(
					'upcoming',
					'series'
				),
				'default' => 'upcoming'
			),
			'categoryTerm' => array(
				'type' => 'number',
				'default' => 0
			),
			'editions' => array(
				'type' => 'boolean',
				'default' => true
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-badge',
			'rooster-lms-ui-card',
			'rooster-lms-live'
		)
	),
	'mark-complete' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/mark-complete',
		'version' => '0.1.0',
		'title' => 'Lesson buttons',
		'category' => 'rooster-lms',
		'icon' => 'yes-alt',
		'description' => 'Previous and Next, and the learner\'s own Mark as complete, under a lesson or quiz.',
		'keywords' => array(
			'complete',
			'next',
			'previous',
			'lesson',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'lessonPost' => array(
				'type' => 'number',
				'default' => 0
			),
			'label' => array(
				'type' => 'string',
				'default' => ''
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'interactivity' => true
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-notice'
		),
		'viewScriptModule' => 'file:./view.js'
	),
	'my-certificates' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/my-certificates',
		'version' => '0.5.0',
		'title' => 'My certificates',
		'category' => 'rooster-lms',
		'icon' => 'awards',
		'description' => 'The viewer\'s course certificates with their codes, status and print links.',
		'keywords' => array(
			'certificate',
			'certificates',
			'award',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'align' => array(
				'type' => 'string',
				'default' => 'wide'
			)
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-form',
			'rooster-lms-pager'
		)
	),
	'my-courses' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/my-courses',
		'version' => '0.1.0',
		'title' => 'My courses',
		'category' => 'rooster-lms',
		'icon' => 'portfolio',
		'description' => 'The courses the learner is enrolled in, with progress.',
		'keywords' => array(
			'learner',
			'dashboard',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'perPage' => array(
				'type' => 'number',
				'default' => 12
			),
			'showTabs' => array(
				'type' => 'boolean',
				'default' => true
			),
			'defaultTab' => array(
				'type' => 'string',
				'enum' => array(
					'all',
					'in_progress',
					'completed'
				),
				'default' => 'all'
			),
			'align' => array(
				'type' => 'string',
				'default' => 'wide'
			)
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-accordion',
			'rooster-lms-ui-badge',
			'rooster-lms-ui-tabs',
			'rooster-lms-ui-notice',
			'rooster-lms-ui-progress',
			'rooster-lms-pager',
			'rooster-lms-path'
		)
	),
	'my-points' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/my-points',
		'version' => '1.0.0',
		'title' => 'My points',
		'category' => 'rooster-lms',
		'icon' => 'awards',
		'description' => 'The learner\'s points: balance, place and history.',
		'keywords' => array(
			'points',
			'gamification',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'showHistory' => array(
				'type' => 'boolean',
				'default' => true
			),
			'perPage' => array(
				'type' => 'number',
				'default' => 10
			),
			'heading' => array(
				'type' => 'string',
				'default' => ''
			),
			'showHeading' => array(
				'type' => 'boolean',
				'default' => true
			),
			'headingLevel' => array(
				'type' => 'number',
				'default' => 2
			),
			'align' => array(
				'type' => 'string'
			)
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'spacing' => array(
				'margin' => true,
				'padding' => true
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-card',
			'rooster-lms-ui-notice',
			'rooster-lms-course-page',
			'rooster-lms-points'
		)
	),
	'online-test' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/online-test',
		'version' => '1.0.0',
		'title' => 'Online test',
		'category' => 'rooster-lms',
		'icon' => 'welcome-learn-more',
		'description' => 'A quiz taken on any page, outside a course, by logged-in users; attempts and results are kept in their account.',
		'keywords' => array(
			'quiz',
			'test',
			'exam',
			'online',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'quizPost' => array(
				'type' => 'number',
				'default' => 0
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false
		),
		'editorScript' => 'file:./index.js',
		'viewScript' => 'file:./view.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-form',
			'rooster-lms-ui-notice',
			'rooster-lms-quiz-style'
		)
	),
	'org-assessments' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/org-assessments',
		'version' => '0.6.0',
		'title' => 'Organisation assessments',
		'category' => 'rooster-lms',
		'icon' => 'clock',
		'description' => 'The organisation\'s quiz settings (timing, results, exam windows, attempts), its cohorts and its members\' extra time.',
		'keywords' => array(
			'assessments',
			'exams',
			'cohorts',
			'organisation',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'orgId' => array(
				'type' => 'number',
				'default' => 0
			),
			'align' => array(
				'type' => 'string',
				'default' => 'wide'
			)
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'interactivity' => true
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-badge',
			'rooster-lms-ui-card',
			'rooster-lms-ui-tabs',
			'rooster-lms-ui-form',
			'rooster-lms-ui-notice',
			'rooster-lms-ui-dialog',
			'rooster-lms-ui-toggle',
			'rooster-lms-portal'
		),
		'viewScriptModule' => 'file:./view.js'
	),
	'org-branding' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/org-branding',
		'version' => '0.4.0',
		'title' => 'Organisation branding',
		'category' => 'rooster-lms',
		'icon' => 'art',
		'description' => 'Logo, colour and footer of the organisation\'s e-mails.',
		'keywords' => array(
			'branding',
			'logo',
			'e-mail',
			'organisation',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'orgId' => array(
				'type' => 'number',
				'default' => 0
			),
			'align' => array(
				'type' => 'string',
				'default' => 'wide'
			)
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'interactivity' => true
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-form',
			'rooster-lms-ui-notice',
			'rooster-lms-ui-dialog',
			'rooster-lms-portal'
		),
		'viewScriptModule' => 'file:./view.js'
	),
	'org-catalogue' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/org-catalogue',
		'version' => '0.5.0',
		'title' => 'Organisation catalogue',
		'category' => 'rooster-lms',
		'icon' => 'category',
		'description' => 'The organisation\'s course catalogue: a course tree for site administrators, the assigned courses for managers.',
		'keywords' => array(
			'catalogue',
			'courses',
			'enroller',
			'organisation',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'orgId' => array(
				'type' => 'number',
				'default' => 0
			),
			'align' => array(
				'type' => 'string',
				'default' => 'wide'
			)
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'interactivity' => true
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-badge',
			'rooster-lms-ui-card',
			'rooster-lms-ui-form',
			'rooster-lms-ui-notice',
			'rooster-lms-ui-dialog',
			'rooster-lms-portal'
		),
		'viewScriptModule' => 'file:./view.js'
	),
	'org-dashboard' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/org-dashboard',
		'version' => '0.4.0',
		'title' => 'Organisation dashboard',
		'category' => 'rooster-lms',
		'icon' => 'chart-bar',
		'description' => 'The organisation\'s figures: members, course assignments and completions.',
		'keywords' => array(
			'dashboard',
			'organisation',
			'organization',
			'report',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'orgId' => array(
				'type' => 'number',
				'default' => 0
			),
			'align' => array(
				'type' => 'string',
				'default' => 'wide'
			)
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-badge',
			'rooster-lms-ui-card',
			'rooster-lms-ui-form',
			'rooster-lms-ui-notice',
			'rooster-lms-ui-dialog',
			'rooster-lms-portal'
		)
	),
	'org-enroller' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/org-enroller',
		'version' => '0.4.0',
		'title' => 'Organisation bulk enrolment',
		'category' => 'rooster-lms',
		'icon' => 'groups',
		'description' => 'Enrol or unenrol many learners of the organisation at once.',
		'keywords' => array(
			'enrol',
			'bulk',
			'organisation',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'orgId' => array(
				'type' => 'number',
				'default' => 0
			),
			'align' => array(
				'type' => 'string',
				'default' => 'wide'
			)
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'interactivity' => true
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-card',
			'rooster-lms-ui-form',
			'rooster-lms-ui-notice',
			'rooster-lms-ui-dialog',
			'rooster-lms-portal'
		),
		'viewScriptModule' => 'file:./view.js'
	),
	'org-job-roles' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/org-job-roles',
		'version' => '0.4.0',
		'title' => 'Organisation job roles',
		'category' => 'rooster-lms',
		'icon' => 'id',
		'description' => 'The job roles of the organisation.',
		'keywords' => array(
			'job roles',
			'specialties',
			'organisation',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'orgId' => array(
				'type' => 'number',
				'default' => 0
			),
			'align' => array(
				'type' => 'string',
				'default' => 'wide'
			)
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'interactivity' => true
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-form',
			'rooster-lms-ui-notice',
			'rooster-lms-ui-dialog',
			'rooster-lms-portal'
		),
		'viewScriptModule' => 'file:./view.js'
	),
	'org-locations' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/org-locations',
		'version' => '0.4.0',
		'title' => 'Organisation structure (previous block)',
		'category' => 'rooster-lms',
		'icon' => 'networking',
		'description' => 'The previous name of the Organisation structure block, kept so that the pages made with it keep working. New pages use Organisation structure.',
		'keywords' => array(
			'structure',
			'organisation',
			'organization',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'orgId' => array(
				'type' => 'number',
				'default' => 0
			),
			'align' => array(
				'type' => 'string',
				'default' => 'wide'
			)
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'interactivity' => true,
			'inserter' => false
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'rooster-lms-org-structure-style',
			'rooster-lms-ui-base',
			'rooster-lms-ui-badge',
			'rooster-lms-ui-card',
			'rooster-lms-portal'
		),
		'viewScriptModule' => 'file:./view.js'
	),
	'org-matrix' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/org-matrix',
		'version' => '0.4.0',
		'title' => 'Organisation access matrix',
		'category' => 'rooster-lms',
		'icon' => 'grid-view',
		'description' => 'Which courses and lessons each job role of the organisation gets.',
		'keywords' => array(
			'programme',
			'matrix',
			'job role',
			'organisation',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'orgId' => array(
				'type' => 'number',
				'default' => 0
			),
			'align' => array(
				'type' => 'string',
				'default' => 'wide'
			)
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'interactivity' => true
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-badge',
			'rooster-lms-ui-card',
			'rooster-lms-ui-form',
			'rooster-lms-ui-notice',
			'rooster-lms-ui-dialog',
			'rooster-lms-matrix',
			'rooster-lms-portal'
		),
		'viewScriptModule' => 'file:./view.js'
	),
	'org-members' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/org-members',
		'version' => '0.4.0',
		'title' => 'Organisation members',
		'category' => 'rooster-lms',
		'icon' => 'admin-users',
		'description' => 'The organisation\'s members, with editing, registration and staff import.',
		'keywords' => array(
			'members',
			'staff',
			'import',
			'organisation',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'orgId' => array(
				'type' => 'number',
				'default' => 0
			),
			'align' => array(
				'type' => 'string',
				'default' => 'wide'
			)
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'interactivity' => true
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-badge',
			'rooster-lms-ui-card',
			'rooster-lms-ui-form',
			'rooster-lms-ui-notice',
			'rooster-lms-ui-dialog',
			'rooster-lms-ui-toggle',
			'rooster-lms-portal'
		),
		'viewScriptModule' => 'file:./view.js'
	),
	'org-offerings' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/org-offerings',
		'version' => '1.0.0',
		'title' => 'Organisation offerings',
		'category' => 'rooster-lms',
		'icon' => 'calendar-alt',
		'description' => 'The organisation\'s offerings (runs of its courses): open, closed and archived, with their learners.',
		'keywords' => array(
			'offerings',
			'runs',
			'courses',
			'organisation',
			'organization',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'orgId' => array(
				'type' => 'number',
				'default' => 0
			),
			'align' => array(
				'type' => 'string',
				'default' => 'wide'
			)
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'interactivity' => true
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-badge',
			'rooster-lms-ui-card',
			'rooster-lms-ui-tabs',
			'rooster-lms-ui-form',
			'rooster-lms-ui-notice',
			'rooster-lms-ui-dialog',
			'rooster-lms-portal'
		)
	),
	'org-portal' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/org-portal',
		'version' => '0.4.0',
		'title' => 'Organisation portal',
		'category' => 'rooster-lms',
		'icon' => 'building',
		'description' => 'The manager portal: tabs for the organisation\'s dashboard, members, programme, progress and settings.',
		'keywords' => array(
			'portal',
			'organisation',
			'organization',
			'manager',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'tab' => array(
				'type' => 'string',
				'default' => ''
			),
			'orgId' => array(
				'type' => 'number',
				'default' => 0
			),
			'apparentRoot' => array(
				'type' => 'string',
				'default' => ''
			),
			'align' => array(
				'type' => 'string',
				'default' => 'wide'
			)
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-badge',
			'rooster-lms-ui-card',
			'rooster-lms-ui-tabs',
			'rooster-lms-ui-form',
			'rooster-lms-ui-notice',
			'rooster-lms-ui-dialog',
			'rooster-lms-portal'
		)
	),
	'org-progress' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/org-progress',
		'version' => '0.1.0',
		'title' => 'Organisation progress',
		'category' => 'rooster-lms',
		'icon' => 'groups',
		'description' => 'The progress report of the organisations the viewer manages.',
		'keywords' => array(
			'report',
			'organisation',
			'organization',
			'manager',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'perPage' => array(
				'type' => 'number',
				'default' => 25
			),
			'orgId' => array(
				'type' => 'number',
				'default' => 0
			),
			'align' => array(
				'type' => 'string',
				'default' => 'wide'
			)
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'interactivity' => true
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-badge',
			'rooster-lms-ui-card',
			'rooster-lms-ui-form',
			'rooster-lms-ui-notice',
			'rooster-lms-ui-progress',
			'rooster-lms-portal',
			'rooster-lms-pager'
		),
		'viewScriptModule' => 'file:./view.js'
	),
	'org-quiz-results' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/org-quiz-results',
		'version' => '0.5.0',
		'title' => 'Organisation quiz results',
		'category' => 'rooster-lms',
		'icon' => 'clipboard',
		'description' => 'The quiz results of the organisation\'s learners, with filters by course, quiz and result.',
		'keywords' => array(
			'quiz',
			'results',
			'scores',
			'organisation',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'orgId' => array(
				'type' => 'number',
				'default' => 0
			),
			'align' => array(
				'type' => 'string',
				'default' => 'wide'
			)
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'interactivity' => true
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-badge',
			'rooster-lms-ui-card',
			'rooster-lms-ui-form',
			'rooster-lms-ui-notice',
			'rooster-lms-ui-dialog',
			'rooster-lms-portal'
		)
	),
	'org-registration-fields' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/org-registration-fields',
		'version' => '0.4.0',
		'title' => 'Organisation registration fields',
		'category' => 'rooster-lms',
		'icon' => 'feedback',
		'description' => 'Which fields are required when members are added.',
		'keywords' => array(
			'registration',
			'fields',
			'organisation',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'orgId' => array(
				'type' => 'number',
				'default' => 0
			),
			'align' => array(
				'type' => 'string',
				'default' => 'wide'
			)
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'interactivity' => true
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-badge',
			'rooster-lms-ui-form',
			'rooster-lms-ui-notice',
			'rooster-lms-ui-dialog',
			'rooster-lms-portal'
		),
		'viewScriptModule' => 'file:./view.js'
	),
	'org-structure' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/org-structure',
		'version' => '1.0.0',
		'title' => 'Organisation structure',
		'category' => 'rooster-lms',
		'icon' => 'networking',
		'description' => 'The structure of the organisation: its units as a tree, with their seat pools and managers.',
		'keywords' => array(
			'structure',
			'units',
			'hierarchy',
			'organisation',
			'organization',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'orgId' => array(
				'type' => 'number',
				'default' => 0
			),
			'align' => array(
				'type' => 'string',
				'default' => 'wide'
			)
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'interactivity' => true
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-badge',
			'rooster-lms-ui-card',
			'rooster-lms-ui-form',
			'rooster-lms-ui-notice',
			'rooster-lms-ui-dialog',
			'rooster-lms-portal'
		)
	),
	'person' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/person',
		'version' => '1.0.0',
		'title' => 'Person',
		'category' => 'rooster-lms',
		'icon' => 'id',
		'description' => 'One person as a card or as the full profile: photo, name, headline, specialities, links, memberships, courses, CV and files.',
		'keywords' => array(
			'person',
			'profile',
			'biography',
			'cv',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'person' => array(
				'type' => 'number',
				'default' => 0
			),
			'view' => array(
				'type' => 'string',
				'enum' => array(
					'card',
					'profile'
				),
				'default' => 'card'
			),
			'headingLevel' => array(
				'type' => 'number',
				'default' => 2
			),
			'showPhoto' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showHonorific' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showHeadline' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showSummary' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showLinks' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showSpecialities' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showMemberships' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showContributions' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showCv' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showFiles' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showFormer' => array(
				'type' => 'boolean',
				'default' => true
			),
			'photoShape' => array(
				'type' => 'string',
				'enum' => array(
					'circle',
					'rounded',
					'square',
					'none'
				),
				'default' => 'circle'
			),
			'photoSize' => array(
				'type' => 'string',
				'default' => 'l'
			),
			'photoRatio' => array(
				'type' => 'string',
				'enum' => array(
					'1:1',
					'4:5',
					'3:4',
					'original'
				),
				'default' => '1:1'
			),
			'photoRadius' => array(
				'type' => 'number',
				'default' => 12
			),
			'photoBorderWidth' => array(
				'type' => 'number',
				'default' => 0
			),
			'photoBorderStyle' => array(
				'type' => 'string',
				'enum' => array(
					'solid',
					'dashed',
					'dotted',
					'double'
				),
				'default' => 'solid'
			),
			'photoBorderColor' => array(
				'type' => 'string',
				'default' => ''
			),
			'photoShadow' => array(
				'type' => 'string',
				'enum' => array(
					'none',
					'ring',
					'soft'
				),
				'default' => 'none'
			),
			'photoHover' => array(
				'type' => 'string',
				'enum' => array(
					'none',
					'lift',
					'zoom'
				),
				'default' => 'none'
			),
			'placeholder' => array(
				'type' => 'string',
				'enum' => array(
					'initials',
					'silhouette',
					'none'
				),
				'default' => 'initials'
			),
			'imageSize' => array(
				'type' => 'string',
				'default' => ''
			),
			'linkPhoto' => array(
				'type' => 'boolean',
				'default' => false
			),
			'cardLayout' => array(
				'type' => 'string',
				'enum' => array(
					'stacked',
					'side'
				),
				'default' => 'stacked'
			),
			'cardStyle' => array(
				'type' => 'string',
				'enum' => array(
					'flat',
					'bordered',
					'shadow'
				),
				'default' => 'flat'
			),
			'textAlign' => array(
				'type' => 'string',
				'enum' => array(
					'start',
					'center'
				),
				'default' => 'center'
			),
			'nameTag' => array(
				'type' => 'string',
				'enum' => array(
					'auto',
					'h2',
					'h3',
					'h4',
					'h5',
					'h6',
					'p',
					'div'
				),
				'default' => 'auto'
			),
			'summaryWords' => array(
				'type' => 'number',
				'default' => 0
			),
			'readMoreText' => array(
				'type' => 'string',
				'default' => ''
			),
			'linkToPage' => array(
				'type' => 'boolean',
				'default' => true
			),
			'align' => array(
				'type' => 'string'
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'anchor' => true,
			'color' => array(
				'text' => true,
				'background' => true,
				'link' => true
			),
			'typography' => array(
				'fontSize' => true,
				'lineHeight' => true
			),
			'spacing' => array(
				'padding' => true,
				'margin' => true
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-accordion',
			'rooster-lms-ui-badge',
			'rooster-lms-ui-notice'
		)
	),
	'person-groups' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/person-groups',
		'version' => '1.0.0',
		'title' => 'Committees',
		'category' => 'rooster-lms',
		'icon' => 'networking',
		'description' => 'Committees with their members: each committee as a section with its heading, description and member cards, in the committee\'s own order; filter by committee type and owner.',
		'keywords' => array(
			'committees',
			'committee',
			'board',
			'scientific committee',
			'persons',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'source' => array(
				'type' => 'string',
				'enum' => array(
					'context',
					'owners',
					'committees',
					'all'
				),
				'default' => 'context'
			),
			'committees' => array(
				'type' => 'string',
				'default' => ''
			),
			'orgs' => array(
				'type' => 'string',
				'default' => ''
			),
			'units' => array(
				'type' => 'string',
				'default' => ''
			),
			'courses' => array(
				'type' => 'string',
				'default' => ''
			),
			'categories' => array(
				'type' => 'string',
				'default' => ''
			),
			'committeeTypes' => array(
				'type' => 'string',
				'default' => ''
			),
			'roles' => array(
				'type' => 'string',
				'default' => ''
			),
			'specialities' => array(
				'type' => 'string',
				'default' => ''
			),
			'subtree' => array(
				'type' => 'boolean',
				'default' => false
			),
			'committeeOrder' => array(
				'type' => 'string',
				'enum' => array(
					'manual',
					'name'
				),
				'default' => 'manual'
			),
			'groupByOwner' => array(
				'type' => 'boolean',
				'default' => false
			),
			'showCommitteeHeading' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showDescription' => array(
				'type' => 'boolean',
				'default' => true
			),
			'hideEmpty' => array(
				'type' => 'boolean',
				'default' => true
			),
			'navigation' => array(
				'type' => 'boolean',
				'default' => false
			),
			'orderBy' => array(
				'type' => 'string',
				'enum' => array(
					'manual',
					'name',
					'role'
				),
				'default' => 'manual'
			),
			'showFormer' => array(
				'type' => 'string',
				'enum' => array(
					'no',
					'section',
					'mixed'
				),
				'default' => 'no'
			),
			'showCount' => array(
				'type' => 'boolean',
				'default' => false
			),
			'layout' => array(
				'type' => 'string',
				'enum' => array(
					'grid',
					'list',
					'compact'
				),
				'default' => 'grid'
			),
			'columns' => array(
				'type' => 'number',
				'default' => 2
			),
			'columnsTablet' => array(
				'type' => 'number',
				'default' => 2
			),
			'columnsPhone' => array(
				'type' => 'number',
				'default' => 1
			),
			'gap' => array(
				'type' => 'string',
				'enum' => array(
					's',
					'm',
					'l'
				),
				'default' => 'm'
			),
			'centerLastRow' => array(
				'type' => 'boolean',
				'default' => false
			),
			'cardLayout' => array(
				'type' => 'string',
				'enum' => array(
					'stacked',
					'side'
				),
				'default' => 'stacked'
			),
			'stackBelow' => array(
				'type' => 'number',
				'enum' => array(
					0,
					768,
					1024
				),
				'default' => 768
			),
			'verticalAlign' => array(
				'type' => 'string',
				'enum' => array(
					'top',
					'center'
				),
				'default' => 'center'
			),
			'cardStyle' => array(
				'type' => 'string',
				'enum' => array(
					'flat',
					'bordered',
					'shadow'
				),
				'default' => 'flat'
			),
			'textAlign' => array(
				'type' => 'string',
				'enum' => array(
					'start',
					'center'
				),
				'default' => 'center'
			),
			'equalHeights' => array(
				'type' => 'boolean',
				'default' => false
			),
			'photoShape' => array(
				'type' => 'string',
				'enum' => array(
					'circle',
					'rounded',
					'square',
					'none'
				),
				'default' => 'circle'
			),
			'photoSize' => array(
				'type' => 'string',
				'default' => 'm'
			),
			'photoRatio' => array(
				'type' => 'string',
				'enum' => array(
					'1:1',
					'4:5',
					'3:4',
					'original'
				),
				'default' => '1:1'
			),
			'photoRadius' => array(
				'type' => 'number',
				'default' => 12
			),
			'photoBorderWidth' => array(
				'type' => 'number',
				'default' => 0
			),
			'photoBorderStyle' => array(
				'type' => 'string',
				'enum' => array(
					'solid',
					'dashed',
					'dotted',
					'double'
				),
				'default' => 'solid'
			),
			'photoBorderColor' => array(
				'type' => 'string',
				'default' => ''
			),
			'photoShadow' => array(
				'type' => 'string',
				'enum' => array(
					'none',
					'ring',
					'soft'
				),
				'default' => 'none'
			),
			'photoHover' => array(
				'type' => 'string',
				'enum' => array(
					'none',
					'lift',
					'zoom'
				),
				'default' => 'none'
			),
			'placeholder' => array(
				'type' => 'string',
				'enum' => array(
					'initials',
					'silhouette',
					'none'
				),
				'default' => 'initials'
			),
			'imageSize' => array(
				'type' => 'string',
				'default' => ''
			),
			'linkPhoto' => array(
				'type' => 'boolean',
				'default' => false
			),
			'nameTag' => array(
				'type' => 'string',
				'enum' => array(
					'auto',
					'h2',
					'h3',
					'h4',
					'h5',
					'h6',
					'p',
					'div'
				),
				'default' => 'auto'
			),
			'showHonorific' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showRole' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showHeadline' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showSummary' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showLinks' => array(
				'type' => 'boolean',
				'default' => false
			),
			'showSpecialities' => array(
				'type' => 'boolean',
				'default' => false
			),
			'showOrganisation' => array(
				'type' => 'boolean',
				'default' => false
			),
			'showCommittees' => array(
				'type' => 'boolean',
				'default' => false
			),
			'summaryWords' => array(
				'type' => 'number',
				'default' => 30
			),
			'roleColor' => array(
				'type' => 'string',
				'default' => ''
			),
			'readMoreText' => array(
				'type' => 'string',
				'default' => ''
			),
			'emptyText' => array(
				'type' => 'string',
				'default' => ''
			),
			'linkToPage' => array(
				'type' => 'boolean',
				'default' => true
			),
			'heading' => array(
				'type' => 'string',
				'default' => ''
			),
			'showHeading' => array(
				'type' => 'boolean',
				'default' => false
			),
			'headingLevel' => array(
				'type' => 'number',
				'default' => 2
			),
			'align' => array(
				'type' => 'string',
				'default' => 'wide'
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'anchor' => true,
			'color' => array(
				'text' => true,
				'background' => true,
				'link' => true
			),
			'typography' => array(
				'fontSize' => true,
				'lineHeight' => true,
				'__experimentalFontFamily' => true
			),
			'spacing' => array(
				'padding' => true,
				'margin' => true,
				'blockGap' => array(
					'horizontal',
					'vertical'
				)
			),
			'__experimentalBorder' => array(
				'color' => true,
				'radius' => true,
				'style' => true,
				'width' => true,
				'__experimentalSkipSerialization' => true
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-badge',
			'rooster-lms-ui-notice'
		)
	),
	'persons' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/persons',
		'version' => '1.0.0',
		'title' => 'Persons',
		'category' => 'rooster-lms',
		'icon' => 'groups',
		'description' => 'The persons your learners should know — committee members, lecturers, staff — as a grid or a list: from committees, organisations, units, courses, lessons or categories, with photos, roles and links.',
		'keywords' => array(
			'persons',
			'committee',
			'faculty',
			'staff',
			'profiles',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'source' => array(
				'type' => 'string',
				'enum' => array(
					'context',
					'committees',
					'targets',
					'persons',
					'all'
				),
				'default' => 'context'
			),
			'committees' => array(
				'type' => 'string',
				'default' => ''
			),
			'orgs' => array(
				'type' => 'string',
				'default' => ''
			),
			'units' => array(
				'type' => 'string',
				'default' => ''
			),
			'courses' => array(
				'type' => 'string',
				'default' => ''
			),
			'lessons' => array(
				'type' => 'string',
				'default' => ''
			),
			'categories' => array(
				'type' => 'string',
				'default' => ''
			),
			'persons' => array(
				'type' => 'string',
				'default' => ''
			),
			'committeeTypes' => array(
				'type' => 'string',
				'default' => ''
			),
			'roles' => array(
				'type' => 'string',
				'default' => ''
			),
			'specialities' => array(
				'type' => 'string',
				'default' => ''
			),
			'subtree' => array(
				'type' => 'boolean',
				'default' => false
			),
			'includeCommittees' => array(
				'type' => 'boolean',
				'default' => false
			),
			'withCategories' => array(
				'type' => 'boolean',
				'default' => false
			),
			'orderBy' => array(
				'type' => 'string',
				'enum' => array(
					'manual',
					'name',
					'role'
				),
				'default' => 'manual'
			),
			'groupBy' => array(
				'type' => 'string',
				'enum' => array(
					'none',
					'role',
					'committee',
					'type',
					'owner'
				),
				'default' => 'none'
			),
			'groupHeadingLevel' => array(
				'type' => 'number',
				'default' => 3
			),
			'showFormer' => array(
				'type' => 'string',
				'enum' => array(
					'no',
					'section',
					'mixed'
				),
				'default' => 'no'
			),
			'showCount' => array(
				'type' => 'boolean',
				'default' => false
			),
			'perPage' => array(
				'type' => 'number',
				'default' => 0
			),
			'layout' => array(
				'type' => 'string',
				'enum' => array(
					'grid',
					'list',
					'compact',
					'carousel',
					'lead',
					'board'
				),
				'default' => 'grid'
			),
			'columns' => array(
				'type' => 'number',
				'default' => 2
			),
			'columnsTablet' => array(
				'type' => 'number',
				'default' => 2
			),
			'columnsPhone' => array(
				'type' => 'number',
				'default' => 1
			),
			'gap' => array(
				'type' => 'string',
				'enum' => array(
					's',
					'm',
					'l'
				),
				'default' => 'm'
			),
			'centerLastRow' => array(
				'type' => 'boolean',
				'default' => false
			),
			'cardLayout' => array(
				'type' => 'string',
				'enum' => array(
					'stacked',
					'side'
				),
				'default' => 'stacked'
			),
			'stackBelow' => array(
				'type' => 'number',
				'enum' => array(
					0,
					768,
					1024
				),
				'default' => 768
			),
			'verticalAlign' => array(
				'type' => 'string',
				'enum' => array(
					'top',
					'center'
				),
				'default' => 'center'
			),
			'cardStyle' => array(
				'type' => 'string',
				'enum' => array(
					'flat',
					'bordered',
					'shadow'
				),
				'default' => 'flat'
			),
			'textAlign' => array(
				'type' => 'string',
				'enum' => array(
					'start',
					'center'
				),
				'default' => 'center'
			),
			'equalHeights' => array(
				'type' => 'boolean',
				'default' => false
			),
			'photoShape' => array(
				'type' => 'string',
				'enum' => array(
					'circle',
					'rounded',
					'square',
					'none'
				),
				'default' => 'circle'
			),
			'photoSize' => array(
				'type' => 'string',
				'default' => 'm'
			),
			'photoRatio' => array(
				'type' => 'string',
				'enum' => array(
					'1:1',
					'4:5',
					'3:4',
					'original'
				),
				'default' => '1:1'
			),
			'photoRadius' => array(
				'type' => 'number',
				'default' => 12
			),
			'photoBorderWidth' => array(
				'type' => 'number',
				'default' => 0
			),
			'photoBorderStyle' => array(
				'type' => 'string',
				'enum' => array(
					'solid',
					'dashed',
					'dotted',
					'double'
				),
				'default' => 'solid'
			),
			'photoBorderColor' => array(
				'type' => 'string',
				'default' => ''
			),
			'photoShadow' => array(
				'type' => 'string',
				'enum' => array(
					'none',
					'ring',
					'soft'
				),
				'default' => 'none'
			),
			'photoHover' => array(
				'type' => 'string',
				'enum' => array(
					'none',
					'lift',
					'zoom'
				),
				'default' => 'none'
			),
			'placeholder' => array(
				'type' => 'string',
				'enum' => array(
					'initials',
					'silhouette',
					'none'
				),
				'default' => 'initials'
			),
			'imageSize' => array(
				'type' => 'string',
				'default' => ''
			),
			'linkPhoto' => array(
				'type' => 'boolean',
				'default' => false
			),
			'nameTag' => array(
				'type' => 'string',
				'enum' => array(
					'auto',
					'h2',
					'h3',
					'h4',
					'h5',
					'h6',
					'p',
					'div'
				),
				'default' => 'auto'
			),
			'showHonorific' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showRole' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showHeadline' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showSummary' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showLinks' => array(
				'type' => 'boolean',
				'default' => false
			),
			'showSpecialities' => array(
				'type' => 'boolean',
				'default' => false
			),
			'showOrganisation' => array(
				'type' => 'boolean',
				'default' => false
			),
			'showCommittees' => array(
				'type' => 'boolean',
				'default' => false
			),
			'committeesShown' => array(
				'type' => 'number',
				'default' => 0
			),
			'committeesPlace' => array(
				'type' => 'string',
				'enum' => array(
					'text',
					'photo'
				),
				'default' => 'text'
			),
			'detailsOnHover' => array(
				'type' => 'boolean',
				'default' => false
			),
			'summaryWords' => array(
				'type' => 'number',
				'default' => 30
			),
			'roleColor' => array(
				'type' => 'string',
				'default' => ''
			),
			'readMoreText' => array(
				'type' => 'string',
				'default' => ''
			),
			'emptyText' => array(
				'type' => 'string',
				'default' => ''
			),
			'linkToPage' => array(
				'type' => 'boolean',
				'default' => true
			),
			'heading' => array(
				'type' => 'string',
				'default' => ''
			),
			'showHeading' => array(
				'type' => 'boolean',
				'default' => false
			),
			'headingLevel' => array(
				'type' => 'number',
				'default' => 2
			),
			'intro' => array(
				'type' => 'string',
				'default' => ''
			),
			'showCourses' => array(
				'type' => 'boolean',
				'default' => false
			),
			'align' => array(
				'type' => 'string',
				'default' => 'wide'
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'anchor' => true,
			'color' => array(
				'text' => true,
				'background' => true,
				'link' => true
			),
			'typography' => array(
				'fontSize' => true,
				'lineHeight' => true,
				'__experimentalFontFamily' => true
			),
			'spacing' => array(
				'padding' => true,
				'margin' => true,
				'blockGap' => array(
					'horizontal',
					'vertical'
				)
			),
			'__experimentalBorder' => array(
				'color' => true,
				'radius' => true,
				'style' => true,
				'width' => true,
				'__experimentalSkipSerialization' => true
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-badge',
			'rooster-lms-ui-button',
			'rooster-lms-ui-form',
			'rooster-lms-ui-notice'
		)
	),
	'plans' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/plans',
		'version' => '1.2.0',
		'title' => 'Plans grid',
		'category' => 'rooster-lms',
		'icon' => 'money-alt',
		'description' => 'Subscription plans as price cards: badge, price per period with special offers, seats, features and a call to action; columns per device and a switch for every element.',
		'keywords' => array(
			'plans',
			'pricing',
			'subscription',
			'packages',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'columns' => array(
				'type' => 'number',
				'default' => 3
			),
			'columnsTablet' => array(
				'type' => 'number',
				'default' => 2
			),
			'columnsPhone' => array(
				'type' => 'number',
				'default' => 1
			),
			'kind' => array(
				'type' => 'string',
				'enum' => array(
					'all',
					'organisation',
					'individual'
				),
				'default' => 'all'
			),
			'plans' => array(
				'type' => 'string',
				'default' => ''
			),
			'heading' => array(
				'type' => 'string',
				'default' => ''
			),
			'showHeading' => array(
				'type' => 'boolean',
				'default' => true
			),
			'headingLevel' => array(
				'type' => 'number',
				'default' => 2
			),
			'footnote' => array(
				'type' => 'string',
				'default' => ''
			),
			'showBadge' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showSubtitle' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showPrice' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showComparePrice' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showPeriod' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showTaxNote' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showOfferEnds' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showSeats' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showFeatures' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showCta' => array(
				'type' => 'boolean',
				'default' => true
			),
			'showFootnote' => array(
				'type' => 'boolean',
				'default' => true
			),
			'hideEndedOffers' => array(
				'type' => 'boolean',
				'default' => true
			),
			'equalHeights' => array(
				'type' => 'boolean',
				'default' => true
			),
			'highlightPlan' => array(
				'type' => 'number',
				'default' => 0
			),
			'cardStyle' => array(
				'type' => 'string',
				'enum' => array(
					'bordered',
					'shadow',
					'flat'
				),
				'default' => 'bordered'
			),
			'textAlign' => array(
				'type' => 'string',
				'enum' => array(
					'start',
					'center',
					'end'
				),
				'default' => 'start'
			),
			'align' => array(
				'type' => 'string',
				'default' => 'wide'
			)
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-badge',
			'rooster-lms-ui-card'
		)
	),
	'points-leaderboard' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/points-leaderboard',
		'version' => '1.0.0',
		'title' => 'Points leaderboard',
		'category' => 'rooster-lms',
		'icon' => 'chart-bar',
		'description' => 'The learners with the most points in the viewer\'s organisations.',
		'keywords' => array(
			'leaderboard',
			'points',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'limit' => array(
				'type' => 'number',
				'default' => 10
			),
			'heading' => array(
				'type' => 'string',
				'default' => ''
			),
			'showHeading' => array(
				'type' => 'boolean',
				'default' => true
			),
			'headingLevel' => array(
				'type' => 'number',
				'default' => 2
			),
			'align' => array(
				'type' => 'string'
			)
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'spacing' => array(
				'margin' => true,
				'padding' => true
			)
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-badge',
			'rooster-lms-ui-notice',
			'rooster-lms-course-page',
			'rooster-lms-points'
		)
	),
	'progress-bar' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/progress-bar',
		'version' => '0.1.0',
		'title' => 'Course progress',
		'category' => 'rooster-lms',
		'icon' => 'chart-bar',
		'description' => 'The learner\'s progress in a course.',
		'keywords' => array(
			'progress',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'coursePost' => array(
				'type' => 'number',
				'default' => 0
			),
			'showLabel' => array(
				'type' => 'boolean',
				'default' => true
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'interactivity' => true
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-progress'
		)
	),
	'question' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/question',
		'version' => '0.7.0',
		'title' => 'Question',
		'category' => 'rooster-lms',
		'icon' => 'editor-help',
		'description' => 'One quiz question with its answer key. In a quiz the quiz shows it; anywhere else it is a practice question, checked on the server.',
		'keywords' => array(
			'question',
			'quiz',
			'answer',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'uuid' => array(
				'type' => 'string',
				'default' => ''
			),
			'qtype' => array(
				'type' => 'string',
				'enum' => array(
					'single',
					'multiple',
					'truefalse',
					'gaps',
					'short',
					'order',
					'match',
					'essay',
					'rating',
					'h5p',
					'hotspot',
					'label',
					'mark'
				),
				'default' => 'single'
			),
			'points' => array(
				'type' => 'number',
				'default' => 1
			),
			'text' => array(
				'type' => 'string',
				'default' => ''
			),
			'explanation' => array(
				'type' => 'string',
				'default' => ''
			),
			'options' => array(
				'type' => 'array',
				'default' => array(

				),
				'items' => array(
					'type' => 'object',
					'properties' => array(
						'uuid' => array(
							'type' => 'string'
						),
						'label' => array(
							'type' => 'string'
						),
						'correct' => array(
							'type' => 'boolean'
						),
						'image' => array(
							'type' => 'number'
						),
						'feedback' => array(
							'type' => 'string'
						)
					)
				)
			),
			'pairs' => array(
				'type' => 'array',
				'default' => array(

				),
				'items' => array(
					'type' => 'object',
					'properties' => array(
						'uuid' => array(
							'type' => 'string'
						),
						'label' => array(
							'type' => 'string'
						),
						'matchUuid' => array(
							'type' => 'string'
						),
						'matchLabel' => array(
							'type' => 'string'
						),
						'image' => array(
							'type' => 'number'
						),
						'matchImage' => array(
							'type' => 'number'
						)
					)
				)
			),
			'gaps' => array(
				'type' => 'array',
				'default' => array(

				),
				'items' => array(
					'type' => 'object',
					'properties' => array(
						'uuid' => array(
							'type' => 'string'
						),
						'answers' => array(
							'type' => 'array',
							'items' => array(
								'type' => 'string'
							)
						),
						'number' => array(
							'type' => array(
								'object',
								'null'
							)
						)
					)
				)
			),
			'gapSelect' => array(
				'type' => 'boolean',
				'default' => true
			),
			'gapExtra' => array(
				'type' => 'array',
				'default' => array(

				),
				'items' => array(
					'type' => 'string'
				)
			),
			'answers' => array(
				'type' => 'array',
				'default' => array(

				),
				'items' => array(
					'type' => 'string'
				)
			),
			'number' => array(
				'type' => array(
					'object',
					'null'
				),
				'default' => null
			),
			'fold' => array(
				'type' => 'object',
				'default' => array(
					'accents' => 'caps',
					'homoglyphs' => true
				)
			),
			'partial' => array(
				'type' => array(
					'boolean',
					'null'
				),
				'default' => null
			),
			'revision' => array(
				'type' => 'number',
				'default' => 0
			),
			'timeLimit' => array(
				'type' => array(
					'number',
					'null'
				),
				'default' => null
			),
			'required' => array(
				'type' => 'boolean',
				'default' => false
			),
			'scale' => array(
				'type' => 'object',
				'default' => array(
					'min' => 1,
					'max' => 5
				)
			),
			'lowLabel' => array(
				'type' => 'string',
				'default' => ''
			),
			'highLabel' => array(
				'type' => 'string',
				'default' => ''
			),
			'self' => array(
				'type' => 'boolean',
				'default' => false
			),
			'hint' => array(
				'type' => 'string',
				'default' => ''
			),
			'image' => array(
				'type' => 'number',
				'default' => 0
			),
			'media' => array(
				'type' => 'number',
				'default' => 0
			),
			'interactive' => array(
				'type' => 'string',
				'enum' => array(
					'',
					'on',
					'off'
				),
				'default' => ''
			),
			'unitLabel' => array(
				'type' => 'string',
				'default' => ''
			),
			'slider' => array(
				'type' => 'object',
				'default' => null
			),
			'nps' => array(
				'type' => 'boolean',
				'default' => false
			),
			'many' => array(
				'type' => 'boolean',
				'default' => false
			),
			'category' => array(
				'type' => 'number',
				'default' => 0
			),
			'h5pContent' => array(
				'type' => 'number',
				'default' => 0
			),
			'h5pLibrary' => array(
				'type' => 'string',
				'default' => ''
			),
			'zones' => array(
				'type' => 'array',
				'default' => array(

				),
				'items' => array(
					'type' => 'object',
					'properties' => array(
						'uuid' => array(
							'type' => 'string'
						),
						'label' => array(
							'type' => 'string'
						),
						'shape' => array(
							'type' => 'string',
							'enum' => array(
								'rect',
								'circle',
								'polygon'
							)
						),
						'coords' => array(
							'type' => 'array',
							'items' => array(
								'type' => 'number'
							)
						),
						'correct' => array(
							'type' => 'boolean'
						),
						'matchUuid' => array(
							'type' => 'string'
						),
						'matchLabel' => array(
							'type' => 'string'
						)
					)
				)
			),
			'passage' => array(
				'type' => 'string',
				'default' => ''
			),
			'difficulty' => array(
				'type' => 'number',
				'default' => 0
			),
			'skill' => array(
				'type' => 'number',
				'default' => 0
			),
			'expectedTime' => array(
				'type' => array(
					'number',
					'null'
				),
				'default' => null
			),
			'family' => array(
				'type' => 'string',
				'default' => ''
			),
			'extra' => array(
				'type' => 'object',
				'default' => array(

				)
			),
			'tries' => array(
				'type' => 'number',
				'default' => 0
			),
			'gapWords' => array(
				'type' => 'string',
				'enum' => array(
					'select',
					'bank'
				),
				'default' => 'select'
			),
			'bankWords' => array(
				'type' => 'array',
				'default' => array(

				),
				'items' => array(
					'type' => 'string'
				)
			),
			'quizPost' => array(
				'type' => 'number',
				'default' => 0
			),
			'quizQuestion' => array(
				'type' => 'string',
				'default' => ''
			),
			'kicker' => array(
				'type' => 'boolean',
				'default' => false
			)
		),
		'supports' => array(
			'html' => false,
			'reusable' => false,
			'customClassName' => false,
			'className' => false
		),
		'editorScript' => 'file:./index.js',
		'editorStyle' => 'file:./index.css',
		'viewScriptModule' => 'file:./view.js'
	),
	'quiz' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/quiz',
		'version' => '0.5.0',
		'title' => 'Quiz',
		'category' => 'rooster-lms',
		'icon' => 'forms',
		'description' => 'A quiz inside its course: start, answer and see the result.',
		'keywords' => array(
			'quiz',
			'test',
			'assessment',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'quizPost' => array(
				'type' => 'number',
				'default' => 0
			),
			'coursePost' => array(
				'type' => 'number',
				'default' => 0
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false,
			'interactivity' => true
		),
		'editorScript' => 'file:./index.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-form',
			'rooster-lms-ui-notice',
			'rooster-lms-ui-dialog'
		),
		'viewScriptModule' => 'file:./view.js'
	),
	'register' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/register',
		'version' => '1.1.0',
		'title' => 'Registration form',
		'category' => 'rooster-lms',
		'icon' => 'id-alt',
		'description' => 'Lets visitors create an account: the fields of a registration form, the consents and an e-mail confirmation.',
		'keywords' => array(
			'register',
			'registration',
			'sign up',
			'account',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'formId' => array(
				'type' => 'number',
				'default' => 0
			),
			'variant' => array(
				'type' => 'string',
				'enum' => array(
					'',
					'organisation'
				),
				'default' => ''
			),
			'align' => array(
				'type' => 'string',
				'default' => ''
			)
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			)
		),
		'editorScript' => 'file:./index.js',
		'viewScriptModule' => 'file:./view.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-form',
			'rooster-lms-ui-notice'
		)
	),
	'review-form' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/review-form',
		'version' => '1.0.0',
		'title' => 'Course review form',
		'category' => 'rooster-lms',
		'icon' => 'star-filled',
		'description' => 'Lets a learner who may review the course write or edit their review and see whether it is published.',
		'keywords' => array(
			'review',
			'rating',
			'stars',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'coursePost' => array(
				'type' => 'number',
				'default' => 0
			),
			'invite' => array(
				'type' => 'boolean',
				'default' => false
			)
		),
		'usesContext' => array(
			'postId',
			'postType'
		),
		'supports' => array(
			'html' => false
		),
		'editorScript' => 'file:./index.js',
		'viewScript' => 'file:./view.js',
		'style' => array(
			'file:./style-index.css',
			'rooster-lms-ui-base',
			'rooster-lms-ui-button',
			'rooster-lms-ui-form',
			'rooster-lms-ui-notice'
		)
	),
	'stimulus' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'rooster-lms/stimulus',
		'version' => '1.0.0',
		'title' => 'Stimulus',
		'category' => 'rooster-lms',
		'icon' => 'media-document',
		'description' => 'A passage, picture, sound or video the questions after it refer to (a case). Shown with those questions, until the next stimulus.',
		'keywords' => array(
			'case',
			'passage',
			'quiz',
			'lms'
		),
		'textdomain' => 'rooster-lms',
		'attributes' => array(
			'uuid' => array(
				'type' => 'string',
				'default' => ''
			),
			'text' => array(
				'type' => 'string',
				'default' => ''
			),
			'media' => array(
				'type' => 'number',
				'default' => 0
			)
		),
		'supports' => array(
			'html' => false
		),
		'editorScript' => 'file:./index.js',
		'editorStyle' => 'file:./index.css'
	)
);
