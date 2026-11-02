<?php

namespace RoosterLMS\Admin\Assignments;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\Lessons\LessonDuplicator;
use RoosterLMS\Admin\Lessons\LessonRows;
use RoosterLMS\Admin\Lessons\LessonStatus;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Admin\RowHandlers;
use RoosterLMS\Admin\StateViews;
use RoosterLMS\Admin\Tables\AssignmentsTable;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\CourseBuilder\EditorPreference;
use RoosterLMS\CourseBuilder\NewItem;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class AssignmentsPage {

	public const PAGE = 'assignments';

	public const SLUG = AdminModule::ASSIGNMENTS_SLUG;

	public const CAP = 'edit_rooster_lessons';

	public const VIEWS = array( 'all', 'unplaced', 'trash' );

	public const DUPLICATE = 'rooster_lms_assignment_duplicate';
	public const TRASH     = 'rooster_lms_assignment_trash';
	public const RESTORE   = 'rooster_lms_assignment_restore';
	public const BULK      = 'rooster_lms_assignments_bulk';

	public const ACTIONS = array(
		self::DUPLICATE => 'duplicate',
		self::TRASH     => 'trash',
		self::RESTORE   => 'restore',
		self::BULK      => 'bulk',
	);

	public static function url( array $args = array() ): string {
		return AdminModule::page_url( self::SLUG, $args );
	}

	public static function view(): string {
		$view = Request::key( 'view' );
		return in_array( $view, self::VIEWS, true ) ? $view : 'all';
	}

	public function render(): void {
		AdminPost::require_cap( self::CAP );
		$view   = self::view();
		$counts = AssignmentsTable::view_counts();
		Page::open(
			self::PAGE,
			array(
				'class'   => 'rooster-lms-assignments',
				'actions' => self::add_button(),
			)
		);
		$views = StateViews::table(
			self::url(),
			'view',
			array(
				'all'      => array(
					'label' => __( 'All', 'rooster-lms' ),
					'count' => $counts['all'],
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
			$view
		);
		Card::open( self::PAGE, 'list', array( 'flush' => true ) );
		DataTable::display( ( new AssignmentsTable() )->with_context( array( 'view' => (int) array_search( $view, self::VIEWS, true ) ) )->with_views( $views ) );
		Card::close();
		Page::close();
	}

	public static function add_button(): string {
		$type = get_post_type_object( PostTypes::LESSON );
		if ( null === $type || ! current_user_can( (string) $type->cap->create_posts ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the lesson type's own create capability.
			return '';
		}
		$href = EditorPreference::DESIGNER === EditorPreference::for_user( get_current_user_id() )
			? NewItem::url( 'lesson', 'assignment' )
			: admin_url( 'post-new.php?post_type=' . PostTypes::LESSON );
		return Ui::button(
			__( 'Add assignment', 'rooster-lms' ),
			'primary',
			array(
				'href' => $href,
				'size' => 'sm',
			)
		);
	}

	public static function row_actions( array $row, int $shown, bool $trash ): array {
		$unit = (int) $row['id'];
		$home = (int) $row['home_post_id'];
		if ( $trash ) {
			return current_user_can( 'delete_post', $home ) ? array( RowActions::restore( self::RESTORE, $unit, array( 'view' => 'trash' ) ) ) : array();
		}
		$post  = $shown > 0 && current_user_can( 'edit_post', $shown ) ? $shown : $home;
		$block = current_user_can( 'edit_post', $post ) ? (string) get_edit_post_link( $post, 'raw' ) : '';
		$items = array();
		foreach ( EditorPreference::actions( get_current_user_id(), $block, LessonRows::editor_url( $unit ) ) as $action ) {
			$items[] = RowActions::link( (string) $action['label'], (string) $action['href'], false, (string) $action['id'] );
		}
		$type = get_post_type_object( PostTypes::LESSON );
		if ( null !== $type && current_user_can( 'edit_post', $home ) && current_user_can( (string) $type->cap->create_posts ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the lesson type's own create capability.
			$items[] = RowActions::action( __( 'Duplicate', 'rooster-lms' ), self::DUPLICATE, $unit );
		}
		if ( current_user_can( 'delete_post', $home ) ) {
			$items[] = RowActions::trash( self::TRASH, $unit );
		}
		return $items;
	}

	public function duplicate(): void {
		RowHandlers::row(
			self::DUPLICATE,
			self::CAP,
			static function ( int $id ): string {
				( new LessonDuplicator() )->duplicate( $id, AdminPost::actor() );
				return 'assignment_copied';
			},
			self::url()
		);
	}

	public function trash(): void {
		RowHandlers::row(
			self::TRASH,
			self::CAP,
			static function ( int $id ): string {
				LessonStatus::trash( $id );
				return 'object_trashed';
			},
			self::url()
		);
	}

	public function restore(): void {
		RowHandlers::row(
			self::RESTORE,
			self::CAP,
			static function ( int $id ): string {
				LessonStatus::restore( $id );
				return 'object_restored';
			},
			self::url( array( 'view' => 'trash' ) )
		);
	}

	public function bulk(): void {
		RowHandlers::bulk(
			self::BULK,
			self::CAP,
			array(
				Bulk::TRASH   => static fn( int $id ) => LessonStatus::trash( $id ),
				Bulk::RESTORE => static fn( int $id ) => LessonStatus::restore( $id ),
			),
			self::url()
		);
	}
}
