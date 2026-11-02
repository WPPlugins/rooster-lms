<?php

namespace RoosterLMS\Import;

use RoosterLMS\Points\PointsEvent;
use RoosterLMS\I18n\Format;

defined( 'ABSPATH' ) || exit;

final class PreviewLabels {

	private static ?array $steps = null;

	private static ?array $counts = null;

	private static ?array $details = null;

	public static function step( string $key ): string {
		return self::steps()[ $key ] ?? self::fallback( $key );
	}

	public static function count( string $key ): string {
		return self::known_count( $key ) ?? self::fallback( $key );
	}

	public static function detail( string $key ): string {
		return self::details()[ $key ] ?? self::known_count( $key ) ?? self::fallback( $key );
	}

	public static function has_step( string $key ): bool {
		return isset( self::steps()[ $key ] );
	}

	public static function has_count( string $key ): bool {
		return null !== self::known_count( $key );
	}

	public static function pair( string $label, string $value ): string {
		/* translators: 1: what is counted (for example "Created"), 2: its number or value. */
		return sprintf( _x( '%1$s: %2$s', 'label and value', 'rooster-lms' ), $label, $value );
	}

	public static function pairs( array $breakdown ): string {
		$out = array();
		foreach ( $breakdown as $key => $value ) {
			$out[] = self::pair( self::count( (string) $key ), Format::number( (int) $value ) );
		}
		return implode( ', ', $out );
	}

	public static function total( string $key ): string {
		$parts = explode( '.', $key, 2 );
		if ( 2 === count( $parts ) && self::has_step( $parts[0] ) ) {
			return self::step( $parts[0] ) . ' › ' . self::count( $parts[1] );
		}
		return self::count( $key );
	}

	public static function fallback( string $key ): string {
		$label = trim( str_replace( array( '_', ':' ), ' ', $key ) );
		return '' === $label ? '?' : $label;
	}

	public static function reset(): void {
		self::$steps   = null;
		self::$counts  = null;
		self::$details = null;
	}

	private static function known_count( string $key ): ?string {
		$map = self::counts();
		if ( isset( $map[ $key ] ) ) {
			return $map[ $key ];
		}
		if ( str_starts_with( $key, 'skipped_' ) ) {
			/* translators: %s: why rows were skipped (for example "No course"). */
			return sprintf( __( 'Skipped: %s', 'rooster-lms' ), self::reason( substr( $key, 8 ) ) );
		}
		if ( str_starts_with( $key, 'archive_' ) ) {
			/* translators: %s: why the rows go to the archive (for example "Not completed"). */
			return sprintf( __( 'Archived: %s', 'rooster-lms' ), self::reason( substr( $key, 8 ) ) );
		}
		if ( str_starts_with( $key, 'event_' ) ) {
			$event = PointsEvent::from_slug( substr( $key, 6 ) );
			if ( null !== $event ) {
				/* translators: %s: a points event (for example "Course completed"). */
				return sprintf( __( 'Points event: %s', 'rooster-lms' ), $event->label() );
			}
		}
		if ( str_starts_with( $key, 'status_' ) ) {
			/* translators: %s: the status in the source (a code). */
			return sprintf( __( 'Status in the source: %s', 'rooster-lms' ), substr( $key, 7 ) );
		}
		if ( str_starts_with( $key, 'customer_' ) ) {
			/* translators: %s: why the customer has no account (for example "No e-mail"). */
			return sprintf( __( 'Customer: %s', 'rooster-lms' ), self::count( substr( $key, 9 ) ) );
		}
		if ( str_starts_with( $key, 'posts:' ) ) {
			$parts  = explode( ':', $key );
			$status = get_post_status_object( (string) ( $parts[2] ?? '' ) );
			/* translators: 1: a post type (a code), 2: a post status. */
			return sprintf( __( 'Posts (%1$s, %2$s)', 'rooster-lms' ), (string) ( $parts[1] ?? '' ), null !== $status && is_string( $status->label ) ? $status->label : (string) ( $parts[2] ?? '' ) );
		}
		return null;
	}

	private static function reason( string $reason ): string {
		return match ( $reason ) {
			'spam'           => __( 'Spam', 'rooster-lms' ),
			'no_unit'        => __( 'No lesson', 'rooster-lms' ),
			'no_course'      => __( 'No course', 'rooster-lms' ),
			'no_account'     => __( 'No account', 'rooster-lms' ),
			'trash'          => __( 'In the bin', 'rooster-lms' ),
			'no_mark'        => __( 'No rating', 'rooster-lms' ),
			'status'         => __( 'Status', 'rooster-lms' ),
			'no_periods'     => __( 'No dates', 'rooster-lms' ),
			'override'       => __( 'Skipped by your choice', 'rooster-lms' ),
			'tag'            => __( 'Tag', 'rooster-lms' ),
			'course_missing' => __( 'Course missing', 'rooster-lms' ),
			'bad_code'       => __( 'Invalid code', 'rooster-lms' ),
			'not_completed'  => __( 'Not completed', 'rooster-lms' ),
			'code_taken'     => __( 'Code already used', 'rooster-lms' ),
			default          => self::count( $reason ),
		};
	}

	private static function steps(): array {
		if ( null !== self::$steps ) {
			return self::$steps;
		}
		self::$steps = array(
			'account_page'          => __( 'My account page', 'rooster-lms' ),
			'admission_flows'       => __( 'Admission flows', 'rooster-lms' ),
			'amelia_bookings'       => __( 'Amelia bookings', 'rooster-lms' ),
			'amelia_courses'        => __( 'Amelia events as courses', 'rooster-lms' ),
			'amelia_shortcodes'     => __( 'Amelia blocks in pages', 'rooster-lms' ),
			'amelia_tags'           => __( 'Amelia tags', 'rooster-lms' ),
			'amelia_users'          => __( 'Amelia customers', 'rooster-lms' ),
			'announcements'         => __( 'Announcements', 'rooster-lms' ),
			'assignments'           => _x( 'Assignments', 'homework', 'rooster-lms' ),
			'attempts'              => __( 'Quiz attempts', 'rooster-lms' ),
			'audiences'             => __( 'Audiences', 'rooster-lms' ),
			'badges'                => __( 'Course badges', 'rooster-lms' ),
			'catalogue'             => __( 'Organisation catalogues', 'rooster-lms' ),
			'categories'            => __( 'Categories', 'rooster-lms' ),
			'certificate_codes'     => __( 'Certificate codes', 'rooster-lms' ),
			'certificate_templates' => __( 'Certificate templates', 'rooster-lms' ),
			'certificates'          => __( 'Certificates', 'rooster-lms' ),
			'content'               => __( 'Page content', 'rooster-lms' ),
			'course_content'        => __( 'Course texts and files', 'rooster-lms' ),
			'courses'               => __( 'Courses', 'rooster-lms' ),
			'curriculum'            => __( 'Curriculum', 'rooster-lms' ),
			'discussions'           => __( 'Discussions', 'rooster-lms' ),
			'elementor'             => __( 'Elementor pages', 'rooster-lms' ),
			'masterstudy_pages'     => __( 'Category grids and the courses page', 'rooster-lms' ),
			'email_history'         => __( 'E-mail history', 'rooster-lms' ),
			'email_templates'       => __( 'E-mail templates', 'rooster-lms' ),
			'eroom_content'         => __( 'eRoom blocks in pages', 'rooster-lms' ),
			'eroom_meetings'        => __( 'eRoom meetings', 'rooster-lms' ),
			'eroom_products'        => __( 'eRoom products', 'rooster-lms' ),
			'faq'                   => __( 'FAQ', 'rooster-lms' ),
			'finalise'              => __( 'Finishing', 'rooster-lms' ),
			'grade_scales'          => __( 'Grade scales', 'rooster-lms' ),
			'grants'                => __( 'Course access', 'rooster-lms' ),
			'groups'                => __( 'Groups', 'rooster-lms' ),
			'instructor_profiles'   => __( 'Instructor profiles', 'rooster-lms' ),
			'job_roles'             => __( 'Job roles', 'rooster-lms' ),
			'lesson_media'          => __( 'Lesson media', 'rooster-lms' ),
			'lessons'               => __( 'Lessons', 'rooster-lms' ),
			'levels'                => __( 'Course levels', 'rooster-lms' ),
			'live_sessions'         => __( 'Live sessions', 'rooster-lms' ),
			'members'               => __( 'Members', 'rooster-lms' ),
			'messages'              => __( 'Messages', 'rooster-lms' ),
			'orders_archive'        => __( 'Orders archive', 'rooster-lms' ),
			'orgs'                  => __( 'Organisations', 'rooster-lms' ),
			'packages'              => __( 'SCORM packages', 'rooster-lms' ),
			'person_committees'     => __( 'Committees', 'rooster-lms' ),
			'persons'               => __( 'Persons', 'rooster-lms' ),
			'plans'                 => __( 'Plans', 'rooster-lms' ),
			'points'                => _x( 'Points', 'gamification', 'rooster-lms' ),
			'prerequisites'         => __( 'Prerequisites', 'rooster-lms' ),
			'pro_subscriptions'     => __( 'Subscriptions', 'rooster-lms' ),
			'progress'              => __( 'Progress', 'rooster-lms' ),
			'question_bank'         => __( 'Question bank', 'rooster-lms' ),
			'quizzes'               => __( 'Quizzes', 'rooster-lms' ),
			'rakuten_feed'          => __( 'Rakuten feed', 'rooster-lms' ),
			'reviews'               => __( 'Reviews', 'rooster-lms' ),
			'sales'                 => __( 'Sales', 'rooster-lms' ),
			'scorm_runtime'         => __( 'SCORM learner data', 'rooster-lms' ),
			'settings'              => __( 'Settings', 'rooster-lms' ),
			'snapshot'              => __( 'Source snapshot', 'rooster-lms' ),
			'submissions'           => __( 'Assignment submissions', 'rooster-lms' ),
			'tags'                  => __( 'Tags', 'rooster-lms' ),
			'templates'             => __( 'Access templates', 'rooster-lms' ),
			'udemy'                 => __( 'Udemy course links', 'rooster-lms' ),
			'udemy_courses'         => __( 'Udemy courses', 'rooster-lms' ),
			'waitlist'              => __( 'Waiting list', 'rooster-lms' ),
			'wishlist'              => __( 'Wishlist', 'rooster-lms' ),
		);
		return self::$steps;
	}

	private static function counts(): array {
		if ( null !== self::$counts ) {
			return self::$counts;
		}
		self::$counts = array(
			'access_days'               => __( 'Courses with an access period', 'rooster-lms' ),
			'already'                   => __( 'Already imported', 'rooster-lms' ),
			'ambiguous'                 => __( 'Names matching several accounts', 'rooster-lms' ),
			'answers'                   => __( 'Quiz answers', 'rooster-lms' ),
			'answers_skipped'           => __( 'Answers of questions not imported', 'rooster-lms' ),
			'applications'              => __( 'Applications', 'rooster-lms' ),
			'apply'                     => __( 'Prerequisites applied', 'rooster-lms' ),
			'approved'                  => __( 'Approved', 'rooster-lms' ),
			'assets_missing'            => __( 'Missing package files', 'rooster-lms' ),
			'assignments'               => _x( 'Assignments', 'homework', 'rooster-lms' ),
			'attempts'                  => __( 'Quiz attempts', 'rooster-lms' ),
			'attempts_archive'          => __( 'Attempts kept in the archive', 'rooster-lms' ),
			'attempts_importable'       => __( 'Attempts to import', 'rooster-lms' ),
			'audio'                     => __( 'Audio lessons', 'rooster-lms' ),
			'awaiting_api'              => __( 'SCORM learner records', 'rooster-lms' ),
			'bands'                     => __( 'Grade bands', 'rooster-lms' ),
			'bank_questions'            => __( 'Questions in banks', 'rooster-lms' ),
			'bank_questions_created'    => __( 'Questions written to banks', 'rooster-lms' ),
			'bank_questions_refused'    => __( 'Bank questions not imported (see the findings)', 'rooster-lms' ),
			'banks'                     => __( 'Question banks', 'rooster-lms' ),
			'below_100'                 => __( 'Prerequisites below 100%', 'rooster-lms' ),
			'blocks'                    => __( 'Blocks', 'rooster-lms' ),
			'bookings'                  => __( 'Bookings', 'rooster-lms' ),
			'builtin'                   => __( 'Built-in', 'rooster-lms' ),
			'builtin_source_off'        => __( 'Built-in, off in the source', 'rooster-lms' ),
			'buyers'                    => __( 'Buyers', 'rooster-lms' ),
			'categories'                => __( 'Categories', 'rooster-lms' ),
			'changed_since_import'      => __( 'Changed since the import', 'rooster-lms' ),
			'changes'                   => __( 'Settings that change', 'rooster-lms' ),
			'client_error'              => __( 'Provider error', 'rooster-lms' ),
			'codes'                     => __( 'Certificate codes', 'rooster-lms' ),
			'coming_soon'               => __( 'Coming-soon courses', 'rooster-lms' ),
			'completed'                 => __( 'Completed', 'rooster-lms' ),
			'conversations'             => __( 'Conversations', 'rooster-lms' ),
			'convert'                   => __( 'Converted from eRoom', 'rooster-lms' ),
			'course'                    => __( 'In a course', 'rooster-lms' ),
			'course_groups'             => __( 'Courses with FAQ', 'rooster-lms' ),
			'course_intros'             => __( 'Course intro videos', 'rooster-lms' ),
			'course_not_imported'       => __( 'Course not imported', 'rooster-lms' ),
			'course_offers'             => __( 'Course offers', 'rooster-lms' ),
			'courses'                   => __( 'Courses', 'rooster-lms' ),
			'courses_assets_missing'    => __( 'Courses with missing files', 'rooster-lms' ),
			'create'                    => __( 'Created', 'rooster-lms' ),
			'customers'                 => __( 'Customers', 'rooster-lms' ),
			'decoded'                   => __( 'Greek entities decoded', 'rooster-lms' ),
			'default'                   => __( 'Default scale', 'rooster-lms' ),
			'deleted_user'              => __( 'Deleted accounts', 'rooster-lms' ),
			'dropped'                   => __( 'Dropped widgets', 'rooster-lms' ),
			'durations'                 => __( 'Durations', 'rooster-lms' ),
			'elementor'                 => __( 'Elementor pages', 'rooster-lms' ),
			'email'                     => __( 'Matched by e-mail', 'rooster-lms' ),
			'email_matches'             => __( 'E-mail matches', 'rooster-lms' ),
			'email_taken'               => __( 'E-mail used by another account', 'rooster-lms' ),
			'empty_sections'            => __( 'Empty sections', 'rooster-lms' ),
			'empty_type'                => __( 'No lesson type', 'rooster-lms' ),
			'encoded'                   => __( 'Encoded blocks', 'rooster-lms' ),
			'enterprise_zero'           => __( 'Without an organisation', 'rooster-lms' ),
			'entries'                   => __( 'Entries', 'rooster-lms' ),
			'event_skipped'             => __( 'Event skipped', 'rooster-lms' ),
			'events'                    => __( 'Events', 'rooster-lms' ),
			'excerpts'                  => __( 'Excerpts', 'rooster-lms' ),
			'existing'                  => __( 'Existing', 'rooster-lms' ),
			'external'                  => __( 'Linked to an account', 'rooster-lms' ),
			'faqs'                      => __( 'FAQ items', 'rooster-lms' ),
			'files'                     => __( 'Files', 'rooster-lms' ),
			'flows'                     => __( 'Admission flows', 'rooster-lms' ),
			'folder_missing'            => __( 'Missing folders', 'rooster-lms' ),
			'folders'                   => __( 'Package folders', 'rooster-lms' ),
			'former'                    => __( 'Former enrolments (history without an enrolment)', 'rooster-lms' ),
			'former_course_missing'     => __( 'Former enrolments of courses not imported', 'rooster-lms' ),
			'former_deleted_user'       => __( 'Former enrolments of deleted accounts', 'rooster-lms' ),
			'former_enrolment'          => __( 'Ended enrolments created', 'rooster-lms' ),
			'former_kept'               => __( 'Former enrolments on existing enrolments', 'rooster-lms' ),
			'former_placeholder'        => __( 'Former enrolments of placeholder accounts', 'rooster-lms' ),
			'former_progress'           => __( 'Progress of ended enrolments', 'rooster-lms' ),
			'former_unchanged'          => __( 'Former enrolments unchanged', 'rooster-lms' ),
			'former_users'              => __( 'Learners with former enrolments', 'rooster-lms' ),
			'gone'                      => __( 'Meeting deleted', 'rooster-lms' ),
			'grants'                    => __( 'Course access grants', 'rooster-lms' ),
			'grids'                     => __( 'Grids', 'rooster-lms' ),
			'courses_page'              => __( 'Courses page', 'rooster-lms' ),
			'group'                     => __( 'In a group', 'rooster-lms' ),
			'guests'                    => __( 'Guest buyers', 'rooster-lms' ),
			'has_block'                 => __( 'Already with the account block', 'rooster-lms' ),
			'hide'                      => __( 'Hidden', 'rooster-lms' ),
			'hotel_missing'             => __( 'Organisation missing', 'rooster-lms' ),
			'import'                    => __( 'To import', 'rooster-lms' ),
			'imported'                  => __( 'Imported', 'rooster-lms' ),
			'in_person'                 => __( 'In person', 'rooster-lms' ),
			'in_progress'               => __( 'In progress', 'rooster-lms' ),
			'instalments'               => __( 'Sold in instalments', 'rooster-lms' ),
			'instances'                 => __( 'Organisation copies', 'rooster-lms' ),
			'instructors'               => __( 'Instructors', 'rooster-lms' ),
			'items'                     => __( 'Curriculum items', 'rooster-lms' ),
			'kept'                      => __( 'Kept', 'rooster-lms' ),
			'language_without_quiz'     => __( 'Languages without the quiz', 'rooster-lms' ),
			'learners'                  => __( 'Learners', 'rooster-lms' ),
			'learners_locked'           => __( 'Learners locked by prerequisites', 'rooster-lms' ),
			'legacy_curricula'          => __( 'Old-style curricula', 'rooster-lms' ),
			'lesson_items'              => __( 'Package lessons', 'rooster-lms' ),
			'lesson_offers'             => __( 'Lesson offers', 'rooster-lms' ),
			'lessons'                   => __( 'Lessons', 'rooster-lms' ),
			'lessons_deleted_user'      => __( 'Lesson completions of deleted accounts', 'rooster-lms' ),
			'lessons_fallback'          => __( 'Packages read as one lesson', 'rooster-lms' ),
			'lessons_mismatch'          => __( 'Languages with different lessons', 'rooster-lms' ),
			'lessons_no_date'           => __( 'Lesson completions without a date', 'rooster-lms' ),
			'lessons_no_enrolment'      => __( 'Lesson completions without an enrolment', 'rooster-lms' ),
			'lessons_not_placed'        => __( 'Lesson completions of lessons not in the course', 'rooster-lms' ),
			'lessons_only'              => __( 'Packages with lessons only', 'rooster-lms' ),
			'lessons_two_level'         => __( 'Packages with sections and lessons', 'rooster-lms' ),
			'link'                      => __( 'Meeting links', 'rooster-lms' ),
			'links'                     => __( 'Links', 'rooster-lms' ),
			'listings'                  => __( 'Listing posts', 'rooster-lms' ),
			'live'                      => __( 'Live lessons', 'rooster-lms' ),
			'locations'                 => __( 'Locations', 'rooster-lms' ),
			'malformed'                 => __( 'Malformed', 'rooster-lms' ),
			'managers'                  => __( 'Managers', 'rooster-lms' ),
			'markers'                   => __( 'Sent e-mail markers', 'rooster-lms' ),
			'masters'                   => __( 'Master templates', 'rooster-lms' ),
			'meet'                      => 'Google Meet',
			'meeting_aliases'           => __( 'Meeting aliases', 'rooster-lms' ),
			'messages'                  => __( 'Messages', 'rooster-lms' ),
			'missing_hotel'             => __( 'Organisation missing', 'rooster-lms' ),
			'missing_questions'         => __( 'Missing questions', 'rooster-lms' ),
			'names_to_check'            => __( 'Names to check', 'rooster-lms' ),
			'needs_pro'                 => __( 'Needs Rooster LMS Pro', 'rooster-lms' ),
			'no_course'                 => __( 'No course', 'rooster-lms' ),
			'no_customer'               => __( 'No customer', 'rooster-lms' ),
			'no_date'                   => __( 'Completed without a date', 'rooster-lms' ),
			'no_email'                  => __( 'No e-mail', 'rooster-lms' ),
			'no_event'                  => __( 'No event', 'rooster-lms' ),
			'no_link'                   => __( 'No link', 'rooster-lms' ),
			'no_order'                  => __( 'No order', 'rooster-lms' ),
			'not_connected'             => __( 'Not connected', 'rooster-lms' ),
			'not_imported'              => __( 'Not imported', 'rooster-lms' ),
			'not_in_curriculum'         => __( 'Not in a curriculum', 'rooster-lms' ),
			'not_started'               => __( 'Not started', 'rooster-lms' ),
			'ok'                        => __( 'Ready', 'rooster-lms' ),
			'order'                     => __( 'Matched by order', 'rooster-lms' ),
			'order_deleted'             => __( 'Order deleted', 'rooster-lms' ),
			'order_linked'              => __( 'Order linked', 'rooster-lms' ),
			'order_unpaid'              => __( 'Order unpaid', 'rooster-lms' ),
			'organisations'             => __( 'Organisations', 'rooster-lms' ),
			'orgs_archived'             => __( 'Organisations archived', 'rooster-lms' ),
			'orgs_create'               => __( 'Organisations to create', 'rooster-lms' ),
			'orgs_existing'             => __( 'Existing organisations', 'rooster-lms' ),
			'orgs_matched'              => __( 'Organisations found by name', 'rooster-lms' ),
			'orphan'                    => __( 'Without an account', 'rooster-lms' ),
			'orphan_items'              => __( 'Order items without a booking', 'rooster-lms' ),
			'orphans'                   => __( 'Unused', 'rooster-lms' ),
			'other'                     => __( 'Other providers', 'rooster-lms' ),
			'own'                       => __( 'In its own course', 'rooster-lms' ),
			'own_courses'               => __( 'Own courses only', 'rooster-lms' ),
			'owner_only'                => __( 'Owner only', 'rooster-lms' ),
			'owners'                    => __( 'Owners', 'rooster-lms' ),
			'pages'                     => __( 'Pages', 'rooster-lms' ),
			'payment_unpaid'            => __( 'Payment unpaid', 'rooster-lms' ),
			'pdf'                       => __( 'PDF lessons', 'rooster-lms' ),
			'pending'                   => __( 'Pending', 'rooster-lms' ),
			'photos'                    => __( 'Photos', 'rooster-lms' ),
			'placed'                    => __( 'Already placed', 'rooster-lms' ),
			'placed_by_author'          => __( 'Placed by the author\'s course', 'rooster-lms' ),
			'placeholder'               => __( 'Placeholder accounts', 'rooster-lms' ),
			'placeholder_rows'          => __( 'Placeholder rows', 'rooster-lms' ),
			'placeholders_off'          => __( 'Templates with unknown placeholders', 'rooster-lms' ),
			'placements'                => __( 'Quiz placements', 'rooster-lms' ),
			'plain'                     => __( 'Plain blocks', 'rooster-lms' ),
			'plans'                     => __( 'Plans', 'rooster-lms' ),
			'points'                    => __( 'Key points', 'rooster-lms' ),
			'posts'                     => __( 'Source posts', 'rooster-lms' ),
			'prerequisite'              => __( 'Courses with prerequisites', 'rooster-lms' ),
			'previews'                  => __( 'Free previews', 'rooster-lms' ),
			'pro_absent'                => __( 'Rooster LMS Pro missing', 'rooster-lms' ),
			'public'                    => __( 'Public profiles', 'rooster-lms' ),
			'purchasable'               => __( 'Sold meetings', 'rooster-lms' ),
			'qrcodes'                   => __( 'QR codes', 'rooster-lms' ),
			'questions'                 => __( 'Questions', 'rooster-lms' ),
			'questions_refused'         => __( 'Quiz questions not imported (see the findings)', 'rooster-lms' ),
			'quiz_materials'            => __( 'Quiz materials', 'rooster-lms' ),
			'quiz_sections'             => __( 'Sections with quizzes only', 'rooster-lms' ),
			'quizzes_drawing'           => __( 'Quizzes drawing from banks', 'rooster-lms' ),
			'quizzes_paginated'         => __( 'Quizzes with one question per page', 'rooster-lms' ),
			'recurring'                 => __( 'Recurring', 'rooster-lms' ),
			'refresh'                   => __( 'Refreshed', 'rooster-lms' ),
			'removed'                   => __( 'Removed', 'rooster-lms' ),
			'replaced'                  => __( 'Replaced', 'rooster-lms' ),
			'role_words_headline'       => __( 'Role words in headlines', 'rooster-lms' ),
			'role_words_summary'        => __( 'Role words in summaries', 'rooster-lms' ),
			'rows'                      => __( 'Rows', 'rooster-lms' ),
			'rules'                     => __( 'Rules', 'rooster-lms' ),
			'sales_rows'                => __( 'Sales', 'rooster-lms' ),
			'scope_item'                => __( 'Lesson bookings', 'rooster-lms' ),
			'scope_section'             => __( 'Section bookings', 'rooster-lms' ),
			'scope_whole'               => __( 'Whole-course bookings', 'rooster-lms' ),
			'sections'                  => __( 'Sections', 'rooster-lms' ),
			'sections_empty'            => __( 'Empty sections skipped', 'rooster-lms' ),
			'sections_placed'           => __( 'Sections placed', 'rooster-lms' ),
			'sent'                      => __( 'Sent', 'rooster-lms' ),
			'series'                    => __( 'Series', 'rooster-lms' ),
			'sessions'                  => __( 'Sessions', 'rooster-lms' ),
			'settings'                  => __( 'Settings', 'rooster-lms' ),
			'single'                    => __( 'Single events', 'rooster-lms' ),
			'site_zone_offset'          => __( 'Site time zone is an offset', 'rooster-lms' ),
			'site_zone_offset_unmapped' => __( 'Site time zone offset without a zone', 'rooster-lms' ),
			'skip'                      => __( 'Skipped', 'rooster-lms' ),
			'skipped'                   => __( 'Skipped', 'rooster-lms' ),
			'source_on'                 => __( 'On in the source', 'rooster-lms' ),
			'stale_course'              => __( 'Courses no longer found', 'rooster-lms' ),
			'stale_lesson'              => __( 'Lessons no longer found', 'rooster-lms' ),
			'standalone'                => __( 'Standalone', 'rooster-lms' ),
			'stream'                    => __( 'Live streams', 'rooster-lms' ),
			'submissions'               => __( 'Submissions', 'rooster-lms' ),
			'subscriptions'             => __( 'Subscriptions', 'rooster-lms' ),
			'suggestions'               => __( 'Account suggestions', 'rooster-lms' ),
			'summaries_differ'          => __( 'Summaries different from the headline (kept)', 'rooster-lms' ),
			'summaries_dropped'         => __( 'Summaries dropped', 'rooster-lms' ),
			'switched_on'               => __( 'Switched on', 'rooster-lms' ),
			'tags'                      => __( 'Tags', 'rooster-lms' ),
			'taken'                     => __( 'Already taken', 'rooster-lms' ),
			'tdc_copies'                => __( 'tagDiv copies', 'rooster-lms' ),
			'teams'                     => 'Microsoft Teams',
			'templates'                 => __( 'Templates', 'rooster-lms' ),
			'terms'                     => __( 'Terms', 'rooster-lms' ),
			'text'                      => __( 'Text lessons', 'rooster-lms' ),
			'texts'                     => __( 'Texts', 'rooster-lms' ),
			'tombstoned'                => __( 'Removed in the source', 'rooster-lms' ),
			'translations'              => __( 'Translations', 'rooster-lms' ),
			'trashed'                   => __( 'In the bin', 'rooster-lms' ),
			'trial_courses'             => __( 'Trial courses', 'rooster-lms' ),
			'types'                     => __( 'Types', 'rooster-lms' ),
			'types_create'              => __( 'Types to create', 'rooster-lms' ),
			'types_matched'             => __( 'Types found by name', 'rooster-lms' ),
			'udemy'                     => 'Udemy',
			'unchanged'                 => __( 'Unchanged', 'rooster-lms' ),
			'unit'                      => __( 'In a lesson', 'rooster-lms' ),
			'unknown'                   => __( 'Unknown widgets', 'rooster-lms' ),
			'unknown_action'            => __( 'Unknown actions', 'rooster-lms' ),
			'unknown_specialty'         => __( 'Unknown job roles', 'rooster-lms' ),
			'unknown_tokens'            => __( 'Unknown placeholders', 'rooster-lms' ),
			'unknown_type'              => __( 'Unknown lesson type', 'rooster-lms' ),
			'unmapped'                  => __( 'Not mapped', 'rooster-lms' ),
			'unmapped_on'               => __( 'Not mapped, on in the source', 'rooster-lms' ),
			'unnamed'                   => __( 'Unnamed', 'rooster-lms' ),
			'unparsed'                  => __( 'Unreadable durations', 'rooster-lms' ),
			'unscheduled'               => __( 'Unscheduled', 'rooster-lms' ),
			'unsupported'               => __( 'Unsupported question types', 'rooster-lms' ),
			'update'                    => __( 'Updated', 'rooster-lms' ),
			'upgrades'                  => __( 'Upgrades', 'rooster-lms' ),
			'user_missing'              => __( 'Rows of deleted accounts', 'rooster-lms' ),
			'users'                     => __( 'Users', 'rooster-lms' ),
			'video'                     => __( 'Video lessons', 'rooster-lms' ),
			'visible'                   => __( 'Visible', 'rooster-lms' ),
			'warnings'                  => __( 'Warnings', 'rooster-lms' ),
			'webinars'                  => __( 'Webinars', 'rooster-lms' ),
			'widget_groups'             => __( 'FAQ widgets', 'rooster-lms' ),
			'widgets'                   => __( 'Widgets found', 'rooster-lms' ),
			'widgets_kept'              => __( 'Widgets kept', 'rooster-lms' ),
			'with_bookings'             => __( 'With bookings', 'rooster-lms' ),
			'wpbakery'                  => 'WPBakery',
			'zip_sources'               => __( 'Original ZIPs', 'rooster-lms' ),
			'zoom'                      => 'Zoom',
		);
		return self::$counts;
	}

	private static function details(): array {
		if ( null !== self::$details ) {
			return self::$details;
		}
		self::$details = array(
			'attachment'   => __( 'Attachment', 'rooster-lms' ),
			'bank'         => __( 'Bank', 'rooster-lms' ),
			'blockers'     => __( 'Blockers', 'rooster-lms' ),
			'booking'      => __( 'Booking', 'rooster-lms' ),
			'bundle'       => __( 'Bundle', 'rooster-lms' ),
			'cert'         => __( 'Certificate', 'rooster-lms' ),
			'certificates' => __( 'Certificates', 'rooster-lms' ),
			'code'         => __( 'Code', 'rooster-lms' ),
			'committee'    => __( 'Committee', 'rooster-lms' ),
			'count'        => __( 'Count', 'rooster-lms' ),
			'course'       => __( 'Course', 'rooster-lms' ),
			'customer'     => __( 'Customer', 'rooster-lms' ),
			'enabled'      => __( 'Enabled', 'rooster-lms' ),
			'eroom_post'   => __( 'eRoom post', 'rooster-lms' ),
			'event'        => __( 'Event', 'rooster-lms' ),
			'field'        => __( 'Field', 'rooster-lms' ),
			'file'         => __( 'File', 'rooster-lms' ),
			'folder'       => __( 'Folder', 'rooster-lms' ),
			'home'         => __( 'Source post', 'rooster-lms' ),
			'hotels'       => __( 'Organisations', 'rooster-lms' ),
			'index'        => __( 'Position', 'rooster-lms' ),
			'item'         => __( 'Item', 'rooster-lms' ),
			'key'          => __( 'Key', 'rooster-lms' ),
			'kind'         => __( 'Kind', 'rooster-lms' ),
			'lang'         => __( 'Language', 'rooster-lms' ),
			'lesson'       => __( 'Lesson', 'rooster-lms' ),
			'level'        => __( 'Level', 'rooster-lms' ),
			'mapped'       => __( 'Mapped', 'rooster-lms' ),
			'masterstudy'  => 'MasterStudy',
			'materials'    => __( 'Materials', 'rooster-lms' ),
			'meeting'      => __( 'Meeting', 'rooster-lms' ),
			'missing'      => __( 'Missing', 'rooster-lms' ),
			'mode'         => __( 'Mode', 'rooster-lms' ),
			'names'        => __( 'Names', 'rooster-lms' ),
			'note'         => __( 'Note', 'rooster-lms' ),
			'offer'        => __( 'Offer', 'rooster-lms' ),
			'options'      => __( 'Options', 'rooster-lms' ),
			'order'        => _x( 'Order', 'WooCommerce order', 'rooster-lms' ),
			'org'          => __( 'Organisation', 'rooster-lms' ),
			'owner'        => __( 'Owner', 'rooster-lms' ),
			'package'      => __( 'Package', 'rooster-lms' ),
			'payment'      => __( 'Payment', 'rooster-lms' ),
			'place'        => __( 'Place', 'rooster-lms' ),
			'post'         => __( 'Post', 'rooster-lms' ),
			'price'        => __( 'Price', 'rooster-lms' ),
			'problems'     => __( 'Problems', 'rooster-lms' ),
			'product'      => __( 'Product', 'rooster-lms' ),
			'provider'     => __( 'Provider', 'rooster-lms' ),
			'question'     => __( 'Question', 'rooster-lms' ),
			'quiz'         => __( 'Quiz', 'rooster-lms' ),
			'reason'       => __( 'Reason', 'rooster-lms' ),
			'refs'         => __( 'References', 'rooster-lms' ),
			'retakes'      => __( 'Retakes', 'rooster-lms' ),
			'review'       => __( 'Review', 'rooster-lms' ),
			'rule'         => __( 'Rule', 'rooster-lms' ),
			'sale'         => __( 'Sale', 'rooster-lms' ),
			'seconds'      => __( 'Seconds', 'rooster-lms' ),
			'section'      => __( 'Section', 'rooster-lms' ),
			'service'      => __( 'Service', 'rooster-lms' ),
			'session'      => __( 'Session', 'rooster-lms' ),
			'source'       => __( 'Source', 'rooster-lms' ),
			'start'        => __( 'Start', 'rooster-lms' ),
			'state'        => __( 'State', 'rooster-lms' ),
			'status'       => __( 'Status', 'rooster-lms' ),
			'step'         => __( 'Step', 'rooster-lms' ),
			'tag'          => __( 'Tag', 'rooster-lms' ),
			'template'     => __( 'Template', 'rooster-lms' ),
			'term'         => __( 'Term', 'rooster-lms' ),
			'type'         => __( 'Type', 'rooster-lms' ),
			'unit'         => __( 'Lesson', 'rooster-lms' ),
			'user'         => __( 'User', 'rooster-lms' ),
			'value'        => __( 'Value', 'rooster-lms' ),
			'zone'         => __( 'Time zone', 'rooster-lms' ),
		);
		return self::$details;
	}
}
