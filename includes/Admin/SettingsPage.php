<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Account\Sections;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\Taxonomies;
use RoosterLMS\Core\Migrator;
use RoosterLMS\Blocks\PortalTabs;
use RoosterLMS\Core\Settings;
use RoosterLMS\I18n\InterfaceLanguage;
use RoosterLMS\Orgs\ProtectedAccounts;
use RoosterLMS\SB\ARModule;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Admin\Tabs;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class SettingsPage {

	public const GROUP = 'rooster_lms';

	public const CREATE_ACCOUNT_PAGE = 'rooster_lms_create_account_page';

	public const SECTION = 'rooster_lms_main';

	public const BASES = array( 'course_base', 'category_base', 'lesson_category_base', 'certificate_base', 'person_base' );

	private const CHOICE_FIELDS = array(
		'translation_create' => 'translation_field',
		'admin_ui_language'  => 'ui_language_field',
	);

	public const FLAGS = array( 'show_learner_counts', 'private_catalogue', 'org_catalogue_listing', 'learner_own_courses', 'delete_data_on_uninstall', 'brand_member_mail', 'keep_managers_out_admin', 'learner_role', 'staff_course_access', 'manager_course_access', 'search_all_languages', 'offers_soft_optin', 'person_links_new_tab', 'person_redirects', 'gravatar' );

	public const SECTIONS = array(
		'rooster_lms_catalogue'     => array( 'catalogue_filters' ),
		'rooster_lms_notifications' => array( 'offers_soft_optin', 'mail_postal_address' ),
		'rooster_lms_branding'      => array( 'brand_member_mail' ),
		'rooster_lms_account'       => array( 'account_page_id', 'learner_menu_hidden' ),
		'rooster_lms_portal'        => array( 'portal_page_id', 'keep_managers_out_admin', 'portal_tabs_hidden' ),
		'rooster_lms_files'         => array( 'course_file_types', 'library_open_types', 'assignment_file_types' ),
		'rooster_lms_roles'         => array( 'learner_role', 'manageable_roles_extra' ),
		'rooster_lms_access'        => array( 'staff_course_access', 'manager_course_access' ),
		'rooster_lms_plans'         => array( 'plan_grace_days' ),
		'rooster_lms_certificates'  => array( 'certificate_default_tpl', 'attendance_default_tpl', 'certificate_base', 'certificate_verify_fields', 'certificate_verify_page_id' ),
		'rooster_lms_appearance'    => array( 'ui_primary', 'ui_dark', 'ui_buttons', 'ui_shell_max', 'ui_shell_pad', 'gravatar' ),
		'rooster_lms_h5p_look'      => array( 'h5p_look', 'h5p_corners', 'h5p_density', 'h5p_buttons' ),
		'rooster_lms_admin_notices' => array( 'quiet_notices' ),
		'rooster_lms_persons'       => array( 'person_base', 'person_name_order', 'person_links_new_tab', 'person_redirects' ),
	);

	public const CARDS = array(
		self::SECTION               => 'general',
		'rooster_lms_editing'       => 'editing',
		'rooster_lms_catalogue'     => 'catalogue',
		'rooster_lms_notifications' => 'notifications',
		'rooster_lms_branding'      => 'branding',
		'rooster_lms_portal'        => 'portal',
		'rooster_lms_account'       => 'account',
		'rooster_lms_plans'         => 'plans',
		'rooster_lms_files'         => 'files',
		'rooster_lms_media'         => 'media',
		'rooster_lms_lesson_buttons' => 'lesson_buttons',
		'rooster_lms_community'     => 'community',
		'rooster_lms_roles'         => 'roles',
		'rooster_lms_access'        => 'access',
		'rooster_lms_certificates'  => 'certificates',
		'rooster_lms_appearance'    => 'appearance',
		'rooster_lms_h5p_look'      => 'h5p_look',
		'rooster_lms_admin_notices' => 'admin_notices',
		'rooster_lms_persons'       => 'persons',
		'rooster_lms_apparent_root' => 'apparent_root',
		'rooster_lms_h5p'           => 'h5p',
		'rooster_lms_h5p_types'     => 'h5p_types',
		'rooster_lms_h5p_import'    => 'h5p_import',
	);

	public const TABS = array(
		'general'      => array( self::SECTION, 'rooster_lms_editing', 'rooster_lms_catalogue', 'rooster_lms_admin_notices' ),
		'content'      => array( 'rooster_lms_files', 'rooster_lms_media', 'rooster_lms_lesson_buttons', 'rooster_lms_community', 'rooster_lms_certificates', 'rooster_lms_persons' ),
		'account'      => array( 'rooster_lms_account', 'rooster_lms_portal' ),
		'access'       => array( 'rooster_lms_roles', 'rooster_lms_access', 'rooster_lms_plans' ),
		'emails'       => array( 'rooster_lms_notifications', 'rooster_lms_branding' ),
		'appearance'   => array( 'rooster_lms_appearance', 'rooster_lms_h5p_look', 'rooster_lms_apparent_root' ),
		'integrations' => array( 'rooster_lms_h5p', 'rooster_lms_h5p_types', 'rooster_lms_h5p_import' ),
	);

	public const TAB_DEFAULT = 'general';

	public const TAB_OTHER = 'other';

	public const APPEARANCE_SELECTS = array( 'ui_primary', 'ui_dark', 'ui_buttons' );

	public const CATALOGUE_FLAGS = array( 'private_catalogue', 'org_catalogue_listing', 'learner_own_courses', 'search_all_languages' );

	public const BASE_MAX = 50;

	public const RESERVED = array( 'lesson', 'quiz', 'course-tag', 'category', 'tag', 'page', 'feed', 'search', 'author', 'attachment', 'embed', 'comments', 'trackback', 'wp-json', 'wp-admin', 'wp-content', 'wp-includes' );

	private static array $errors = array();

	private static bool $purge_notice = false;

	private static array $no_pages = array();

	public function register(): void {
		add_action( 'admin_init', array( $this, 'admin_init' ) );
		add_action( 'admin_post_' . self::CREATE_ACCOUNT_PAGE, array( $this, 'create_account_page' ) );
		add_filter( 'option_page_capability_' . self::GROUP, array( $this, 'capability' ) );
		add_action( 'update_option_' . Settings::OPTION, array( $this, 'updated' ), 10, 2 );
	}

	public function admin_init(): void {
		register_setting(
			self::GROUP,
			Settings::OPTION,
			array(
				'type'              => 'object',
				'sanitize_callback' => array( self::class, 'sanitize_option' ),
				'show_in_rest'      => false,
			)
		);
		add_settings_section( self::SECTION, '', array( $this, 'section_intro' ), AdminModule::SETTINGS_SLUG );
		$fields = array(
			'course_base'              => __( 'Course base', 'rooster-lms' ),
			'category_base'            => __( 'Course category base', 'rooster-lms' ),
			'lesson_category_base'     => __( 'Lesson category base', 'rooster-lms' ),
			'show_learner_counts'      => __( 'Learner counts', 'rooster-lms' ),
			'private_catalogue'        => __( 'Private catalogue', 'rooster-lms' ),
			'org_catalogue_listing'    => __( 'Organisation catalogues', 'rooster-lms' ),
			'learner_own_courses'      => __( 'Learners\' course lists', 'rooster-lms' ),
			'search_all_languages'     => __( 'Search in every language', 'rooster-lms' ),
			'translation_create'       => __( 'Missing language versions', 'rooster-lms' ),
			'delete_data_on_uninstall' => __( 'Data on uninstall', 'rooster-lms' ),
		);
		if ( InterfaceLanguage::available() ) {
			$fields = array_slice( $fields, 0, -1, true ) + array( InterfaceLanguage::KEY => __( 'Interface language', 'rooster-lms' ) ) + array_slice( $fields, -1, null, true );
		}
		foreach ( $fields as $key => $title ) {
			add_settings_field(
				'rooster_lms_' . $key,
				$title,
				array( $this, in_array( $key, self::BASES, true ) ? 'base_field' : ( self::CHOICE_FIELDS[ $key ] ?? 'flag_field' ) ),
				AdminModule::SETTINGS_SLUG,
				self::SECTION,
				array(
					'key'       => $key,
					'label_for' => self::field_id( $key ),
					'help'      => array( self::class, 'help' ),
				)
			);
		}

		$sections = array(
			'rooster_lms_catalogue'     => __( 'Catalogue filters', 'rooster-lms' ),
			'rooster_lms_notifications' => __( 'E-mails to members', 'rooster-lms' ),
			'rooster_lms_branding'      => __( 'Branding of other e-mails', 'rooster-lms' ),
			'rooster_lms_portal'        => __( 'Manager portal', 'rooster-lms' ),
			'rooster_lms_account'       => __( 'My account', 'rooster-lms' ),
			'rooster_lms_plans'         => __( 'Plans', 'rooster-lms' ),
			'rooster_lms_files'         => __( 'Files and media', 'rooster-lms' ),
			'rooster_lms_roles'         => __( 'Roles', 'rooster-lms' ),
			'rooster_lms_access'        => __( 'Access', 'rooster-lms' ),
			'rooster_lms_certificates'  => __( 'Certificates', 'rooster-lms' ),
			'rooster_lms_appearance'    => __( 'Appearance', 'rooster-lms' ),
			'rooster_lms_h5p_look'      => __( 'Interactive content', 'rooster-lms' ),
			'rooster_lms_admin_notices' => __( 'Admin notices', 'rooster-lms' ),
			'rooster_lms_persons'       => _x( 'Persons', 'post type general name', 'rooster-lms' ),
		);
		$titles   = array(
			'ui_primary'                 => __( 'Primary colour', 'rooster-lms' ),
			'ui_dark'                    => __( 'Dark mode', 'rooster-lms' ),
			'ui_buttons'                 => __( 'Buttons', 'rooster-lms' ),
			'ui_shell_max'               => __( 'Page width', 'rooster-lms' ),
			'ui_shell_pad'               => __( 'Side padding', 'rooster-lms' ),
			'brand_member_mail'          => __( 'Other plugins\' e-mails', 'rooster-lms' ),
			'mail_postal_address'        => __( 'Postal address for e-mails', 'rooster-lms' ),
			'portal_page_id'             => __( 'Portal page', 'rooster-lms' ),
			'account_page_id'            => __( 'My account page', 'rooster-lms' ),
			'learner_menu_hidden'        => __( 'Learner menu', 'rooster-lms' ),
			'catalogue_filters'          => __( 'Sidebar filters', 'rooster-lms' ),
			'keep_managers_out_admin'    => __( 'Keep managers out of wp-admin', 'rooster-lms' ),
			'portal_tabs_hidden'         => __( 'Portal tabs', 'rooster-lms' ),
			'learner_role'               => __( 'Learner role', 'rooster-lms' ),
			'manageable_roles_extra'     => __( 'Roles managers may manage', 'rooster-lms' ),
			'staff_course_access'        => __( 'Staff access', 'rooster-lms' ),
			'manager_course_access'      => __( 'Course directors', 'rooster-lms' ),
			'certificate_default_tpl'    => __( 'Default course certificate', 'rooster-lms' ),
			'attendance_default_tpl'     => __( 'Default attendance certificate', 'rooster-lms' ),
			'certificate_base'           => __( 'Certificate base', 'rooster-lms' ),
			'certificate_verify_fields'  => __( 'Verification shows', 'rooster-lms' ),
			'certificate_verify_page_id' => __( 'Verification page', 'rooster-lms' ),
			'quiet_notices'              => __( 'Other plugins\' notices', 'rooster-lms' ),
			'offers_soft_optin'          => __( 'Soft opt-in for buyers', 'rooster-lms' ),
			'plan_grace_days'            => __( 'Grace after a plan ends', 'rooster-lms' ),
			'course_file_types'          => __( 'Allowed file types', 'rooster-lms' ),
			'library_open_types'         => __( 'Shared library types', 'rooster-lms' ),
			'assignment_file_types'      => __( 'Assignment answer types', 'rooster-lms' ),
			'person_base'                => __( 'Person base', 'rooster-lms' ),
			'person_name_order'          => __( 'Alphabetical order of persons', 'rooster-lms' ),
			'person_links_new_tab'       => __( 'Persons\' links', 'rooster-lms' ),
			'gravatar'                   => __( 'Gravatar', 'rooster-lms' ),
			'person_redirects'           => __( 'Old person addresses', 'rooster-lms' ),
			'h5p_look'                   => __( 'Look', 'rooster-lms' ),
			'h5p_corners'                => __( 'Corners', 'rooster-lms' ),
			'h5p_density'                => __( 'Spacing', 'rooster-lms' ),
			'h5p_buttons'                => __( 'Buttons', 'rooster-lms' ),
		);
		foreach ( self::SECTIONS as $section => $keys ) {
			add_settings_section( $section, $sections[ $section ], '__return_false', AdminModule::SETTINGS_SLUG );
			foreach ( $keys as $key ) {
				$callback = match ( $key ) {
					'portal_page_id' => 'portal_field',
					'account_page_id' => 'account_field',
					'manageable_roles_extra' => 'roles_field',
					'portal_tabs_hidden' => 'portal_tabs_field',
					'learner_menu_hidden' => 'learner_menu_field',
					'catalogue_filters' => 'catalogue_filters_field',
					'certificate_base', 'person_base' => 'base_field',
					'person_name_order' => 'person_order_field',
					'certificate_verify_fields' => 'verify_fields_field',
					'certificate_verify_page_id' => 'verify_page_field',
					'certificate_default_tpl', 'attendance_default_tpl' => 'default_template_field',
					'ui_primary', 'ui_dark', 'ui_buttons' => 'appearance_select_field',
					'h5p_look', 'h5p_corners', 'h5p_density', 'h5p_buttons' => 'h5p_look_field',
					'ui_shell_max', 'ui_shell_pad' => 'appearance_number_field',
					'quiet_notices' => 'notices_field',
					'plan_grace_days' => 'grace_field',
					'mail_postal_address' => 'postal_address_field',
					'course_file_types', 'library_open_types', 'assignment_file_types' => 'file_types_field',
					default => 'flag_field',
				};
				add_settings_field(
					'rooster_lms_' . $key,
					$titles[ $key ],
					array( $this, $callback ),
					AdminModule::SETTINGS_SLUG,
					$section,
					array(
						'key'       => $key,
						'label_for' => in_array( $key, array( 'manageable_roles_extra', 'certificate_verify_fields', 'portal_tabs_hidden', 'learner_menu_hidden', 'catalogue_filters' ), true ) ? '' : self::field_id( $key ),
						'help'      => array( self::class, 'help' ),
					)
				);
			}
		}
		( new MA\SettingsCards() )->admin_init();
		\RoosterLMS\CourseBuilder\EditorSettings::admin_init();
		\RoosterLMS\H5P\Admin\SettingsCards::admin_init();
	}

	public static function note( string $section ): string {
		return match ( $section ) {
			'rooster_lms_notifications' => __( 'Each e-mail now has its own switch, text, translations and timing in the notification centre. Members only get e-mails while their staff status is active.', 'rooster-lms' ),
			'rooster_lms_catalogue' => __( 'The filters beside the results of the course catalogue (a Course grid block with its filters at the side). Drag a filter to change its place; a filter switched off is not offered. A filter only shows while the results have values for it: Format and Date while a course has live sessions, Location while one has a venue.', 'rooster-lms' ),
			'rooster_lms_access' => __( 'Who may open and use courses without being enrolled, to check them. Their first lesson records a staff enrolment: no e-mail, no learner count, nothing in any organisation\'s reports.', 'rooster-lms' ),
			'rooster_lms_certificates' => __( 'Every certificate has a code anyone can check. Choose which details the check shows: the code proves the certificate, so show only what the holder would share.', 'rooster-lms' ),
			'rooster_lms_appearance' => __( 'How Rooster LMS pages and blocks look on the site. wp-admin always uses the light Rooster look; an organisation\'s own colour still brands its portal.', 'rooster-lms' ),
			'rooster_lms_h5p_look' => __( 'How H5P activities and quiz questions look: buttons, answers, inputs, feedback and score bars follow these choices on every page. Under a theme that manages the design, corners and buttons follow the theme.', 'rooster-lms' ),
			'rooster_lms_admin_notices' => __( 'Hide the notices other plugins and themes put at the top of wp-admin screens: upgrade adverts, licence reminders, "required plugin" prompts. WordPress\'s own notices (updates, errors, "Settings saved") and Rooster\'s always show.', 'rooster-lms' ),
			ARModule::SECTION => ARModule::note(),
			default => '',
		};
	}

	public static function help( array $args ): array {
		$key = is_string( $args['key'] ?? null ) ? $args['key'] : '';
		if ( in_array( $key, self::BASES, true ) ) {
			return array(
				'help' => self::base_help_html( $key ),
				'html' => true,
			);
		}
		if ( ( in_array( $key, self::APPEARANCE_SELECTS, true ) || in_array( $key, array( 'h5p_corners', 'h5p_buttons' ), true ) ) && \RoosterLMS\UI\Theme::designs() ) {
			return array( 'reason' => __( 'Managed by the theme (Appearance → Rooster Zero → Design).', 'rooster-lms' ) );
		}
		$essential = array(
			'delete_data_on_uninstall' => __( 'Warning: deleting the plugin then removes every organisation, enrolment, progress record and category setting. This cannot be undone.', 'rooster-lms' ),
			'offers_soft_optin'        => __( 'Off by default: the box starts unticked. Turn this on only after your legal adviser confirms the soft opt-in for existing customers (for Greece: law 3471/2006 art. 11(3); ePrivacy Directive art. 13(2)). A box left ticked counts for this site\'s own e-mails about related lessons only, never for an external newsletter list, and every such e-mail has a one-click unsubscribe.', 'rooster-lms' ),
			'gravatar'                 => __( 'Off by default: Rooster LMS shows a person\'s own photo (their person record) or their initials, and never asks Gravatar, a service of another company that every visit would call, slowing the page and telling it who looked at what.', 'rooster-lms' ),
		);
		if ( isset( $essential[ $key ] ) ) {
			return array(
				'help' => $essential[ $key ],
				'role' => 'essential',
			);
		}
		$help = match ( $key ) {
			'private_catalogue' => __( 'Course lists, search, feeds and sitemaps show visitors no courses; links to public and link-only courses still open.', 'rooster-lms' ),
			'org_catalogue_listing' => __( 'Off: organisation-only courses are listed only to the learners they are assigned to. Members of the organisation can open them either way.', 'rooster-lms' ),
			'learner_own_courses' => __( 'Course grids, category counts, search and feeds show a logged-in learner only the courses they are enrolled in (and, with organisation catalogues, their catalogue). Visitors who are not logged in still see every public course; administrators, course editors and the managers and instructors of organisations see the full list. Course pages open as before.', 'rooster-lms' ),
			'search_all_languages' => __( 'Off: a search finds courses by their text in the language of the page (and the default language). On: also by their translations\' text; the results still show in the language of the page.', 'rooster-lms' ),
			'translation_create' => __( 'The "+ EN" chips of the Courses, Lessons and Quizzes pages and the Designer\'s language chip. A copy takes the title, text, excerpt, featured image and tags, joins the same course or lesson (its settings, curriculum and categories) and is linked as the translation. Used while a translation plugin is active.', 'rooster-lms' ),
			InterfaceLanguage::KEY => __( 'The language of the Rooster LMS screens in wp-admin and of the names in their lists and pickers. With the admin bar\'s language, WordPress\'s own texts follow it too, and "All languages" there keeps each user\'s own language. Each person can choose otherwise with the language switch in the menu bar.', 'rooster-lms' ),
			'quiet_notices' => __( 'Notices a plugin shows inside its own pages are not affected. Switch back to "Show them" when you need to see one.', 'rooster-lms' ),
			'account_page_id' => array(
				__( 'The page that holds the account block ([rooster_lms_account]): dashboard, courses, certificates, settings and, for instructors and managers, their tools. Every Rooster "My account" link opens it, never the WordPress profile screen; without one, those links open the login page.', 'rooster-lms' ),
				__( '"Create account page" adds a page called "My account" with the account block and chooses it here.', 'rooster-lms' ),
			),
			'learner_menu_hidden' => __( 'The entries of the learning area: the account page\'s menu and the header\'s account dropdown. An entry switched off here is left out for every learner and its address opens the dashboard instead; nothing else changes. The Dashboard and Log out always stay, and entries added later are on. The instructor area is not affected.', 'rooster-lms' ),
			'portal_page_id' => __( 'The page that holds the organisation portal ([rooster_lms_org_portal]). With "Keep managers out of wp-admin" on, organisation managers, instructors and reporters who open wp-admin are sent there.', 'rooster-lms' ),
			'keep_managers_out_admin' => __( 'Accounts with site-level rights (administrators, editors) always keep wp-admin.', 'rooster-lms' ),
			'portal_tabs_hidden' => __( 'A tab switched off here is off in every organisation\'s portal; wp-admin → Organisations → an organisation → Settings can show or hide a tab for that organisation. Rights do not change: REST and wp-admin keep working for whoever holds them. Tabs added later are on.', 'rooster-lms' ),
			'learner_role' => __( 'Accounts with any other role keep their roles. Turn this off when other plugins rely on the roles your learners already have.', 'rooster-lms' ),
			'manageable_roles_extra' => __( 'Managers can always manage subscribers and learners. Tick other roles whose accounts they may add, remove and assign courses to (for example roles a previous LMS gave learners). Roles that can edit content or users are never offered.', 'rooster-lms' ),
			'staff_course_access', 'manager_course_access' => __( 'Off: no new staff enrolments and no opening past locks. Staff enrolments recorded earlier stay; their courses then follow the learners\' rules.', 'rooster-lms' ),
			'plan_grace_days' => __( 'When a plan ends without a renewal, its organisation or learner keeps access for these days while managers see a banner; then the plan\'s access is suspended (history and certificates stay) until a renewal restores it. 0 suspends at once.', 'rooster-lms' ),
			'brand_member_mail' => __( 'E-mails that WordPress, WooCommerce and other plugins send to a member of an organisation take that organisation\'s e-mail design and sender name. Rooster LMS\'s own e-mails always do.', 'rooster-lms' ),
			'mail_postal_address' => __( 'Printed with the site\'s name at the bottom of the e-mails that are not an organisation\'s (invitations, "Tell earlier learners", account e-mails), as a commercial message must name its sender and where to reach them. Empty: WooCommerce\'s store address, when WooCommerce is active. An organisation\'s own e-mail footer replaces both.', 'rooster-lms' ),
			'course_file_types' => __( 'The only file types course files, lesson materials, lesson and intro media, posters and captions may use; every other type is blocked. Separate them with commas, e.g. pdf, docx, jpg, mp4.', 'rooster-lms' ),
			'library_open_types' => __( 'Types anyone who may upload can take from the shared media library (images, video and audio by default). Other files, such as documents, only their uploader or someone who may edit them can use.', 'rooster-lms' ),
			'assignment_file_types' => __( 'The file types learners may upload as an assignment answer.', 'rooster-lms' ),
			'certificate_default_tpl' => __( 'Printed for courses without a template of their own (the course\'s certificate box). A course\'s own template wins.', 'rooster-lms' ),
			'attendance_default_tpl' => __( 'Printed for live sessions without a template of their own. A session\'s own template wins.', 'rooster-lms' ),
			'certificate_verify_fields' => __( 'The status (valid, expired or revoked) and the code are always shown; e-mail addresses never are.', 'rooster-lms' ),
			'certificate_verify_page_id' => __( 'The page that holds the "Verify a certificate" block. Certificates link to it with their code; without one they link to their own address.', 'rooster-lms' ),
			'person_name_order' => __( 'Used where a block or a list sorts persons by name, in each visitor\'s language.', 'rooster-lms' ),
			'person_links_new_tab' => __( 'Off by default: a link that opens a new tab without warning is harder to use with a screen reader.', 'rooster-lms' ),
			'person_redirects' => __( 'After an import of persons from posts, each old post and committee archive answers with a permanent redirect to the person\'s page or the committee\'s page.', 'rooster-lms' ),
			'ui_primary' => __( 'Buttons, links and highlights of Rooster LMS pages. Text on it turns dark or light to stay readable.', 'rooster-lms' ),
			'ui_buttons' => __( 'The theme\'s buttons keep the theme\'s colours and shape inside Rooster LMS blocks.', 'rooster-lms' ),
			'ui_shell_max' => __( 'The width of Rooster LMS pages in classic themes. 0 = as wide as the theme\'s header.', 'rooster-lms' ),
			'ui_shell_pad' => __( 'The space left and right of Rooster LMS pages in classic themes.', 'rooster-lms' ),
			'h5p_look' => __( 'The Rooster look uses the colours set above; under a theme that manages the design they are the theme\'s.', 'rooster-lms' ),
			default => '',
		};
		$out = array() !== $help && '' !== $help ? array( 'help' => $help ) : array();
		if ( isset( self::$no_pages[ $key ] ) ) {
			$out['reason'] = __( 'There are no pages yet.', 'rooster-lms' );
		}
		return $out;
	}

	private static function base_help_html( string $key ): string {
		$value   = Settings::base( $key );
		$example = match ( $key ) {
			'course_base' => home_url( '/' . $value . '/' ),
			'certificate_base' => home_url( '/' . $value . '/ABCD-EFGH-JKMN-PQRS/' ),
			'person_base' => home_url( '/' . $value . '/' . _x( 'maria-papadopoulou', 'example person slug in a URL', 'rooster-lms' ) . '/' ),
			default => home_url( '/' . $value . '/' . _x( 'example', 'example category slug in a URL', 'rooster-lms' ) . '/' ),
		};
		$help = match ( $key ) {
			'course_base' => __( 'The course archive and every course page are under this address, for example:', 'rooster-lms' ),
			'category_base' => __( 'Course category pages are under this address, for example:', 'rooster-lms' ),
			'certificate_base' => __( 'Each certificate is printed and checked under this address with its code, for example:', 'rooster-lms' ),
			'person_base' => __( 'Each person\'s page is under this address, for example:', 'rooster-lms' ),
			default => __( 'Lesson category pages are under this address, for example:', 'rooster-lms' ),
		};
		return esc_html( $help ) . ' <code>' . esc_html( $example ) . '</code>';
	}

	private static function card_actions( string $section ): string {
		if ( 'rooster_lms_notifications' !== $section ) {
			return '';
		}
		return Ui::button(
			__( 'Open the notification centre', 'rooster-lms' ),
			'outline',
			array(
				'href' => AdminModule::page_url( AdminModule::NOTIFICATIONS_SLUG ),
				'size' => 'sm',
			)
		);
	}

	public function grace_field( $args ): void {
		unset( $args );
		printf(
			'<input type="number" id="%1$s" name="%2$s[plan_grace_days]" value="%3$d" min="0" max="90" step="1" class="' . esc_attr( Ui::input_class( 'small-text', array( 'short' => true ) ) ) . '" /> %4$s',
			esc_attr( self::field_id( 'plan_grace_days' ) ),
			esc_attr( Settings::OPTION ),
			(int) Settings::get( 'plan_grace_days' ),
			esc_html__( 'days', 'rooster-lms' )
		);
	}

	public function file_types_field( $args ): void {
		$key = is_array( $args ) && is_string( $args['key'] ?? null ) ? $args['key'] : '';
		if ( ! in_array( $key, array( 'course_file_types', 'library_open_types', 'assignment_file_types' ), true ) ) {
			return;
		}
		printf(
			'<input type="text" id="%1$s" name="%2$s[%3$s]" value="%4$s" class="' . esc_attr( Ui::input_class( 'large-text code', array( 'code' => true ) ) ) . '" spellcheck="false" autocomplete="off" />',
			esc_attr( self::field_id( $key ) ),
			esc_attr( Settings::OPTION ),
			esc_attr( $key ),
			esc_attr( implode( ', ', (array) Settings::get( $key ) ) )
		);
	}

	public static function appearance_choices(): array {
		return array(
			'ui_primary' => array(
				'rooster' => __( 'Rooster blue', 'rooster-lms' ),
				'theme'   => __( 'The theme\'s primary colour', 'rooster-lms' ),
				'custom'  => __( 'A colour of my own (below)', 'rooster-lms' ),
			),
			'ui_dark'    => array(
				'off'  => __( 'Off: always light', 'rooster-lms' ),
				'auto' => __( 'Follow the visitor\'s system setting', 'rooster-lms' ),
				'on'   => __( 'Always dark', 'rooster-lms' ),
			),
			'ui_buttons' => array(
				'rooster' => __( 'Rooster buttons', 'rooster-lms' ),
				'theme'   => __( 'The theme\'s buttons', 'rooster-lms' ),
			),
		);
	}

	public function appearance_select_field( $args ): void {
		$key = is_array( $args ) && isset( $args['key'] ) && in_array( $args['key'], self::APPEARANCE_SELECTS, true ) ? (string) $args['key'] : '';
		if ( '' === $key ) {
			return;
		}
		$value   = (string) Settings::get( $key );
		$current = 'ui_primary' === $key && str_starts_with( $value, '#' ) ? 'custom' : $value;
		if ( \RoosterLMS\UI\Theme::designs() ) {
			printf( '<input type="hidden" name="%1$s[%2$s]" value="%3$s" />', esc_attr( Settings::OPTION ), esc_attr( $key ), esc_attr( $value ) );
			printf( '<select id="%1$s" class="' . esc_attr( \RoosterLMS\UI\Ui::select_class() ) . '" disabled><option>%2$s</option></select>', esc_attr( self::field_id( $key ) ), esc_html( (string) ( self::appearance_choices()[ $key ][ $current ] ?? $value ) ) );
			return;
		}
		printf( '<select id="%1$s" name="%2$s[%3$s]" class="' . esc_attr( \RoosterLMS\UI\Ui::select_class() ) . '">', esc_attr( self::field_id( $key ) ), esc_attr( Settings::OPTION ), esc_attr( $key ) );
		foreach ( self::appearance_choices()[ $key ] as $option => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $option ), selected( $current, $option, false ), esc_html( $label ) );
		}
		echo '</select>';
		if ( 'ui_primary' === $key ) {
			printf(
				' <label for="%1$s" class="screen-reader-text">%2$s</label><input type="color" id="%1$s" name="%3$s[ui_primary_hex]" value="%4$s" />',
				esc_attr( self::field_id( 'ui_primary_hex' ) ),
				esc_html__( 'Your colour', 'rooster-lms' ),
				esc_attr( Settings::OPTION ),
				esc_attr( str_starts_with( $value, '#' ) ? $value : '#2a69b8' )
			);
		}
	}

	public static function h5p_look_choices(): array {
		return array(
			'h5p_look'    => array(
				'rooster' => __( 'Rooster look: the site\'s Rooster LMS colours and shapes, in a card', 'rooster-lms' ),
				'theme'   => __( 'Follow the theme: its colours and font, no card around the content', 'rooster-lms' ),
				'compact' => __( 'Compact: the Rooster look with tighter spacing', 'rooster-lms' ),
			),
			'h5p_corners' => array(
				'preset' => __( 'As the look says', 'rooster-lms' ),
				'square' => __( 'Square', 'rooster-lms' ),
				'soft'   => __( 'Soft (slightly rounded)', 'rooster-lms' ),
				'round'  => __( 'Round (pill buttons, rounded cards)', 'rooster-lms' ),
			),
			'h5p_density' => array(
				'preset'      => __( 'As the look says', 'rooster-lms' ),
				'comfortable' => __( 'Comfortable', 'rooster-lms' ),
				'compact'     => __( 'Compact', 'rooster-lms' ),
			),
			'h5p_buttons' => array(
				'preset'  => __( 'As the look says', 'rooster-lms' ),
				'filled'  => __( 'Filled', 'rooster-lms' ),
				'outline' => __( 'Outline', 'rooster-lms' ),
			),
		);
	}

	public function h5p_look_field( $args ): void {
		$choices = self::h5p_look_choices();
		$key     = is_array( $args ) && is_string( $args['key'] ?? null ) && isset( $choices[ $args['key'] ] ) ? $args['key'] : '';
		if ( '' === $key ) {
			return;
		}
		$value = (string) Settings::get( $key );
		if ( in_array( $key, array( 'h5p_corners', 'h5p_buttons' ), true ) && \RoosterLMS\UI\Theme::designs() ) {
			printf( '<input type="hidden" name="%1$s[%2$s]" value="%3$s" />', esc_attr( Settings::OPTION ), esc_attr( $key ), esc_attr( $value ) );
			printf( '<select id="%1$s" class="' . esc_attr( \RoosterLMS\UI\Ui::select_class() ) . '" disabled><option>%2$s</option></select>', esc_attr( self::field_id( $key ) ), esc_html( (string) ( $choices[ $key ][ $value ] ?? $value ) ) );
			return;
		}
		printf( '<select id="%1$s" name="%2$s[%3$s]" class="' . esc_attr( \RoosterLMS\UI\Ui::select_class() ) . '">', esc_attr( self::field_id( $key ) ), esc_attr( Settings::OPTION ), esc_attr( $key ) );
		foreach ( $choices[ $key ] as $option => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $option ), selected( $value, $option, false ), esc_html( $label ) );
		}
		echo '</select>';
	}

	public function person_order_field( $args ): void {
		unset( $args );
		$current = (string) Settings::get( 'person_name_order' );
		$choices = array(
			'family'  => __( 'By family name, then given name', 'rooster-lms' ),
			'written' => __( 'As the name is written (given name first)', 'rooster-lms' ),
		);
		printf( '<select id="%1$s" name="%2$s[person_name_order]" class="' . esc_attr( \RoosterLMS\UI\Ui::select_class() ) . '">', esc_attr( self::field_id( 'person_name_order' ) ), esc_attr( Settings::OPTION ) );
		foreach ( $choices as $option => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $option ), selected( $current, $option, false ), esc_html( $label ) );
		}
		echo '</select>';
	}

	public function translation_field( $args ): void {
		unset( $args );
		$choices = array(
			'copy'   => __( 'Create a draft copy to translate, then open it', 'rooster-lms' ),
			/* translators: %s: the active translation plugin, e.g. WPML. */
			'plugin' => '' !== TranslationLinks::plugin_name() ? sprintf( __( 'Open %s\'s own new-translation screen', 'rooster-lms' ), TranslationLinks::plugin_name() ) : __( 'Open the translation plugin\'s own screen', 'rooster-lms' ),
		);
		$value   = TranslationLinks::mode();
		printf( '<select id="%1$s" name="%2$s[translation_create]" class="' . esc_attr( \RoosterLMS\UI\Ui::select_class() ) . '">', esc_attr( self::field_id( 'translation_create' ) ), esc_attr( Settings::OPTION ) );
		foreach ( $choices as $option => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $option ), selected( $value, $option, false ), esc_html( $label ) );
		}
		echo '</select>';
	}

	public function ui_language_field( $args ): void {
		unset( $args );
		$plugin  = TranslationLinks::plugin_name();
		$choices = array(
			InterfaceLanguage::PROFILE  => __( 'Each user\'s own WordPress language', 'rooster-lms' ),
			/* translators: %s: the active translation plugin (WPML, Polylang). */
			InterfaceLanguage::SWITCHER => '' !== $plugin ? sprintf( __( 'The language chosen in the %s admin bar', 'rooster-lms' ), $plugin ) : __( 'The language chosen in the translation plugin\'s admin bar', 'rooster-lms' ),
		);
		$value   = InterfaceLanguage::site();
		$id      = self::field_id( InterfaceLanguage::KEY );
		printf( '<select id="%1$s" name="%2$s[%3$s]" class="' . esc_attr( \RoosterLMS\UI\Ui::select_class() ) . '">', esc_attr( $id ), esc_attr( Settings::OPTION ), esc_attr( InterfaceLanguage::KEY ) );
		foreach ( $choices as $option => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $option ), selected( $value, $option, false ), esc_html( $label ) );
		}
		echo '</select>';
	}

	public function notices_field( $args ): void {
		unset( $args );
		$choices = array(
			'off'  => __( 'Show them', 'rooster-lms' ),
			'ours' => __( 'Hide them on Rooster LMS screens', 'rooster-lms' ),
			'all'  => __( 'Hide them on every wp-admin screen', 'rooster-lms' ),
		);
		$value   = (string) Settings::get( 'quiet_notices' );
		printf( '<select id="%1$s" name="%2$s[quiet_notices]" class="' . esc_attr( \RoosterLMS\UI\Ui::select_class() ) . '">', esc_attr( self::field_id( 'quiet_notices' ) ), esc_attr( Settings::OPTION ) );
		foreach ( $choices as $option => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $option ), selected( $value, $option, false ), esc_html( $label ) );
		}
		echo '</select>';
	}

	public function appearance_number_field( $args ): void {
		$key = is_array( $args ) && isset( $args['key'] ) && in_array( $args['key'], array( 'ui_shell_max', 'ui_shell_pad' ), true ) ? (string) $args['key'] : '';
		if ( '' === $key ) {
			return;
		}
		printf(
			'<input type="number" id="%1$s" name="%2$s[%3$s]" value="%4$d" min="0" max="%5$d" step="1" class="' . esc_attr( Ui::input_class( 'small-text', array( 'short' => true ) ) ) . '" /> px',
			esc_attr( self::field_id( $key ) ),
			esc_attr( Settings::OPTION ),
			esc_attr( $key ),
			(int) Settings::get( $key ),
			'ui_shell_max' === $key ? 3840 : 200
		);
	}

	public function portal_field( $args ): void {
		unset( $args );
		$html = wp_dropdown_pages(
			array(
				'name'              => esc_attr( Settings::OPTION . '[portal_page_id]' ),
				'id'                => esc_attr( self::field_id( 'portal_page_id' ) ),
				'class'             => esc_attr( Ui::select_class() ),
				'selected'          => (int) Settings::get( 'portal_page_id' ),
				'show_option_none'  => esc_html__( '— None —', 'rooster-lms' ),
				'option_none_value' => '0',
				'post_status'       => array( 'publish', 'private' ),
				'echo'              => 0,
			)
		);
		echo wp_kses( '' !== $html ? $html : self::no_pages_html( 'portal_page_id', __( '— None —', 'rooster-lms' ) ), Kses::admin() );
	}

	private static function no_pages_html( string $key, string $none ): string {
		self::$no_pages[ $key ] = true;
		return '<input type="hidden" name="' . esc_attr( Settings::OPTION . '[' . $key . ']' ) . '" value="0" />'
			. '<select id="' . esc_attr( self::field_id( $key ) ) . '" class="' . esc_attr( Ui::select_class() ) . '" disabled><option>' . esc_html( $none ) . '</option></select>';
	}

	public function account_field( $args ): void {
		unset( $args );
		$current = (int) Settings::get( 'account_page_id' );
		$html    = wp_dropdown_pages(
			array(
				'name'              => esc_attr( Settings::OPTION . '[account_page_id]' ),
				'id'                => esc_attr( self::field_id( 'account_page_id' ) ),
				'class'             => esc_attr( Ui::select_class() ),
				'selected'          => (int) $current,
				'show_option_none'  => esc_html__( '— None —', 'rooster-lms' ),
				'option_none_value' => '0',
				'post_status'       => array( 'publish', 'private' ),
				'echo'              => 0,
			)
		);
		echo wp_kses( '' !== $html ? $html : self::no_pages_html( 'account_page_id', __( '— None —', 'rooster-lms' ) ), Kses::admin() );
		if ( $current <= 0 ) {
			$url = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::CREATE_ACCOUNT_PAGE ), self::CREATE_ACCOUNT_PAGE );
			echo ' ' . wp_kses(
				Ui::button(
					__( 'Create account page', 'rooster-lms' ),
					'secondary',
					array(
						'href'  => $url,
						'class' => 'rooster-lms-create-account-page',
					)
				),
				Kses::admin()
			);
		} else {
			$link = get_permalink( $current );
			if ( is_string( $link ) ) {
				echo ' <a href="' . esc_url( $link ) . '">' . esc_html__( 'View the page', 'rooster-lms' ) . '</a>';
			}
		}
	}

	public function create_account_page(): void {
		if ( ! current_user_can( AdminModule::SETTINGS_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::CREATE_ACCOUNT_PAGE );
		$back = AdminModule::page_url( AdminModule::SETTINGS_SLUG );
		if ( \RoosterLMS\Account\AccountUrls::has_page() ) {
			AdminPost::redirect( $back, 'account_page_exists' );
			return;
		}
		$page = self::insert_account_page();
		AdminPost::redirect( $back, $page > 0 ? 'account_page_created' : \RoosterLMS\Domain\ErrorCode::DB->value );
	}

	public static function insert_account_page(): int {
		$page = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => __( 'My account', 'rooster-lms' ),
				'post_name'    => sanitize_title( _x( 'my-account', 'account page slug', 'rooster-lms' ) ),
				'post_content' => '<!-- wp:rooster-lms/account /-->',
			),
			true
		);
		if ( is_wp_error( $page ) || (int) $page <= 0 ) {
			return 0;
		}
		Settings::update( array( 'account_page_id' => (int) $page ) );
		return (int) $page;
	}

	public function roles_field( $args ): void {
		unset( $args );
		$chosen = (array) Settings::get( 'manageable_roles_extra' );
		$base   = array( 'subscriber', 'customer', \RoosterLMS\Orgs\Roles::LEARNER, \RoosterLMS\Orgs\Roles::STAFF );
		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Roles managers may manage', 'rooster-lms' ) . '</legend>';
		echo '<input type="hidden" name="' . esc_attr( Settings::OPTION ) . '[manageable_roles_extra][]" value="" />';
		$offered = 0;
		$items   = '';
		foreach ( wp_roles()->get_names() as $role => $label ) {
			$role = (string) $role;
			if ( in_array( $role, $base, true ) || ProtectedAccounts::role_is_site_level( $role ) ) {
				continue;
			}
			++$offered;
			$items .= Ui::check( '<input type="checkbox" name="' . esc_attr( Settings::OPTION ) . '[manageable_roles_extra][]" value="' . esc_attr( $role ) . '"' . checked( in_array( $role, $chosen, true ), true, false ) . ' />', esc_html( translate_user_role( (string) $label ) ), array( 'class' => 'rooster-lms-role' ) ) . ' ';
		}
		if ( '' !== $items ) {
			echo wp_kses( Ui::checks( $items, array( 'inline' => true ) ), Kses::admin() );
		}
		if ( 0 === $offered ) {
			echo '<p>' . esc_html__( 'No other role qualifies.', 'rooster-lms' ) . '</p>';
		}
		echo '</fieldset>';
	}

	public function portal_tabs_field( $args ): void {
		unset( $args );
		$hidden = PortalTabs::site_hidden();
		echo '<fieldset class="rooster-lms-portal-tabs"><legend class="screen-reader-text">' . esc_html__( 'Portal tabs', 'rooster-lms' ) . '</legend>';
		echo '<input type="hidden" name="' . esc_attr( Settings::OPTION ) . '[portal_tabs_shown][]" value="" />';
		$grid = \RoosterLMS\UI\Ui::kit_markup();
		if ( $grid ) {
			echo '<div class="rooster-admin-checks">';
		}
		foreach ( PortalTabs::offered() as $slug => $label ) {
			$locked = in_array( $slug, PortalTabs::LOCKED, true );
			$why = self::field_id( 'portal_tab_' . $slug ) . '-reason';
			$sw  = \RoosterLMS\UI\Ui::kit_toggle( Settings::OPTION . '[portal_tabs_shown][]', $locked || ! in_array( $slug, $hidden, true ), array( 'id' => self::field_id( 'portal_tab_' . $slug ), 'value' => $slug, 'hidden' => false, 'disabled' => $locked, 'label' => $label ) + ( $locked ? array( 'attrs' => array( 'aria-describedby' => $why ) ) : array() ) );
			$kit = null !== $sw ? '<div class="rooster-admin-checks__item rooster-lms-portal-tabs__tab" data-tab="' . esc_attr( $slug ) . '">' . $sw . ( $locked ? ' <span class="description rooster-admin-reason" id="' . esc_attr( $why ) . '">' . esc_html__( 'Always shown', 'rooster-lms' ) . '</span>' : '' ) . '</div>' : null;
			if ( null !== $kit ) {
				echo wp_kses( $kit, \RoosterLMS\UI\Kses::admin() );
			} else {
				printf(
					'<div class="rooster-lms-portal-tabs__tab" data-tab="%2$s"><label class="rooster-lms-toggle"><input class="rooster-lms-toggle__input" type="checkbox" role="switch" id="%3$s" name="%1$s[portal_tabs_shown][]" value="%2$s"%4$s%5$s /> <span class="rooster-lms-toggle__label">%6$s</span></label>%7$s</div>',
					esc_attr( Settings::OPTION ),
					esc_attr( $slug ),
					esc_attr( self::field_id( 'portal_tab_' . $slug ) ),
					checked( $locked || ! in_array( $slug, $hidden, true ), true, false ),
					$locked ? ' disabled="disabled"' : '',
					esc_html( $label ),
					$locked ? ' <span class="description">' . esc_html__( 'Always shown', 'rooster-lms' ) . '</span>' : ''
				);
			}
		}
		if ( $grid ) {
			echo '</div>';
		}
		echo '</fieldset>';
	}

	public function learner_menu_field( $args ): void {
		unset( $args );
		$hidden = Sections::hidden();
		echo '<fieldset class="rooster-lms-learner-menu"><legend class="screen-reader-text">' . esc_html__( 'Learner menu', 'rooster-lms' ) . '</legend>';
		echo '<input type="hidden" name="' . esc_attr( Settings::OPTION ) . '[learner_menu_shown][]" value="" />';
		$grid = \RoosterLMS\UI\Ui::kit_markup();
		if ( $grid ) {
			echo '<div class="rooster-admin-checks">';
		}
		foreach ( Sections::offered() as $slug => $label ) {
			$sw  = \RoosterLMS\UI\Ui::kit_toggle( Settings::OPTION . '[learner_menu_shown][]', ! in_array( $slug, $hidden, true ), array( 'id' => self::field_id( 'learner_menu_' . $slug ), 'value' => $slug, 'hidden' => false, 'label' => $label ) );
			$kit = null !== $sw ? '<div class="rooster-admin-checks__item rooster-lms-learner-menu__entry" data-entry="' . esc_attr( $slug ) . '">' . $sw . '</div>' : null;
			if ( null !== $kit ) {
				echo wp_kses( $kit, \RoosterLMS\UI\Kses::admin() );
			} else {
				printf(
					'<div class="rooster-lms-learner-menu__entry" data-entry="%2$s"><label class="rooster-lms-toggle"><input class="rooster-lms-toggle__input" type="checkbox" role="switch" id="%3$s" name="%1$s[learner_menu_shown][]" value="%2$s"%4$s /> <span class="rooster-lms-toggle__label">%5$s</span></label></div>',
					esc_attr( Settings::OPTION ),
					esc_attr( $slug ),
					esc_attr( self::field_id( 'learner_menu_' . $slug ) ),
					checked( ! in_array( $slug, $hidden, true ), true, false ),
					esc_html( $label )
				);
			}
		}
		if ( $grid ) {
			echo '</div>';
		}
		echo '</fieldset>';
	}

	public function catalogue_filters_field( $args ): void {
		unset( $args );
		$titles = \RoosterLMS\Display\CataloguePanel::titles();
		$rows   = array();
		foreach ( \RoosterLMS\Display\CataloguePanel::layout() as $slug => $on ) {
			$rows[] = array(
				'key'       => $slug,
				'label'     => $titles[ \RoosterLMS\Display\CataloguePanel::PANEL_KEYS[ $slug ] ?? $slug ],
				'show'      => $on,
				'show_name' => Settings::OPTION . '[catalogue_filters_on][' . $slug . ']',
			);
		}
		if ( Ui::kit_markup() && function_exists( 'rooster_admin_ordered_list' ) ) {
			echo wp_kses(
				rooster_admin_ordered_list(
					$rows,
					array(
						'id'      => 'rooster-lms-catalogue-filters',
						'label'   => __( 'Sidebar filters', 'rooster-lms' ),
						'name'    => Settings::OPTION . '[catalogue_filter_order]',
						'default' => Settings::FILTER_ORDER,
					)
				),
				Kses::admin()
			);
			return;
		}
		echo '<fieldset class="rooster-lms-catalogue-filters-order"><legend class="screen-reader-text">' . esc_html__( 'Sidebar filters', 'rooster-lms' ) . '</legend>';
		foreach ( $rows as $row ) {
			printf(
				'<div class="rooster-lms-catalogue-filters-order__row" data-filter="%2$s"><input type="hidden" name="%1$s[catalogue_filter_order][]" value="%2$s" /><label class="rooster-lms-toggle"><input class="rooster-lms-toggle__input" type="checkbox" role="switch" id="%3$s" name="%4$s" value="1"%5$s /> <span class="rooster-lms-toggle__label">%6$s</span></label></div>',
				esc_attr( Settings::OPTION ),
				esc_attr( $row['key'] ),
				esc_attr( self::field_id( 'catalogue_filter_' . $row['key'] ) ),
				esc_attr( $row['show_name'] ),
				checked( $row['show'], true, false ),
				esc_html( $row['label'] )
			);
		}
		echo '</fieldset>';
	}

	public function verify_fields_field( $args ): void {
		unset( $args );
		$chosen = (array) Settings::get( 'certificate_verify_fields' );
		$labels = self::verify_field_labels();
		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Verification shows', 'rooster-lms' ) . '</legend>';
		echo '<input type="hidden" name="' . esc_attr( Settings::OPTION ) . '[certificate_verify_fields][]" value="" />';
		$items = '';
		foreach ( Settings::VERIFY_FIELDS as $field ) {
			$items .= Ui::check( '<input type="checkbox" name="' . esc_attr( Settings::OPTION ) . '[certificate_verify_fields][]" value="' . esc_attr( $field ) . '"' . checked( in_array( $field, $chosen, true ), true, false ) . ' />', esc_html( $labels[ $field ] ?? $field ), array( 'class' => 'rooster-lms-role' ) ) . ' ';
		}
		echo wp_kses( Ui::checks( $items, array( 'inline' => true ) ), Kses::admin() );
		echo '</fieldset>';
	}

	public static function verify_field_labels(): array {
		return array(
			'learner_name' => __( 'Learner\'s name', 'rooster-lms' ),
			'course_title' => __( 'Course', 'rooster-lms' ),
			'completed_on' => __( 'Completion date', 'rooster-lms' ),
			'org_name'     => __( 'Organisation', 'rooster-lms' ),
			'expires_on'   => __( 'Expiry date', 'rooster-lms' ),
			'score'        => __( 'Score (final-quiz courses)', 'rooster-lms' ),
		);
	}

	public function default_template_field( $args ): void {
		$key     = is_array( $args ) ? (string) ( $args['key'] ?? '' ) : '';
		$kind    = 'attendance_default_tpl' === $key ? \RoosterLMS\Certificates\CertTemplateKind::ATTENDANCE : \RoosterLMS\Certificates\CertTemplateKind::COURSE;
		$current = (int) Settings::get( $key );
		$html    = '<select name="' . esc_attr( Settings::OPTION . '[' . $key . ']' ) . '" id="' . esc_attr( self::field_id( $key ) ) . '" class="' . esc_attr( Ui::select_class() ) . '"><option value="0">' . esc_html__( '— Built-in —', 'rooster-lms' ) . '</option>';
		foreach ( \RoosterLMS\Domain\Services::cert_templates()->choices( $kind ) as $post_id => $title ) {
			$html .= '<option value="' . (int) $post_id . '"' . selected( $current, (int) $post_id, false ) . '>' . esc_html( '' !== $title ? $title : '#' . $post_id ) . '</option>';
		}
		echo wp_kses( $html . '</select>', Kses::admin() );
	}

	public function verify_page_field( $args ): void {
		unset( $args );
		$html = wp_dropdown_pages(
			array(
				'name'              => esc_attr( Settings::OPTION . '[certificate_verify_page_id]' ),
				'id'                => esc_attr( self::field_id( 'certificate_verify_page_id' ) ),
				'class'             => esc_attr( Ui::select_class() ),
				'selected'          => (int) Settings::get( 'certificate_verify_page_id' ),
				'show_option_none'  => esc_html__( '— The certificate address —', 'rooster-lms' ),
				'option_none_value' => '0',
				'post_status'       => array( 'publish' ),
				'echo'              => 0,
			)
		);
		echo wp_kses( '' !== $html ? $html : self::no_pages_html( 'certificate_verify_page_id', __( '— The certificate address —', 'rooster-lms' ) ), Kses::admin() );
	}

	public function capability( $capability ): string {
		unset( $capability );
		return AdminModule::SETTINGS_CAP;
	}

	private static function field_id( string $key ): string {
		return 'rooster-lms-' . str_replace( '_', '-', $key );
	}

	public function render(): void {
		if ( ! current_user_can( AdminModule::SETTINGS_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			wp_die( esc_html__( 'Sorry, you are not allowed to change the Rooster LMS settings.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$tabs = self::tabs();
		$tab  = Tabs::current( $tabs, array( 'default' => self::TAB_DEFAULT ) );
		$board = Ui::chrome() && method_exists( '\Rooster\Admin\Board', 'start' );
		Page::open(
			'settings',
			array(
				'class' => 'rooster-lms-settings',
				'board' => false,
			)
		);
		settings_errors();
		Tabs::strip( 'settings', $tabs, $tab, array( 'label' => __( 'Settings sections', 'rooster-lms' ) ) );
		if ( $board ) {
			\Rooster\Admin\Board::start( 'rooster-lms/settings' );
		}
		self::sections( $tab );
		if ( $board ) {
			\Rooster\Admin\Board::end();
		}
		Page::close();
	}

	private static function form_fields(): string {
		return '<input type="hidden" name="option_page" value="' . esc_attr( self::GROUP ) . '" />'
			. '<input type="hidden" name="action" value="update" />'
			. '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::GROUP . '-options' ) ) . '" />'
			. wp_referer_field( false );
	}

	private static function field_rows( array $fields ): void {
		$rows = array();
		foreach ( $fields as $field ) {
			if ( ! is_callable( $field['callback'] ?? null ) ) {
				continue;
			}
			$args    = is_array( $field['args'] ?? null ) ? $field['args'] : array();
			$for     = is_string( $args['label_for'] ?? null ) ? $args['label_for'] : '';
			$control = \RoosterLMS\UI\Output::capture( static fn() => call_user_func( $field['callback'], $args ) );
			$help    = is_callable( $args['help'] ?? null ) ? (array) call_user_func( $args['help'], $args ) : array();
			$opts    = '' !== $for ? array( 'for' => $for ) : array( 'id' => 'rooster-lms-setting-' . sanitize_html_class( (string) ( $field['id'] ?? '' ) ) . '-row' );
			$rows[]  = Field::row(
				(string) ( $field['title'] ?? '' ),
				$control,
				is_array( $help['help'] ?? null ) ? array_map( 'strval', $help['help'] ) : (string) ( $help['help'] ?? '' ),
				$opts + array(
					'help_html' => ! empty( $help['html'] ),
					'role'      => (string) ( $help['role'] ?? '' ),
					'reason'    => (string) ( $help['reason'] ?? '' ),
				)
			);
		}
		Card::rows( $rows );
	}

	public static function tabs(): array {
		$tabs = array(
			'general'      => __( 'General', 'rooster-lms' ),
			'content'      => __( 'Content and media', 'rooster-lms' ),
			'account'      => __( 'Account and portal', 'rooster-lms' ),
			'access'       => __( 'Roles and access', 'rooster-lms' ),
			'emails'       => __( 'E-mails', 'rooster-lms' ),
			'appearance'   => __( 'Appearance', 'rooster-lms' ),
			'integrations' => __( 'Integrations', 'rooster-lms' ),
		);
		global $wp_settings_sections;
		foreach ( (array) ( $wp_settings_sections[ AdminModule::SETTINGS_SLUG ] ?? array() ) as $section ) {
			if ( self::TAB_OTHER === self::tab_of( (string) ( $section['id'] ?? '' ) ) ) {
				$tabs[ self::TAB_OTHER ] = __( 'Other settings', 'rooster-lms' );
				break;
			}
		}
		return $tabs;
	}

	public static function tab_of( string $section ): string {
		foreach ( self::TABS as $tab => $sections ) {
			if ( in_array( $section, $sections, true ) ) {
				return $tab;
			}
		}
		return self::TAB_OTHER;
	}

	private static function sections( string $tab ): void {
		global $wp_settings_sections, $wp_settings_fields;
		$page = AdminModule::SETTINGS_SLUG;
		foreach ( (array) ( $wp_settings_sections[ $page ] ?? array() ) as $section ) {
			$id = (string) ( $section['id'] ?? '' );
			if ( self::tab_of( $id ) !== $tab ) {
				continue;
			}
			$card   = self::CARDS[ $id ] ?? '';
			$fields = (array) ( $wp_settings_fields[ $page ][ $id ] ?? array() );
			$form   = 'rooster-lms-settings-form-' . sanitize_html_class( str_replace( '_', '-', $id ) );
			$kit    = '' === $card && Ui::kit_markup() && function_exists( 'rooster_admin_card_open_html' );
			if ( '' !== $card ) {
				Card::open(
					'settings',
					$card,
					array(
						'class'   => 'rooster-lms-settings-section',
						'actions' => self::card_actions( $id ),
					)
				);
			} elseif ( $kit ) {
				echo wp_kses( rooster_admin_card_open_html( '', '' !== (string) ( $section['title'] ?? '' ) ? (string) $section['title'] : __( 'Other settings', 'rooster-lms' ), array( 'dom_id' => $id ) ), Kses::admin() );
			} elseif ( '' !== (string) ( $section['title'] ?? '' ) ) {
				echo '<h2>' . esc_html( (string) $section['title'] ) . '</h2>';
			}
			if ( array() !== $fields ) {
				echo wp_kses( '<form method="post" action="' . esc_url( admin_url( 'options.php' ) ) . '" id="' . esc_attr( $form ) . '">' . self::form_fields(), Kses::admin() );
			}
			if ( is_callable( $section['callback'] ?? null ) ) {
				call_user_func( $section['callback'], $section );
			}
			if ( array() !== $fields ) {
				self::field_rows( $fields );
				echo '</form>';
			}
			$note = '' !== $card ? self::note( $id ) : '';
			$save = array() !== $fields ? Ui::button(
				__( 'Save changes', 'rooster-lms' ),
				'primary',
				array(
					'type' => 'submit',
					'form' => $form,
				)
			) : '';
			if ( '' !== $card ) {
				if ( '' !== $note || '' !== $save ) {
					Card::footer();
				}
				if ( '' !== $note ) {
					Card::note( $note );
				}
				if ( '' !== $save ) {
					echo wp_kses( $save, Kses::admin() );
				}
				Card::close();
			} elseif ( $kit ) {
				echo wp_kses( ( '' !== $save ? rooster_admin_card_footer_html() . $save : '' ) . rooster_admin_card_close_html(), Kses::admin() );
			} elseif ( '' !== $save ) {
				echo wp_kses( '<p class="submit">' . $save . '</p>', Kses::admin() );
			}
		}
	}

	public function section_intro(): void {
		echo wp_kses( Notices::message_html( 'warning', __( 'Changing a base changes every existing link to your courses, lessons and categories; old links are not redirected.', 'rooster-lms' ) ), Kses::admin() );
	}

	public function base_field( $args ): void {
		$key = is_array( $args ) && isset( $args['key'] ) && in_array( $args['key'], self::BASES, true ) ? (string) $args['key'] : '';
		if ( '' === $key ) {
			return;
		}
		printf(
			'<input type="text" id="%1$s" name="%2$s[%3$s]" value="%4$s" maxlength="%5$d" class="' . esc_attr( Ui::input_class( 'regular-text code', array( 'medium' => true, 'code' => true ) ) ) . '" required dir="auto" />',
			esc_attr( self::field_id( $key ) ),
			esc_attr( Settings::OPTION ),
			esc_attr( $key ),
			esc_attr( Settings::base( $key ) ),
			(int) self::BASE_MAX
		);
	}

	public function postal_address_field( $args ): void {
		unset( $args );
		printf(
			'<textarea id="%1$s" name="%2$s[mail_postal_address]" rows="3" maxlength="%3$d" class="%4$s" dir="auto" placeholder="%5$s">%6$s</textarea>',
			esc_attr( self::field_id( 'mail_postal_address' ) ),
			esc_attr( Settings::OPTION ),
			(int) Settings::POSTAL_MAX,
			esc_attr( Ui::textarea_class( 'large-text' ) ),
			esc_attr( \RoosterLMS\Notify\BrandedRenderer::store_address() ),
			esc_textarea( (string) Settings::get( 'mail_postal_address' ) )
		);
	}

	public function flag_field( $args ): void {
		$key = is_array( $args ) && isset( $args['key'] ) && in_array( $args['key'], self::FLAGS, true ) ? (string) $args['key'] : '';
		if ( '' === $key ) {
			return;
		}
		$labels = array(
			'show_learner_counts'      => __( 'Show learner counts on course cards', 'rooster-lms' ),
			'private_catalogue'        => __( 'Private catalogue: hide course titles from visitors who are not logged in', 'rooster-lms' ),
			'org_catalogue_listing'    => __( 'Members see every course in their organisation\'s catalogue, not only the courses assigned to them', 'rooster-lms' ),
			'learner_own_courses'      => __( 'Logged-in learners see only their own courses in course lists', 'rooster-lms' ),
			'delete_data_on_uninstall' => __( 'Delete all Rooster LMS data when the plugin is deleted', 'rooster-lms' ),
			'brand_member_mail'        => __( 'Wrap other plugins\' e-mails to organisation members in their organisation\'s branding', 'rooster-lms' ),
			'keep_managers_out_admin'  => __( 'Send organisation managers, instructors and reporters to the portal page instead of wp-admin', 'rooster-lms' ),
			'learner_role'             => __( 'Give members the Rooster learner or organisation staff role (accounts whose only role is Subscriber)', 'rooster-lms' ),
			'staff_course_access'      => __( 'Administrators use every course, and course editors the courses they can edit, past every lock', 'rooster-lms' ),
			'manager_course_access'    => __( 'Organisation managers use every course of their organisation\'s catalogue, past every lock', 'rooster-lms' ),
			'search_all_languages'     => __( 'Course searches also find courses by their text in the other languages', 'rooster-lms' ),
			'offers_soft_optin'        => __( 'Tick "Tell me about related lessons" in advance for buyers at checkout', 'rooster-lms' ),
			'person_links_new_tab'     => __( 'Open persons\' social and web links in a new tab', 'rooster-lms' ),
			'gravatar'                 => __( 'Show Gravatar pictures for people without a photo of their own', 'rooster-lms' ),
			'person_redirects'         => __( 'Send the old addresses of imported person posts and committee archives to the new pages', 'rooster-lms' ),
		);
		$kit = \RoosterLMS\UI\Ui::kit_toggle( Settings::OPTION . '[' . $key . ']', true === Settings::get( $key ), array( 'id' => self::field_id( $key ), 'label' => $labels[ $key ] ) );
		if ( null !== $kit ) {
			echo wp_kses( $kit, \RoosterLMS\UI\Kses::admin() );
		} else {
			printf(
				'<input type="hidden" name="%1$s[%2$s]" value="0" /><label class="rooster-lms-toggle"><input class="rooster-lms-toggle__input" type="checkbox" role="switch" id="%3$s" name="%1$s[%2$s]" value="1"%4$s /> <span class="rooster-lms-toggle__label">%5$s</span></label>',
				esc_attr( Settings::OPTION ),
				esc_attr( $key ),
				esc_attr( self::field_id( $key ) ),
				checked( true === Settings::get( $key ), true, false ),
				esc_html( $labels[ $key ] )
			);
		}
	}

	public static function sanitize_option( $input ): array {
		$form = Request::posted_nonce_valid( '_wpnonce', self::GROUP . '-options' ) && self::GROUP === Request::posted_key( 'option_page' );
		return self::sanitize( $input, $form );
	}

	public static function sanitize( $input, bool $form = true ): array {
		$stored = Settings::all();
		if ( ! is_array( $input ) ) {
			return $stored;
		}
		if ( 'custom' === ( $input['ui_primary'] ?? null ) ) {
			$hex                 = is_scalar( $input['ui_primary_hex'] ?? null ) ? (string) sanitize_hex_color( (string) $input['ui_primary_hex'] ) : '';
			$input['ui_primary'] = '' !== $hex ? $hex : $stored['ui_primary'];
		}
		unset( $input['ui_primary_hex'] );
		$merged = array_merge( $stored, array_intersect_key( $input, $stored ) );
		if ( $form ) {
			$merged = self::sanitize_m3( $input, $merged, $stored );
			$merged = self::sanitize_m4( $input, $merged, $stored );
		}
		$wanted = array();
		foreach ( self::BASES as $key ) {
			$merged[ $key ] = $stored[ $key ];
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$candidate = is_scalar( $input[ $key ] ) ? sanitize_title( (string) $input[ $key ] ) : '';
			if ( $candidate !== $stored[ $key ] ) {
				$wanted[ $key ] = $candidate;
			}
		}
		foreach ( $wanted as $key => $candidate ) {
			$others = array();
			foreach ( self::BASES as $other ) {
				if ( $other !== $key ) {
					$others[] = (string) ( $wanted[ $other ] ?? $stored[ $other ] );
				}
			}
			$problem = self::base_problem( $candidate, $others );
			if ( '' === $problem ) {
				$merged[ $key ] = $candidate;
				continue;
			}
			self::error(
				sprintf(
					/* translators: 1: setting name, 2: the refused value, 3: why it was refused. */
					__( '%1$s "%2$s" was not saved: %3$s The previous value is kept.', 'rooster-lms' ),
					self::base_label( $key ),
					urldecode( $candidate ),
					$problem
				)
			);
		}
		return Settings::sanitize( $merged );
	}

	public const NOT_ON_FORM = array( 'lms_portal_alias', 'legacy_routes' );

	public static function sanitize_m3( array $input, array $merged, array $stored ): array {
		foreach ( self::NOT_ON_FORM as $key ) {
			$merged[ $key ] = $stored[ $key ];
		}
		if ( array_key_exists( 'portal_page_id', $input ) ) {
			$page = is_scalar( $input['portal_page_id'] ) ? absint( $input['portal_page_id'] ) : 0;
			$post = $page > 0 ? get_post( $page ) : null;
			if ( $page > 0 && ( ! $post instanceof \WP_Post || 'page' !== $post->post_type || ! in_array( $post->post_status, array( 'publish', 'private' ), true ) ) ) {
				$page = (int) $stored['portal_page_id'];
				self::error( __( 'The portal page was not saved: choose a published page. The previous page is kept.', 'rooster-lms' ), 'rooster_lms_invalid_page' );
			}
			$merged['portal_page_id'] = $page;
		}
		if ( array_key_exists( 'account_page_id', $input ) ) {
			$page = is_scalar( $input['account_page_id'] ) ? absint( $input['account_page_id'] ) : 0;
			$post = $page > 0 ? get_post( $page ) : null;
			if ( $page > 0 && ( ! $post instanceof \WP_Post || 'page' !== $post->post_type || ! in_array( $post->post_status, array( 'publish', 'private' ), true ) ) ) {
				$page = (int) $stored['account_page_id'];
				self::error( __( 'The account page was not saved: choose a published page. The previous page is kept.', 'rooster-lms' ), 'rooster_lms_invalid_page' );
			}
			$merged['account_page_id'] = $page;
		}
		if ( array_key_exists( 'manageable_roles_extra', $input ) ) {
			$roles = array();
			foreach ( is_array( $input['manageable_roles_extra'] ) ? $input['manageable_roles_extra'] : array() as $role ) {
				$role = is_string( $role ) ? sanitize_key( $role ) : '';
				if ( '' !== $role && wp_roles()->is_role( $role ) && ! ProtectedAccounts::role_is_site_level( $role ) && ! in_array( $role, $roles, true ) ) {
					$roles[] = $role;
				}
			}
			$merged['manageable_roles_extra'] = is_array( $input['manageable_roles_extra'] ) ? $roles : $stored['manageable_roles_extra'];
		}
		foreach ( array( 'notify_delay_minutes', 'offers_weekly_cap' ) as $number ) {
			if ( array_key_exists( $number, $input ) && ! is_numeric( $input[ $number ] ) ) {
				$merged[ $number ] = $stored[ $number ];
			}
		}
		if ( array_key_exists( 'portal_tabs_shown', $input ) ) {
			$shown = PortalTabs::clean_list( is_array( $input['portal_tabs_shown'] ) ? $input['portal_tabs_shown'] : array() );
			$offered                      = array_diff( array_keys( PortalTabs::offered() ), PortalTabs::LOCKED );
			$kept                         = array_diff( PortalTabs::clean_list( $stored['portal_tabs_hidden'] ?? array() ), $offered );
			$merged['portal_tabs_hidden'] = PortalTabs::clean_list( array_merge( $kept, array_diff( $offered, $shown ) ) );
		}
		if ( array_key_exists( 'learner_menu_shown', $input ) ) {
			$shown                         = Sections::clean_hidden( is_array( $input['learner_menu_shown'] ) ? $input['learner_menu_shown'] : array() );
			$offered                       = array_keys( Sections::offered() );
			$kept                          = array_diff( Sections::clean_hidden( $stored['learner_menu_hidden'] ?? array() ), $offered );
			$merged['learner_menu_hidden'] = Sections::clean_hidden( array_merge( $kept, array_diff( $offered, $shown ) ) );
		}
		if ( array_key_exists( 'catalogue_filter_order', $input ) ) {
			$order                            = is_array( $input['catalogue_filter_order'] ) ? array_values( array_unique( array_intersect( array_filter( $input['catalogue_filter_order'], 'is_string' ), Settings::FILTER_ORDER ) ) ) : array();
			$order                            = array_merge( $order, array_diff( Settings::FILTER_ORDER, $order ) );
			$on                               = is_array( $input['catalogue_filters_on'] ?? null ) ? array_map( 'strval', array_keys( $input['catalogue_filters_on'] ) ) : array();
			$merged['catalogue_filter_order'] = $order;
			$merged['catalogue_filters']      = array_values( array_intersect( $order, $on ) );
		}
		return $merged;
	}

	public static function sanitize_m4( array $input, array $merged, array $stored ): array {
		foreach ( array( 'certificate_default_tpl', 'attendance_default_tpl' ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$tpl            = is_scalar( $input[ $key ] ) ? absint( $input[ $key ] ) : 0;
				$ok             = 0 === $tpl || ( \RoosterLMS\Content\PostTypes::CERTIFICATE_TPL === get_post_type( $tpl ) && 'publish' === get_post_status( $tpl ) );
				$merged[ $key ] = $ok ? $tpl : (int) ( $stored[ $key ] ?? 0 );
			}
		}
		if ( array_key_exists( 'certificate_verify_page_id', $input ) ) {
			$page = is_scalar( $input['certificate_verify_page_id'] ) ? absint( $input['certificate_verify_page_id'] ) : 0;
			$post = $page > 0 ? get_post( $page ) : null;
			if ( $page > 0 && ( ! $post instanceof \WP_Post || 'page' !== $post->post_type || 'publish' !== $post->post_status ) ) {
				$page = (int) $stored['certificate_verify_page_id'];
				self::error( __( 'The verification page was not saved: choose a published page. The previous page is kept.', 'rooster-lms' ), 'rooster_lms_invalid_page' );
			}
			$merged['certificate_verify_page_id'] = $page;
		}
		if ( array_key_exists( 'certificate_verify_fields', $input ) ) {
			$fields = array();
			foreach ( is_array( $input['certificate_verify_fields'] ) ? $input['certificate_verify_fields'] : array() as $field ) {
				$field = is_string( $field ) ? sanitize_key( $field ) : '';
				if ( '' !== $field ) {
					$fields[] = $field;
				}
			}
			$merged['certificate_verify_fields'] = is_array( $input['certificate_verify_fields'] ) ? $fields : $stored['certificate_verify_fields'];
		}
		return $merged;
	}

	public static function base_problem( string $base, array $others ): string {
		$length = mb_strlen( urldecode( $base ) );
		if ( $length < 1 || $length > self::BASE_MAX ) {
			/* translators: %d: most characters. */
			return sprintf( __( 'a base needs 1 to %d letters, digits or hyphens.', 'rooster-lms' ), self::BASE_MAX );
		}
		if ( in_array( $base, self::RESERVED, true ) ) {
			return __( 'it is reserved for another address of the site.', 'rooster-lms' );
		}
		if ( in_array( $base, $others, true ) ) {
			return __( 'another Rooster LMS base already uses it.', 'rooster-lms' );
		}
		foreach ( array( 'category_base', 'tag_base' ) as $option ) {
			if ( self::slug_matches( $base, array( (string) get_option( $option, '' ) ) ) ) {
				return 'category_base' === $option
					? __( 'it is the category base of the Permalinks settings.', 'rooster-lms' )
					: __( 'it is the tag base of the Permalinks settings.', 'rooster-lms' );
			}
		}
		$page = get_page_by_path( $base );
		if ( $page instanceof \WP_Post && 'trash' !== $page->post_status ) {
			/* translators: %s: page title. */
			return sprintf( __( 'the page "%s" has that address.', 'rooster-lms' ), wp_strip_all_tags( get_the_title( $page ) ) );
		}
		$portal = (int) Settings::get( 'portal_page_id' );
		if ( $portal > 0 && self::slug_matches( $base, array( (string) get_page_uri( $portal ) ) ) ) {
			return __( 'the learner portal page has that address.', 'rooster-lms' );
		}
		$ours = array( PostTypes::COURSE, Taxonomies::COURSE_CATEGORY, Taxonomies::LESSON_CATEGORY );
		foreach ( get_post_types( array(), 'objects' ) as $name => $type ) {
			if ( in_array( $name, $ours, true ) ) {
				continue;
			}
			$slugs = array();
			if ( is_array( $type->rewrite ) && isset( $type->rewrite['slug'] ) ) {
				$slugs[] = (string) $type->rewrite['slug'];
			}
			if ( is_string( $type->has_archive ) && '' !== $type->has_archive ) {
				$slugs[] = $type->has_archive;
			}
			if ( self::slug_matches( $base, $slugs ) ) {
				/* translators: %s: post type name. */
				return sprintf( __( 'the content type "%s" uses that address.', 'rooster-lms' ), (string) $type->labels->name );
			}
		}
		foreach ( get_taxonomies( array(), 'objects' ) as $name => $taxonomy ) {
			if ( in_array( $name, $ours, true ) || ! is_array( $taxonomy->rewrite ) || ! isset( $taxonomy->rewrite['slug'] ) ) {
				continue;
			}
			if ( self::slug_matches( $base, array( (string) $taxonomy->rewrite['slug'] ) ) ) {
				/* translators: %s: taxonomy name. */
				return sprintf( __( 'the taxonomy "%s" uses that address.', 'rooster-lms' ), (string) $taxonomy->labels->name );
			}
		}
		return '';
	}

	private static function slug_matches( string $base, array $slugs ): bool {
		foreach ( $slugs as $slug ) {
			$slug = trim( $slug, '/' );
			if ( '' !== $slug && in_array( $base, array( $slug, (string) strtok( $slug, '/' ) ), true ) ) {
				return true;
			}
		}
		return false;
	}

	private static function base_label( string $key ): string {
		return match ( $key ) {
			'course_base' => __( 'The course base', 'rooster-lms' ),
			'category_base' => __( 'The course category base', 'rooster-lms' ),
			'certificate_base' => __( 'The certificate base', 'rooster-lms' ),
			'person_base' => __( 'The person base', 'rooster-lms' ),
			default => __( 'The lesson category base', 'rooster-lms' ),
		};
	}

	private static function error( string $message, string $code = 'rooster_lms_invalid_base' ): void {
		if ( isset( self::$errors[ $message ] ) ) {
			return;
		}
		self::$errors[ $message ] = true;
		add_settings_error( Settings::OPTION, $code, $message, 'error' );
	}

	public function updated( $old_value, $value ): void {
		$old = Settings::sanitize( is_array( $old_value ) ? $old_value : array() );
		$new = Settings::sanitize( is_array( $value ) ? $value : array() );
		foreach ( self::BASES as $key ) {
			if ( $old[ $key ] !== $new[ $key ] ) {
				update_option( Migrator::FLUSH_OPTION, 1, true );
				break;
			}
		}
		if ( self::$purge_notice || ! Request::posted_nonce_valid( '_wpnonce', self::GROUP . '-options' ) || self::GROUP !== Request::posted_key( 'option_page' ) ) {
			return;
		}
		foreach ( self::CATALOGUE_FLAGS as $key ) {
			if ( $old[ $key ] !== $new[ $key ] ) {
				self::$purge_notice = true;
				add_filter( 'wp_redirect', array( $this, 'redirect_notice' ) );
				return;
			}
		}
	}

	public static function purge_notice_pending(): bool {
		return self::$purge_notice;
	}

	public static function reset(): void {
		self::$purge_notice = false;
		self::$errors       = array();
	}

	public function redirect_notice( $location ) {
		remove_filter( 'wp_redirect', array( $this, 'redirect_notice' ) );
		if ( ! is_string( $location ) || ! self::$purge_notice ) {
			return $location;
		}
		return Notices::url( $location, 'settings_purge_cache' );
	}
}
