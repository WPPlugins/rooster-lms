<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Admin\Courses\CourseDuplicator;
use RoosterLMS\Admin\Courses\CourseListWrites;
use RoosterLMS\Admin\Courses\CoursesPage;
use RoosterLMS\Admin\Courses\CoursesTree;
use RoosterLMS\Categories\CourseOrder;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Core\InstructorCaps;
use RoosterLMS\CourseBuilder\Lessons\UnitFactory;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Names;
use RoosterLMS\UI\TreeTable;

defined( 'ABSPATH' ) || exit;

final class CourseListController extends Controller {

	protected const ADMIN_MARKUP = true;

	public const BASE = '/admin/course-list';

	public const ROUTES = array(
		'/rooster-lms/v1/admin/course-list/children/(?P<row>k\d{1,19}-c\d{1,19})' => array( 'GET' ),
		'/rooster-lms/v1/admin/course-list/children' => array( 'GET' ),
		'/rooster-lms/v1/admin/course-list/save'     => array( 'POST' ),
		'/rooster-lms/v1/admin/course-list/courses/(?P<id>\d+)/items' => array( 'POST' ),
		'/rooster-lms/v1/admin/course-list/courses/(?P<id>\d+)' => array( 'GET', 'POST' ),
		'/rooster-lms/v1/admin/course-list/items/(?P<id>\d+)' => array( 'POST' ),
		'/rooster-lms/v1/admin/course-list/courses/(?P<id>\d+)/duplicate' => array( 'POST' ),
		'/rooster-lms/v1/admin/course-list/courses/(?P<id>\d+)/candidates' => array( 'GET' ),
	);

	protected function route( string $path, array $endpoints ): void {
		parent::route( $path, Args::strict( $path, $endpoints ) );
	}

	public function register_routes(): void {
		$b      = self::BASE;
		$course = array( 'id' => Args::id( __( 'Canonical course ID.', 'rooster-lms' ) ) );
		$this->route(
			$b . '/children/(?P<row>k\d{1,19}-c\d{1,19})',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'children' ),
					'permission_callback' => array( $this, 'can_row' ),
					'args'                => array(
						'row' => array(
							'description' => __( 'The course row (k{category}-c{course}).', 'rooster-lms' ),
							'type'        => 'string',
							'pattern'     => '^k\d{1,19}-c\d{1,19}$',
						),
					),
				),
			)
		);
		$this->route(
			$b . '/children',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'children_many' ),
					'permission_callback' => array( $this, 'can_save' ),
					'args'                => array(
						'rows' => array(
							'description' => __( 'Course rows (k{category}-c{course}), comma separated, at most 25.', 'rooster-lms' ),
							'type'        => 'string',
							'pattern'     => '^k\d{1,19}-c\d{1,19}(,k\d{1,19}-c\d{1,19}){0,24}$',
							'required'    => true,
						),
					),
				),
			)
		);
		$this->route(
			$b . '/save',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'save' ),
					'permission_callback' => array( $this, 'can_save' ),
					'args'                => array(
						'op'       => array(
							'description' => __( 'The step: move, edit, or a category\'s order of courses (order, with `sorting`).', 'rooster-lms' ),
							'type'        => 'string',
							'enum'        => array( 'move', 'edit', 'order' ),
							'required'    => true,
						),
						'id'       => array(
							'description' => __( 'The row.', 'rooster-lms' ),
							'type'        => 'string',
							'pattern'     => '^k\d{1,19}(-c\d{1,19}(-[si]\d{1,19})?)?$',
							'required'    => true,
						),
						'kind'     => array(
							'description' => __( 'The row kind.', 'rooster-lms' ),
							'type'        => 'string',
							'enum'        => array( CoursesTree::CATEGORY, CoursesTree::COURSE, CoursesTree::SECTION, CoursesTree::ITEM ),
							'default'     => '',
						),
						'parent'   => array(
							'description' => __( 'The new parent row (move).', 'rooster-lms' ),
							'type'        => 'string',
							'maxLength'   => 80,
							'default'     => '',
						),
						'position' => array(
							'description' => __( 'The index among the new siblings (move).', 'rooster-lms' ),
							'type'        => 'integer',
							'minimum'     => 0,
							'default'     => 0,
						),
						'order'    => array(
							'description' => __( 'The new siblings in order (move).', 'rooster-lms' ),
							'type'        => 'array',
							'items'       => array(
								'type'      => 'string',
								'maxLength' => 80,
							),
							'maxItems'    => CourseListWrites::MAX * 2,
							'default'     => array(),
						),
						'field'    => array(
							'description' => __( 'The edited field (edit).', 'rooster-lms' ),
							'type'        => 'string',
							'enum'        => array( '', 'title' ),
							'default'     => '',
						),
						'value'    => array(
							'description' => __( 'The new text (edit).', 'rooster-lms' ),
							'type'        => 'string',
							'maxLength'   => 255,
							'default'     => '',
						),
						'undo'     => Args::boolean( __( 'Whether the step undoes the previous one.', 'rooster-lms' ), false ),
						'rev'      => array(
							'description' => __( 'A section or item move: the course\'s curriculum revision the page read (R300); a stale one is 409 rooster_lms_stale_curriculum and changes nothing.', 'rooster-lms' ),
							'type'        => 'string',
							'pattern'     => '^([0-9a-f]{40})?$',
							'default'     => '',
						),
						'sorting'  => array(
							'description' => __( 'A course move: the category\'s course order afterwards (the Undo of the move that switched it to manual order); empty = manual.', 'rooster-lms' ),
							'type'        => 'string',
							'enum'        => array_merge( array( '' ), array_map( static fn( CourseOrder $o ): string => $o->slug(), CourseOrder::cases() ) ),
							'default'     => '',
						),
					),
				),
			)
		);
		$this->route(
			$b . '/courses/(?P<id>\d+)/items',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'add' ),
					'permission_callback' => array( $this, 'can_add' ),
					'args'                => $course + array(
						'kind'       => array(
							'description' => __( 'What to add: section, existing, or the kind of a new lesson (text, video, audio, pdf, stream, live, quiz, assignment, or an add-on\'s).', 'rooster-lms' ),
							'type'        => 'string',
							'pattern'     => '^[a-z][a-z0-9_-]{0,31}$',
							'required'    => true,
						),
						'title'      => array(
							'description' => __( 'Title of the new lesson or section (a new lesson without one is called after its kind).', 'rooster-lms' ),
							'type'        => 'string',
							'maxLength'   => 255,
							'default'     => '',
						),
						'section_id' => Args::optional_id( __( 'Section to place them in (0 = no section).', 'rooster-lms' ) ),
						'unit_ids'   => array(
							'description' => __( 'Existing units to place.', 'rooster-lms' ),
							'type'        => 'array',
							'items'       => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'maxItems'    => 50,
							'default'     => array(),
						),
						'row'        => array(
							'description' => __( 'The course row the menu was opened on (the new rows go under it).', 'rooster-lms' ),
							'type'        => 'string',
							'pattern'     => '^k\d{1,19}-c\d{1,19}$',
							'required'    => true,
						),
					),
				),
			)
		);
		$this->route(
			$b . '/courses/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can_course' ),
					'args'                => $course,
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_course' ),
					'args'                => $course + array(
						'post'       => Args::id( __( 'The post shown (a post of this course).', 'rooster-lms' ) ),
						'title'      => array(
							'description' => __( 'New title.', 'rooster-lms' ),
							'type'        => array( 'string', 'null' ),
							'maxLength'   => 255,
						),
						'slug'       => array(
							'description' => __( 'New slug.', 'rooster-lms' ),
							'type'        => array( 'string', 'null' ),
							'maxLength'   => 200,
						),
						'status'     => array(
							'description' => __( 'New status.', 'rooster-lms' ),
							'type'        => array( 'string', 'null' ),
							'enum'        => array( 'publish', 'draft', 'pending', 'private', null ),
						),
						'categories' => array(
							'description' => __( 'The complete new set of categories.', 'rooster-lms' ),
							'type'        => array( 'array', 'null' ),
							'items'       => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'maxItems'    => 200,
						),
					),
				),
			)
		);
		$this->route(
			$b . '/items/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'flags' ),
					'permission_callback' => array( $this, 'can_item' ),
					'args'                => array(
						'id'       => Args::id( __( 'Curriculum item ID.', 'rooster-lms' ) ),
						'required' => array(
							'description' => __( 'Required for completion (null = keep).', 'rooster-lms' ),
							'type'        => array( 'boolean', 'null' ),
						),
						'preview'  => array(
							'description' => __( 'Free preview (null = keep).', 'rooster-lms' ),
							'type'        => array( 'boolean', 'null' ),
						),
					),
				),
			)
		);
		$this->route(
			$b . '/courses/(?P<id>\d+)/duplicate',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'duplicate' ),
					'permission_callback' => array( $this, 'can_duplicate' ),
					'args'                => $course,
				),
			)
		);
		$this->route(
			$b . '/courses/(?P<id>\d+)/candidates',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'candidates' ),
					'permission_callback' => array( $this, 'can_course' ),
					'args'                => $course + array(
						'search' => array(
							'description' => __( 'Words of the title.', 'rooster-lms' ),
							'type'        => 'string',
							'maxLength'   => 100,
							'default'     => '',
						),
					),
				),
			)
		);
	}

	private static function can_edit_course( int $course_id ) {
		if ( self::user() <= 0 ) {
			return Errors::not_logged_in();
		}
		$course = $course_id > 0 ? Services::course_repo()->get( $course_id ) : null;
		if ( null === $course || $course->home_post_id <= 0 ) {
			return current_user_can( 'edit_others_rooster_courses' ) ? Errors::not_found() : Errors::forbidden(); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- the course post type's primitive.
		}
		return current_user_can( 'edit_post', $course->home_post_id ) ? true : Errors::forbidden();
	}

	public function can_course( \WP_REST_Request $request ) {
		return self::can_edit_course( self::int( $request, 'id' ) );
	}

	public function can_row( \WP_REST_Request $request ) {
		$row = CoursesTree::parse( self::str( $request, 'row' ) );
		return self::can_edit_course( null === $row ? 0 : $row['course'] );
	}

	public function can_save( \WP_REST_Request $request ) {
		unset( $request );
		if ( self::user() <= 0 ) {
			return Errors::not_logged_in();
		}
		return current_user_can( CoursesPage::CAP ) ? true : Errors::forbidden(); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- the course post type's primitive.
	}

	public function can_add( \WP_REST_Request $request ) {
		$ok = self::can_edit_course( self::int( $request, 'id' ) );
		if ( true !== $ok ) {
			return $ok;
		}
		$kind = self::str( $request, 'kind' );
		if ( ! in_array( $kind, array( 'section', 'existing' ), true ) && ! UnitFactory::can_create( 'lesson' === $kind ? 'text' : $kind, self::user() ) ) {
			return Errors::forbidden();
		}
		return true;
	}

	public function can_item( \WP_REST_Request $request ) {
		$item = self::item( self::int( $request, 'id' ) );
		return self::can_edit_course( null === $item ? 0 : $item['course'] );
	}

	public function can_duplicate( \WP_REST_Request $request ) {
		$ok = self::can_edit_course( self::int( $request, 'id' ) );
		if ( true !== $ok ) {
			return $ok;
		}
		return current_user_can( InstructorCaps::CREATE_COURSES ) ? true : Errors::forbidden(); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- mapped by InstructorCaps.
	}

	private static function item( int $item_id ): ?array {
		if ( $item_id <= 0 ) {
			return null;
		}
		$row = Db::row( 'SELECT course_id, unit_id FROM %i WHERE id = %d', Db::table( 'items' ), $item_id );
		return null === $row ? null : array(
			'course' => (int) $row['course_id'],
			'unit'   => (int) $row['unit_id'],
		);
	}

	public function children( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$row  = (array) CoursesTree::parse( self::str( $request, 'row' ) );
				$rows = CoursesTree::children( (int) $row['course'], self::str( $request, 'row' ), $lang, true );
				return self::no_store(
					array(
						'rows'       => TreeTable::rows_json( $rows, CoursesTree::columns() ),
						'curriculum' => self::curriculum( (int) $row['course'] ),
					)
				);
			}
		);
	}

	public function children_many( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$rows      = array();
				$curricula = array();
				foreach ( array_slice( array_unique( explode( ',', self::str( $request, 'rows' ) ) ), 0, 25 ) as $id ) {
					$row = CoursesTree::parse( $id );
					if ( null === $row || CoursesTree::COURSE !== $row['kind'] || true !== self::can_edit_course( $row['course'] ) ) {
						continue;
					}
					foreach ( CoursesTree::children( $row['course'], $id, $lang, true ) as $child ) {
						$rows[] = $child;
					}
					$curricula[ $id ] = self::curriculum( $row['course'] );
				}
				return self::no_store(
					array(
						'rows'      => TreeTable::rows_json( $rows, CoursesTree::columns() ),
						'curricula' => (object) $curricula,
					)
				);
			}
		);
	}

	public function save( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$actor = Actor::admin( self::user() );
				$row   = CoursesTree::parse( self::str( $request, 'id' ) );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$inside = in_array( $row['kind'], array( CoursesTree::SECTION, CoursesTree::ITEM ), true );
				if ( CoursesTree::CATEGORY === $row['kind'] ) {
					return self::no_store( self::category_step( $row['id'], $request, $lang, $actor ) );
				}
				if ( 'edit' === self::str( $request, 'op' ) ) {
					$value = self::edit( $row, self::str( $request, 'value' ), $lang, $actor );
					return self::no_store( array( 'value' => $value ) + ( $inside ? array( 'curriculum' => self::curriculum( $row['course'] ) ) : array() ) );
				}
				$extra = self::move( $row, (string) $request->get_param( 'parent' ), array_map( 'strval', self::values( $request, 'order' ) ), $actor, self::str( $request, 'sorting' ), self::str( $request, 'rev' ) );
				if ( isset( $extra['stale'] ) ) {
					return new \WP_Error(
						CurriculumController::STALE,
						__( 'The curriculum was changed elsewhere since you opened it. Reload it and make your change again.', 'rooster-lms' ),
						array(
							'status' => 409,
							'rev'    => $extra['stale'],
						)
					);
				}
				if ( $inside ) {
					$extra['curriculum'] = self::curriculum( $row['course'] );
				}
				return self::no_store( array( 'ok' => true ) + $extra );
			}
		);
	}

	private static function category_step( int $category_id, \WP_REST_Request $request, string $lang, Actor $actor ): array {
		if ( $category_id <= 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'kind' ) );
		}
		$op = self::str( $request, 'op' );
		if ( 'edit' === $op ) {
			return array( 'value' => CourseListWrites::rename_category( $category_id, self::str( $request, 'value' ), $lang, $actor ) );
		}
		if ( 'order' === $op ) {
			$order = CourseOrder::from_slug( self::str( $request, 'sorting' ) );
			if ( null === $order ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'sorting' ) );
			}
			$was = CourseListWrites::set_course_order( $category_id, $order, $actor );
			return array(
				'course_order'     => $order->slug(),
				'course_order_was' => $was->slug(),
				'status'           => CoursesTree::order_text( $order ),
				'rows'             => CoursesTree::category_course_rows( $category_id, self::user(), $lang ),
			);
		}
		$parent = (string) $request->get_param( 'parent' );
		$to     = '' === $parent ? 0 : ( CoursesTree::parse( $parent )['id'] ?? -1 );
		if ( $to < 0 || ( '' !== $parent && ( CoursesTree::CATEGORY !== ( CoursesTree::parse( $parent )['kind'] ?? '' ) || 0 === $to ) ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'parent' ) );
		}
		$visible = array();
		foreach ( array_map( 'strval', self::values( $request, 'order' ) ) as $sibling ) {
			if ( 1 === preg_match( '/^k([1-9]\d{0,18})$/', $sibling, $m ) ) {
				$visible[] = (int) $m[1];
			}
		}
		CourseListWrites::move_category( $category_id, $to, $visible, $actor );
		return array( 'ok' => true );
	}

	private static function move( array $row, string $to_row, array $order, Actor $actor, string $course_order = '', string $rev = '' ): array {
		$to = CoursesTree::parse( $to_row );
		if ( null === $to ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'parent' ) );
		}
		$ids = static function ( string $pattern ) use ( $order ): array {
			$out = array();
			foreach ( $order as $sibling ) {
				if ( 1 === preg_match( $pattern, $sibling, $m ) ) {
					$out[] = (int) $m[1];
				}
			}
			return $out;
		};
		switch ( $row['kind'] ) {
			case CoursesTree::COURSE:
				if ( CoursesTree::CATEGORY !== $to['kind'] || $to['category'] !== $row['category'] || $row['category'] <= 0 ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'parent' ) );
				}
				$was = null;
				CourseListWrites::reorder_category( $row['category'], $ids( '/^k' . $row['category'] . '-c(\d+)$/' ), $actor, CourseOrder::from_slug( $course_order ), $was );
				return array( 'course_order_was' => null !== $was && CourseOrder::MANUAL !== $was ? $was->slug() : '' );
			case CoursesTree::SECTION:
				if ( CoursesTree::COURSE !== $to['kind'] || $to['course'] !== $row['course'] ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'parent' ) );
				}
				$stale = CourseListWrites::move_in_curriculum( $row['course'], CoursesTree::SECTION, $row['id'], null, $ids( '/^k\d+-c' . $row['course'] . '-s(\d+)$/' ), $actor, $rev );
				return '' === $stale ? array() : array( 'stale' => $stale );
			case CoursesTree::ITEM:
				if ( ! in_array( $to['kind'], array( CoursesTree::COURSE, CoursesTree::SECTION ), true ) || $to['course'] !== $row['course'] ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'other_course' ) );
				}
				$item = self::item( $row['id'] );
				if ( null === $item || $item['course'] !== $row['course'] ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$stale = CourseListWrites::move_in_curriculum( $row['course'], CoursesTree::ITEM, $row['id'], CoursesTree::SECTION === $to['kind'] ? $to['id'] : null, $ids( '/^k\d+-c' . $row['course'] . '-i(\d+)$/' ), $actor, $rev );
				return '' === $stale ? array() : array( 'stale' => $stale );
			default:
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'kind' ) );
		}
	}

	private static function curriculum( int $course_id ): array {
		return array(
			'course' => $course_id,
			'rev'    => Services::curriculum_repo()->rev( $course_id ),
		);
	}

	private static function edit( array $row, string $value, string $lang, Actor $actor ): string {
		switch ( $row['kind'] ) {
			case CoursesTree::COURSE:
				$post = CourseListWrites::post_in( ObjectType::COURSE, $row['course'], $lang );
				if ( $post <= 0 ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				return CourseListWrites::rename_post( $post, $value, $actor );
			case CoursesTree::SECTION:
				$course = (int) Db::value( 'SELECT course_id FROM %i WHERE id = %d', Db::table( 'sections' ), $row['id'] );
				if ( $course !== $row['course'] ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				return CourseListWrites::rename_section( $row['id'], $value, $lang, $actor );
			case CoursesTree::ITEM:
				$item = self::item( $row['id'] );
				if ( null === $item || $item['course'] !== $row['course'] ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$post = CourseListWrites::post_in( ObjectType::UNIT, $item['unit'], $lang );
				if ( $post <= 0 ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				return CourseListWrites::rename_post( $post, $value, $actor );
			default:
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'kind' ) );
		}
	}

	public function add( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$course_id = self::int( $request, 'id' );
				$prefix    = self::str( $request, 'row' );
				$parsed    = CoursesTree::parse( $prefix );
				if ( null === $parsed || $parsed['course'] !== $course_id ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'row' ) );
				}
				$section = self::int( $request, 'section_id' );
				$result  = CourseListWrites::quick_add(
					$course_id,
					self::str( $request, 'kind' ),
					self::str( $request, 'title' ),
					$section > 0 ? $section : null,
					array_map( 'intval', self::values( $request, 'unit_ids' ) ),
					$lang,
					Actor::admin( self::user() )
				);
				$want    = array();
				foreach ( $result['placed'] as $item_id ) {
					$want[ $prefix . '-i' . (int) $item_id ] = true;
				}
				if ( $result['section'] > 0 ) {
					$want[ $prefix . '-s' . $result['section'] ] = true;
				}
				$rows = array_values( array_filter( CoursesTree::children( $course_id, $prefix, $lang, true ), static fn( array $r ): bool => isset( $want[ (string) $r['id'] ] ) ) );
				$out  = array(
					'rows'       => TreeTable::rows_json( $rows, CoursesTree::columns() ),
					'created'    => null,
					'curriculum' => self::curriculum( $course_id ),
				);
				if ( $result['post'] > 0 ) {
					$translate = array();
					foreach ( Names::other_languages() as $other ) {
						$translate[] = array(
							'lang'  => $other,
							'label' => Names::native_name( $other ),
							'url'   => CoursesPage::translate_url( $result['post'], $other ),
						);
					}
					$out['created'] = array(
						'post_id'      => $result['post'],
						'unit_id'      => $result['unit'],
						'title'        => (string) get_post_field( 'post_title', $result['post'], 'raw' ),
						'edit_url'     => admin_url( 'post.php?post=' . $result['post'] . '&action=edit' ),
						'designer_url' => $result['unit'] > 0 && \RoosterLMS\CourseBuilder\EditorPreference::can_use_designer( self::user() ) ? add_query_arg( 'lesson', $result['unit'], \RoosterLMS\CourseBuilder\BuilderPage::url( $course_id, 'curriculum' ) ) : '',
						'primary'      => \RoosterLMS\CourseBuilder\EditorPreference::for_user( self::user() ),
						'translate'    => $translate,
					);
				}
				return self::no_store( $out, 201 );
			}
		);
	}

	public function show( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$course_id = self::int( $request, 'id' );
				$post_id   = CourseListWrites::post_in( ObjectType::COURSE, $course_id, $lang );
				$post      = $post_id > 0 ? get_post( $post_id ) : null;
				if ( ! $post instanceof \WP_Post ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				return self::no_store(
					array(
						'course'      => $course_id,
						'post'        => $post_id,
						'title'       => $post->post_title,
						'slug'        => '' !== $post->post_name ? $post->post_name : sanitize_title( $post->post_title ),
						'status'      => $post->post_status,
						'categories'  => Services::category_repo()->filings( ObjectType::COURSE, array( $course_id ) )[ $course_id ] ?? array(),
						'can_publish' => current_user_can( 'publish_post', $post_id ),
						'lang'        => Language::normalize( $lang ),
					)
				);
			}
		);
	}

	public function update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$changes = array();
				foreach ( array( 'title', 'slug', 'status', 'categories' ) as $key ) {
					if ( null !== $request->get_param( $key ) ) {
						$changes[ $key ] = $request->get_param( $key );
					}
				}
				$post_id = self::int( $request, 'post' );
				$moved   = CourseListWrites::quick_edit( self::int( $request, 'id' ), $post_id, $changes, Actor::admin( self::user() ) );
				$status  = (string) get_post_status( $post_id );
				return self::no_store(
					array(
						'reload'       => $moved || isset( $changes['status'] ),
						'title'        => (string) get_post_field( 'post_title', $post_id, 'raw' ),
						'slug'         => (string) get_post_field( 'post_name', $post_id, 'raw' ),
						'status'       => $status,
						'status_label' => CoursesTree::status_label( $status ),
					)
				);
			}
		);
	}

	public function flags( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$item_id  = self::int( $request, 'id' );
				$required = $request->get_param( 'required' );
				$preview  = $request->get_param( 'preview' );
				CourseListWrites::item_flags( $item_id, null === $required ? null : (bool) $required, null === $preview ? null : (bool) $preview, Actor::admin( self::user() ) );
			$row = Db::row( 'SELECT is_required, is_preview FROM %i WHERE id = %d', Db::table( 'items' ), $item_id );
				return self::no_store(
					array(
						'required' => 1 === (int) ( $row['is_required'] ?? 1 ),
						'preview'  => 1 === (int) ( $row['is_preview'] ?? 0 ),
					)
				);
			}
		);
	}

	public function duplicate( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$copy = CourseDuplicator::duplicate( self::int( $request, 'id' ), Actor::admin( self::user() ) );
				return self::no_store(
					array(
						'course'   => $copy['course'],
						'post'     => $copy['post'],
						'title'    => (string) get_post_field( 'post_title', $copy['post'], 'raw' ),
						'edit_url' => \RoosterLMS\CourseBuilder\EditorPreference::url( self::user(), \RoosterLMS\CourseBuilder\EditorPreference::block_url( (int) $copy['post'] ), CoursesTree::builder_url( $copy['course'] ) ),
						'list_url' => CoursesPage::url( array( CoursesPage::VIEW_ARG => 'draft' ) ),
					),
					201
				);
			}
		);
	}

	public function candidates( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				global $wpdb;
				$course_id = self::int( $request, 'id' );
				$split     = preg_split( '/\s+/u', trim( self::str( $request, 'search' ) ) );
				$words     = array_slice( array_filter( is_array( $split ) ? $split : array(), 'strlen' ), 0, 5 );
				$where     = SqlPart::of( '' );
				foreach ( $words as $word ) {
					$where = $where->add( SqlPart::of( ' AND p.post_title LIKE %s', '%' . $wpdb->esc_like( $word ) . '%' ) );
				}
				$langs = array_values( array_unique( array( Language::normalize( $lang ), Names::default_language(), '' ) ) );
				$all   = current_user_can( 'edit_others_rooster_lessons' ) && current_user_can( 'edit_others_rooster_quizzes' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- the Rooster post types' capabilities.
				$rows  = Db::rows(
					SqlPart::of(
						'SELECT u.id, u.unit_type, u.lesson_kind, u.home_post_id, MIN(p.post_title) AS title, MIN(p.post_status) AS status
						FROM %i u
						JOIN %i op ON op.object_type = %d AND op.object_id = u.id AND op.lang IN (' . implode( ',', array_fill( 0, count( $langs ), '%s' ) ) . ')
						JOIN %i p ON p.ID = op.post_id AND p.post_type IN (%s, %s) AND p.post_status NOT IN (%s, %s)
						LEFT JOIN %i i ON i.course_id = %d AND i.unit_id = u.id AND i.state = 1
						WHERE i.id IS NULL AND u.state <> 3 AND (u.unit_type <> %d OR u.quiz_mode <> %d)',
						array_merge( array( Db::table( 'units' ), Db::table( 'object_posts' ), ObjectType::UNIT->value ), $langs, array( $wpdb->posts, PostTypes::LESSON, PostTypes::QUIZ, 'trash', 'auto-draft', Db::table( 'items' ), $course_id, UnitType::QUIZ->value, \RoosterLMS\Assessment\QuizMode::BANK->value ) )
					)->add( $where->add( ' GROUP BY u.id, u.unit_type, u.lesson_kind, u.home_post_id ORDER BY title LIMIT ' . ( $all ? 20 : 200 ) ) )
				);
				if ( ! $all ) {
					$homes = array_values( array_filter( array_map( static fn( array $r ): int => (int) $r['home_post_id'], $rows ) ) );
					if ( array() !== $homes ) {
						_prime_post_caches( $homes, false, false );
					}
					$rows = array_slice( array_values( array_filter( $rows, static fn( array $r ): bool => (int) $r['home_post_id'] > 0 && current_user_can( 'edit_post', (int) $r['home_post_id'] ) ) ), 0, 20 );
				}
				$out = array();
				foreach ( $rows as $row ) {
					$out[] = array(
						'unit'   => (int) $row['id'],
						'title'  => html_entity_decode( (string) $row['title'], ENT_QUOTES, 'UTF-8' ),
						'type'   => \RoosterLMS\CourseBuilder\Lessons\Kinds::label( \RoosterLMS\CourseBuilder\Lessons\Kinds::of_row( (int) $row['unit_type'], null === $row['lesson_kind'] ? null : (int) $row['lesson_kind'], null ) ),
						'status' => CoursesTree::status_label( (string) $row['status'] ),
					);
				}
				return self::no_store( array( 'items' => $out ) );
			}
		);
	}
}
