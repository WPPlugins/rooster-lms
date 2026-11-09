<?php

namespace RoosterLMS\Admin\Lessons;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\CoreList;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\Home\Icons;
use RoosterLMS\Admin\Home\Prefs;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\StateViews;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\I18n\Names;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Admin\Upload;
use RoosterLMS\UI\Assets;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Pager;
use RoosterLMS\UI\TreeTable;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class LessonsPage {

	public const PANEL = 'lessons-courses';

	public const PAGE = 'lessons';

	public const SLUG = 'rooster-lms-lessons';

	public const CAP = 'edit_rooster_lessons';

	public const HANDLE = 'rooster-lms-lessons';

	public const HINT = 'lessons_dnd';

	private static bool $registered = false;

	public const LOCAL_CAP = 500;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'pre_get_posts', array( self::class, 'redirect_core_list' ), 20 );
		add_action( 'admin_menu', array( self::class, 'remove_core_item' ), 999 );
		add_filter( 'submenu_file', array( self::class, 'submenu_file' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ), 20 );
	}

	public static function url( array $args = array() ): string {
		return AdminModule::page_url( self::SLUG, $args );
	}

	public static function redirect_core_list( $query = null ): void {
		if ( ! CoreList::is_list( $query, PostTypes::LESSON ) ) {
			return;
		}
		$vars   = CoreList::vars( $query, \RoosterLMS\Content\Taxonomies::LESSON_CATEGORY );
		$status = $vars['status'];
		$args   = array();
		if ( 'trash' === $status ) {
			$args[ LessonsFilter::VIEW ] = 'trash';
		} elseif ( in_array( $status, array( 'draft', 'pending', 'future' ), true ) ) {
			$args[ LessonsFilter::VIEW ] = 'draft';
		} elseif ( 'publish' === $status ) {
			$args[ LessonsFilter::VIEW ] = 'published';
		}
		if ( '' !== $vars['search'] ) {
			$args['s'] = $vars['search'];
		}
		if ( '' !== $vars['term'] ) {
			$term = get_term_by( 'slug', $vars['term'], \RoosterLMS\Content\Taxonomies::LESSON_CATEGORY );
			if ( $term instanceof \WP_Term ) {
				$category = \RoosterLMS\Domain\Services::category_repo()->for_term( (int) $term->term_id );
				if ( null !== $category ) {
					$args[ LessonsFilter::CATEGORY ] = $category->id;
				}
			}
		}
		CoreList::take( PostTypes::LESSON );
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( self::url( $args ) ), 302 );
		exit;
	}

	public static function remove_core_item(): void {
		remove_submenu_page( AdminModule::PARENT, 'edit.php?post_type=' . PostTypes::LESSON );
	}

	public static function submenu_file( $submenu_file, $parent_file = '' ) {
		unset( $parent_file );
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null !== $screen && PostTypes::LESSON === $screen->post_type && in_array( $screen->base, array( 'post', 'edit' ), true ) ) {
			return self::SLUG;
		}
		return $submenu_file;
	}

	public static function enqueue( $hook_suffix ): void {
		if ( ! is_string( $hook_suffix ) || ! AdminModule::is_page( $hook_suffix, self::SLUG ) ) {
			return;
		}
		self::enqueue_styles();
		wp_enqueue_script( self::HANDLE, plugins_url( 'assets/admin/lessons.js', ROOSTER_LMS_FILE ), array( Assets::TREE_TABLE ), ROOSTER_LMS_VERSION, array( 'in_footer' => true ) );
		if ( current_user_can( 'upload_files' ) ) {
			wp_enqueue_media();
		}
	}

	public static function enqueue_styles(): void {
		Assets::enqueue_tree_table();
		wp_enqueue_style( self::HANDLE, plugins_url( 'assets/admin/lessons.css', ROOSTER_LMS_FILE ), array( Assets::TREE_TABLE ), ROOSTER_LMS_VERSION );
	}

	public static function columns(): array {
		return array(
			array(
				'key'    => 'title',
				'label'  => __( 'Title', 'rooster-lms' ),
				'sticky' => true,
				'sort'   => 'text',
			),
			array(
				'key'      => 'courses',
				'label'    => __( 'Courses', 'rooster-lms' ),
				'search'   => true,
				'class'    => 'is-courses',
				'hideable' => true,
			),
			array(
				'key'      => 'type',
				'label'    => __( 'Type', 'rooster-lms' ),
				'search'   => true,
				'class'    => 'is-type',
				'hideable' => true,
			),
			array(
				'key'      => 'status',
				'label'    => __( 'Status', 'rooster-lms' ),
				'class'    => 'is-status',
				'hideable' => true,
			),
			array(
				'key'      => 'languages',
				'label'    => __( 'Languages', 'rooster-lms' ),
				'class'    => 'is-languages',
				'hideable' => true,
			),
			array(
				'key'      => 'learners',
				'label'    => __( 'Learners', 'rooster-lms' ),
				'class'    => 'is-learners',
				'hideable' => true,
			),
			array(
				'key'      => 'created',
				'label'    => __( 'Created', 'rooster-lms' ),
				'class'    => 'is-date',
				'hideable' => true,
				'sort'     => 'date',
			),
			array(
				'key'      => 'updated',
				'label'    => __( 'Updated', 'rooster-lms' ),
				'class'    => 'is-date',
				'hideable' => true,
				'sort'     => 'date',
			),
			array(
				'key'      => 'editor',
				'label'    => __( 'Last edited by', 'rooster-lms' ),
				'class'    => 'is-editor',
				'hideable' => true,
				'sort'     => 'text',
			),
		);
	}

	public function render(): void {
		AdminPost::require_cap( self::CAP );
		$filter = LessonsFilter::from_request();
		$lang   = Names::display_language();
		$query  = new LessonsQuery();
		$all   = $query->page( new LessonsFilter( view: $filter->view, orderby: $filter->orderby, order: $filter->order ), $lang, self::LOCAL_CAP );
		$local = $all['total'] <= self::LOCAL_CAP;
		if ( $local ) {
			$page = $all;
			foreach ( $query->facets( $page['lessons'] ) as $id => $values ) {
				$page['lessons'][ $id ]['facets'] = $values;
			}
			foreach ( $query->ranks( array_keys( $page['lessons'] ) ) as $id => $ranks ) {
				$page['lessons'][ $id ]['ranks'] = $ranks;
			}
		} else {
			$page = $query->page( $filter, $lang );
		}
		$categories = $query->categories( $lang );
		$by_course  = $query->categories( $lang, \RoosterLMS\Categories\CategoryTaxonomy::COURSE );
		$courses    = $query->courses( $lang );
		$trash      = 'trash' === $filter->view;
		$type       = get_post_type_object( PostTypes::LESSON );
		$add        = null !== $type && current_user_can( (string) $type->cap->create_posts ) // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the lesson type's own create capability.
			? Ui::button(
				__( 'Add lesson', 'rooster-lms' ),
				'primary',
				array(
					'href' => admin_url( 'post-new.php?post_type=' . PostTypes::LESSON ),
					'size' => 'sm',
				)
			)
			: '';
		$split = Ui::kit_markup() && ! $trash;
		Page::open(
			self::PAGE,
			array(
				'class'   => 'rooster-lms-lessons-page',
				'actions' => $add,
				'board'   => false,
			)
		);
		$counts = $query->view_counts();
		$views = StateViews::pills(
			self::url( $filter->args() ),
			LessonsFilter::VIEW,
			array(
				'all'       => array(
					'label' => __( 'All', 'rooster-lms' ),
					'count' => $counts['all'],
				),
				'published' => array(
					'label' => __( 'Published', 'rooster-lms' ),
					'count' => $counts['published'],
				),
				'draft'     => array(
					'label' => __( 'Drafts', 'rooster-lms' ),
					'count' => $counts['draft'],
				),
				'archived'  => array(
					'label' => __( 'Archived', 'rooster-lms' ),
					'count' => $counts['archived'],
				),
				'trash'     => array(
					'label' => __( 'Trash', 'rooster-lms' ),
					'count' => $counts['trash'],
				),
			),
			$filter->view
		);
		echo '<div class="rooster-lms rooster-lms-lessons' . ( Ui::kit_markup() ? ' is-split' : '' ) . '" data-rl-lessons="' . esc_attr( (string) wp_json_encode( self::config( $trash ) ) ) . '">';
		if ( $split ) {
			echo wp_kses( \Rooster\Admin\Ui::panel_open( self::PANEL, array( 'width' => 'medium' ) ), Kses::admin() );
		}
		echo '<div class="rooster-lms-lessons__main">';
		Card::open(
			self::PAGE,
			'list',
			array(
				'flush' => true,
				'title' => __( 'All lessons', 'rooster-lms' ),
			) + ( $split ? array( 'actions' => \Rooster\Admin\Ui::panel_open_button( self::PANEL, __( 'Show the courses', 'rooster-lms' ) ) ) : array() )
		);
		if ( Ui::kit_markup() ) {
			echo wp_kses( '<div class="rooster-admin-table__toolbar">' . $views . '<div class="rooster-admin-table__aside">' . self::filters_html( $filter, $categories, $courses, $local ) . '</div></div>', Kses::admin() );
		} else {
			echo wp_kses( '<div class="rooster-lms-lessons__bar">' . $views . '</div>', Kses::admin() );
			echo wp_kses( self::filters_html( $filter, $categories, $courses, $local ), Kses::admin() );
		}
		if ( 0 === $page['total'] ) {
			Card::empty_state(
				$filter->narrowed() ? __( 'No lesson matches these filters', 'rooster-lms' ) : __( 'No lessons yet', 'rooster-lms' ),
				$filter->narrowed() ? __( 'Change the filters or clear them to see every lesson.', 'rooster-lms' ) : __( 'Write a lesson, then add it to your courses by dragging it onto them.', 'rooster-lms' ),
				$filter->narrowed() ? Ui::button( __( 'Clear the filters', 'rooster-lms' ), 'outline', array( 'href' => self::url( 'all' === $filter->view ? array() : array( LessonsFilter::VIEW => $filter->view ) ) ) ) : $add
			);
		} else {
			echo wp_kses( self::tree_html( $page, $categories, $trash, $filter, $by_course, $local ), Kses::admin() );
			TreeTable::print_scripts();
			echo wp_kses(
				$local ? '' : Pager::with_summary(
					Pager::clamp( $filter->page, LessonsQuery::PER_PAGE, $page['total'] ),
					LessonsQuery::PER_PAGE,
					count( $page['lessons'] ),
					$page['total'],
					static fn( int $n ): string => self::url( $filter->args() + ( 'all' === $filter->view ? array() : array( LessonsFilter::VIEW => $filter->view ) ) + ( $n > 1 ? array( 'paged' => $n ) : array() ) )
				),
				Kses::admin()
			);
		}
		Card::close();
		echo '</div>';
		if ( $split ) {
			echo wp_kses( \Rooster\Admin\Ui::panel_side( self::PANEL, __( 'Courses', 'rooster-lms' ), array( 'bar' => false ) ), Kses::admin() );
			Card::open( self::PAGE, 'courses', array( 'actions' => \Rooster\Admin\Ui::panel_tools( self::PANEL ) ) );
			echo wp_kses( self::panel_html( $courses ), Kses::admin() );
			Card::close();
			echo wp_kses( \Rooster\Admin\Ui::panel_close(), Kses::admin() );
		} elseif ( ! $trash ) {
			echo '<aside class="rooster-lms-lessons__side">';
			Card::open( self::PAGE, 'courses' );
			echo wp_kses( self::panel_html( $courses ), Kses::admin() );
			Card::close();
			echo '</aside>';
		}
		echo wp_kses( self::dialogs_html( $courses ) . self::descriptions_html(), Kses::admin() );
		echo '</div>';
		Page::close();
	}

	private static function descriptions_html(): string {
		return '<span class="screen-reader-text" id="' . esc_attr( LessonRows::ADD_TIP_ID ) . '">' . esc_html( LessonRows::add_tip() ) . '</span>'
			. '<span class="screen-reader-text" id="' . esc_attr( LessonRows::CHIP_TIP_ID ) . '">' . esc_html( LessonRows::chip_tip() ) . '</span>'
			. '<span hidden>' . Icons::svg( 'lock', 14 ) . Icons::svg( 'external-link', 14 ) . '</span>';
	}

	public static function panel_help(): string {
		return __( 'Drag a lesson’s “Add to course” onto a course to add it there, a course chip onto another course to move the lesson, or off its row to remove it.', 'rooster-lms' );
	}

	private static function config( bool $trash ): array {
		return array(
			'rest'   => esc_url_raw( rest_url( 'rooster-lms/v1/' ) ),
			'nonce'  => wp_create_nonce( 'wp_rest' ),
			'lang'   => Names::display_language(),
			'trash'  => $trash,
			'media'  => current_user_can( 'upload_files' ),
			'types'  => LessonRows::type_labels(),
			'live'   => \RoosterLMS\Admin\LivePage::new_url( array( 'placement' => 'activity' ) ),
			'l10n'   => array(
				'add'          => __( 'Add to a course', 'rooster-lms' ),
				/* translators: %s: lesson title. */
				'addTitle'     => __( 'Add “%s” to a course', 'rooster-lms' ),
				/* translators: %s: lesson title. */
				'moveTitle'    => __( 'Move “%s” to another course', 'rooster-lms' ),
				'remove'       => __( 'Remove from the course', 'rooster-lms' ),
				/* translators: %1$s: lesson title, %2$s: course title. */
				'removeTitle'  => __( 'Remove “%1$s” from “%2$s”?', 'rooster-lms' ),
				/* translators: %s: lesson title. */
				'removePick'   => __( 'Remove “%s” from a course', 'rooster-lms' ),
				/* translators: %1$s: lesson title, %2$s: the course it leaves, %3$s: the course it moves to. */
				'moveConfirm'  => __( 'Move “%1$s” from “%2$s” to “%3$s”?', 'rooster-lms' ),
				/* translators: %s: course title. */
				'bulkRemove'   => __( 'Remove the selected lessons from “%s”?', 'rooster-lms' ),
				'checking'     => __( 'Checking the learners’ progress…', 'rooster-lms' ),
				'undo'         => __( 'Undo', 'rooster-lms' ),
				/* translators: %s: lesson title. */
				'undone'       => __( 'Undone: “%s” is back where it was.', 'rooster-lms' ),
				'close'        => __( 'Close', 'rooster-lms' ),
				'cancel'       => __( 'Cancel', 'rooster-lms' ),
				'confirm'      => __( 'Remove', 'rooster-lms' ),
				'confirmMove'  => __( 'Move', 'rooster-lms' ),
				/* translators: %s: lesson title. */
				'dropHere'     => __( 'Drop on a course to add “%s” there', 'rooster-lms' ),
				/* translators: %s: lesson title. */
				'dropOff'      => __( 'Release outside the course to remove “%s” from it', 'rooster-lms' ),
				/* translators: %1$s: lesson title, %2$s: course title. */
				'already'      => __( '“%1$s” is already in “%2$s”.', 'rooster-lms' ),
				/* translators: %s: course title. */
				'notAllowed'   => __( 'You may not change the lessons of “%s”.', 'rooster-lms' ),
				'noAnswer'     => __( 'The site did not answer. Nothing was changed.', 'rooster-lms' ),
				/* translators: %s: the reason the server gave. */
				'notSaved'     => __( 'Not saved: %s', 'rooster-lms' ),
				/* translators: %s: title of the lesson copy. */
				'copyAdd'      => __( 'Add the copy to “%s”', 'rooster-lms' ),
				/* translators: %s: material title. */
				'materialDone' => __( 'Added the material “%s”.', 'rooster-lms' ),
				'mediaDone'    => __( 'Saved the lesson’s media.', 'rooster-lms' ),
				'removedPart'  => __( 'Removed.', 'rooster-lms' ),
				/* translators: %s: lesson title. */
				'trashed'      => __( 'Moved “%s” to the trash.', 'rooster-lms' ),
				'pickCourse'   => __( 'Choose a course first.', 'rooster-lms' ),
				'pickFile'     => __( 'Choose a file from the media library or enter a link.', 'rooster-lms' ),
				'mediaFrame'   => __( 'Choose the lesson’s file', 'rooster-lms' ),
				'mediaUse'     => __( 'Use this file', 'rooster-lms' ),
				/* translators: %s: file name. */
				'chosen'       => __( 'Chosen: %s', 'rooster-lms' ),
				'removeMedia'  => __( 'Remove the lesson’s video, audio or PDF? Learners’ watch progress is kept.', 'rooster-lms' ),
				'removeFile'   => __( 'Remove this material from the lesson? The file stays in the media library.', 'rooster-lms' ),
				/* translators: %s: lesson title. */
				'trashAsk'     => __( 'Move “%s” to the trash, in every language? Its places in courses come back if you restore it.', 'rooster-lms' ),
				'bulkTrashAsk' => __( 'Move the selected lessons to the trash, in every language?', 'rooster-lms' ),
				'findCourse'   => __( 'Find a course', 'rooster-lms' ),
				'noMatch'      => __( 'Nothing matches this search.', 'rooster-lms' ),
				'dropToAdd'    => __( 'Drop to add', 'rooster-lms' ),
				'dropToMove'   => __( 'Drop to move', 'rooster-lms' ),
				'alreadyIn'    => __( 'Already in this course', 'rooster-lms' ),
				'lockedCourse' => __( 'You may not change this course’s lessons', 'rooster-lms' ),
				/* translators: %s: course title. */
				'movedTo'      => __( 'Moved to “%s”.', 'rooster-lms' ),
				/* translators: %s: course title. */
				'removedFrom'  => __( 'Removed from “%s”.', 'rooster-lms' ),
				'openCourse'   => __( 'Open the course', 'rooster-lms' ),
				/* translators: %s: course title. */
				'openTitle'    => __( 'Open the course “%s”', 'rooster-lms' ),
				'panelHelp'    => self::panel_help(),
			),
			'hints' => array_values( array_filter( (array) Prefs::get( get_current_user_id(), Prefs::HINTS, array() ), 'is_string' ) ),
		);
	}

	private static function filters_kit( LessonsFilter $f, array $categories, array $courses, bool $local = false ): string {
		$kit = '\Rooster\Admin\Ui';
		$html = '<form class="rooster-admin-filters" method="get" action="' . esc_url( admin_url( AdminModule::PARENT ) ) . '" role="search" data-rl-tree-filters="rooster-lms-lessons-tree" data-rl-local="' . ( $local ? '1' : '0' ) . '">'
			. '<input type="hidden" name="post_type" value="' . esc_attr( PostTypes::COURSE ) . '" /><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" />';
		if ( 'all' !== $f->view ) {
			$html .= '<input type="hidden" name="' . esc_attr( LessonsFilter::VIEW ) . '" value="' . esc_attr( $f->view ) . '" />';
		}
		if ( '' !== $f->orderby ) {
			$html .= '<input type="hidden" name="orderby" value="' . esc_attr( $f->orderby ) . '" /><input type="hidden" name="order" value="' . esc_attr( $f->order ) . '" />';
		}
		$html   .= $kit::filter(
			__( 'Search every lesson', 'rooster-lms' ),
			$kit::input(
				's',
				$f->search,
				array(
					'id'    => 'rooster-lms-lessons-s',
					'type'  => 'search',
					'attrs' => array( 'data-rl-tree-query' => '' ),
				)
			),
			'rooster-lms-lessons-s'
		);
		$options = array( '0' => __( 'Any course', 'rooster-lms' ) );
		foreach ( $courses as $c ) {
			$options[ (string) $c['id'] ] = (string) $c['title'];
		}
		$html   .= $kit::filter( __( 'Course', 'rooster-lms' ), $kit::select( LessonsFilter::COURSE, $options, (string) $f->course, array( 'id' => 'rooster-lms-lessons-course' ) ), 'rooster-lms-lessons-course' );
		$options = array(
			'0'    => __( 'Any category', 'rooster-lms' ),
			'none' => __( 'No lesson category', 'rooster-lms' ),
		);
		foreach ( $categories as $c ) {
			$options[ (string) $c['id'] ] = str_repeat( '— ', max( 0, $c['depth'] ) ) . $c['title'];
		}
		$html   .= $kit::filter( __( 'Lesson category', 'rooster-lms' ), $kit::select( LessonsFilter::CATEGORY, $options, -1 === $f->category ? 'none' : (string) $f->category, array( 'id' => 'rooster-lms-lessons-category' ) ), 'rooster-lms-lessons-category' );
		$options = array( '' => __( 'Any type', 'rooster-lms' ) ) + LessonRows::type_labels();
		$html   .= $kit::filter( __( 'Type', 'rooster-lms' ), $kit::select( LessonsFilter::TYPE, $options, (string) $f->type, array( 'id' => 'rooster-lms-lessons-type' ) ), 'rooster-lms-lessons-type' );
		$html   .= $kit::toggle(
			LessonsFilter::ORPHANS,
			$f->orphans,
			array(
				'id'     => 'rooster-lms-lessons-orphans',
				'label'  => __( 'Not in any course', 'rooster-lms' ),
				'tip'    => __( 'Only lessons that no course uses yet', 'rooster-lms' ),
				'hidden' => false,
			)
		);
		$html .= '<div class="rooster-admin-filters__actions">' . \RoosterLMS\UI\DataTable::nojs_submit( __( 'Filter', 'rooster-lms' ) );
		$html .= $kit::button(
			__( 'Clear', 'rooster-lms' ),
			array(
				'variant' => 'ghost',
				'href'    => self::url( 'all' === $f->view ? array() : array( LessonsFilter::VIEW => $f->view ) ),
				'attrs'   => array(
					'data-rl-clear' => '',
					'hidden'        => ! $f->narrowed(),
				),
			)
		);
		$html .= \RoosterLMS\Admin\Lists\ListExports::pair( \RoosterLMS\Admin\Lists\ListExports::LESSONS, ( 'all' === $f->view ? array() : array( LessonsFilter::VIEW => $f->view ) ) + $f->args() );
		return $html . '</div></form>';
	}

	private static function filters_html( LessonsFilter $f, array $categories, array $courses, bool $local = false ): string {
		if ( Ui::kit_markup() ) {
			return self::filters_kit( $f, $categories, $courses, $local );
		}
		$html  = '<form class="rooster-lms-lessons__filters" method="get" action="' . esc_url( admin_url( AdminModule::PARENT ) ) . '" role="search">';
		$html .= '<input type="hidden" name="post_type" value="' . esc_attr( PostTypes::COURSE ) . '" /><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" />';
		if ( 'all' !== $f->view ) {
			$html .= '<input type="hidden" name="' . esc_attr( LessonsFilter::VIEW ) . '" value="' . esc_attr( $f->view ) . '" />';
		}
		$html .= '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-lessons-s">' . esc_html__( 'Search every lesson', 'rooster-lms' ) . '</label>'
			. '<input class="rooster-lms-input" type="search" id="rooster-lms-lessons-s" name="s" value="' . esc_attr( $f->search ) . '" /></p>';
		$html .= '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-lessons-course">' . esc_html__( 'Course', 'rooster-lms' ) . '</label><select class="rooster-lms-select" id="rooster-lms-lessons-course" name="' . esc_attr( LessonsFilter::COURSE ) . '"><option value="0">' . esc_html__( 'Any course', 'rooster-lms' ) . '</option>';
		foreach ( $courses as $c ) {
			$html .= '<option value="' . esc_attr( (string) $c['id'] ) . '"' . selected( $f->course, $c['id'], false ) . '>' . esc_html( $c['title'] ) . '</option>';
		}
		$html .= '</select></p>';
		$html .= '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-lessons-category">' . esc_html__( 'Lesson category', 'rooster-lms' ) . '</label><select class="rooster-lms-select" id="rooster-lms-lessons-category" name="' . esc_attr( LessonsFilter::CATEGORY ) . '"><option value="0">' . esc_html__( 'Any category', 'rooster-lms' ) . '</option><option value="none"' . selected( -1, $f->category, false ) . '>' . esc_html__( 'No lesson category', 'rooster-lms' ) . '</option>';
		foreach ( $categories as $c ) {
			$html .= '<option value="' . esc_attr( (string) $c['id'] ) . '"' . selected( $f->category, $c['id'], false ) . '>' . esc_html( str_repeat( '— ', max( 0, $c['depth'] ) ) . $c['title'] ) . '</option>';
		}
		$html .= '</select></p>';
		$html .= '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-lessons-type">' . esc_html__( 'Type', 'rooster-lms' ) . '</label><select class="rooster-lms-select" id="rooster-lms-lessons-type" name="' . esc_attr( LessonsFilter::TYPE ) . '"><option value="">' . esc_html__( 'Any type', 'rooster-lms' ) . '</option>';
		foreach ( LessonRows::type_labels() as $key => $label ) {
			$html .= '<option value="' . esc_attr( $key ) . '"' . selected( $f->type, $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		$html .= '</select></p>';
		$tip   = __( 'Only lessons that no course uses yet', 'rooster-lms' );
		$html .= '<p class="rooster-lms-field rooster-lms-field--check rooster-lms-lessons__orphans"><label class="rooster-lms-toggle" data-rl-tip="' . esc_attr( $tip ) . '">'
			. '<input class="rooster-lms-toggle__input" type="checkbox" role="switch" id="rooster-lms-lessons-orphans" name="' . esc_attr( LessonsFilter::ORPHANS ) . '" value="1" aria-describedby="rooster-lms-lessons-orphans-tip"' . checked( $f->orphans, true, false ) . ' /> '
			. '<span class="rooster-lms-toggle__label">' . esc_html__( 'Not in any course', 'rooster-lms' ) . '</span></label>'
			. '<span class="screen-reader-text" id="rooster-lms-lessons-orphans-tip">' . esc_html( $tip ) . '</span></p>';
		$html .= '<p class="rooster-lms-lessons__filter-actions">' . Ui::button( __( 'Filter', 'rooster-lms' ), 'secondary', array( 'type' => 'submit' ) );
		if ( $f->narrowed() ) {
			$html .= ' ' . Ui::button( __( 'Clear', 'rooster-lms' ), 'ghost', array( 'href' => self::url( 'all' === $f->view ? array() : array( LessonsFilter::VIEW => $f->view ) ) ) );
		}
		return $html . '</p></form>';
	}

	public static function tree_html( array $page, array $categories, bool $trash, ?LessonsFilter $filter = null, array $by_course = array(), bool $local = false ): string {
		$filter ??= LessonsFilter::from_request();
		$facets = $local ? array(
			LessonsFilter::COURSE   => $filter->course > 0 ? (string) $filter->course : '',
			LessonsFilter::CATEGORY => -1 === $filter->category ? 'none' : ( $filter->category > 0 ? (string) $filter->category : '' ),
			LessonsFilter::TYPE     => $filter->type,
			LessonsFilter::ORPHANS  => $filter->orphans ? '1' : '',
		) : array();
		$bulk   = match ( true ) {
			$trash => Ui::button( __( 'Restore', 'rooster-lms' ), 'outline', array( 'size' => 'sm', 'data-rl-bulk' => 'restore' ) ),
			'archived' === $filter->view => Ui::button( __( 'Unarchive', 'rooster-lms' ), 'outline', array( 'size' => 'sm', 'data-rl-bulk' => 'unarchive' ) )
				. Ui::button( __( 'Trash', 'rooster-lms' ), 'destructive', array( 'size' => 'sm', 'data-rl-bulk' => 'trash' ) ),
			default => Ui::button( __( 'Add to a course…', 'rooster-lms' ), 'outline', array( 'size' => 'sm', 'data-rl-bulk' => 'add' ) )
				. Ui::button( __( 'Remove from a course…', 'rooster-lms' ), 'outline', array( 'size' => 'sm', 'data-rl-bulk' => 'remove' ) )
				. Ui::button( __( 'Publish', 'rooster-lms' ), 'outline', array( 'size' => 'sm', 'data-rl-bulk' => 'publish' ) )
				. Ui::button( __( 'Back to draft', 'rooster-lms' ), 'outline', array( 'size' => 'sm', 'data-rl-bulk' => 'draft' ) )
				. Ui::button( __( 'Archive', 'rooster-lms' ), 'outline', array( 'size' => 'sm', 'data-rl-bulk' => 'archive' ) )
				. Ui::button( __( 'Trash', 'rooster-lms' ), 'destructive', array( 'size' => 'sm', 'data-rl-bulk' => 'trash' ) ),
		};
		return TreeTable::render(
			array(
				'id'         => 'rooster-lms-lessons-tree',
				'text_size'  => true,
				'caption'    => __( 'Lessons by lesson category, with their courses', 'rooster-lms' ),
				'columns'    => self::columns(),
				'rows'       => LessonRows::rows( $page, $categories, $trash, $by_course ),
				'batch'      => rest_url( 'rooster-lms/v1/lessons/parts' ),
				'rules'      => array(
					'lessoncat' => array( 'parents' => array( '', 'lessoncat' ) ),
					'coursecat' => array( 'parents' => array( '', 'coursecat' ) ),
					'lesson'    => array( 'parents' => array( 'lessoncat', 'coursecat' ) ),
					'placement' => array( 'parents' => array( 'lesson' ) ),
				),
				'select'     => true,
				'bulk'       => $bulk,
				'count_kind' => 'lesson',
				'sort'       => array(
					'mode'    => $local ? 'client' : 'server',
					'kinds'   => array( 'lesson' ),
					'key'     => $filter->orderby,
					'dir'     => $filter->order,
					'address' => $local,
				),
				'search'     => $local ? false : __( 'Search these lessons and their courses…', 'rooster-lms' ),
				'facets'     => $facets,
				'pages'      => $local ? array(
					'size'  => LessonsQuery::PER_PAGE,
					'paged' => $filter->page,
					'url'   => static fn( int $n ): string => self::url( $filter->args() + ( 'all' === $filter->view ? array() : array( LessonsFilter::VIEW => $filter->view ) ) + ( $n > 1 ? array( 'paged' => $n ) : array() ) ),
				) : null,
				'class'      => 'rooster-lms-lessons-tree',
				'l10n'       => array(
					/* translators: %s: number of lessons. */
					'countOne'  => _n( '%s lesson', '%s lessons', 1, 'rooster-lms' ),
					/* translators: %s: number of lessons. */
					'countMany' => _n( '%s lesson', '%s lessons', 2, 'rooster-lms' ),
					/* translators: 1: number of lessons shown, 2: number of lessons on the page. */
					'countSome' => __( '%1$s of %2$s lessons', 'rooster-lms' ),
					'empty'     => __( 'No lessons on this page.', 'rooster-lms' ),
				),
			)
		);
	}

	private static function panel_html( array $courses ): string {
		$html  = in_array( self::HINT, (array) Prefs::get( get_current_user_id(), Prefs::HINTS, array() ), true )
			? '<p class="description" id="rooster-lms-lessons-panel-help">' . esc_html( self::panel_help() ) . '</p>'
			: '<div class="rooster-lms-lessons__hint" id="rooster-lms-lessons-panel-help" data-rl-hint="' . esc_attr( self::HINT ) . '"><ol class="rooster-lms-lessons__steps">'
				. '<li>' . Icons::svg( 'grip-vertical', 16 ) . '<span>' . esc_html__( 'Drag a lesson’s “Add to course” and drop it on a course here, or click it to choose one.', 'rooster-lms' ) . '</span></li>'
				. '<li>' . Icons::svg( 'arrow-right-left', 16 ) . '<span>' . esc_html__( 'Drag a course chip onto another course to move the lesson.', 'rooster-lms' ) . '</span></li>'
				. '<li>' . Icons::svg( 'x', 16 ) . '<span>' . esc_html__( 'Drag a chip out of its row, or press its ×, to remove the lesson from that course.', 'rooster-lms' ) . '</span></li>'
				. '</ol>' . Ui::button(
					__( 'Got it', 'rooster-lms' ),
					'ghost',
					array(
						'size'                 => 'sm',
						'data-rl-hint-dismiss' => '1',
					)
				) . '</div>';
		$html .= Ui::kit_markup()
			? '<div class="rooster-admin-fields rooster-admin-fields--stacked">' . \Rooster\Admin\Ui::field_row(
				array(
					'id'      => 'rooster-lms-lessons-panel-search',
					'label'   => __( 'Find a course', 'rooster-lms' ),
					'control' => '<input type="search" class="rooster-admin-input" id="rooster-lms-lessons-panel-search" autocomplete="off" data-rl-panel-search />',
				)
			) . '</div>'
			: '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-lessons-panel-search">' . esc_html__( 'Find a course', 'rooster-lms' ) . '</label>'
				. '<input class="rooster-lms-input" type="search" id="rooster-lms-lessons-panel-search" data-rl-panel-search autocomplete="off" /></p>';
		$html .= '<ul class="rooster-lms-lessons__courses" data-rl-panel aria-describedby="rooster-lms-lessons-panel-help">';
		foreach ( $courses as $c ) {
			$html .= self::panel_item( $c );
		}
		$html .= '</ul><p class="rooster-lms-muted" data-rl-panel-empty' . ( array() === $courses ? '' : ' hidden' ) . '>' . esc_html__( 'Nothing matches this search.', 'rooster-lms' ) . '</p>';
		return $html;
	}

	public static function panel_item( array $c ): string {
		$locked = __( 'You may not change this course’s lessons', 'rooster-lms' );
		$tip    = Ui::kit_markup() ? 'data-ra-tip' : 'data-rl-tip';
		return '<li class="rooster-lms-lessons__course' . ( $c['editable'] ? '' : ' is-locked' ) . '" data-rl-course-drop data-course="' . esc_attr( (string) $c['id'] ) . '" data-title="' . esc_attr( $c['title'] ) . '"' . ( $c['editable'] ? '' : ' data-locked="1"' ) . '>'
			. '<button type="button" class="rooster-lms-lessons__course-button" data-rl-course-pick' . ( $c['editable'] ? '' : ' disabled' ) . '>' . esc_html( $c['title'] ) . '</button>'
			. ( $c['editable'] ? '' : '<span class="rooster-lms-lessons__course-lock" role="img" aria-label="' . esc_attr( $locked ) . '" ' . $tip . '="' . esc_attr( $locked ) . '">' . Icons::svg( 'lock', 14 ) . '</span>' )
			. '<span class="rooster-lms-lessons__course-state" data-rl-course-state aria-hidden="true"></span>'
			. '<a class="rooster-lms-lessons__course-open" href="' . esc_url( LessonRows::course_open_url( $c['id'], (int) ( $c['home'] ?? 0 ), $c['editable'] ) ) . '" ' . $tip . '="' . esc_attr__( 'Open the course', 'rooster-lms' ) . '" aria-label="' . esc_attr(
				/* translators: %s: course title. */
				sprintf( __( 'Open the course “%s”', 'rooster-lms' ), $c['title'] )
			) . '">' . Icons::svg( 'external-link', 14 ) . '</a></li>';
	}

	private static function dialogs_html( array $courses ): string {
		$options = '<option value="0">' . esc_html__( '— Choose a course —', 'rooster-lms' ) . '</option>';
		foreach ( $courses as $c ) {
			if ( $c['editable'] ) {
				$options .= '<option value="' . esc_attr( (string) $c['id'] ) . '">' . esc_html( $c['title'] ) . '</option>';
			}
		}
		$cancel = Ui::button(
			__( 'Cancel', 'rooster-lms' ),
			'outline',
			array(
				'type'           => 'submit',
				'value'          => 'cancel',
				'formnovalidate' => true,
			)
		);
		if ( Ui::kit_markup() ) {
			return self::kit_dialogs_html( $options, $cancel );
		}
		$html = '<dialog class="rooster-lms rooster-lms-dialog" id="rooster-lms-lessons-pick" aria-labelledby="rooster-lms-lessons-pick-title"><form method="dialog">'
			. '<div class="rooster-lms-dialog__header"><h2 id="rooster-lms-lessons-pick-title" data-rl-dialog-title></h2></div><div class="rooster-lms-dialog__body">'
			. '<p class="rooster-lms-field" data-rl-pick-from-row hidden><label class="rooster-lms-field__label" for="rooster-lms-lessons-pick-from">' . esc_html__( 'From the course', 'rooster-lms' ) . '</label><select class="rooster-lms-select" id="rooster-lms-lessons-pick-from" data-rl-pick-from></select></p>'
			. '<p class="rooster-lms-field" data-rl-pick-course-row><label class="rooster-lms-field__label" for="rooster-lms-lessons-pick-course" data-rl-pick-label>' . esc_html__( 'Course', 'rooster-lms' ) . '</label><select class="rooster-lms-select" id="rooster-lms-lessons-pick-course" data-rl-pick-course>' . $options . '</select></p>'
			. '<p class="description" data-rl-pick-note>' . esc_html__( 'The lesson goes at the end of the course’s last section. Reorder it in the Designer.', 'rooster-lms' ) . '</p>'
			. '<p class="rooster-lms-lessons__error" role="alert" data-rl-dialog-error hidden></p>'
			. '</div><div class="rooster-lms-dialog__footer">' . $cancel . Ui::button( __( 'Continue', 'rooster-lms' ), 'primary', array( 'type' => 'submit', 'value' => 'confirm', 'data-rl-dialog-ok' => '1' ) ) . '</div></form></dialog>';

		$html .= '<dialog class="rooster-lms rooster-lms-dialog" id="rooster-lms-lessons-confirm" aria-labelledby="rooster-lms-lessons-confirm-title" aria-describedby="rooster-lms-lessons-confirm-text"><form method="dialog">'
			. '<div class="rooster-lms-dialog__header"><h2 id="rooster-lms-lessons-confirm-title" data-rl-dialog-title></h2></div><div class="rooster-lms-dialog__body">'
			. '<p id="rooster-lms-lessons-confirm-text" data-rl-confirm-text aria-live="polite"></p>'
			. '<p class="rooster-lms-lessons__done" role="status" data-rl-confirm-done hidden></p>'
			. '<p class="rooster-lms-lessons__error" role="alert" data-rl-dialog-error hidden></p>'
			. '</div><div class="rooster-lms-dialog__footer">'
			. Ui::button( __( 'Cancel', 'rooster-lms' ), 'outline', array( 'type' => 'submit', 'value' => 'cancel', 'data-rl-dialog-cancel' => '1' ) )
			. Ui::button( __( 'Undo', 'rooster-lms' ), 'outline', array( 'type' => 'button', 'data-rl-dialog-undo' => '1', 'hidden' => true ) )
			. Ui::button( __( 'Remove', 'rooster-lms' ), 'destructive', array( 'type' => 'button', 'data-rl-dialog-ok' => '1' ) )
			. '</div></form></dialog>';

		$html .= '<dialog class="rooster-lms rooster-lms-dialog" id="rooster-lms-lessons-material" aria-labelledby="rooster-lms-lessons-material-title"><form method="dialog" enctype="multipart/form-data">'
			. '<div class="rooster-lms-dialog__header"><h2 id="rooster-lms-lessons-material-title" data-rl-dialog-title>' . esc_html__( 'Add a material', 'rooster-lms' ) . '</h2></div><div class="rooster-lms-dialog__body">'
			. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-lessons-material-title-field">' . esc_html__( 'Title', 'rooster-lms' ) . '</label><input class="rooster-lms-input" type="text" id="rooster-lms-lessons-material-title-field" maxlength="190" data-rl-material-title /></p>'
			. Upload::field_html(
				'file',
				array(
					'id'    => 'rooster-lms-lessons-material-file',
					'label' => __( 'File', 'rooster-lms' ),
				)
			)
			. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-lessons-material-url">' . esc_html__( 'Or a link', 'rooster-lms' ) . '</label><input class="rooster-lms-input" type="url" id="rooster-lms-lessons-material-url" maxlength="2000" placeholder="https://" data-rl-material-url /></p>'
			. '<p class="description">' . esc_html__( 'Learners who may open the lesson see its materials; the files stay protected.', 'rooster-lms' ) . '</p>'
			. '<p class="rooster-lms-lessons__error" role="alert" data-rl-dialog-error hidden></p>'
			. '</div><div class="rooster-lms-dialog__footer">' . $cancel . Ui::button( __( 'Add the material', 'rooster-lms' ), 'primary', array( 'type' => 'button', 'data-rl-dialog-ok' => '1' ) ) . '</div></form></dialog>';

		$html .= '<dialog class="rooster-lms rooster-lms-dialog" id="rooster-lms-lessons-media" aria-labelledby="rooster-lms-lessons-media-title"><form method="dialog">'
			. '<div class="rooster-lms-dialog__header"><h2 id="rooster-lms-lessons-media-title" data-rl-dialog-title>' . esc_html__( 'The lesson’s video, audio or PDF', 'rooster-lms' ) . '</h2></div><div class="rooster-lms-dialog__body">'
			. '<fieldset class="rooster-lms-field"><legend class="rooster-lms-field__label">' . esc_html__( 'Kind', 'rooster-lms' ) . '</legend>'
			. '<label><input type="radio" name="rl_media_kind" value="video" checked data-rl-media-kind /> ' . esc_html__( 'Video', 'rooster-lms' ) . '</label> '
			. '<label><input type="radio" name="rl_media_kind" value="audio" data-rl-media-kind /> ' . esc_html__( 'Audio', 'rooster-lms' ) . '</label> '
			. '<label><input type="radio" name="rl_media_kind" value="pdf" data-rl-media-kind /> ' . esc_html__( 'PDF', 'rooster-lms' ) . '</label></fieldset>'
			. ( current_user_can( 'upload_files' ) ? '<p class="rooster-lms-field">' . Ui::button( __( 'Choose from the media library…', 'rooster-lms' ), 'outline', array( 'data-rl-media-library' => '1' ) ) . ' <span class="rooster-lms-muted" data-rl-media-chosen></span></p>' : '' )
			. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-lessons-media-url">' . esc_html__( 'Or a link (YouTube, Vimeo or a file on another site)', 'rooster-lms' ) . '</label><input class="rooster-lms-input" type="url" id="rooster-lms-lessons-media-url" maxlength="2000" placeholder="https://" data-rl-media-url /></p>'
			. '<p class="description">' . esc_html__( 'Only files you may use and of the chosen kind are accepted. More settings (poster, captions, how much to watch) are in the lesson editor.', 'rooster-lms' ) . '</p>'
			. '<p class="rooster-lms-lessons__error" role="alert" data-rl-dialog-error hidden></p>'
			. '</div><div class="rooster-lms-dialog__footer">' . $cancel . Ui::button( __( 'Save', 'rooster-lms' ), 'primary', array( 'type' => 'button', 'data-rl-dialog-ok' => '1' ) ) . '</div></form></dialog>';
		return $html;
	}

	private static function kit_dialogs_html( string $options, string $cancel ): string {
		$dialog = static function ( string $id, string $title, string $body, string $footer, string $more = '', string $form = '' ): string {
			return '<dialog class="rooster-admin-dialog rooster-admin-dialog--kit rooster-lms" id="' . esc_attr( $id ) . '" aria-labelledby="' . esc_attr( $id ) . '-title"' . $more . '><form method="dialog"' . $form . '>'
				. '<div class="rooster-admin-dialog__header"><h2 id="' . esc_attr( $id ) . '-title" data-rl-dialog-title>' . esc_html( $title ) . '</h2>'
				. '<button type="button" class="rooster-admin-dialog__x" data-ra-dialog-close aria-label="' . esc_attr__( 'Close', 'rooster-lms' ) . '">' . \Rooster\Admin\Icons::ui( 'close', 16 ) . '</button></div>'
				. '<div class="rooster-admin-dialog__body">' . $body . '</div><div class="rooster-admin-dialog__footer">' . $footer . '</div></form></dialog>';
		};
		$row    = static fn( string $id, string $label, string $control, array $attrs = array(), bool $group = false, string $help = '' ): string => \Rooster\Admin\Ui::field_row(
			array(
				'id'      => $id,
				'label'   => $label,
				'control' => $control,
				'attrs'   => $attrs,
				'group'   => $group,
				'help'    => $help,
			)
		);
		$fields = static fn( string $rows ): string => '<div class="rooster-admin-fields rooster-admin-fields--stacked">' . $rows . '</div>';
		$error  = '<p class="rooster-lms-lessons__error" role="alert" data-rl-dialog-error hidden></p>';

		$html = $dialog(
			'rooster-lms-lessons-pick',
			'',
			$fields(
				$row(
					'rooster-lms-lessons-pick-from',
					__( 'From the course', 'rooster-lms' ),
					'<select class="rooster-admin-select" id="rooster-lms-lessons-pick-from" data-rl-pick-from></select>',
					array(
						'data-rl-pick-from-row' => true,
						'hidden'                => true,
					)
				)
				. str_replace(
					array( '<label for="rooster-lms-lessons-pick-course">', '<p class="rooster-admin-field__help" id="rooster-lms-lessons-pick-course-help">' ),
					array( '<label for="rooster-lms-lessons-pick-course" data-rl-pick-label>', '<p class="rooster-admin-field__help" id="rooster-lms-lessons-pick-course-help" data-rl-pick-note>' ),
					$row(
						'rooster-lms-lessons-pick-course',
						__( 'Course', 'rooster-lms' ),
						'<select class="rooster-admin-select" id="rooster-lms-lessons-pick-course" data-rl-pick-course>' . $options . '</select>',
						array( 'data-rl-pick-course-row' => true ),
						false,
						__( 'The lesson goes at the end of the course’s last section. Reorder it in the Designer.', 'rooster-lms' )
					)
				)
			)
			. $error,
			$cancel . Ui::button(
				__( 'Continue', 'rooster-lms' ),
				'primary',
				array(
					'type'              => 'submit',
					'value'             => 'confirm',
					'data-rl-dialog-ok' => '1',
				)
			)
		);

		$html .= $dialog(
			'rooster-lms-lessons-confirm',
			'',
			'<p id="rooster-lms-lessons-confirm-text" data-rl-confirm-text aria-live="polite"></p>'
			. '<p class="rooster-lms-lessons__done" role="status" data-rl-confirm-done hidden></p>' . $error,
			Ui::button(
				__( 'Cancel', 'rooster-lms' ),
				'outline',
				array(
					'type'                  => 'submit',
					'value'                 => 'cancel',
					'data-rl-dialog-cancel' => '1',
				)
			)
			. Ui::button(
				__( 'Undo', 'rooster-lms' ),
				'outline',
				array(
					'type'                => 'button',
					'data-rl-dialog-undo' => '1',
					'hidden'              => true,
				)
			)
			. Ui::button(
				__( 'Remove', 'rooster-lms' ),
				'destructive',
				array(
					'type'              => 'button',
					'data-rl-dialog-ok' => '1',
				)
			),
			' aria-describedby="rooster-lms-lessons-confirm-text"'
		);

		$html .= $dialog(
			'rooster-lms-lessons-material',
			__( 'Add a material', 'rooster-lms' ),
			$fields(
				$row(
					'rooster-lms-lessons-material-title-field',
					__( 'Title', 'rooster-lms' ),
					'<input type="text" class="rooster-admin-input" id="rooster-lms-lessons-material-title-field" maxlength="190" data-rl-material-title autofocus />'
				)
				. $row( 'rooster-lms-lessons-material-file', __( 'File', 'rooster-lms' ), Upload::field_html( 'file', array( 'id' => 'rooster-lms-lessons-material-file' ) ), array(), false, __( 'Learners who may open the lesson see its materials; the files stay protected.', 'rooster-lms' ) )
				. $row(
					'rooster-lms-lessons-material-url',
					__( 'Or a link', 'rooster-lms' ),
					'<input type="url" class="rooster-admin-input" id="rooster-lms-lessons-material-url" maxlength="2000" placeholder="https://" data-rl-material-url />'
				)
			)
			. $error,
			$cancel . Ui::button(
				__( 'Add the material', 'rooster-lms' ),
				'primary',
				array(
					'type'              => 'button',
					'data-rl-dialog-ok' => '1',
				)
			),
			'',
			' enctype="multipart/form-data"'
		);

		$kinds = '';
		foreach (
			array(
				'video' => __( 'Video', 'rooster-lms' ),
				'audio' => __( 'Audio', 'rooster-lms' ),
				'pdf'   => __( 'PDF', 'rooster-lms' ),
			) as $value => $label
		) {
			$kinds .= '<label class="rooster-admin-check"><input type="radio" name="rl_media_kind" value="' . esc_attr( $value ) . '"' . ( 'video' === $value ? ' checked' : '' ) . ' data-rl-media-kind /><span>' . esc_html( $label ) . '</span></label>';
		}
		$html .= $dialog(
			'rooster-lms-lessons-media',
			__( 'The lesson’s video, audio or PDF', 'rooster-lms' ),
			$fields( $row( 'rooster-lms-lessons-media-kind', __( 'Kind', 'rooster-lms' ), '<div class="rooster-admin-checks is-inline">' . $kinds . '</div>', array(), true, __( 'Only files you may use and of the chosen kind are accepted. More settings (poster, captions, how much to watch) are in the lesson editor.', 'rooster-lms' ) ) )
			. ( current_user_can( 'upload_files' ) ? '<p>' . Ui::button( __( 'Choose from the media library…', 'rooster-lms' ), 'outline', array( 'data-rl-media-library' => '1' ) ) . ' <span class="rooster-lms-muted" data-rl-media-chosen></span></p>' : '' )
			. $fields(
				$row(
					'rooster-lms-lessons-media-url',
					__( 'Or a link (YouTube, Vimeo or a file on another site)', 'rooster-lms' ),
					'<input type="url" class="rooster-admin-input" id="rooster-lms-lessons-media-url" maxlength="2000" placeholder="https://" data-rl-media-url />'
				)
			)
			. $error,
			$cancel . Ui::button(
				__( 'Save', 'rooster-lms' ),
				'primary',
				array(
					'type'              => 'button',
					'data-rl-dialog-ok' => '1',
				)
			)
		);
		return $html;
	}
}
