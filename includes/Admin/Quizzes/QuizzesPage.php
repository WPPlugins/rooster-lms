<?php

namespace RoosterLMS\Admin\Quizzes;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\CoreList;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\Notices;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\StateViews;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\I18n\Format;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Assets;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Pager;
use RoosterLMS\UI\TreeTable;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class QuizzesPage {

	public const PANEL = 'quizzes-courses';

	public const PAGE = 'quizzes';

	public const SLUG = AdminModule::QUIZZES_SLUG;

	public const CAP = 'edit_rooster_quizzes';

	public const HANDLE = 'rooster-lms-quizzes';

	public const ACTIONS = array();

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'pre_get_posts', array( self::class, 'redirect_core_list' ), 20 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_filter( 'parent_file', array( self::class, 'parent_file' ) );
		add_filter( 'submenu_file', array( self::class, 'submenu_file' ), 20 );
	}

	public static function url( array $args = array() ): string {
		return AdminModule::page_url( self::SLUG, $args );
	}

	public static function columns(): array {
		$columns = array(
			array(
				'key'    => 'title',
				'label'  => __( 'Quiz', 'rooster-lms' ),
				'sticky' => true,
				'sort'   => 'text',
			),
			array(
				'key'      => 'courses',
				'label'    => __( 'Courses', 'rooster-lms' ),
				'class'    => 'rooster-lms-quizzes__courses',
				'hideable' => true,
				'sort'     => 'text',
			),
			array(
				'key'      => 'mode',
				'label'    => __( 'Mode', 'rooster-lms' ),
				'hideable' => true,
				'sort'     => 'text',
			),
			array(
				'key'      => 'questions',
				'label'    => __( 'Questions', 'rooster-lms' ),
				'class'    => 'is-number',
				'hideable' => true,
				'sort'     => 'number',
			),
			array(
				'key'      => 'types',
				'label'    => __( 'Question types', 'rooster-lms' ),
				'class'    => 'rooster-lms-quizzes__types',
				'hideable' => true,
				'search'   => true,
				'sort'     => 'text',
			),
			array(
				'key'      => 'points',
				'label'    => __( 'Points', 'rooster-lms' ),
				'class'    => 'is-number',
				'hideable' => true,
				'sort'     => 'number',
			),
			array(
				'key'      => 'category',
				'label'    => __( 'Category', 'rooster-lms' ),
				'hideable' => true,
				'search'   => true,
				'sort'     => 'text',
			),
			array(
				'key'      => 'answers',
				'label'    => __( 'Answers', 'rooster-lms' ),
				'hideable' => true,
				'sort'     => 'number',
			),
			array(
				'key'      => 'required',
				'label'    => __( 'Required', 'rooster-lms' ),
				'class'    => 'is-number',
				'hideable' => true,
				'sort'     => 'number',
			),
			array(
				'key'      => 'scale',
				'label'    => __( 'Grade scale', 'rooster-lms' ),
				'hideable' => true,
				'sort'     => 'text',
			),
			array(
				'key'      => 'attempts',
				'label'    => __( 'Attempts', 'rooster-lms' ),
				'class'    => 'is-number',
				'hideable' => true,
				'sort'     => 'number',
			),
			array(
				'key'      => 'status',
				'label'    => __( 'Status', 'rooster-lms' ),
				'hideable' => true,
				'sort'     => 'text',
			),
		);
		$others = QuizList::other_languages();
		if ( array() !== $others ) {
			$columns[] = array(
				'key'      => 'languages',
				'label'    => implode( ' · ', array_map( array( \RoosterLMS\I18n\Names::class, 'native_name' ), $others ) ),
				'hideable' => true,
			);
		}
		return $columns;
	}

	public static function enqueue( $hook_suffix ): void {
		if ( ! is_string( $hook_suffix ) || ! AdminModule::is_page( $hook_suffix, self::SLUG ) ) {
			return;
		}
		Assets::enqueue_tree_table();
		\RoosterLMS\Admin\Questions\QuestionPreview::enqueue();
		$base = plugins_url( 'assets/admin/', ROOSTER_LMS_FILE );
		$dir  = dirname( ROOSTER_LMS_FILE ) . '/assets/admin/';
		wp_enqueue_style( self::HANDLE, $base . 'quizzes.css', array( Assets::TREE_TABLE ), ROOSTER_LMS_VERSION . '.' . (int) @filemtime( $dir . 'quizzes.css' ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing file only loses the suffix.
		wp_enqueue_script(
			self::HANDLE,
			$base . 'quizzes.js',
			array( Assets::TREE_TABLE ),
			ROOSTER_LMS_VERSION . '.' . (int) @filemtime( $dir . 'quizzes.js' ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing file only loses the suffix.
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	public static function parent_file( $file ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return null !== $screen && PostTypes::QUIZ === $screen->post_type && in_array( $screen->base, array( 'post', 'edit' ), true ) ? AdminModule::PARENT : $file;
	}

	public static function submenu_file( $file ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return null !== $screen && PostTypes::QUIZ === $screen->post_type && 'post' === $screen->base ? self::SLUG : $file;
	}

	public static function redirect_core_list( $query = null ): void {
		if ( ! CoreList::is_list( $query, PostTypes::QUIZ ) ) {
			return;
		}
		$vars   = CoreList::vars( $query );
		$status = $vars['status'];
		$args   = array();
		if ( 'trash' === $status ) {
			$args['view'] = 'trash';
		} elseif ( in_array( $status, QuizList::STATUSES, true ) ) {
			$args['status'] = $status;
		}
		if ( '' !== $vars['search'] ) {
			$args['s'] = $vars['search'];
		}
		$url                = self::url( $args );
		list( $verb, $ids ) = CoreList::take( PostTypes::QUIZ );
		$words              = array(
			'trashed'   => 'trashed',
			'untrashed' => 'restored',
			'deleted'   => 'deleted',
		);
		if ( '' !== $verb ) {
			$n   = count( $ids );
			$url = Notices::url( $url, 1 === $n ? 'object_' . $words[ $verb ] : 'bulk_' . $words[ $verb ], 1 === $n ? array() : array( $n, 0, 0 ) );
		}
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( $url ), 302 );
		exit;
	}

	public function render(): void {
		AdminPost::require_cap( self::CAP );
		$list = new QuizList( QuizList::from_request() );
		$list->load();
		$state   = $list->state;
		$counts  = QuizList::view_counts();
		$courses = QuizList::course_choices();
		$trash   = 'trash' === $state['view'];
		$type    = get_post_type_object( PostTypes::QUIZ );
		$add     = '';
		if ( null !== $type && current_user_can( (string) $type->cap->create_posts ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the quiz type's own capability.
			$add = Ui::button(
				__( 'Add new quiz', 'rooster-lms' ),
				'primary',
				array(
					'href' => admin_url( 'post-new.php?post_type=' . PostTypes::QUIZ ),
					'size' => 'sm',
				)
			);
		}
		$split = Ui::kit_markup() && 'trash' !== $state['view'];
		Page::open(
			self::PAGE,
			array(
				'class'   => 'rooster-lms-quizzes',
				'actions' => $add,
				'board'   => false,
			)
		);
		echo '<div class="rooster-lms-quizzes__body" data-rl-quizzes="' . esc_attr( (string) wp_json_encode( self::config() ) ) . '">';
		$bar = StateViews::pills(
			self::url( self::filter_args( $state, false ) + self::order_args() ),
			'view',
			array(
				'all'      => array(
					'label' => __( 'All', 'rooster-lms' ),
					'count' => $counts['all'],
				),
				'banks'    => array(
					'label' => __( 'Question banks', 'rooster-lms' ),
					'count' => $counts['banks'],
				),
				'unplaced' => array(
					'label' => __( 'Not in any course', 'rooster-lms' ),
					'count' => $counts['unplaced'],
				),
				'trash'    => array(
					'label' => __( 'Trash', 'rooster-lms' ),
					'count' => $counts['trash'],
				),
			),
			$state['view']
		);
		$bar = Ui::kit_markup()
			? '<div class="rooster-admin-table__toolbar">' . $bar . '<div class="rooster-admin-table__aside">' . self::filters_html( $state, $courses, $list->local() ) . '</div></div>'
			: '<div class="rooster-lms-quizzes__bar">' . $bar . self::filters_html( $state, $courses ) . '</div>';
		echo wp_kses( $split ? \Rooster\Admin\Ui::panel_open( self::PANEL, array( 'width' => 'medium' ) ) : '<div class="rooster-lms-quizzes__grid">', Kses::admin() );
		Card::open( self::PAGE, 'list', array( 'flush' => true ) + ( $split ? array( 'actions' => \Rooster\Admin\Ui::panel_open_button( self::PANEL, __( 'Show the courses', 'rooster-lms' ) ) ) : array() ) );
		echo wp_kses( $bar, Kses::admin() );
		echo wp_kses( self::tree_html( $list, $trash ), Kses::admin() );
		TreeTable::print_scripts();
		echo wp_kses(
			$list->local() ? '' : Pager::with_summary(
				$state['paged'],
				QuizList::PER_PAGE,
				count( $list->raw_rows() ),
				$list->total(),
				static fn( int $page ): string => self::url( array( 'paged' => $page ) + self::filter_args( $state, true ) + self::order_args() )
			),
			Kses::admin()
		);
		Card::close();
		if ( $split ) {
			echo wp_kses( \Rooster\Admin\Ui::panel_side( self::PANEL, __( 'Courses', 'rooster-lms' ), array( 'bar' => false ) ), Kses::admin() );
		}
		if ( ! $trash ) {
			Card::open( self::PAGE, 'courses', array( 'class' => 'rooster-lms-quizzes__panel' ) + ( $split ? array( 'actions' => \Rooster\Admin\Ui::panel_tools( self::PANEL ) ) : array() ) );
			echo wp_kses( self::panel_html( $courses ), Kses::admin() );
			Card::close();
		}
		echo wp_kses( $split ? \Rooster\Admin\Ui::panel_close() : '</div>', Kses::admin() );
		echo wp_kses( self::dialogs_html( $courses ), Kses::admin() );
		if ( ! $trash ) {
			echo wp_kses( \RoosterLMS\Admin\Questions\QuestionsPage::type_menu_html( true ), Kses::admin() );
		}
		echo '</div>';
		Page::close();
	}

	private static function order_args(): array {
		$sorts   = array_column( array_filter( self::columns(), static fn( array $c ): bool => isset( $c['sort'] ) ), 'key' );
		$orderby = Request::key( 'orderby' );
		return in_array( $orderby, $sorts, true ) ? array(
			'orderby' => $orderby,
			'order'   => 'desc' === Request::key( 'order' ) ? 'desc' : 'asc',
		) : array();
	}

	private static function filter_args( array $state, bool $with_view ): array {
		$args = array();
		if ( $with_view && 'all' !== $state['view'] ) {
			$args['view'] = $state['view'];
		}
		foreach ( array( 'course', 'mode', 'status', 's' ) as $key ) {
			if ( '' !== (string) $state[ $key ] && 0 !== $state[ $key ] ) {
				$args[ $key ] = $state[ $key ];
			}
		}
		return $args;
	}

	private static function filters_html( array $state, array $courses, bool $local = false ): string {
		if ( Ui::kit_markup() ) {
			return self::filters_kit( $state, $courses, $local );
		}
		$html  = '<form class="rooster-lms-quizzes__filters" method="get" action="' . esc_url( admin_url( AdminModule::PARENT ) ) . '" data-rl-quiz-filters>';
		$html .= '<input type="hidden" name="post_type" value="' . esc_attr( PostTypes::COURSE ) . '"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		if ( 'all' !== $state['view'] ) {
			$html .= '<input type="hidden" name="view" value="' . esc_attr( $state['view'] ) . '">';
		}
		$course_options = '<option value="">' . esc_html__( 'All courses', 'rooster-lms' ) . '</option>';
		foreach ( $courses as $id => $title ) {
			$course_options .= '<option value="' . (int) $id . '"' . selected( $state['course'], $id, false ) . '>' . esc_html( $title ) . '</option>';
		}
		$html .= self::select( 'rl-quiz-filter-course', 'course', __( 'Course', 'rooster-lms' ), $course_options );
		if ( 'banks' !== $state['view'] ) {
			$modes = '<option value="">' . esc_html__( 'Any mode', 'rooster-lms' ) . '</option>';
			foreach ( QuizList::MODES as $slug ) {
				$mode   = \RoosterLMS\Assessment\QuizMode::from_slug( $slug );
				$modes .= '<option value="' . esc_attr( $slug ) . '"' . selected( $state['mode'], $slug, false ) . '>' . esc_html( null !== $mode ? $mode->label() : $slug ) . '</option>';
			}
			$html .= self::select( 'rl-quiz-filter-mode', 'mode', __( 'Mode', 'rooster-lms' ), $modes );
		}
		if ( 'trash' !== $state['view'] ) {
			$statuses = '<option value="">' . esc_html__( 'Any status', 'rooster-lms' ) . '</option>';
			foreach ( QuizList::STATUSES as $slug ) {
				$object    = get_post_status_object( $slug );
				$statuses .= '<option value="' . esc_attr( $slug ) . '"' . selected( $state['status'], $slug, false ) . '>' . esc_html( null !== $object ? (string) $object->label : $slug ) . '</option>';
			}
			$html .= self::select( 'rl-quiz-filter-status', 'status', __( 'Status', 'rooster-lms' ), $statuses );
		}
		$html .= '<span class="rooster-lms-field rooster-lms-quizzes__search"><label class="rooster-lms-field__label" for="rl-quiz-filter-s">' . esc_html__( 'Search every page', 'rooster-lms' ) . '</label>'
			. '<input type="search" class="rooster-lms-input" id="rl-quiz-filter-s" name="s" value="' . esc_attr( $state['s'] ) . '"></span>';
		$html .= Ui::button( __( 'Apply', 'rooster-lms' ), 'outline', array( 'type' => 'submit' ) );
		if ( array() !== self::filter_args( $state, false ) ) {
			$html .= ' ' . Ui::button(
				__( 'Clear filters', 'rooster-lms' ),
				'ghost',
				array( 'href' => self::url( 'all' !== $state['view'] ? array( 'view' => $state['view'] ) : array() ) )
			);
		}
		return $html . '</form>';
	}

	private static function filters_kit( array $state, array $courses, bool $local = false ): string {
		$kit = '\Rooster\Admin\Ui';
		$html = '<form class="rooster-admin-filters" method="get" action="' . esc_url( admin_url( AdminModule::PARENT ) ) . '" role="search" data-rl-quiz-filters data-rl-tree-filters="rooster-lms-quizzes-tree" data-rl-local="' . ( $local ? '1' : '0' ) . '">'
			. '<input type="hidden" name="post_type" value="' . esc_attr( PostTypes::COURSE ) . '"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		if ( 'all' !== $state['view'] ) {
			$html .= '<input type="hidden" name="view" value="' . esc_attr( $state['view'] ) . '">';
		}
		$html   .= $kit::filter(
			__( 'Search every quiz', 'rooster-lms' ),
			$kit::input(
				's',
				(string) $state['s'],
				array(
					'id'    => 'rl-quiz-filter-s',
					'type'  => 'search',
					'attrs' => array( 'data-rl-tree-query' => '' ),
				)
			),
			'rl-quiz-filter-s'
		);
		$options = array( '' => __( 'All courses', 'rooster-lms' ) );
		foreach ( $courses as $id => $title ) {
			$options[ (string) (int) $id ] = (string) $title;
		}
		$html .= $kit::filter( __( 'Course', 'rooster-lms' ), $kit::select( 'course', $options, $state['course'] ? (string) $state['course'] : '', array( 'id' => 'rl-quiz-filter-course' ) ), 'rl-quiz-filter-course' );
		if ( 'banks' !== $state['view'] ) {
			$options = array( '' => __( 'Any mode', 'rooster-lms' ) );
			foreach ( QuizList::MODES as $slug ) {
				$mode             = \RoosterLMS\Assessment\QuizMode::from_slug( $slug );
				$options[ $slug ] = null !== $mode ? $mode->label() : $slug;
			}
			$html .= $kit::filter( __( 'Mode', 'rooster-lms' ), $kit::select( 'mode', $options, (string) $state['mode'], array( 'id' => 'rl-quiz-filter-mode' ) ), 'rl-quiz-filter-mode' );
		}
		if ( 'trash' !== $state['view'] ) {
			$options = array( '' => __( 'Any status', 'rooster-lms' ) );
			foreach ( QuizList::STATUSES as $slug ) {
				$object           = get_post_status_object( $slug );
				$options[ $slug ] = null !== $object ? (string) $object->label : $slug;
			}
			$html .= $kit::filter( __( 'Status', 'rooster-lms' ), $kit::select( 'status', $options, (string) $state['status'], array( 'id' => 'rl-quiz-filter-status' ) ), 'rl-quiz-filter-status' );
		}
		$html .= '<div class="rooster-admin-filters__actions">' . \RoosterLMS\UI\DataTable::nojs_submit( __( 'Apply', 'rooster-lms' ) );
		$html .= $kit::button(
			__( 'Clear filters', 'rooster-lms' ),
			array(
				'variant' => 'ghost',
				'href'    => self::url( 'all' !== $state['view'] ? array( 'view' => $state['view'] ) : array() ),
				'attrs'   => array(
					'data-rl-clear' => '',
					'hidden'        => array() === self::filter_args( $state, false ),
				),
			)
		);
		$html .= \RoosterLMS\Admin\Lists\ListExports::pair( \RoosterLMS\Admin\Lists\ListExports::QUIZZES, self::filter_args( $state, true ) );
		return $html . '</div></form>';
	}

	private static function select( string $id, string $name, string $label, string $options ): string {
		return '<span class="rooster-lms-field"><label class="rooster-lms-field__label" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>'
			. '<select class="rooster-lms-select" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" data-rl-quiz-autosubmit>' . $options . '</select></span>';
	}

	private static function tree_html( QuizList $list, bool $trash ): string {
		$state = $list->state;
		$local = $list->local();
		$order = self::order_args();
		$bulk  = $trash
			? self::bulk_button( 'restore', __( 'Restore', 'rooster-lms' ) )
			: self::bulk_button( 'add', __( 'Add to course…', 'rooster-lms' ) )
				. self::bulk_button( 'remove', __( 'Remove from course…', 'rooster-lms' ) )
				. self::bulk_button( 'publish', __( 'Publish', 'rooster-lms' ) )
				. self::bulk_button( 'draft', __( 'Move to draft', 'rooster-lms' ) )
				. self::bulk_button( 'trash', __( 'Move to Trash', 'rooster-lms' ) );
		return TreeTable::render(
			array(
				'id'         => 'rooster-lms-quizzes-tree',
				'text_size'  => true,
				'caption'    => __( 'Quizzes and the courses they are in', 'rooster-lms' ),
				'columns'    => self::columns(),
				'rows'       => $list->tree_rows(),
				'kinds'      => array(
					'qgroup' => array(
						/* translators: %s: number of questions. */
						'count' => array( _n( '%s question', '%s questions', 1, 'rooster-lms' ), _n( '%s question', '%s questions', 2, 'rooster-lms' ) ),
					),
				),
				'rules'      => array(
					'question' => array(
						'parents' => array( 'qgroup' ),
						'across'  => true,
					),
				),
				'children'   => rest_url( 'rooster-lms/v1/quizzes/rows/{id}' ),
				'batch'      => rest_url( 'rooster-lms/v1/quizzes/rows' ),
				'sort'       => array(
					'mode'    => 'client',
					'kinds'   => array( 'quiz', 'bank', 'question' ),
					'key'     => $order['orderby'] ?? '',
					'dir'     => $order['order'] ?? 'asc',
					'address' => $local,
					'none'    => true,
				),
				'select'     => true,
				'bulk'       => $bulk,
				'count_kind' => array( 'quiz', 'bank' ),
				'search'     => $local ? false : __( 'Filter the quizzes shown…', 'rooster-lms' ),
				'facets'     => $local ? array(
					'course' => $state['course'] > 0 ? (string) $state['course'] : '',
					'mode'   => (string) $state['mode'],
					'status' => (string) $state['status'],
				) : array(),
				'pages'      => $local ? array(
					'size'  => QuizList::PER_PAGE,
					'paged' => (int) $state['paged'],
					'url'   => static fn( int $n ): string => self::url( ( $n > 1 ? array( 'paged' => $n ) : array() ) + self::filter_args( $state, true ) + self::order_args() ),
				) : null,
				'class'      => 'rooster-lms-quizzes__tree',
				'l10n'       => array(
					/* translators: %s: number of quizzes. */
					'countOne'  => __( '%s quiz', 'rooster-lms' ),
					/* translators: %s: number of quizzes. */
					'countMany' => __( '%s quizzes', 'rooster-lms' ),
					/* translators: 1: quizzes found, 2: quizzes shown. */
					'countSome' => __( '%1$s of %2$s quizzes', 'rooster-lms' ),
					'empty'     => $trash ? __( 'The Trash is empty.', 'rooster-lms' ) : __( 'No quizzes match. Add one with “Add new quiz”, or clear the filters.', 'rooster-lms' ),
				),
			)
		);
	}

	private static function bulk_button( string $action, string $label ): string {
		return Ui::button(
			$label,
			'trash' === $action ? 'destructive' : 'outline',
			array(
				'size'              => 'sm',
				'data-rl-quiz-bulk' => $action,
			)
		);
	}

	private static function panel_html( array $courses ): string {
		$html = Ui::guidance( __( 'Drag a quiz onto a course to add it at the end of the course. Drag a course chip off its quiz, or press its ×, to remove it. From the keyboard: the quiz’s menu (⋯), “Add to course…”.', 'rooster-lms' ), array( 'question' => __( 'How do I add a quiz to a course?', 'rooster-lms' ) ) );
		if ( array() === $courses ) {
			return $html . '<p class="rooster-lms-muted">' . esc_html__( 'There are no courses you can add quizzes to.', 'rooster-lms' ) . '</p>';
		}
		$html .= Ui::kit_markup()
			? '<div class="rooster-admin-fields rooster-admin-fields--stacked">' . \Rooster\Admin\Ui::field_row(
				array(
					'id'      => 'rl-quiz-course-filter',
					'label'   => __( 'Find a course', 'rooster-lms' ),
					'control' => '<input type="search" class="rooster-admin-input" id="rl-quiz-course-filter" autocomplete="off" data-rl-quiz-course-filter>',
				)
			) . '</div>'
			: '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rl-quiz-course-filter">' . esc_html__( 'Find a course', 'rooster-lms' ) . '</label>'
				. '<input type="search" class="rooster-lms-input" id="rl-quiz-course-filter" autocomplete="off" data-rl-quiz-course-filter></p>';
		$html .= '<ul class="rooster-lms-quizzes__courses-list" data-rl-quiz-courses aria-label="' . esc_attr__( 'Courses: drop a quiz here', 'rooster-lms' ) . '">';
		foreach ( $courses as $id => $title ) {
			$html .= '<li class="rooster-lms-quizzes__course" data-rl-quiz-course="' . (int) $id . '">' . esc_html( $title ) . '</li>';
		}
		$html .= '</ul>';
		$html .= '<div class="rooster-lms-quizzes__dropoff" data-rl-quiz-dropoff hidden>' . esc_html__( 'Drop a chip here to remove the quiz from that course', 'rooster-lms' ) . '</div>';
		if ( count( $courses ) >= QuizList::COURSE_LIMIT ) {
			/* translators: %s: number of courses. */
			$html .= '<p class="rooster-lms-muted">' . esc_html( sprintf( __( 'The %s newest courses are listed.', 'rooster-lms' ), Format::number( QuizList::COURSE_LIMIT ) ) ) . '</p>';
		}
		return $html;
	}

	private static function dialogs_html( array $courses ): string {
		$options = '';
		foreach ( $courses as $id => $title ) {
			$options .= '<option value="' . (int) $id . '">' . esc_html( $title ) . '</option>';
		}
		$field = Ui::kit_markup()
			? '<div class="rooster-admin-fields rooster-admin-fields--stacked">' . \Rooster\Admin\Ui::field_row(
				array(
					'id'      => 'rooster-lms-quiz-add-course',
					'label'   => __( 'Course', 'rooster-lms' ),
					'control' => '<select class="rooster-admin-select" id="rooster-lms-quiz-add-course" data-rl-quiz-add-course>' . $options . '</select>',
				)
			) . '</div>'
			: '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-quiz-add-course">' . esc_html__( 'Course', 'rooster-lms' ) . '</label>'
				. '<select class="rooster-lms-select" id="rooster-lms-quiz-add-course" data-rl-quiz-add-course>' . $options . '</select></p>';
		$add    = Ui::dialog(
			'rooster-lms-quiz-add',
			__( 'Add to a course', 'rooster-lms' ),
			'<p data-rl-quiz-add-text></p>' . $field
				. '<p class="rooster-lms-muted">' . esc_html__( 'The quiz goes at the end of the course’s last section.', 'rooster-lms' ) . '</p>',
			__( 'Add', 'rooster-lms' )
		);
		$remove = Ui::dialog(
			'rooster-lms-quiz-remove',
			__( 'Remove from the course?', 'rooster-lms' ),
			'<p data-rl-quiz-remove-text></p><p>' . esc_html__( 'Their attempts and results are kept. The quiz stops counting towards the course and the course progress of its learners is recalculated. Adding the quiz back to the course brings its results back.', 'rooster-lms' ) . '</p>',
			__( 'Remove', 'rooster-lms' ),
			'destructive'
		);
		return $add . $remove;
	}

	public static function config(): array {
		return array(
			'rest'  => esc_url_raw( rest_url( 'rooster-lms/v1/quiz-list/' ) ),
			'questions' => esc_url_raw( rest_url( 'rooster-lms/v1/quizzes/' ) ),
			'nonce' => wp_create_nonce( 'wp_rest' ),
			'l10n'  => array(
				/* translators: 1: quiz title, 2: course title. */
				'added'        => __( 'Added “%1$s” to “%2$s”.', 'rooster-lms' ),
				/* translators: 1: quiz title, 2: course title. */
				'removed'      => __( 'Removed “%1$s” from “%2$s”.', 'rooster-lms' ),
				/* translators: %s: quiz title. */
				'addText'      => __( 'Add “%s” to:', 'rooster-lms' ),
				/* translators: 1: learners, 2: attempts, 3: quiz title, 4: course title. */
				'impact'       => __( '%1$s learners have progress in “%3$s” in “%4$s”, with %2$s attempts.', 'rooster-lms' ),
				/* translators: 1: learners, 2: attempts, 3: placements. */
				'impactBulk'   => __( '%1$s learners have progress in these %3$s placements, with %2$s attempts.', 'rooster-lms' ),
				/* translators: %s: the copy's title. */
				'copied'       => __( 'Copied as “%s”, a draft.', 'rooster-lms' ),
				'openEditor'   => __( 'Open in editor', 'rooster-lms' ),
				/* translators: %s: number of quizzes. */
				'bulkDone'     => __( 'Done for %s quizzes.', 'rooster-lms' ),
				/* translators: 1: quizzes done, 2: quizzes refused. */
				'bulkPartly'   => __( 'Done for %1$s quizzes; %2$s could not be changed (no permission, or a question bank).', 'rooster-lms' ),
				'pickCourse'   => __( 'Pick a course first.', 'rooster-lms' ),
				'bankNoCourse' => __( 'A question bank is never in a course: quizzes draw their questions from it.', 'rooster-lms' ),
				/* translators: %s: the server's message. */
				'failed'       => __( 'Not saved: %s', 'rooster-lms' ),
				'noAnswer'     => __( 'The site did not answer.', 'rooster-lms' ),
				'trashed'      => __( 'Moved to the Trash.', 'rooster-lms' ),
				'restored'     => __( 'Restored.', 'rooster-lms' ),
				'published'    => __( 'Published', 'rooster-lms' ),
				'draft'        => __( 'Draft', 'rooster-lms' ),
				'notInCourse'  => __( 'Not in any course', 'rooster-lms' ),
				/* translators: %s: course title. */
				'dropOn'       => __( 'Drop to add the quiz to “%s”', 'rooster-lms' ),
				/* translators: %s: quiz title. */
				'movedTo'      => __( 'Moved the question to “%s”.', 'rooster-lms' ),
				'questionNew'  => __( 'Question added.', 'rooster-lms' ),
				/* translators: %s: the question's text. */
				'insertAbove'  => __( 'Add a question above “%s”', 'rooster-lms' ),
			),
		);
	}
}
