<?php

namespace RoosterLMS\Admin\Courses;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\CoreList;
use RoosterLMS\Admin\Notices;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\StateViews;
use RoosterLMS\Admin\TranslationLinks;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Names;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Assets;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\TreeTable;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class CoursesPage {

	public const SLUG = 'rooster-lms-courses';

	public const PAGE = 'courses';

	public const CAP = 'edit_rooster_courses';

	public const VIEW_ARG     = 'status';
	public const CATEGORY_ARG = 'rl_cat';
	public const STATUS_ARG   = 'rl_status';
	public const AUTHOR_ARG   = 'rl_author';
	public const LANG_ARG     = 'rl_lang';
	public const SEARCH_ARG   = 'rl_s';

	public const STATUS = 'rooster_lms_course_status';

	public const BULK = 'rooster_lms_courses_bulk';

	public const BULK_MAX = 500;

	public const HANDLE = 'rooster-lms-courses-page';

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'admin_menu', array( $this, 'menu' ), 30 );
		add_action( 'pre_get_posts', array( self::class, 'redirect_core_list' ), 20 );
		TranslationLinks::register();
		add_action( 'admin_post_' . self::STATUS, array( self::class, 'status' ) );
		add_action( 'admin_post_' . self::BULK, array( self::class, 'bulk' ) );
		add_filter( 'parent_file', array( self::class, 'parent_file' ) );
		add_filter( 'submenu_file', array( self::class, 'submenu_file' ), 20 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'wp_insert_post', array( self::class, 'preset_category' ), 10, 3 );
	}

	public const NEW_CATEGORY_ARG = 'rl_category';

	public static function new_course_url( int $term_id = 0 ): string {
		$url = admin_url( 'post-new.php?post_type=' . PostTypes::COURSE );
		return $term_id > 0 ? add_query_arg( self::NEW_CATEGORY_ARG, $term_id, $url ) : $url;
	}

	public static function preset_category( $post_id, $post = null, $update = false ): void {
		if ( $update || ! is_admin() || ! $post instanceof \WP_Post || PostTypes::COURSE !== $post->post_type || 'auto-draft' !== $post->post_status ) {
			return;
		}
		$term = Request::int( self::NEW_CATEGORY_ARG );
		$tax  = get_taxonomy( \RoosterLMS\Content\Taxonomies::COURSE_CATEGORY );
		if ( $term <= 0 || false === $tax || ! current_user_can( (string) $tax->cap->assign_terms ) || ! get_term( $term, \RoosterLMS\Content\Taxonomies::COURSE_CATEGORY ) instanceof \WP_Term ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the taxonomy's assign_terms capability.
			return;
		}
		wp_set_object_terms( (int) $post_id, array( $term ), \RoosterLMS\Content\Taxonomies::COURSE_CATEGORY );
	}

	public static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	public static function is_current(): bool {
		return is_admin() && self::SLUG === (string) ( $GLOBALS['plugin_page'] ?? '' );
	}

	public function menu(): void {
		remove_submenu_page( AdminModule::PARENT, 'post-new.php?post_type=' . PostTypes::COURSE );
		add_submenu_page( '', __( 'Courses', 'rooster-lms' ), __( 'Courses', 'rooster-lms' ), self::CAP, self::SLUG, \RoosterLMS\UI\Admin\Page::screen( array( $this, 'render' ) ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- the course post type's primitive (Core\Capabilities, InstructorCaps).
	}

	public static function parent_file( $file ) {
		return self::is_current() ? AdminModule::PARENT : $file;
	}

	public static function submenu_file( $file ) {
		return self::is_current() ? AdminModule::PARENT : $file;
	}

	public static function redirect_core_list( $query = null ): void {
		if ( ! CoreList::is_list( $query, PostTypes::COURSE ) ) {
			return;
		}
		$vars   = CoreList::vars( $query, \RoosterLMS\Content\Taxonomies::COURSE_CATEGORY );
		$status = $vars['status'];
		$args   = array();
		if ( 'trash' === $status ) {
			$args[ self::VIEW_ARG ] = 'trash';
		} elseif ( in_array( $status, array( 'draft', 'pending' ), true ) ) {
			$args[ self::VIEW_ARG ] = 'draft';
		} elseif ( 'publish' === $status ) {
			$args[ self::VIEW_ARG ] = 'published';
		}
		if ( $vars['author'] > 0 ) {
			$args[ self::AUTHOR_ARG ] = $vars['author'];
		}
		$term = '' !== $vars['term'] ? get_term_by( 'slug', $vars['term'], \RoosterLMS\Content\Taxonomies::COURSE_CATEGORY ) : false;
		if ( $term instanceof \WP_Term ) {
			$category = \RoosterLMS\Domain\Services::category_repo()->for_term( (int) $term->term_id );
			if ( null !== $category ) {
				$args[ self::CATEGORY_ARG ] = $category->id;
			}
		}
		if ( '' !== $vars['search'] ) {
			$args[ self::SEARCH_ARG ] = $vars['search'];
		}
		$url    = self::url( $args );
		$notice = self::core_notice();
		if ( '' !== $notice[0] ) {
			$url = Notices::url( $url, $notice[0], $notice[1] );
		}
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( $url ), 302 );
		exit;
	}

	public static function core_notice(): array {
		list( $verb, $ids ) = CoreList::take( PostTypes::COURSE );
		if ( '' === $verb ) {
			return array( '', array() );
		}
		$words   = array(
			'trashed'   => 'trashed',
			'untrashed' => 'restored',
			'deleted'   => 'deleted',
		);
		$repo    = \RoosterLMS\Domain\Services::course_repo();
		$courses = 'deleted' === $verb ? array() : array_values( array_unique( array_filter( array_map( static fn( int $id ): int => $repo->id_for_post( $id ), $ids ) ) ) );
		$n       = array() !== $courses ? count( $courses ) : count( $ids );
		$key     = 1 === $n ? 'object_' . $words[ $verb ] : 'bulk_' . $words[ $verb ];
		if ( 'trashed' === $verb && 1 === count( $courses ) && current_user_can( 'delete_post', $ids[0] ) ) {
			Notices::set_detail(
				$key,
				array(
					'action_url'   => self::status_url( $courses[0], 'untrash' ),
					'action_label' => __( 'Undo', 'rooster-lms' ),
				)
			);
		}
		return array( $key, 1 === $n ? array() : array( $n, 0, 0 ) );
	}

	public static function status_url( int $course_id, string $op ): string {
		return add_query_arg(
			array(
				'action'   => self::STATUS,
				'course'   => $course_id,
				'op'       => $op,
				'_wpnonce' => wp_create_nonce( self::STATUS . '_' . $op ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	public static function status(): void {
		AdminPost::require_cap( self::CAP );
		$ops    = CourseStatus::OPS;
		$op     = substr( Request::check_referer_any( array_map( static fn( string $op ): string => self::STATUS . '_' . $op, $ops ) ), strlen( self::STATUS ) + 1 );
		$course = Request::posted_int( 'course' );
		if ( ! in_array( $op, $ops, true ) || Request::posted_key( 'op' ) !== $op ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$key = array(
			'trash'     => 'object_trashed',
			'untrash'   => 'object_restored',
			'delete'    => 'object_deleted',
			'archive'   => 'course_archived',
			'unarchive' => 'course_unarchived',
		)[ $op ];
		try {
			CourseStatus::apply( $course, $op );
		} catch ( \RoosterLMS\Domain\DomainError $e ) {
			if ( 'archive' === $op && 'trashed' === ( $e->data['reason'] ?? '' ) ) {
				$key = 'course_archive_trashed';
			} else {
				wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => \RoosterLMS\Domain\ErrorCode::NOT_FOUND === $e->error ? 404 : 403 ) );
			}
		}
		$back = wp_validate_redirect( (string) wp_get_referer(), self::url() );
		if ( ! str_contains( $back, 'page=' . self::SLUG ) ) {
			$back = self::url();
		}
		$back = remove_query_arg( array_merge( array( Notices::ARG, 'trashed', 'untrashed', 'deleted', 'ids' ), Request::COUNT_ARGS ), $back );
		if ( 'trash' === $op || 'archive' === $op ) {
			Notices::set_detail(
				$key,
				array(
					'action_url'   => self::status_url( $course, 'trash' === $op ? 'untrash' : 'unarchive' ),
					'action_label' => __( 'Undo', 'rooster-lms' ),
				)
			);
		}
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( Notices::url( $back, $key ) ), 302 );
		exit;
	}

	public static function bulk(): void {
		AdminPost::require_cap( self::CAP );
		Request::check_referer( self::BULK );
		$op = Request::posted_key( 'op' );
		if ( ! in_array( $op, array( 'archive', 'unarchive' ), true ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$done = 0;
		foreach ( array_slice( Request::posted_ints( 'courses' ), 0, self::BULK_MAX ) as $course ) {
			try {
				$done += CourseStatus::apply( $course, $op );
			} catch ( \RoosterLMS\Domain\DomainError $e ) {
				unset( $e );
			}
		}
		$back = wp_validate_redirect( (string) wp_get_referer(), self::url() );
		if ( ! str_contains( $back, 'page=' . self::SLUG ) ) {
			$back = self::url();
		}
		$back = remove_query_arg( array_merge( array( Notices::ARG ), Request::COUNT_ARGS ), $back );
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( Notices::url( $back, 'archive' === $op ? 'courses_archived' : 'courses_unarchived', array( $done ) ) ), 302 );
		exit;
	}

	public static function translate_url( int $post_id, string $lang ): string {
		return TranslationLinks::url( $post_id, $lang );
	}

	public static function filters(): array {
		$view   = Request::key( self::VIEW_ARG );
		$status = Request::key( self::STATUS_ARG );
		$lang   = Language::normalize( Request::text( self::LANG_ARG, 35 ) );
		return array(
			'view'     => in_array( $view, CoursesTree::VIEWS, true ) ? $view : 'all',
			'category' => max( 0, Request::int( self::CATEGORY_ARG ) ),
			'status'   => in_array( $status, CoursesTree::STATUSES, true ) ? $status : '',
			'author'   => max( 0, Request::int( self::AUTHOR_ARG ) ),
			'language' => in_array( $lang, Names::languages(), true ) && count( Names::languages() ) > 1 ? $lang : '',
		);
	}

	public static function enqueue( $hook_suffix ): void {
		if ( ! is_string( $hook_suffix ) || ! str_ends_with( $hook_suffix, '_page_' . self::SLUG ) ) {
			return;
		}
		Assets::enqueue_admin();
		wp_enqueue_style( Assets::ADMIN_STYLE );
		Assets::enqueue_tree_table();
		$base = plugins_url( 'assets/admin/', ROOSTER_LMS_FILE );
		wp_enqueue_style( self::HANDLE, $base . 'courses-page.css', array( 'rooster-lms-tree-table' ), ROOSTER_LMS_VERSION );
		wp_enqueue_script( self::HANDLE, $base . 'courses-page.js', array( 'rooster-lms-tree-table' ), ROOSTER_LMS_VERSION, array( 'in_footer' => true ) );
		\RoosterLMS\CourseBuilder\Lessons\PickerScript::enqueue();
	}

	public static function client_config( array $data, array $rights ): array {
		$categories = array();
		foreach ( $data['categories'] as $c ) {
			$categories[] = array(
				'id'    => $c['id'],
				'name'  => '' !== $c['name'] ? $c['name'] : '#' . $c['id'],
				'depth' => $c['depth'],
			);
		}
		$statuses = array();
		foreach ( array( 'publish', 'draft', 'pending', 'private' ) as $status ) {
			$statuses[] = array(
				'value' => $status,
				'label' => CoursesTree::status_label( $status ),
			);
		}
		return array(
			'rest'       => esc_url_raw( rest_url( 'rooster-lms/v1/admin/course-list/' ) ),
			'nonce'      => wp_create_nonce( 'wp_rest' ),
			'lang'       => $data['lang'],
			'search'     => Request::text( self::SEARCH_ARG, 100 ),
			'categories' => $categories,
			'statuses'   => $statuses,
			'publish'    => $rights['publish'],
			'orders'     => array_map(
				static fn( \RoosterLMS\Categories\CourseOrder $o ): array => array(
					'value' => $o->slug(),
					'label' => $o->label(),
				),
				\RoosterLMS\Categories\CourseOrder::cases()
			),
			'picker'     => $rights['lesson'] || $rights['quiz'] ? \RoosterLMS\CourseBuilder\Lessons\Kinds::picker( (int) $rights['user'], false ) : null,
			'l10n'       => self::l10n(),
			'bulk'       => array(
				'url'    => admin_url( 'admin-post.php' ),
				'action' => self::BULK,
				'nonce'  => wp_create_nonce( self::BULK ),
			),
		);
	}

	public static function l10n(): array {
		return array(
			'newSection'    => __( 'New section', 'rooster-lms' ),
			'addExisting'   => __( 'Add an existing lesson', 'rooster-lms' ),
			'quickEdit'     => __( 'Quick edit', 'rooster-lms' ),
			'flags'         => __( 'Required and preview', 'rooster-lms' ),
			'title'         => __( 'Title', 'rooster-lms' ),
			'slug'          => __( 'Slug', 'rooster-lms' ),
			'status'        => __( 'Status', 'rooster-lms' ),
			'categories'    => __( 'Categories', 'rooster-lms' ),
			'required'      => __( 'Required for completion', 'rooster-lms' ),
			'preview'       => __( 'Free preview (open without enrolment)', 'rooster-lms' ),
			'optional'      => __( 'Optional', 'rooster-lms' ),
			'freePreview'   => __( 'Free preview', 'rooster-lms' ),
			'save'          => __( 'Save', 'rooster-lms' ),
			'add'           => __( 'Add', 'rooster-lms' ),
			'cancel'        => __( 'Cancel', 'rooster-lms' ),
			'search'        => __( 'Search lessons and quizzes', 'rooster-lms' ),
			'searching'     => __( 'Searching…', 'rooster-lms' ),
			'noneFound'     => __( 'No lesson or quiz matches.', 'rooster-lms' ),
			'saving'        => __( 'Saving…', 'rooster-lms' ),
			'saved'         => __( 'Saved.', 'rooster-lms' ),
			/* translators: %s: title of the new lesson, quiz or section. */
			'created'       => __( '“%s” was created as a draft.', 'rooster-lms' ),
			/* translators: %s: number of lessons and quizzes added. */
			'added'         => __( '%s added to the course.', 'rooster-lms' ),
			'openEditor'    => __( 'Edit in the block editor', 'rooster-lms' ),
			'openDesigner'  => __( 'Edit with Designer', 'rooster-lms' ),
			/* translators: %s: language name. */
			'translate'     => 'copy' === TranslationLinks::mode() ? __( 'Create the %s version', 'rooster-lms' ) : __( 'Translate into %s', 'rooster-lms' ),
			/* translators: %s: course title. */
			'duplicated'    => __( 'Copied as a draft: “%s”.', 'rooster-lms' ),
			'openCopy'      => __( 'Open the copy', 'rooster-lms' ),
			'confirmDelete' => __( 'Delete this course permanently? Its posts are deleted for good; learners\' records stay in the reports.', 'rooster-lms' ),
			/* translators: %s: the reason the server gave. */
			'failed'        => __( 'Not saved: %s', 'rooster-lms' ),
			'noAnswer'      => __( 'The site did not answer.', 'rooster-lms' ),
			'reloading'     => __( 'Saved. The list is reloading…', 'rooster-lms' ),
			/* translators: %s: course title. */
			'stale'         => __( 'Someone else changed the curriculum of “%s” meanwhile: its rows are shown again as they are now. Make your change again.', 'rooster-lms' ),
			'kindBelow'     => __( 'Sections come after the lessons outside a section, and courses after the subcategories.', 'rooster-lms' ),
			'otherCourse'   => __( 'A lesson stays in its course here: use “Add an existing lesson” in the other course.', 'rooster-lms' ),
			'titleRequired' => __( 'Type a title.', 'rooster-lms' ),
			'close'         => __( 'Close', 'rooster-lms' ),
			'courseOrder'   => __( 'Order of courses', 'rooster-lms' ),
			/* translators: %s: category name. */
			'orderSaved'    => __( 'Order of courses saved for “%s”.', 'rooster-lms' ),
			'noCategory'    => __( 'A category cannot go into “Uncategorised”.', 'rooster-lms' ),
		);
	}

	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- the course post type's primitive.
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		echo wp_kses( self::html(), Kses::admin() );
		TreeTable::print_scripts();
	}

	public static function html(): string {
		$user    = get_current_user_id();
		$filters = self::filters();
		$data    = CoursesTree::load( $user, CoursesTree::screen_language() );
		$rights  = CoursesTree::rights( $user );
		$view    = array( 'view' => $filters['view'] );
		$shown   = CoursesTree::filter( $data, $view );
		$rows    = CoursesTree::rows( $data, $shown, $view, $user );
		$order   = self::order_args();
		$actions = '';
		if ( $rights['create'] ) {
			$actions .= Ui::button(
				__( 'Add new course', 'rooster-lms' ),
				'primary',
				array(
					'href' => admin_url( 'post-new.php?post_type=' . PostTypes::COURSE ),
					'size' => 'sm',
				)
			);
		}
		if ( $rights['categories'] ) {
			$actions .= ' ' . Ui::button(
				__( 'Course category tree', 'rooster-lms' ),
				'outline',
				array(
					'href' => AdminModule::page_url( AdminModule::CATEGORIES_SLUG ),
					'size' => 'sm',
				)
			);
		}
		$html  = Page::open_html(
			self::PAGE,
			array(
				'class'   => 'rooster-lms-courses',
				'actions' => $actions,
			)
		);
		$key   = Request::notice();
		$core  = '' === $key ? self::core_notice() : array( '', array() );
		$html .= '' !== $key ? Notices::html( $key, Request::notice_counts() ) : ( '' !== $core[0] ? Notices::html( $core[0], $core[1] ) : '' );
		$html .= Card::open_html( self::PAGE, 'list', array( 'flush' => true ) );
		$html .= Ui::kit_markup()
			? '<div class="rooster-admin-table__toolbar">' . self::views_pills( CoursesTree::view_counts( $data ), $filters ) . '<div class="rooster-admin-table__aside">' . self::filters_kit( $data, $filters ) . '</div></div>'
			: '<div class="rooster-lms-courses__bar">' . self::views_html( CoursesTree::view_counts( $data ), $filters ) . self::filters_html( $data, $filters ) . '</div>';
		$html .= '<p class="rooster-lms-courses__note" data-rl-courses-note role="status" aria-live="polite"></p>';
		$html .= '<div class="rooster-lms-courses__tree" data-rl-courses data-rl-courses-config="' . esc_attr( (string) wp_json_encode( self::client_config( $data, $rights ) ) ) . '">';
		$html .= TreeTable::render(
			array(
				'id'         => 'rooster-lms-courses-tree',
				'text_size'  => true,
				'caption'    => __( 'Courses by category', 'rooster-lms' ),
				'columns'    => CoursesTree::columns(),
				'rows'       => $rows,
				'kinds'      => array(
					/* translators: %s: number of curriculum entries (lessons, quizzes, sections). */
					CoursesTree::COURSE  => array( 'count' => array( _n( '%s entry', '%s entries', 1, 'rooster-lms' ), _n( '%s entry', '%s entries', 2, 'rooster-lms' ) ) ),
					/* translators: %s: number of lessons and quizzes. */
					CoursesTree::SECTION => array( 'count' => array( _n( '%s item', '%s items', 1, 'rooster-lms' ), _n( '%s item', '%s items', 2, 'rooster-lms' ) ) ),
				),
				'rules'      => array(
					CoursesTree::CATEGORY => array(
						'parents' => array( CoursesTree::CATEGORY, '' ),
						'across'  => true,
					),
					CoursesTree::COURSE  => array(
						'parents' => array( CoursesTree::CATEGORY ),
						'across'  => false,
					),
					CoursesTree::SECTION => array(
						'parents' => array( CoursesTree::COURSE ),
						'across'  => false,
					),
					CoursesTree::ITEM    => array(
						'parents' => array( CoursesTree::COURSE, CoursesTree::SECTION ),
						'across'  => true,
					),
				),
				'save'       => add_query_arg( 'lang', $data['lang'], rest_url( 'rooster-lms/v1/admin/course-list/save' ) ),
				'children'   => rest_url( 'rooster-lms/v1/admin/course-list/children/{id}' ) . '?lang=' . rawurlencode( $data['lang'] ),
				'batch'      => add_query_arg( 'lang', rawurlencode( $data['lang'] ), rest_url( 'rooster-lms/v1/admin/course-list/children' ) ),
				'count_kind' => CoursesTree::COURSE,
				'select'     => 'trash' !== $filters['view'],
				'bulk'       => 'trash' === $filters['view'] ? '' : ( 'archived' === $filters['view']
					? Ui::button( __( 'Unarchive', 'rooster-lms' ), 'outline', array( 'size' => 'sm', 'data-rl-courses-bulk' => 'unarchive' ) )
					: Ui::button( __( 'Archive', 'rooster-lms' ), 'outline', array( 'size' => 'sm', 'data-rl-courses-bulk' => 'archive' ) ) ),
				'sort'       => array(
					'mode'    => 'client',
					'kinds'   => array( CoursesTree::COURSE ),
					'key'     => $order['orderby'] ?? '',
					'dir'     => $order['order'] ?? 'asc',
					'address' => true,
					'none'    => true,
				),
				'search'     => Ui::kit_markup() ? false : __( 'Search courses, lessons and categories…', 'rooster-lms' ),
				'facets'     => array(
					self::CATEGORY_ARG => $filters['category'] > 0 ? (string) $filters['category'] : '',
					self::STATUS_ARG   => $filters['status'],
					self::AUTHOR_ARG   => $filters['author'] > 0 ? (string) $filters['author'] : '',
					self::LANG_ARG     => $filters['language'],
				),
				'l10n'       => array(
					/* translators: %s: number of course rows. */
					'countOne'  => _n( '%s course row', '%s course rows', 1, 'rooster-lms' ),
					/* translators: %s: number of course rows. */
					'countMany' => _n( '%s course row', '%s course rows', 2, 'rooster-lms' ),
					/* translators: 1: rows found, 2: rows in all. */
					'countSome' => __( '%1$s of %2$s course rows', 'rooster-lms' ),
					'empty'     => self::empty_text( $filters, $data ),
				),
			)
		);
		$html .= '</div>';
		$html .= Card::close_html();
		return $html . Page::close_html();
	}

	private static function empty_text( array $filters, array $data ): string {
		if ( array() === $data['courses'] ) {
			return __( 'No courses yet. Add your first course with “Add new course”.', 'rooster-lms' );
		}
		if ( 'archived' === $filters['view'] ) {
			return __( 'No archived course. Archive a course from its row menu: it leaves the catalogue and takes no new learners, and its learners keep it, read only.', 'rooster-lms' );
		}
		return 'trash' === $filters['view'] ? __( 'The trash is empty.', 'rooster-lms' ) : __( 'No course matches this view and these filters.', 'rooster-lms' );
	}

	private static function order_args(): array {
		$sorts   = array_column( array_filter( CoursesTree::columns(), static fn( array $c ): bool => ! empty( $c['sort'] ) ), 'key' );
		$orderby = Request::key( 'orderby' );
		return in_array( $orderby, $sorts, true ) ? array(
			'orderby' => $orderby,
			'order'   => 'desc' === Request::key( 'order' ) ? 'desc' : 'asc',
		) : array();
	}

	private static function views_pills( array $counts, array $filters ): string {
		$labels = array(
			'all'           => __( 'All', 'rooster-lms' ),
			'published'     => __( 'Published', 'rooster-lms' ),
			'draft'         => __( 'Drafts', 'rooster-lms' ),
			'archived'      => __( 'Archived', 'rooster-lms' ),
			'trash'         => __( 'Trash', 'rooster-lms' ),
			'uncategorised' => __( 'Uncategorised', 'rooster-lms' ),
		);
		$views  = array();
		foreach ( $labels as $key => $label ) {
			$views[ $key ] = array(
				'label' => $label,
				'count' => (int) ( $counts[ $key ] ?? 0 ),
			);
		}
		return StateViews::pills( self::url( self::filter_args( $filters ) + self::order_args() ), self::VIEW_ARG, $views, $filters['view'] );
	}

	private static function filters_kit( array $data, array $filters ): string {
		$kit  = '\Rooster\Admin\Ui';
		$html = '<form class="rooster-admin-filters" method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" role="search" data-rl-tree-filters="rooster-lms-courses-tree" data-rl-local="1">'
			. '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		if ( 'all' !== $filters['view'] ) {
			$html .= '<input type="hidden" name="' . esc_attr( self::VIEW_ARG ) . '" value="' . esc_attr( $filters['view'] ) . '">';
		}
		$html .= $kit::filter(
			__( 'Search courses', 'rooster-lms' ),
			$kit::input(
				self::SEARCH_ARG,
				Request::text( self::SEARCH_ARG, 200 ),
				array(
					'id'    => 'rooster-lms-courses-s',
					'type'  => 'search',
					'attrs' => array( 'data-rl-tree-query' => '' ),
				)
			),
			'rooster-lms-courses-s'
		);
		$cats  = array( '' => __( 'All categories', 'rooster-lms' ) );
		foreach ( $data['categories'] as $c ) {
			$cats[ (string) $c['id'] ] = str_repeat( '— ', min( 6, (int) $c['depth'] ) ) . ( '' !== $c['name'] ? $c['name'] : '#' . $c['id'] );
		}
		$html    .= $kit::filter( __( 'Category', 'rooster-lms' ), $kit::select( self::CATEGORY_ARG, $cats, $filters['category'] > 0 ? (string) $filters['category'] : '', array( 'id' => 'rooster-lms-courses-' . self::CATEGORY_ARG ) ), 'rooster-lms-courses-' . self::CATEGORY_ARG );
		$statuses = array( '' => __( 'Any status', 'rooster-lms' ) );
		foreach ( CoursesTree::STATUSES as $status ) {
			$statuses[ $status ] = CoursesTree::status_label( $status );
		}
		$html   .= $kit::filter( __( 'Status', 'rooster-lms' ), $kit::select( self::STATUS_ARG, $statuses, $filters['status'], array( 'id' => 'rooster-lms-courses-' . self::STATUS_ARG ) ), 'rooster-lms-courses-' . self::STATUS_ARG );
		$authors = array( '' => __( 'Any author', 'rooster-lms' ) );
		foreach ( $data['authors'] as $id => $name ) {
			$authors[ (string) $id ] = $name;
		}
		$html .= $kit::filter( __( 'Author', 'rooster-lms' ), $kit::select( self::AUTHOR_ARG, $authors, $filters['author'] > 0 ? (string) $filters['author'] : '', array( 'id' => 'rooster-lms-courses-' . self::AUTHOR_ARG ) ), 'rooster-lms-courses-' . self::AUTHOR_ARG );
		if ( count( Names::languages() ) > 1 ) {
			$langs = array( '' => __( 'Any language', 'rooster-lms' ) );
			foreach ( Names::languages() as $lang ) {
				/* translators: %s: language name. */
				$langs[ $lang ] = sprintf( __( 'Has a %s version', 'rooster-lms' ), Names::native_name( $lang ) );
			}
			$html .= $kit::filter( __( 'Language', 'rooster-lms' ), $kit::select( self::LANG_ARG, $langs, $filters['language'], array( 'id' => 'rooster-lms-courses-' . self::LANG_ARG ) ), 'rooster-lms-courses-' . self::LANG_ARG );
		}
		$html .= '<div class="rooster-admin-filters__actions">' . DataTable::nojs_submit( __( 'Apply', 'rooster-lms' ) );
		$html .= $kit::button(
			__( 'Clear filters', 'rooster-lms' ),
			array(
				'variant' => 'ghost',
				'href'    => self::url( 'all' !== $filters['view'] ? array( self::VIEW_ARG => $filters['view'] ) : array() ),
				'attrs'   => array(
					'data-rl-clear' => '',
					'hidden'        => array() === self::filter_args( $filters ) && '' === Request::text( self::SEARCH_ARG, 200 ),
				),
			)
		);
		return $html . '</div></form>';
	}

	private static function views_html( array $counts, array $filters ): string {
		$labels = array(
			'all'           => __( 'All', 'rooster-lms' ),
			'published'     => __( 'Published', 'rooster-lms' ),
			'draft'         => __( 'Drafts', 'rooster-lms' ),
			'archived'      => __( 'Archived', 'rooster-lms' ),
			'trash'         => __( 'Trash', 'rooster-lms' ),
			'uncategorised' => __( 'Uncategorised', 'rooster-lms' ),
		);
		$keep   = self::filter_args( $filters );
		$html   = '';
		foreach ( $labels as $key => $label ) {
			$count = (int) ( $counts[ $key ] ?? 0 );
			$link  = self::url( 'all' === $key ? $keep : array( self::VIEW_ARG => $key ) + $keep );
			$html .= '<li><a class="rooster-lms-table__view' . ( 0 === $count ? ' is-empty' : '' ) . '" href="' . esc_url( $link ) . '"' . ( $key === $filters['view'] ? ' aria-current="page"' : '' ) . '>'
				. esc_html( $label ) . '<span class="rooster-lms-table__view-count">' . esc_html( \RoosterLMS\I18n\Format::number( $count ) ) . '</span></a></li>';
		}
		return '<nav class="rooster-lms-table__views" aria-label="' . esc_attr__( 'Status', 'rooster-lms' ) . '"><ul class="rooster-lms-table__views-list">' . $html . '</ul></nav>';
	}

	private static function filter_args( array $filters ): array {
		return array_filter(
			array(
				self::CATEGORY_ARG => $filters['category'] > 0 ? $filters['category'] : null,
				self::STATUS_ARG   => '' !== $filters['status'] ? $filters['status'] : null,
				self::AUTHOR_ARG   => $filters['author'] > 0 ? $filters['author'] : null,
				self::LANG_ARG     => '' !== $filters['language'] ? $filters['language'] : null,
			),
			static fn( $v ): bool => null !== $v
		);
	}

	private static function filters_html( array $data, array $filters ): string {
		$select = static function ( string $name, string $label, array $options, string $current ): string {
			$id   = 'rooster-lms-courses-' . $name;
			$html = '<label class="screen-reader-text" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label><select class="rooster-lms-select rooster-lms-courses__filter" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">';
			foreach ( $options as $value => $text ) {
				$html .= '<option value="' . esc_attr( (string) $value ) . '"' . selected( $current, (string) $value, false ) . '>' . esc_html( (string) $text ) . '</option>';
			}
			return $html . '</select>';
		};
		$cats   = array( '' => __( 'All categories', 'rooster-lms' ) );
		foreach ( $data['categories'] as $c ) {
			$cats[ (string) $c['id'] ] = str_repeat( '— ', min( 6, (int) $c['depth'] ) ) . ( '' !== $c['name'] ? $c['name'] : '#' . $c['id'] );
		}
		$statuses = array( '' => __( 'Any status', 'rooster-lms' ) );
		foreach ( CoursesTree::STATUSES as $status ) {
			$statuses[ $status ] = CoursesTree::status_label( $status );
		}
		$authors = array( '' => __( 'Any author', 'rooster-lms' ) );
		foreach ( $data['authors'] as $id => $name ) {
			$authors[ (string) $id ] = $name;
		}
		$html  = '<form class="rooster-lms-courses__filters" method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		$html .= '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		if ( 'all' !== $filters['view'] ) {
			$html .= '<input type="hidden" name="' . esc_attr( self::VIEW_ARG ) . '" value="' . esc_attr( $filters['view'] ) . '">';
		}
		$html .= $select( self::CATEGORY_ARG, __( 'Filter by category', 'rooster-lms' ), $cats, $filters['category'] > 0 ? (string) $filters['category'] : '' );
		$html .= $select( self::STATUS_ARG, __( 'Filter by status', 'rooster-lms' ), $statuses, $filters['status'] );
		$html .= $select( self::AUTHOR_ARG, __( 'Filter by author', 'rooster-lms' ), $authors, $filters['author'] > 0 ? (string) $filters['author'] : '' );
		if ( count( Names::languages() ) > 1 ) {
			$langs = array( '' => __( 'Any language', 'rooster-lms' ) );
			foreach ( Names::languages() as $lang ) {
				/* translators: %s: language name. */
				$langs[ $lang ] = sprintf( __( 'Has a %s version', 'rooster-lms' ), Names::native_name( $lang ) );
			}
			$html .= $select( self::LANG_ARG, __( 'Filter by language', 'rooster-lms' ), $langs, $filters['language'] );
		}
		$html .= '<button type="submit" class="rooster-lms-button rooster-lms-button--outline rooster-lms-button--sm">' . esc_html__( 'Filter', 'rooster-lms' ) . '</button>';
		if ( array() !== self::filter_args( $filters ) ) {
			$html .= '<a class="rooster-lms-button rooster-lms-button--ghost rooster-lms-button--sm" href="' . esc_url( self::url( 'all' !== $filters['view'] ? array( self::VIEW_ARG => $filters['view'] ) : array() ) ) . '">' . esc_html__( 'Clear filters', 'rooster-lms' ) . '</a>';
		}
		return $html . '</form>';
	}
}
