<?php

namespace RoosterLMS\Elementor;

use RoosterLMS\Blocks\BlockRegistry;
use RoosterLMS\Persons\Render\Attributes;

defined( 'ABSPATH' ) || exit;

final class ControlMap {

	public const POST_ATTRIBUTES = array(
		'coursePost' => 'rooster_course',
		'lessonPost' => 'rooster_lesson',
		'quizPost'   => 'rooster_quiz',
	);

	public const TERM_ATTRIBUTES = array( 'categoryTerm', 'parentTerm', 'include' );

	public const REPEATER_ATTRIBUTES = array( 'levelTargets' );

	public const PERSONS_ID_LISTS = array(
		'committees'     => array( 'source' => 'person_group' ),
		'orgs'           => array( 'source' => 'org' ),
		'units'          => array( 'source' => 'org_unit' ),
		'courses'        => array(
			'source'    => 'post',
			'post_type' => 'rooster_course',
		),
		'lessons'        => array(
			'source'    => 'post',
			'post_type' => 'rooster_lesson',
		),
		'categories'     => array( 'source' => 'category' ),
		'persons'        => array( 'source' => 'person' ),
		'committeeTypes' => array( 'source' => 'person_group_type' ),
		'roles'          => array( 'source' => 'person_role' ),
		'specialities'   => array( 'source' => 'person_tag' ),
	);

	public const PERSONS_SECTIONS = array(
		'source'  => array( 'person', 'view', 'source', 'committees', 'orgs', 'units', 'courses', 'lessons', 'categories', 'subtree', 'includeCommittees', 'withCategories', 'persons', 'committeeTypes' ),
		'profile' => array( 'showMemberships', 'showContributions', 'showCv', 'showFiles' ),
		'groups'  => array( 'committeeOrder', 'groupByOwner', 'showCommitteeHeading', 'showDescription', 'hideEmpty', 'navigation', 'groupBy', 'groupHeadingLevel', 'perPage' ),
		'filters' => array( 'roles', 'specialities' ),
		'order'   => array( 'orderBy', 'showFormer', 'showCount' ),
		'layout'  => array( 'layout', 'columns', 'columnsTablet', 'columnsPhone', 'gap', 'centerLastRow', 'cardLayout', 'stackBelow', 'verticalAlign', 'cardStyle', 'textAlign', 'equalHeights' ),
		'photo'   => array( 'showPhoto', 'photoShape', 'photoSize', 'photoRatio', 'photoRadius', 'photoBorderWidth', 'photoBorderStyle', 'photoBorderColor', 'photoShadow', 'photoHover', 'placeholder', 'imageSize', 'linkPhoto' ),
		'fields'  => array( 'nameTag', 'showHonorific', 'showRole', 'showHeadline', 'showSummary', 'summaryWords', 'showLinks', 'showSpecialities', 'showOrganisation', 'showCommittees', 'committeesShown', 'committeesPlace', 'detailsOnHover', 'roleColor', 'linkToPage', 'readMoreText', 'showCourses', 'emptyText' ),
		'heading' => array( 'showHeading', 'heading', 'headingLevel', 'intro' ),
	);

	public const PERSONS_SECTION_ORDER = array(
		'persons'       => array( 'source', 'filters', 'order', 'groups', 'layout', 'photo', 'fields', 'heading' ),
		'person-groups' => array( 'source', 'groups', 'filters', 'order', 'layout', 'photo', 'fields', 'heading' ),
		'person'        => array( 'source', 'profile', 'photo', 'fields', 'layout' ),
	);

	public const OVERRIDES = array(
		'course-grid.perPage'             => array(
			'min' => 1,
			'max' => 48,
		),
		'course-grid.columns'             => array(
			'min' => 1,
			'max' => 6,
		),
		'category-grid.columns'           => array(
			'min' => 1,
			'max' => 6,
		),
		'category-grid.depth'             => array(
			'min' => 1,
			'max' => 6,
		),
		'*.level'                         => array(
			'min' => 1,
			'max' => 100,
		),
		'my-courses.perPage'              => array(
			'min' => 1,
			'max' => 48,
		),
		'org-progress.perPage'            => array(
			'min' => 1,
			'max' => 100,
		),
		'course-outline.moreCoursesCount' => array(
			'min' => 1,
			'max' => 12,
		),
		'course-outline.openFirst'        => array(
			'min' => -1,
			'max' => 20,
		),
		'*.headingLevel'                  => array(
			'min' => 2,
			'max' => 6,
		),
		'live-sessions.count'             => array(
			'min' => 1,
			'max' => 50,
		),
		'plans.columns'                   => array(
			'min' => 1,
			'max' => 6,
		),
		'plans.columnsTablet'             => array(
			'min' => 1,
			'max' => 6,
		),
		'plans.columnsPhone'              => array(
			'min' => 1,
			'max' => 6,
		),
		'plans.headingLevel'              => array(
			'min' => 2,
			'max' => 4,
		),
		'plans.highlightPlan'             => array(
			'min' => 0,
		),
		'catalogue-masthead.headingLevel' => array(
			'min' => 1,
			'max' => 3,
		),
		'learning-path.headingLevel'      => array(
			'min' => 2,
			'max' => 4,
		),
		'learning-path.plan'              => array(
			'min' => 0,
		),
		'persons:columns'                 => array(
			'min' => 1,
			'max' => 6,
		),
		'persons:columnsTablet'           => array(
			'min' => 1,
			'max' => 6,
		),
		'persons:columnsPhone'            => array(
			'min' => 1,
			'max' => 3,
		),
		'persons:groupHeadingLevel'       => array(
			'min' => 2,
			'max' => 6,
		),
		'persons:perPage'                 => array(
			'min' => 0,
			'max' => 500,
		),
		'persons:photoRadius'             => array(
			'min' => 0,
			'max' => 64,
		),
		'persons:photoBorderWidth'        => array(
			'min' => 0,
			'max' => 8,
		),
		'persons:summaryWords'            => array(
			'min' => 0,
			'max' => 200,
		),
		'person.headingLevel'             => array(
			'min' => 1,
			'max' => 6,
		),
		'course-points.columns'           => array(
			'min' => 1,
			'max' => 2,
		),
		'course-reviews.perPage'          => array(
			'min' => 1,
			'max' => 50,
		),
		'my-points.perPage'               => array(
			'min' => 1,
			'max' => 100,
		),
		'points-leaderboard.limit'        => array(
			'min' => 1,
			'max' => 50,
		),
	);

	public const MAX_POSTS = 500;

	public const MAX_ORGS = 200;

	public static function labels(): array {
		return array(
			'coursePost'            => __( 'Course', 'rooster-lms' ),
			'lessonPost'            => __( 'Lesson', 'rooster-lms' ),
			'quizPost'              => __( 'Quiz', 'rooster-lms' ),
			'orgId'                 => __( 'Organisation', 'rooster-lms' ),
			'apparentRoot'          => __( 'Apparent root', 'rooster-lms' ),
			'tab'                   => __( 'First tab', 'rooster-lms' ),
			'perPage'               => __( 'Items per page', 'rooster-lms' ),
			'columns'               => __( 'Columns', 'rooster-lms' ),
			'orderBy'               => _x( 'Order', 'sort position', 'rooster-lms' ),
			'show'                  => __( 'Show', 'rooster-lms' ),
			'showProgress'          => __( 'Show progress', 'rooster-lms' ),
			'showExcerpt'           => __( 'Show the excerpt', 'rooster-lms' ),
			'showInstructor'        => __( 'Show the principal instructor', 'rooster-lms' ),
			'showInstructors'       => __( 'Show the instructors', 'rooster-lms' ),
			'categoryTerm'          => __( 'Category', 'rooster-lms' ),
			'includeSubcategories'  => __( 'Include subcategories', 'rooster-lms' ),
			'showFilters'           => __( 'Show the category filters', 'rooster-lms' ),
			'showSort'              => __( 'Show the sort menu', 'rooster-lms' ),
			'headingLevel'          => __( 'Heading level', 'rooster-lms' ),
			'taxonomy'              => __( 'Categories of', 'rooster-lms' ),
			'parentTerm'            => __( 'Parent category', 'rooster-lms' ),
			'include'               => __( 'Only these categories', 'rooster-lms' ),
			'depth'                 => __( 'Depth', 'rooster-lms' ),
			'showCount'             => __( 'Show the counts', 'rooster-lms' ),
			'showImage'             => __( 'Show the images', 'rooster-lms' ),
			'showDescription'       => __( 'Show the descriptions', 'rooster-lms' ),
			'hideEmpty'             => __( 'Hide empty categories', 'rooster-lms' ),
			'showHome'              => __( 'Show the home link', 'rooster-lms' ),
			'showArchive'           => __( 'Show the course archive link', 'rooster-lms' ),
			'showCurrent'           => __( 'Show the current page', 'rooster-lms' ),
			'breadcrumbs.postId'    => __( 'Show the path to', 'rooster-lms' ),
			'events.applyOnChange' => __( 'Apply each choice at once (no Show button)', 'rooster-lms' ),
			'events.intro'          => __( 'Introduction under the heading', 'rooster-lms' ),
			'events.linkText'       => __( 'Link text under the introduction', 'rooster-lms' ),
			'events.linkUrl'        => __( 'Link address', 'rooster-lms' ),
			'events.imageId'        => __( 'Picture beside the heading', 'rooster-lms' ),
			'events.cardStyle'      => __( 'Card style', 'rooster-lms' ),
			'events.plain'          => __( 'Plain: the date, the title, how and how long, the price; the whole card the link', 'rooster-lms' ),
			'events.rows'           => __( 'Rows: the date, the title, the price, the action', 'rooster-lms' ),
			'events.accordion'      => __( 'Accordion', 'rooster-lms' ),
			'events.ctaText'        => __( 'The booking button’s words', 'rooster-lms' ),
			'events.cardFrame'      => __( 'Card frame', 'rooster-lms' ),
			'events.paper'          => __( 'Paper: a white card in a line, inverted under the pointer', 'rooster-lms' ),
			'events.row'            => __( 'Row: the date, the title over its teachers, price and places, the place, the action', 'rooster-lms' ),
			'events.joinDays'       => __( 'A course’s days in a row as one card (plain cards)', 'rooster-lms' ),
			'events.'               => __( 'As the card style draws it', 'rooster-lms' ),
			'persons.intro'         => __( 'Introduction beside the heading', 'rooster-lms' ),
			'persons.showCourses'   => __( 'Show how many courses each teaches', 'rooster-lms' ),
			'breadcrumbs.termId'    => __( 'Or the path to a term', 'rooster-lms' ),
			'breadcrumbs.taxonomy'  => __( 'Taxonomy of the term', 'rooster-lms' ),
			'homeLabel'             => __( 'Home link text (empty: “Home”)', 'rooster-lms' ),
			'homeUrl'               => __( 'Home link address (empty: the site’s home page)', 'rooster-lms' ),
			'singleCourseLink'      => __( 'Link straight to a single course', 'rooster-lms' ),
			'showLessonCount'       => __( 'Show the number of lessons', 'rooster-lms' ),
			'levelTargets'          => __( 'Level target pages', 'rooster-lms' ),
			'parentFromUrl'         => __( 'Subcategories of the category in the address', 'rooster-lms' ),
			'level'                 => __( 'Level', 'rooster-lms' ),
			'pageId'                => __( 'Page', 'rooster-lms' ),
			'enrolLabel'            => __( 'Enrol button text', 'rooster-lms' ),
			'startLabel'            => __( 'Start button text', 'rooster-lms' ),
			'continueLabel'         => __( 'Continue button text', 'rooster-lms' ),
			'label'                 => __( 'Button text', 'rooster-lms' ),
			'showLabel'             => __( 'Show the percentage', 'rooster-lms' ),
			'showTabs'              => __( 'Show the tabs', 'rooster-lms' ),
			'defaultTab'            => __( 'First tab', 'rooster-lms' ),
			'showMoreCourses'       => __( 'Show more courses of the category', 'rooster-lms' ),
			'moreCoursesCount'      => __( 'Number of courses', 'rooster-lms' ),
			'course-outline.numbered'          => __( 'Number the lessons through the course', 'rooster-lms' ),
			'course-outline.showDurations'     => __( 'Show each lesson’s length (“Free” on a preview)', 'rooster-lms' ),
			'course-outline.showIcons'         => __( 'Show each lesson’s icon (its kind, a lock, a check)', 'rooster-lms' ),
			'course-outline.showSectionCounts' => __( 'Show each section’s lessons and length', 'rooster-lms' ),
			'course-outline.openFirst'         => __( 'Sections open (-1: all, 0: none, else the first ones)', 'rooster-lms' ),
			'newest'                => __( 'Newest first', 'rooster-lms' ),
			'title'                 => __( 'Title', 'rooster-lms' ),
			'category'              => __( 'Category order', 'rooster-lms' ),
			'popularity'            => __( 'Most learners first', 'rooster-lms' ),
			'arranged'              => __( 'By category order', 'rooster-lms' ),
			'all'                   => __( 'All', 'rooster-lms' ),
			'enrolled'              => __( 'My courses only', 'rooster-lms' ),
			'related'               => __( 'Related to the current course', 'rooster-lms' ),
			'course'                => __( 'Courses', 'rooster-lms' ),
			'lesson'                => __( 'Lessons', 'rooster-lms' ),
			'in_progress'           => __( 'In progress', 'rooster-lms' ),
			'completed'             => __( 'Completed', 'rooster-lms' ),
			'field'                 => __( 'Show', 'rooster-lms' ),
			'placeholder'           => __( 'Placeholder', 'rooster-lms' ),
			'loginLabel'            => __( 'Log in text', 'rooster-lms' ),
			'registerLabel'         => __( 'Register text', 'rooster-lms' ),
			'myCoursesLabel'        => __( 'My courses text', 'rooster-lms' ),
			'myCoursesPage'         => __( 'My courses page', 'rooster-lms' ),
			'portalLabel'           => __( 'Organisation portal text', 'rooster-lms' ),
			'logoutLabel'           => __( 'Log out text', 'rooster-lms' ),
			'mode'                  => __( 'Display', 'rooster-lms' ),
			'suggestions'           => __( 'Suggest courses while typing', 'rooster-lms' ),
			'suggestionCount'       => __( 'Number of suggestions', 'rooster-lms' ),
			'resultsPage'           => __( 'Results page (a page with a course grid)', 'rooster-lms' ),
			'showButtonText'        => __( 'Show the text next to the button', 'rooster-lms' ),
			'buttonLabel'           => __( 'Button text', 'rooster-lms' ),
			'accountLabel'          => __( 'My account text', 'rooster-lms' ),
			'panelColor'            => __( 'Instructor panel colour', 'rooster-lms' ),
			'panelTextColor'        => __( 'Instructor panel text colour', 'rooster-lms' ),
			'accountPage'           => __( 'My account page', 'rooster-lms' ),
			'menu'                  => __( 'Menu', 'rooster-lms' ),
			'menuLabel'             => __( 'Name for screen readers', 'rooster-lms' ),
			'align'                 => __( 'Alignment', 'rooster-lms' ),
			'breakpoint'            => __( 'Show the menu button', 'rooster-lms' ),
			'mobileLayout'          => __( 'Menu button opens', 'rooster-lms' ),
			'opt:field'             => __( 'Search field', 'rooster-lms' ),
			'opt:icon'              => __( 'Round button', 'rooster-lms' ),
			'opt:list'              => __( 'Links', 'rooster-lms' ),
			'opt:start'             => __( 'Start', 'rooster-lms' ),
			'opt:center'            => __( 'Centre', 'rooster-lms' ),
			'opt:end'               => __( 'End', 'rooster-lms' ),
			'opt:stretch'           => __( 'Spread out', 'rooster-lms' ),
			'opt:mobile'            => __( 'On phones', 'rooster-lms' ),
			'opt:tablet'            => __( 'On tablets and phones', 'rooster-lms' ),
			'opt:none'              => __( 'Never', 'rooster-lms' ),
			'opt:dropdown'          => __( 'A dropdown panel', 'rooster-lms' ),
			'opt:offcanvas'         => __( 'A side panel', 'rooster-lms' ),
			'buttonBackground'      => __( 'Button colour', 'rooster-lms' ),
			'buttonColor'           => __( 'Icon colour', 'rooster-lms' ),
			'buttonHoverBackground' => __( 'Button colour on hover', 'rooster-lms' ),
			'buttonHoverColor'      => __( 'Icon colour on hover', 'rooster-lms' ),
			'buttonSize'            => __( 'Button size', 'rooster-lms' ),
			'buttonPadding'         => __( 'Space around the button', 'rooster-lms' ),
			'toggleAlign'           => __( 'Menu button position', 'rooster-lms' ),
			'tileStyle'             => __( 'Tile style', 'rooster-lms' ),
			'card'                  => __( 'Card', 'rooster-lms' ),
			'spotlight'             => __( 'Spotlight (picture, title, "more" link)', 'rooster-lms' ),
			'overlay'               => __( 'Picture with the text on it', 'rooster-lms' ),
			'moreLabel'             => __( '"More" link text', 'rooster-lms' ),
			'gridWidth'             => __( 'Width of the tiles\' grid', 'rooster-lms' ),
			'titleBackground'       => __( 'Title band colour', 'rooster-lms' ),
			'titleColor'            => __( 'Title colour', 'rooster-lms' ),
			'titlePadding'          => __( 'Title padding', 'rooster-lms' ),
			'linkColor'             => __( '"More" link colour', 'rooster-lms' ),
			'iconBackground'        => __( 'Arrow background', 'rooster-lms' ),
			'iconColor'             => __( 'Arrow colour', 'rooster-lms' ),
			'card_shadow'           => __( 'Tile shadow', 'rooster-lms' ),
			'labelColor'            => __( 'Text colour', 'rooster-lms' ),
			'label_typography'      => __( 'Text typography', 'rooster-lms' ),
			'itemColor'             => __( 'Link colour', 'rooster-lms' ),
			'itemHoverColor'        => __( 'Link colour on hover', 'rooster-lms' ),
			'itemActiveColor'       => __( 'Current page colour', 'rooster-lms' ),
			'item_typography'       => __( 'Link typography', 'rooster-lms' ),
			'itemGap'               => __( 'Space between links', 'rooster-lms' ),
			'dropdownBackground'    => __( 'Submenu background', 'rooster-lms' ),
			'dropdownColor'         => __( 'Submenu link colour', 'rooster-lms' ),
			'toggleColor'           => __( 'Menu button colour', 'rooster-lms' ),
			'toggleBackground'      => __( 'Menu button background', 'rooster-lms' ),
			'layout'                => __( 'Layout', 'rooster-lms' ),
			'grid'                  => __( 'Grid', 'rooster-lms' ),
			'carousel'              => __( 'Carousel', 'rooster-lms' ),
			'showSearch'            => __( 'Show a search field', 'rooster-lms' ),
			'filtersLayout'         => __( 'Filters', 'rooster-lms' ),
			'top'                   => __( 'Above the courses', 'rooster-lms' ),
			'side'                  => __( 'Beside the courses', 'rooster-lms' ),
			'course-grid.code'             => __( 'By course code', 'rooster-lms' ),
			'course-grid.showPager'        => __( 'Show the pages', 'rooster-lms' ),
			'course-grid.intro'            => __( 'Paragraph beside the heading', 'rooster-lms' ),
			'course-grid.filterGroups'     => __( 'Filter groups above the courses (Prospectus: the key, in this order)', 'rooster-lms' ),
			'course-grid.listDensity'      => __( 'List density', 'rooster-lms' ),
			'course-grid.detailed'         => __( 'Detailed', 'rooster-lms' ),
			'course-grid.compact'          => __( 'Compact', 'rooster-lms' ),
			'course-grid.showLessonGroups' => __( 'Show the lead course’s lesson groups', 'rooster-lms' ),
			'course-grid.kickerAccent'     => __( 'Kickers in the accent', 'rooster-lms' ),
			'course-grid.kickerLang'       => __( 'The kickers’ language (a language tag, where it is not the page’s)', 'rooster-lms' ),
			'course-grid.ends'             => __( 'The first and the last', 'rooster-lms' ),
			'course-grid.metaPlace'        => __( 'Lessons and length', 'rooster-lms' ),
			'course-grid.after'            => __( 'Under the title', 'rooster-lms' ),
			'course-grid.inline'           => __( 'On the title’s line', 'rooster-lms' ),
			'course-grid.showStart'        => __( 'Show «Start course» (off: the whole card is the link)', 'rooster-lms' ),
			'course-grid.cardFrame'        => __( 'Card frame', 'rooster-lms' ),
			'course-grid.ruled'            => __( 'A rule between the cards', 'rooster-lms' ),
			'course-grid.row'              => __( 'One course a line (kicker, title over its meta, price)', 'rooster-lms' ),
			'course-grid.showMetaLine'     => __( 'One line: lessons, length, delivery and price', 'rooster-lms' ),
			'course-grid.priceInFoot'      => __( 'Keep the price at the card’s foot (plain card)', 'rooster-lms' ),
			'course-grid.'                 => __( 'As the card style draws it', 'rooster-lms' ),
			'course-grid.leadCourse'       => __( 'The first course as the lead (Prospectus)', 'rooster-lms' ),
			'course-grid.sentence'         => __( 'In one sentence above the courses', 'rooster-lms' ),
			'course-grid.catalogueUrl'     => __( 'The catalogue’s address (the sentence without scripts; empty: the course archive)', 'rooster-lms' ),
			'course-grid.priceUpTo'        => __( 'A price choice «up to» (0: none)', 'rooster-lms' ),
			'course-grid.rowPicture'       => __( 'The course’s picture at the line’s start (one course a line)', 'rooster-lms' ),
			'course-grid.showTeachers'     => __( 'The teachers under the title (plain card)', 'rooster-lms' ),
			'course-grid.rowColumns'       => __( 'Delivery and length in columns of their own (one course a line)', 'rooster-lms' ),
			'course-grid.end'              => __( 'After the excerpt: the length and the certificate', 'rooster-lms' ),
			'course-grid.actionByAccess'   => __( 'The action by the course’s access: Start now, Buy now, Pre-order (plain card)', 'rooster-lms' ),
			'course-grid.plainCategory'    => __( 'The course’s category above it (plain card)', 'rooster-lms' ),
			'course-grid.plainCategoryFrom' => __( 'The category from this branch (a category’s slug or ID; empty: the main category)', 'rooster-lms' ),
			'sessionId'             => __( 'Session ID (0: the page lesson’s sessions)', 'rooster-lms' ),
			'experience'            => __( 'eRoom meetings', 'rooster-lms' ),
			'scope'                 => __( 'Sessions', 'rooster-lms' ),
			'count'                 => __( 'Number of sessions', 'rooster-lms' ),
			'live-session.session'  => __( 'One session (or the page lesson’s)', 'rooster-lms' ),
			'live-session.next'     => __( 'The viewer’s next live session', 'rooster-lms' ),
			'live-session.auto'     => __( 'eRoom’s join screen when open', 'rooster-lms' ),
			'live-session.eroom'    => __( 'Always eRoom’s join screen when open', 'rooster-lms' ),
			'live-session.rooster'  => __( 'The Rooster card', 'rooster-lms' ),
			'live-session.scope'        => __( 'Whose session', 'rooster-lms' ),
			'live-session.mine'         => __( 'The viewer’s', 'rooster-lms' ),
			'live-session.public'       => __( 'The next public one', 'rooster-lms' ),
			'live-session.presentation' => __( 'Shown as', 'rooster-lms' ),
			'live-session.card'         => __( 'A card', 'rooster-lms' ),
			'live-session.chip'         => __( 'A chip', 'rooster-lms' ),
			'live-sessions.mine'    => __( 'The viewer’s', 'rooster-lms' ),
			'live-sessions.course'  => __( 'A course’s', 'rooster-lms' ),
			'upcoming'              => __( 'Upcoming live sessions', 'rooster-lms' ),
			'live-sessions.series'  => __( 'The next lesson of a series', 'rooster-lms' ),
			'editions'              => __( 'Include its editions', 'rooster-lms' ),
			'showMaterials'         => __( 'Show the materials', 'rooster-lms' ),
			'live-sessions.org'     => __( 'An organisation’s', 'rooster-lms' ),
			'live-sessions.all'     => __( 'All the viewer may see', 'rooster-lms' ),
			'live-sessions.list'    => __( 'List', 'rooster-lms' ),
			'plans.columns'         => __( 'Columns (desktop)', 'rooster-lms' ),
			'columnsTablet'         => __( 'Columns (tablet)', 'rooster-lms' ),
			'columnsPhone'          => __( 'Columns (phone)', 'rooster-lms' ),
			'plans.kind'            => __( 'Plans for', 'rooster-lms' ),
			'plans.all'             => __( 'Organisations and individuals', 'rooster-lms' ),
			'plans.organisation'    => __( 'Organisations', 'rooster-lms' ),
			'plans.individual'      => __( 'Individuals', 'rooster-lms' ),
			'plans.plans'           => __( 'Only these plans (IDs, in order)', 'rooster-lms' ),
			'heading'               => __( 'Heading', 'rooster-lms' ),
			'showHeading'           => __( 'Show the heading', 'rooster-lms' ),
			'footnote'              => __( 'Footnote', 'rooster-lms' ),
			'showBadge'             => __( 'Show the badge', 'rooster-lms' ),
			'showSubtitle'          => __( 'Show the short line', 'rooster-lms' ),
			'showPrice'             => __( 'Show the price', 'rooster-lms' ),
			'showComparePrice'      => __( 'Show the earlier price of an offer', 'rooster-lms' ),
			'showPeriod'            => __( 'Show the billing period', 'rooster-lms' ),
			'showTaxNote'           => __( 'Show the tax note', 'rooster-lms' ),
			'showOfferEnds'         => __( 'Show when an offer ends', 'rooster-lms' ),
			'showSeats'             => __( 'Show the seats', 'rooster-lms' ),
			'showFeatures'          => __( 'Show the features', 'rooster-lms' ),
			'showCta'               => __( 'Show the button', 'rooster-lms' ),
			'showFootnote'          => __( 'Show the footnote', 'rooster-lms' ),
			'hideEndedOffers'       => __( 'Hide an offer once it ends', 'rooster-lms' ),
			'equalHeights'          => __( 'Equal card heights', 'rooster-lms' ),
			'plans.highlightPlan'   => __( 'Highlighted plan (ID; 0: the plans with a badge)', 'rooster-lms' ),
			'cardStyle'             => __( 'Card style', 'rooster-lms' ),
			'plans.bordered'        => __( 'Bordered', 'rooster-lms' ),
			'plans.shadow'          => __( 'Shadow', 'rooster-lms' ),
			'plans.flat'            => __( 'Flat', 'rooster-lms' ),
			'textAlign'             => __( 'Text alignment', 'rooster-lms' ),
			'plans.start'           => __( 'Start', 'rooster-lms' ),
			'plans.center'          => __( 'Centre', 'rooster-lms' ),
			'plans.end'             => __( 'End', 'rooster-lms' ),
			'showBadge'                    => __( 'Show the badge', 'rooster-lms' ),
			'showFeatured'                 => __( 'Show “Featured”', 'rooster-lms' ),
			'showLevel'                    => __( 'Show the level', 'rooster-lms' ),
			'showDurations'                => __( 'Show the durations', 'rooster-lms' ),
			'showRating'                   => __( 'Show the rating', 'rooster-lms' ),
			'showBadges'                   => __( 'Show badges', 'rooster-lms' ),
			'showWishlist'                 => __( 'Show the heart that saves a course', 'rooster-lms' ),
			'showLevels'                   => __( 'Show the level filter', 'rooster-lms' ),
			'course-grid.saved'            => __( 'The visitor’s saved courses', 'rooster-lms' ),
			'course-grid.featured'         => __( 'Featured first', 'rooster-lms' ),
			'course-grid.rating'           => __( 'Best rated', 'rooster-lms' ),
			'cardStyle'                    => __( 'Card style', 'rooster-lms' ),
			'course-grid.classic'          => __( 'Picture above the text', 'rooster-lms' ),
			'course-grid.overlay'          => __( 'Picture with the text on it', 'rooster-lms' ),
			'course-grid.feature'          => __( 'Picture beside the text, with a button', 'rooster-lms' ),
			'centerLastRow'                => __( 'Centre a last row that is not full', 'rooster-lms' ),
			'course-grid.oldest'           => __( 'Oldest first', 'rooster-lms' ),
			'course-grid.view'             => __( 'View', 'rooster-lms' ),
			'course-grid.list'             => __( 'List', 'rooster-lms' ),
			'course-grid.showViewSwitch'   => __( 'Let visitors switch between grid and list', 'rooster-lms' ),
			'course-grid.showCategory'     => __( 'Show the category above the title', 'rooster-lms' ),
			'course-grid.showSummary'      => __( 'Show a summary on hover', 'rooster-lms' ),
			'showEmpty'                    => __( 'Say so when there is no review yet', 'rooster-lms' ),
			'invite'                       => __( 'Invite the visitors who cannot review yet', 'rooster-lms' ),
			'showLearners'                 => __( 'Show the learners enrolled', 'rooster-lms' ),
			'showShare'                    => __( 'Show the share button', 'rooster-lms' ),
			'fallbackImage'                => __( 'Show the featured image when there is no video', 'rooster-lms' ),
			'imageSize'                    => __( 'Image size', 'rooster-lms' ),
			'course-intro.large'           => __( 'Large', 'rooster-lms' ),
			'course-intro.medium_large'    => __( 'Medium', 'rooster-lms' ),
			'course-intro.full'            => __( 'Full size', 'rooster-lms' ),
			'course-points.kind'           => __( 'List', 'rooster-lms' ),
			'course-points.learn'          => __( 'What you’ll learn', 'rooster-lms' ),
			'course-points.requirements'   => __( 'Requirements', 'rooster-lms' ),
			'course-points.audience'       => __( 'Who this course is for', 'rooster-lms' ),
			'course-points.includes'       => __( 'This course includes', 'rooster-lms' ),
			'course-text.kind'             => __( 'Text', 'rooster-lms' ),
			'course-text.about'            => __( 'About this course', 'rooster-lms' ),
			'course-text.notice'           => __( 'Notice', 'rooster-lms' ),
			'course-text.certificate_info' => __( 'Certificate', 'rooster-lms' ),
			'course-text.access_devices'   => __( 'Access on devices', 'rooster-lms' ),
			'showLocked'                   => __( 'Count the files kept for enrolled learners', 'rooster-lms' ),
			'faq.source'                   => __( 'Questions of', 'rooster-lms' ),
			'faq.course'                   => __( 'The course', 'rooster-lms' ),
			'faq.lesson'                   => __( 'The page’s lesson', 'rooster-lms' ),
			'faq.site'                     => __( 'The site', 'rooster-lms' ),
			'faq.group'                    => __( 'An FAQ group', 'rooster-lms' ),
			'faq.ids'                      => __( 'Chosen questions', 'rooster-lms' ),
			'faq.groupId'                  => __( 'FAQ group ID', 'rooster-lms' ),
			'faq.faqIds'                   => __( 'Question IDs, in order', 'rooster-lms' ),
			'faq.accordion'                => __( 'Accordion', 'rooster-lms' ),
			'faq.list'                     => __( 'List', 'rooster-lms' ),
			'faq.sectioned'                => __( 'Sections by group', 'rooster-lms' ),
			'openFirst'                    => __( 'Open the first question', 'rooster-lms' ),
			'course-reviews.all'           => __( 'Summary and reviews', 'rooster-lms' ),
			'course-reviews.summary'       => __( 'Summary only', 'rooster-lms' ),
			'course-reviews.list'          => __( 'Reviews only', 'rooster-lms' ),
			'course-reviews.perPage'       => __( 'Reviews per page', 'rooster-lms' ),
			'course-coming-soon.all'       => __( 'Message, date, countdown, price and waitlist', 'rooster-lms' ),
			'course-coming-soon.countdown' => __( 'Countdown only', 'rooster-lms' ),
			'course-coming-soon.message'   => __( 'Message only', 'rooster-lms' ),
			'course-coming-soon.waitlist'  => __( 'Waitlist button only', 'rooster-lms' ),
			'until'                        => __( 'Count down to (site time, YYYY-MM-DD HH:MM)', 'rooster-lms' ),
			'showHistory'                  => __( 'Show the history', 'rooster-lms' ),
			'my-points.perPage'            => __( 'Rows per page', 'rooster-lms' ),
			'points-leaderboard.limit'     => __( 'Learners', 'rooster-lms' ),
		) + self::persons_labels() + self::prospectus_labels() + self::continue_learning_labels();
	}

	public static function continue_learning_labels(): array {
		return array(
			'continue-learning.coursePost'   => __( 'Course (none: the one the learner opened last)', 'rooster-lms' ),
			'continue-learning.showProgress' => __( 'Show the progress line', 'rooster-lms' ),
			'showMyCourses'                  => __( 'Show the My courses link', 'rooster-lms' ),
			'certificate-preview.coursePost' => __( 'Course (none: the page’s course)', 'rooster-lms' ),
			'enrol-form.coursePost'          => __( 'Course chosen first (none: the page’s course, else the first of the list)', 'rooster-lms' ),
		);
	}

	public static function prospectus_labels(): array {
		return array(
			'catalogue-masthead.headingLevel' => __( 'Title heading level (1: the page’s main heading)', 'rooster-lms' ),
			'showLead'                        => __( 'Show the lead', 'rooster-lms' ),
			'showFacts'                       => __( 'Show the facts', 'rooster-lms' ),
			'catalogue-masthead.showImage'    => __( 'Show the photograph', 'rooster-lms' ),
			'learning-path.plan'              => __( 'Path (plan ID; 0: the first one-off plan for individuals with two or more courses)', 'rooster-lms' ),
			'learning-path.showImage'         => __( 'Show the photograph', 'rooster-lms' ),
			'showVerify'                      => __( 'Link the certificate check', 'rooster-lms' ),
		);
	}

	public static function persons_labels(): array {
		return array(
			'persons:source'               => __( 'Show the persons of', 'rooster-lms' ),
			'person-groups.source'         => __( 'Show the committees of', 'rooster-lms' ),
			'persons:committees'           => _x( 'Committees', 'persons', 'rooster-lms' ),
			'persons:orgs'                 => __( 'Organisations', 'rooster-lms' ),
			'persons:units'                => __( 'Units', 'rooster-lms' ),
			'persons:courses'              => __( 'Courses', 'rooster-lms' ),
			'persons:lessons'              => __( 'Lessons', 'rooster-lms' ),
			'persons:categories'           => __( 'Categories', 'rooster-lms' ),
			'persons:persons'              => __( 'Only these persons (in this order)', 'rooster-lms' ),
			'persons:committeeTypes'       => __( 'Committee types', 'rooster-lms' ),
			'persons:roles'                => __( 'Only these person roles', 'rooster-lms' ),
			'persons:specialities'         => __( 'Only these specialities', 'rooster-lms' ),
			'persons:subtree'              => __( 'Include subcategories and lower units', 'rooster-lms' ),
			'persons:includeCommittees'    => __( 'Also the members of their committees', 'rooster-lms' ),
			'persons:withCategories'       => __( 'Also the persons of their categories', 'rooster-lms' ),
			'persons:orderBy'              => __( 'Order of the persons', 'rooster-lms' ),
			'persons:groupBy'              => __( 'Group by', 'rooster-lms' ),
			'persons:groupHeadingLevel'    => __( 'Group heading level', 'rooster-lms' ),
			'persons:showFormer'           => __( 'Former members', 'rooster-lms' ),
			'persons:showCount'            => __( 'Show the number of persons', 'rooster-lms' ),
			'persons:perPage'              => __( 'Persons per page (0: all)', 'rooster-lms' ),
			'persons:layout'               => __( 'Layout', 'rooster-lms' ),
			'persons:columns'              => __( 'Columns (desktop)', 'rooster-lms' ),
			'persons:columnsTablet'        => __( 'Columns (tablet)', 'rooster-lms' ),
			'persons:columnsPhone'         => __( 'Columns (phone)', 'rooster-lms' ),
			'persons:gap'                  => __( 'Space between cards', 'rooster-lms' ),
			'persons:centerLastRow'        => __( 'Centre an odd last card', 'rooster-lms' ),
			'persons:cardLayout'           => __( 'Card layout', 'rooster-lms' ),
			'persons:stackBelow'           => __( 'Photo above the text on', 'rooster-lms' ),
			'persons:verticalAlign'        => __( 'Text beside the photo', 'rooster-lms' ),
			'persons:cardStyle'            => __( 'Card style', 'rooster-lms' ),
			'persons:textAlign'            => __( 'Text alignment', 'rooster-lms' ),
			'persons:equalHeights'         => __( 'Equal card heights', 'rooster-lms' ),
			'persons:photoShape'           => __( 'Photo shape', 'rooster-lms' ),
			'persons:photoSize'            => __( 'Photo size (s, m, l or 48–320 px)', 'rooster-lms' ),
			'persons:photoRatio'           => __( 'Photo proportions', 'rooster-lms' ),
			'persons:photoRadius'          => __( 'Rounded corners (px)', 'rooster-lms' ),
			'persons:photoBorderWidth'     => __( 'Photo border width (px)', 'rooster-lms' ),
			'persons:photoBorderStyle'     => __( 'Photo border style', 'rooster-lms' ),
			'persons:photoBorderColor'     => __( 'Photo border colour', 'rooster-lms' ),
			'persons:photoShadow'          => __( 'Photo shadow', 'rooster-lms' ),
			'persons:photoHover'           => __( 'Photo on hover', 'rooster-lms' ),
			'persons:placeholder'          => __( 'Without a photo', 'rooster-lms' ),
			'persons:imageSize'            => __( 'Image size (empty: automatic)', 'rooster-lms' ),
			'persons:linkPhoto'            => __( 'Link the photo to the page', 'rooster-lms' ),
			'persons:nameTag'              => __( 'Name tag', 'rooster-lms' ),
			'persons:showHonorific'        => __( 'Show the honorific', 'rooster-lms' ),
			'persons:showRole'             => __( 'Show the roles', 'rooster-lms' ),
			'persons:showHeadline'         => __( 'Show the headline', 'rooster-lms' ),
			'persons:showSummary'          => __( 'Show the summary', 'rooster-lms' ),
			'persons:showLinks'            => __( 'Show the links', 'rooster-lms' ),
			'persons:showSpecialities'     => __( 'Show the specialities', 'rooster-lms' ),
			'persons:showOrganisation'     => __( 'Show the organisation', 'rooster-lms' ),
			'persons:showCommittees'       => __( 'Show the committees', 'rooster-lms' ),
			'persons:committeesShown'      => __( 'Committees shown (0: all)', 'rooster-lms' ),
			'persons:committeesPlace'      => __( 'Where the committees show', 'rooster-lms' ),
			'persons:text'                 => __( 'Under the name', 'rooster-lms' ),
			'persons:photo'                => __( 'On the photo', 'rooster-lms' ),
			'persons:detailsOnHover'       => __( 'Headline and summary in a pop-over on hover', 'rooster-lms' ),
			'persons:summaryWords'         => __( 'Summary length in words (0: all)', 'rooster-lms' ),
			'persons:roleColor'            => __( 'Role colour', 'rooster-lms' ),
			'persons:readMoreText'         => __( '"Read more" text (empty: none)', 'rooster-lms' ),
			'persons:emptyText'            => __( 'Text when there is nobody to show', 'rooster-lms' ),
			'persons:linkToPage'           => __( 'Link the name to the person page', 'rooster-lms' ),
			'persons:heading'              => __( 'Heading', 'rooster-lms' ),
			'persons:showHeading'          => __( 'Show the heading', 'rooster-lms' ),
			'persons:headingLevel'         => __( 'Heading level', 'rooster-lms' ),
			'person-groups.headingLevel'   => __( 'Committee heading level', 'rooster-lms' ),
			'persons:committeeOrder'       => __( 'Order of the committees', 'rooster-lms' ),
			'persons:groupByOwner'         => __( 'One section per owner', 'rooster-lms' ),
			'persons:showCommitteeHeading' => __( 'Show the committee headings', 'rooster-lms' ),
			'persons:showDescription'      => __( 'Show the descriptions', 'rooster-lms' ),
			'persons:hideEmpty'            => __( 'Hide committees without members', 'rooster-lms' ),
			'persons:navigation'           => __( 'Links to the committees on top (3 or more)', 'rooster-lms' ),
			'persons:person'               => _x( 'Person', 'post type singular name', 'rooster-lms' ),
			'persons:view'                 => __( 'Display', 'rooster-lms' ),
			'persons:showPhoto'            => __( 'Show the photo', 'rooster-lms' ),
			'persons:showMemberships'      => __( 'Show the memberships', 'rooster-lms' ),
			'persons:showContributions'    => __( 'Show the courses', 'rooster-lms' ),
			'persons:showCv'               => __( 'Show the biography', 'rooster-lms' ),
			'persons:showFiles'            => __( 'Show the files', 'rooster-lms' ),
			'person.showFormer'            => __( 'Show former memberships', 'rooster-lms' ),
			'persons:context'              => __( 'This page (course, lesson, category, committee)', 'rooster-lms' ),
			'persons:targets'              => __( 'Organisations, units, courses, lessons or categories', 'rooster-lms' ),
			'persons:owners'               => __( 'Organisations, units, courses or categories', 'rooster-lms' ),
			'persons:all'                  => __( 'All', 'rooster-lms' ),
			'persons:manual'               => __( 'As arranged', 'rooster-lms' ),
			'persons:name'                 => __( 'Alphabetical', 'rooster-lms' ),
			'persons:role'                 => __( 'By role', 'rooster-lms' ),
			'persons:none'                 => __( 'None', 'rooster-lms' ),
			'persons:committee'            => _x( 'Committee', 'persons', 'rooster-lms' ),
			'persons:type'                 => __( 'Committee type', 'rooster-lms' ),
			'persons:owner'                => __( 'Organisation or owner', 'rooster-lms' ),
			'persons:no'                   => __( 'Hidden', 'rooster-lms' ),
			'persons:section'              => __( 'In their own section', 'rooster-lms' ),
			'persons:mixed'                => __( 'With the current members', 'rooster-lms' ),
			'persons:grid'                 => __( 'Grid', 'rooster-lms' ),
			'persons:list'                 => __( 'List', 'rooster-lms' ),
			'persons:compact'              => __( 'Compact', 'rooster-lms' ),
			'persons:carousel'             => __( 'Carousel (slides)', 'rooster-lms' ),
			'persons:lead'                 => __( 'Lead (the first person large)', 'rooster-lms' ),
			'persons:board'                => __( 'Roles without photos', 'rooster-lms' ),
			'persons:s'                    => __( 'Small', 'rooster-lms' ),
			'persons:m'                    => __( 'Medium', 'rooster-lms' ),
			'persons:l'                    => __( 'Large', 'rooster-lms' ),
			'persons:stacked'              => __( 'Photo above the text', 'rooster-lms' ),
			'persons:side'                 => __( 'Photo beside the text', 'rooster-lms' ),
			'persons:0'                    => __( 'Never', 'rooster-lms' ),
			'persons:768'                  => __( 'Phones (below 768 px)', 'rooster-lms' ),
			'persons:1024'                 => __( 'Tablets and phones (below 1024 px)', 'rooster-lms' ),
			'persons:top'                  => __( 'At the top', 'rooster-lms' ),
			'persons:center'               => __( 'Centre', 'rooster-lms' ),
			'persons:start'                => __( 'Start', 'rooster-lms' ),
			'persons:flat'                 => __( 'Flat', 'rooster-lms' ),
			'persons:bordered'             => __( 'Bordered', 'rooster-lms' ),
			'persons:shadow'               => __( 'Shadow', 'rooster-lms' ),
			'persons:circle'               => __( 'Circle', 'rooster-lms' ),
			'persons:rounded'              => __( 'Rounded', 'rooster-lms' ),
			'persons:square'               => __( 'Square', 'rooster-lms' ),
			'persons:1:1'                  => __( 'Square (1:1)', 'rooster-lms' ),
			'persons:4:5'                  => __( 'Portrait (4:5)', 'rooster-lms' ),
			'persons:3:4'                  => __( 'Portrait (3:4)', 'rooster-lms' ),
			'persons:original'             => __( 'As uploaded', 'rooster-lms' ),
			'persons:solid'                => __( 'Solid', 'rooster-lms' ),
			'persons:dashed'               => __( 'Dashed', 'rooster-lms' ),
			'persons:dotted'               => __( 'Dotted', 'rooster-lms' ),
			'persons:double'               => __( 'Double', 'rooster-lms' ),
			'persons:ring'                 => __( 'Ring', 'rooster-lms' ),
			'persons:soft'                 => __( 'Soft shadow', 'rooster-lms' ),
			'persons:lift'                 => __( 'Lift', 'rooster-lms' ),
			'persons:zoom'                 => __( 'Zoom', 'rooster-lms' ),
			'persons:initials'             => __( 'Initials', 'rooster-lms' ),
			'persons:silhouette'           => __( 'Silhouette', 'rooster-lms' ),
			'persons:auto'                 => __( 'Automatic (one below the heading)', 'rooster-lms' ),
			'persons:p'                    => __( 'Paragraph', 'rooster-lms' ),
			'persons:div'                  => __( 'Plain', 'rooster-lms' ),
			'persons:card'                 => __( 'Card', 'rooster-lms' ),
			'persons:profile'              => __( 'Full profile', 'rooster-lms' ),
			'persons:nameColor'            => __( 'Name colour', 'rooster-lms' ),
			'persons:name_typography'      => __( 'Name typography', 'rooster-lms' ),
			'persons:role_typography'      => __( 'Role typography', 'rooster-lms' ),
			'persons:text_typography'      => __( 'Text typography', 'rooster-lms' ),
			'persons:textColor'            => __( 'Text colour', 'rooster-lms' ),
			'persons:background'           => __( 'Background', 'rooster-lms' ),
			'persons:cardBackground'       => __( 'Card background', 'rooster-lms' ),
			'persons:cardPadding'          => __( 'Card padding', 'rooster-lms' ),
			'persons:cardRadius'           => __( 'Card corners', 'rooster-lms' ),
			'persons:gapRow'               => __( 'Space between rows', 'rooster-lms' ),
			'persons:gapColumn'            => __( 'Space between columns', 'rooster-lms' ),
			'persons:cardBorderWidth'      => __( 'Card border width', 'rooster-lms' ),
			'persons:cardBorderColor'      => __( 'Card border colour', 'rooster-lms' ),
			'persons:card_shadow'          => __( 'Card shadow', 'rooster-lms' ),
		);
	}

	public static function rules(): array {
		return array(
			'id'       => 'rooster_lms',
			'eicon'    => 'eicon-apps',
			'keywords' => array( 'rooster', 'lms' ),
			'labels'   => array( self::class, 'entries' ),
			'groups'   => array( 'persons' => Attributes::BLOCKS ),
			'describe' => array( self::class, 'describe' ),
			'sections' => array( self::class, 'sections' ),
			'sources'  => self::sources(),
			'max'      => self::MAX_POSTS,
			'strings'  => static fn(): array => array( 'note' => __( 'This widget has no settings: it shows what the viewer may see.', 'rooster-lms' ) ),
			'styles'   => array( self::class, 'styles' ),
			'scripts'  => '__return_empty_array',
			'style'    => static fn( string $block ): array => self::style_controls( 'block:' . self::short( $block ) ),
			'print'    => array( \RoosterLMS\UI\EarlyScripts::class, 'print_escaped' ),
			'json'     => static fn( string $block ): string => BlockRegistry::build_dir() . self::short( $block ) . '/block.json',
			'fallback' => static function ( string $block, array $attrs ): string {
				$class = BlockRegistry::BLOCKS[ self::short( $block ) ] ?? '';
				return '' === $class ? '' : (string) $class::render( $attrs );
			},
			'domain'   => 'rooster-lms',
		);
	}

	public static function short( string $block ): string {
		return str_starts_with( $block, 'rooster-lms/' ) ? substr( $block, strlen( 'rooster-lms/' ) ) : $block;
	}

	public static function entries(): array {
		$out = array();
		foreach ( array( self::labels(), self::OVERRIDES, self::kinds() ) as $map ) {
			foreach ( $map as $key => $entry ) {
				if ( ! isset( $out[ $key ] ) ) {
					$out[ $key ] = $entry;
					continue;
				}
				$have        = is_array( $out[ $key ] ) ? $out[ $key ] : array( 'label' => (string) $out[ $key ] );
				$out[ $key ] = array_merge( $have, is_array( $entry ) ? $entry : array( 'label' => (string) $entry ) );
			}
		}
		return $out;
	}

	private static function kinds(): array {
		$out = array();
		foreach ( self::POST_ATTRIBUTES as $key => $post_type ) {
			$out[ '*.' . $key ] = array(
				'source'    => 'post',
				'post_type' => $post_type,
			);
		}
		$out['*.orgId']        = array( 'source' => 'org' );
		$out['course-grid.filterGroups'] = array(
			'multiple' => true,
			'out'      => 'array',
			'options'  => \RoosterLMS\Display\CataloguePanel::titles(),
		);
		$out['course-grid.intro']        = array( 'type' => 'textarea' );
		$out['*.apparentRoot']           = array(
			'source'   => 'apparent_root',
			'sanitize' => static fn( $value ): string => \RoosterLMS\Orgs\ApparentRoot::format( \RoosterLMS\Orgs\ApparentRoot::parse( $value ) ),
		);
		foreach ( self::TERM_ATTRIBUTES as $key ) {
			$out[ '*.' . $key ] = array(
				'source'   => 'term',
				'multiple' => 'include' === $key,
			);
		}
		foreach ( self::REPEATER_ATTRIBUTES as $key ) {
			$out[ '*.' . $key ] = array(
				'type'   => 'repeater',
				'fields' => array(
					'pageId' => array(
						'source'    => 'post',
						'post_type' => 'page',
						'zero'      => __( 'None', 'rooster-lms' ),
					),
				),
			);
		}
		foreach ( self::PERSONS_ID_LISTS as $key => $spec ) {
			$out[ 'persons:' . $key ] = $spec + array( 'multiple' => true );
		}
		foreach ( array( 'photoBorderColor', 'roleColor' ) as $key ) {
			$out[ 'persons:' . $key ] = array(
				'type'     => 'color',
				'sanitize' => array( Attributes::class, 'color' ),
			);
		}
		$out['person.person'] = array( 'source' => 'person' );
		$out['events.intro']   = array( 'type' => 'textarea' );
		$out['events.imageId'] = array(
			'source' => 'image',
			'zero'   => __( 'None', 'rooster-lms' ),
		);
		$out['persons.intro']  = array( 'type' => 'textarea' );
		$out['breadcrumbs.postId']   = array( 'source' => 'item' );
		$out['breadcrumbs.termId']   = array( 'source' => 'any_term' );
		$out['breadcrumbs.taxonomy'] = array( 'source' => 'taxonomy' );
		return $out;
	}

	public static function describe( array $control, string $block, array $attributes ): array {
		static $labels = array();

		$short   = self::short( $block );
		$persons = in_array( $short, Attributes::BLOCKS, true );
		if ( 'term' === ( $control['source'] ?? '' ) && ! isset( $control['taxonomy'] ) ) {
			$control['taxonomy'] = 'lesson' === ( $attributes['taxonomy']['default'] ?? 'course' ) ? 'rooster_lesson_category' : 'rooster_course_category';
		}
		if ( 'select' === ( $control['type'] ?? '' ) && is_array( $control['options'] ?? null ) ) {
			$locale            = determine_locale();
			$labels[ $locale ] = $labels[ $locale ] ?? self::labels();
			$map               = $labels[ $locale ];
			foreach ( array_keys( $control['options'] ) as $value ) {
				$value = (string) $value;
				$label = $map[ $short . '.' . $value ] ?? ( $persons ? $map[ 'persons:' . $value ] ?? null : null );
				if ( null === $label && 'int' !== ( $control['cast'] ?? '' ) ) {
					$label = $map[ $value ] ?? null;
				}
				$control['options'][ $value ] = null !== $label ? (string) $label : $value;
			}
		}
		if ( $persons ) {
			$control = array_merge( $control, self::persons_place( $short, (string) $control['key'] ) );
		}
		return $control;
	}

	public static function sections( string $block ): array {
		$short = self::short( $block );
		if ( ! isset( self::PERSONS_SECTION_ORDER[ $short ] ) ) {
			return array( 'settings' => __( 'Settings', 'rooster-lms' ) );
		}
		$out = array();
		foreach ( array_unique( array_merge( self::PERSONS_SECTION_ORDER[ $short ], array_keys( self::PERSONS_SECTIONS ) ) ) as $section ) {
			$out[ $section ] = self::persons_section_label( $short, $section );
		}
		return $out;
	}

	public static function sources(): array {
		$persons = static fn( array $control ): ?array => PersonOptions::for( (string) ( $control['source'] ?? '' ), ! empty( $control['multiple'] ) );
		return array(
			'org'               => static function ( array $control ): ?array {
				$orgs = Options::orgs();
				if ( ! empty( $control['multiple'] ) && is_array( $orgs ) ) {
					unset( $orgs['0'] );
				}
				return $orgs;
			},
			'apparent_root'     => static fn(): array => Options::apparent_roots(),
			'menu'              => static fn(): array => NavMenu::options(),
			'person'            => $persons,
			'person_group'      => $persons,
			'person_group_type' => $persons,
			'person_role'       => $persons,
			'person_tag'        => $persons,
			'org_unit'          => $persons,
			'category'          => $persons,
			'item'              => static fn(): ?array => self::items(),
			'any_term'          => static fn(): ?array => self::any_terms(),
			'taxonomy'          => static fn(): array => self::taxonomies(),
			'image'             => static fn(): ?array => self::images(),
		);
	}

	private static function images(): ?array {
		$images = get_posts(
			array(
				'post_type'              => 'attachment',
				'post_status'            => 'inherit',
				'post_mime_type'         => 'image',
				'posts_per_page'         => self::MAX_POSTS + 1,
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		if ( count( $images ) > self::MAX_POSTS ) {
			return null;
		}
		$out = array();
		foreach ( $images as $image ) {
			$title                      = trim( wp_strip_all_tags( (string) $image->post_title ) );
			$out[ (string) $image->ID ] = '' !== $title ? $title : (string) wp_basename( (string) get_attached_file( (int) $image->ID ) );
		}
		return $out;
	}

	private static function items(): ?array {
		$types = array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) );
		$posts = get_posts(
			array(
				'post_type'              => array_values( $types ),
				'post_status'            => 'publish',
				'posts_per_page'         => self::MAX_POSTS + 1,
				'orderby'                => 'title',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'suppress_filters'       => false,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		if ( count( $posts ) > self::MAX_POSTS ) {
			return null;
		}
		$out = array( '0' => __( 'The page the block is on', 'rooster-lms' ) );
		foreach ( $posts as $post ) {
			$type  = get_post_type_object( $post->post_type );
			$title = wp_strip_all_tags( get_the_title( $post ) );

			/* translators: 1: a post's title, 2: its type (Page, Product, Course…). */
			$out[ (string) $post->ID ] = sprintf( __( '%1$s (%2$s)', 'rooster-lms' ), '' !== $title ? $title : '#' . $post->ID, null !== $type ? (string) $type->labels->singular_name : $post->post_type );
		}
		return $out;
	}

	private static function any_terms(): ?array {
		$taxonomies = array_values( array_filter( get_taxonomies( array( 'public' => true ) ), 'is_taxonomy_viewable' ) );
		$terms      = array() === $taxonomies ? array() : get_terms(
			array(
				'taxonomy'               => $taxonomies,
				'hide_empty'             => false,
				'number'                 => self::MAX_POSTS + 1,
				'orderby'                => 'name',
				'update_term_meta_cache' => false,
			)
		);
		if ( ! is_array( $terms ) ) {
			$terms = array();
		}
		if ( count( $terms ) > self::MAX_POSTS ) {
			return null;
		}
		$out = array( '0' => __( 'None', 'rooster-lms' ) );
		foreach ( $terms as $term ) {
			$taxonomy = get_taxonomy( $term->taxonomy );

			/* translators: 1: a term's name, 2: its taxonomy (Category, Product category…). */
			$out[ (string) $term->term_id ] = sprintf( __( '%1$s (%2$s)', 'rooster-lms' ), $term->name, false !== $taxonomy ? (string) $taxonomy->labels->singular_name : $term->taxonomy );
		}
		return $out;
	}

	private static function taxonomies(): array {
		$out = array( '' => __( 'The term\'s own', 'rooster-lms' ) );
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $taxonomy ) {
			if ( is_taxonomy_viewable( $taxonomy ) ) {
				$out[ $taxonomy->name ] = (string) $taxonomy->labels->singular_name;
			}
		}
		return $out;
	}

	public static function styles( string $block, array $handles ): array {
		$out = array_merge( array( \RoosterLMS\UI\Assets::UI_BASE ), $handles );
		if ( in_array( self::short( $block ), ElementorModule::TABLE_BLOCKS, true ) ) {
			$out[] = \RoosterLMS\UI\Assets::TABLE;
		}
		return array_values( array_unique( $out ) );
	}

	public static function persons_place( string $block, string $key ): array {
		$section = 'fields';
		foreach ( self::PERSONS_SECTIONS as $name => $keys ) {
			if ( in_array( $key, $keys, true ) ) {
				$section = $name;
				break;
			}
		}
		if ( 'person' === $block && in_array( $key, array( 'headingLevel' ), true ) ) {
			$section = 'source';
		} elseif ( 'person' === $block && 'showFormer' === $key ) {
			$section = 'profile';
		} elseif ( 'person' === $block && in_array( $key, array( 'cardLayout', 'cardStyle', 'textAlign' ), true ) ) {
			$section = 'layout';
		}
		$owners = 'person-groups' === $block ? 'owners' : 'targets';
		$zero   = array( 0, '0', '' );
		$when   = array(
			'committees'        => array( 'source' => 'committees' ),
			'orgs'              => array( 'source' => $owners ),
			'units'             => array( 'source' => $owners ),
			'courses'           => array( 'source' => $owners ),
			'lessons'           => array( 'source' => 'targets' ),
			'categories'        => array( 'source' => $owners ),
			'subtree'           => array( 'source' => $owners ),
			'includeCommittees' => array( 'source' => 'targets' ),
			'withCategories'    => array( 'source' => array( 'targets', 'context' ) ),
			'persons'           => array( 'source' => 'persons' ),
			'committeeTypes'    => 'persons' === $block ? array( 'source!' => 'persons' ) : null,
			'groupHeadingLevel' => array( 'groupBy!' => 'none' ),
			'stackBelow'        => array( 'cardLayout' => 'side' ),
			'verticalAlign'     => array( 'cardLayout' => 'side' ),
			'photoSize'         => array( 'photoShape!' => 'none' ),
			'photoRatio'        => array( 'photoShape!' => 'none' ),
			'photoRadius'       => array( 'photoShape' => 'rounded' ),
			'photoBorderWidth'  => array( 'photoShape!' => 'none' ),
			'photoBorderStyle'  => array(
				'photoShape!'       => 'none',
				'photoBorderWidth!' => $zero,
			),
			'photoBorderColor'  => array(
				'photoShape!'       => 'none',
				'photoBorderWidth!' => $zero,
			),
			'photoShadow'       => array( 'photoShape!' => 'none' ),
			'photoHover'        => array( 'photoShape!' => 'none' ),
			'placeholder'       => array( 'photoShape!' => 'none' ),
			'imageSize'         => array( 'photoShape!' => 'none' ),
			'linkPhoto'         => array( 'photoShape!' => 'none' ),
			'summaryWords'      => array( 'showSummary' => 'yes' ),
			'committeesShown'   => array( 'showCommittees' => 'yes' ),
			'committeesPlace'   => array( 'showCommittees' => 'yes' ),
			'heading'           => array( 'showHeading' => 'yes' ),
		)[ $key ] ?? null;
		if ( 'person' === $block ) {
			if ( 'profile' === $section ) {
				$when = array( 'view' => 'profile' );
			} elseif ( 'layout' === $section ) {
				$when = array( 'view' => 'card' );
			}
		}
		return null === $when ? array( 'section' => $section ) : array(
			'section'   => $section,
			'condition' => $when,
		);
	}

	public static function persons_section_label( string $block, string $section ): string {
		switch ( $section ) {
			case 'source':
				return 'person' === $block ? _x( 'Person', 'persons', 'rooster-lms' ) : ( 'person-groups' === $block ? __( 'Committees to show', 'rooster-lms' ) : __( 'Persons to show', 'rooster-lms' ) );
			case 'profile':
				return __( 'Profile sections', 'rooster-lms' );
			case 'groups':
				return 'person-groups' === $block ? __( 'Committees', 'rooster-lms' ) : __( 'Groups and pages', 'rooster-lms' );
			case 'filters':
				return __( 'Filters', 'rooster-lms' );
			case 'order':
				return __( 'Order of the persons', 'rooster-lms' );
			case 'layout':
				return 'person' === $block ? __( 'Card', 'rooster-lms' ) : __( 'Layout', 'rooster-lms' );
			case 'photo':
				return __( 'Photo', 'rooster-lms' );
			case 'heading':
				return __( 'Heading', 'rooster-lms' );
			default:
				return __( 'Fields', 'rooster-lms' );
		}
	}

	public static function widget_controls( string $kind ): array {
		$labels = self::labels();
		$text   = static fn( string $key, string $fallback = '' ): array => array(
			'key'     => $key,
			'type'    => 'text',
			'label'   => $labels[ $key ],
			'default' => $fallback,
		);
		switch ( $kind ) {
			case 'course-field':
				return array(
					array(
						'key'     => 'field',
						'type'    => 'select',
						'label'   => $labels['field'],
						'default' => 'title',
						'options' => CourseField::options(),
					),
					array(
						'key'       => 'course',
						'type'      => 'select2',
						'label'     => $labels['coursePost'],
						'default'   => '0',
						'source'    => 'post',
						'post_type' => 'rooster_course',
					),
				);
			case 'course-search':
				return array(
					self::select( 'mode', $labels['mode'], 'field', array( 'field', 'icon' ) ),
					$text( 'placeholder' ),
					array(
						'key'     => 'suggestions',
						'type'    => 'switcher',
						'label'   => $labels['suggestions'],
						'default' => 'yes',
					),
					array(
						'key'     => 'suggestionCount',
						'type'    => 'number',
						'label'   => $labels['suggestionCount'],
						'default' => 5,
						'min'     => 1,
						'max'     => 10,
					),
					array(
						'key'       => 'resultsPage',
						'type'      => 'select2',
						'label'     => $labels['resultsPage'],
						'default'   => '0',
						'source'    => 'post',
						'post_type' => 'page',
						'zero'      => __( 'None', 'rooster-lms' ),
					),
				);
			case 'account-links':
				$page = static fn( string $key ): array => array(
					'key'       => $key,
					'type'      => 'select2',
					'label'     => $labels[ $key ],
					'default'   => '0',
					'source'    => 'post',
					'post_type' => 'page',
				);
				return array(
					self::select( 'mode', $labels['mode'], 'list', array( 'list', 'icon' ) ),
					array(
						'key'     => 'showButtonText',
						'type'    => 'switcher',
						'label'   => $labels['showButtonText'],
						'default' => 'yes',
					),
					$text( 'buttonLabel' ),
					$text( 'loginLabel' ),
					$text( 'registerLabel' ),
					$text( 'myCoursesLabel' ),
					$page( 'myCoursesPage' ),
					$text( 'accountLabel' ),
					$page( 'accountPage' ),
					$text( 'portalLabel' ),
					$text( 'logoutLabel' ),
				);
			case 'menu':
				return array(
					array(
						'key'     => 'menu',
						'type'    => 'select2',
						'label'   => $labels['menu'],
						'default' => '0',
						'source'  => 'menu',
					),
					$text( 'menuLabel' ),
					self::select( 'align', $labels['align'], 'start', NavMenu::ALIGNS ),
					self::select( 'breakpoint', $labels['breakpoint'], 'mobile', NavMenu::BREAKPOINTS ),
					self::select( 'mobileLayout', $labels['mobileLayout'], 'dropdown', NavMenu::LAYOUTS ),
					self::select( 'toggleAlign', $labels['toggleAlign'], 'end', NavMenu::TOGGLE_ALIGNS ),
				);
		}
		return array();
	}

	private static function select( string $key, string $label, string $default_value, array $values ): array {
		$labels  = self::labels();
		$options = array();
		foreach ( $values as $value ) {
			$options[ $value ] = $labels[ 'opt:' . $value ] ?? $labels[ $value ] ?? $value;
		}
		return array(
			'key'     => $key,
			'type'    => 'select',
			'label'   => $label,
			'default' => $default_value,
			'options' => $options,
		);
	}

	public static function style_controls( string $kind ): array {
		$labels = self::labels();
		$color  = static fn( string $key, string $property, string $global_color = '' ): array => array_filter(
			array(
				'key'      => $key,
				'type'     => 'color',
				'label'    => $labels[ $key ],
				'property' => $property,
				'global'   => $global_color,
			)
		);
		$button = array(
			$color( 'buttonBackground', '--rl-icon-bg', 'globals/colors?id=primary' ),
			$color( 'buttonColor', '--rl-icon-fg' ),
			$color( 'buttonHoverBackground', '--rl-icon-hover-bg', 'globals/colors?id=accent' ),
			$color( 'buttonHoverColor', '--rl-icon-hover-fg' ),
			array(
				'key'        => 'buttonSize',
				'type'       => 'slider',
				'label'      => $labels['buttonSize'],
				'property'   => '--rl-icon-size',
				'min'        => 24,
				'max'        => 96,
				'responsive' => true,
			),
		);
		switch ( $kind ) {
			case 'block:persons':
			case 'block:person-groups':
			case 'block:person':
				return array(
					array(
						'key'      => 'personsTextColor',
						'type'     => 'color',
						'label'    => $labels['persons:textColor'],
						'property' => 'color',
					),
					array(
						'key'      => 'personsBackground',
						'type'     => 'color',
						'label'    => $labels['persons:background'],
						'property' => 'background-color',
					),
					array(
						'key'      => 'nameColor',
						'type'     => 'color',
						'label'    => $labels['persons:nameColor'],
						'property' => '--rl-persons-name-color',
					),
					array(
						'key'      => 'name_typography',
						'type'     => 'typography',
						'label'    => $labels['persons:name_typography'],
						'selector' => '.rooster-lms-persons__name, .rooster-lms-person-profile__name',
					),
					array(
						'key'      => 'role_typography',
						'type'     => 'typography',
						'label'    => $labels['persons:role_typography'],
						'selector' => '.rooster-lms-persons__role',
					),
					array(
						'key'      => 'text_typography',
						'type'     => 'typography',
						'label'    => $labels['persons:text_typography'],
						'selector' => '.rooster-lms-persons__body, .rooster-lms-person-profile',
					),
					array(
						'key'      => 'cardBackground',
						'type'     => 'color',
						'label'    => $labels['persons:cardBackground'],
						'property' => '--rl-persons-card-bg',
					),
					array(
						'key'      => 'cardPadding',
						'type'     => 'dimensions',
						'label'    => $labels['persons:cardPadding'],
						'property' => '--rl-persons-card-pad',
					),
					array(
						'key'        => 'gapRow',
						'type'       => 'slider',
						'label'      => $labels['persons:gapRow'],
						'property'   => '--rl-persons-gap-row',
						'min'        => 0,
						'max'        => 120,
						'responsive' => true,
					),
					array(
						'key'        => 'gapColumn',
						'type'       => 'slider',
						'label'      => $labels['persons:gapColumn'],
						'property'   => '--rl-persons-gap-col',
						'min'        => 0,
						'max'        => 120,
						'responsive' => true,
					),
					array(
						'key'      => 'cardRadius',
						'type'     => 'slider',
						'label'    => $labels['persons:cardRadius'],
						'property' => '--rl-persons-card-radius',
						'min'      => 0,
						'max'      => 48,
					),
					array(
						'key'      => 'cardBorderWidth',
						'type'     => 'slider',
						'label'    => $labels['persons:cardBorderWidth'],
						'property' => '--rl-persons-card-border-width',
						'min'      => 0,
						'max'      => 8,
					),
					array(
						'key'      => 'cardBorderColor',
						'type'     => 'color',
						'label'    => $labels['persons:cardBorderColor'],
						'property' => '--rl-persons-card-border-color',
					),
					array(
						'key'      => 'card_shadow',
						'type'     => 'box-shadow',
						'label'    => $labels['persons:card_shadow'],
						'selector' => '.rooster-lms-persons__card',
					),
				);
			case 'course-search':
				return $button;
			case 'block:category-grid':
				return array(
					array(
						'key'        => 'gridWidth',
						'type'       => 'slider',
						'label'      => $labels['gridWidth'],
						'property'   => '--rl-cat-width',
						'min'        => 100,
						'max'        => 1600,
						'percent'    => true,
						'responsive' => true,
					),
					$color( 'titleBackground', '--rl-cat-title-bg' ),
					$color( 'titleColor', '--rl-cat-title-fg' ),
					array(
						'key'      => 'titlePadding',
						'type'     => 'dimensions',
						'label'    => $labels['titlePadding'],
						'property' => '--rl-cat-title-pad',
					),
					$color( 'linkColor', '--rl-cat-more-fg' ),
					$color( 'iconBackground', '--rl-cat-arrow-bg', 'globals/colors?id=accent' ),
					$color( 'iconColor', '--rl-cat-arrow-fg' ),
					array(
						'key'      => 'card_shadow',
						'type'     => 'box-shadow',
						'label'    => $labels['card_shadow'],
						'selector' => '.rooster-lms-category-tile',
					),
				);
			case 'account-links':
				return array_merge(
					$button,
					array(
						array(
							'key'      => 'buttonPadding',
							'type'     => 'dimensions',
							'label'    => $labels['buttonPadding'],
							'property' => '--rl-account-pad',
						),
						$color( 'labelColor', '--rl-account-label' ),
						$color( 'panelColor', '--rl-account-accent' ),
						$color( 'panelTextColor', '--rl-account-accent-fg' ),
						array(
							'key'      => 'label_typography',
							'type'     => 'typography',
							'label'    => $labels['label_typography'],
							'selector' => '.rooster-lms-account__label',
						),
					)
				);
			case 'menu':
				return array(
					$color( 'itemColor', '--rl-menu-color', 'globals/colors?id=text' ),
					$color( 'itemHoverColor', '--rl-menu-hover', 'globals/colors?id=accent' ),
					$color( 'itemActiveColor', '--rl-menu-active' ),
					array(
						'key'      => 'item_typography',
						'type'     => 'typography',
						'label'    => $labels['item_typography'],
						'selector' => '.rooster-lms-menu__link',
					),
					array(
						'key'        => 'itemGap',
						'type'       => 'slider',
						'label'      => $labels['itemGap'],
						'property'   => '--rl-menu-gap',
						'min'        => 0,
						'max'        => 80,
						'responsive' => true,
					),
					$color( 'dropdownBackground', '--rl-menu-sub-bg' ),
					$color( 'dropdownColor', '--rl-menu-sub-color' ),
					$color( 'toggleColor', '--rl-menu-toggle-color' ),
					$color( 'toggleBackground', '--rl-menu-toggle-bg' ),
				);
		}
		return array();
	}
}
