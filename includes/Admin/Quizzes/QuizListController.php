<?php

namespace RoosterLMS\Admin\Quizzes;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Rest\Args;
use RoosterLMS\Rest\Controller;
use RoosterLMS\UI\TreeTable;

defined( 'ABSPATH' ) || exit;

final class QuizListController extends Controller {

	protected const ADMIN_MARKUP = true;

	protected function route( string $path, array $endpoints ): void {
		parent::route( $path, Args::strict( $path, $endpoints ) );
	}

	public function register_routes(): void {
		$this->route(
			'/quiz-list/placements',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'add' ),
					'permission_callback' => array( $this, 'can_author' ),
					'args'                => array(
						'unit'    => Args::id( __( 'Quiz unit ID.', 'rooster-lms' ) ),
						'course'  => Args::id( __( 'Course ID.', 'rooster-lms' ) ),
						'section' => Args::integer( __( 'Section of the course (Undo of a removal); 0 = the end of its last section.', 'rooster-lms' ), 0, null, 0 ),
					),
				),
			)
		);
		$this->route(
			'/quiz-list/placements/(?P<item>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'impact' ),
					'permission_callback' => array( $this, 'can_author' ),
					'args'                => array(
						'item' => Args::id( __( 'Placement (curriculum item) ID.', 'rooster-lms' ) ),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'remove' ),
					'permission_callback' => array( $this, 'can_author' ),
					'args'                => array(
						'item' => Args::id( __( 'Placement (curriculum item) ID.', 'rooster-lms' ) ),
					),
				),
			)
		);
		$this->route(
			'/quiz-list/(?P<unit>\d+)/duplicate',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'duplicate' ),
					'permission_callback' => array( $this, 'can_author' ),
					'args'                => array(
						'unit' => Args::id( __( 'Quiz unit ID.', 'rooster-lms' ) ),
					),
				),
			)
		);
		$this->route(
			'/quiz-list/bulk',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'bulk' ),
					'permission_callback' => array( $this, 'can_author' ),
					'args'                => array(
						'action'  => array(
							'description' => __( 'add, remove, publish, draft, trash or restore.', 'rooster-lms' ),
							'type'        => 'string',
							'enum'        => QuizActions::BULK,
							'required'    => true,
						),
						'units'   => Args::id_set( __( 'Quiz unit IDs.', 'rooster-lms' ), QuizActions::BULK_MAX, true ),
						'course'  => Args::integer( __( 'Course (add, remove).', 'rooster-lms' ), 0, null, 0 ),
						'dry_run' => Args::boolean( __( 'Only count what a removal touches.', 'rooster-lms' ), false ),
					),
				),
			)
		);
	}

	public function can_author( \WP_REST_Request $request ) {
		unset( $request );
		$type = get_post_type_object( \RoosterLMS\Content\PostTypes::QUIZ );
		return $this->can( null !== $type ? (string) $type->cap->edit_posts : 'edit_rooster_quizzes' );
	}

	private static function actor(): Actor {
		return Actor::admin( self::user() );
	}

	private static function chips_answer( int $unit ): array {
		$now   = QuizActions::chips( $unit );
		$title = QuizActions::title( $unit );
		$rows  = array();
		foreach ( $now['placements'] as $p ) {
			$course = '';
			foreach ( $now['chips'] as $chip ) {
				if ( $chip['item'] === $p['item'] ) {
					$course = $chip['title'];
				}
			}
			$rows[] = QuizList::placement_row_of( $unit, $p, $title, $course, (int) ( $now['posts'][ $p['course'] ] ?? 0 ) );
		}
		return array(
			'unit'  => $unit,
			'chips' => QuizList::chips_html( $unit, $title, $now['chips'] ),
			'count' => count( $now['chips'] ),
			'rows'  => TreeTable::rows_json( $rows, QuizzesPage::columns() ),
		);
	}

	public function add( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$unit    = self::int( $request, 'unit' );
				$section = self::int( $request, 'section' );
				$item    = QuizActions::add( $unit, self::int( $request, 'course' ), $section > 0 ? $section : null, self::actor() );
				return new \WP_REST_Response( array( 'item' => $item ) + self::chips_answer( $unit ), 201 );
			}
		);
	}

	public function impact( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$item = QuizActions::placement( self::int( $request, 'item' ) );
				$post = (int) ( \RoosterLMS\Domain\Services::course_repo()->get( $item->course_id )?->home_post_id ?? 0 );
				if ( $post <= 0 || ! current_user_can( 'edit_post', $post ) ) {
					DomainError::raise( ErrorCode::FORBIDDEN );
				}
				return array(
					'item'   => $item->id,
					'unit'   => $item->unit_id,
					'course' => $item->course_id,
				) + QuizActions::impact( array( $item->id ) );
			}
		);
	}

	public function remove( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$item = QuizActions::remove( self::int( $request, 'item' ), self::actor() );
				return array(
					'item'    => $item->id,
					'course'  => $item->course_id,
					'section' => (int) $item->section_id,
				) + self::chips_answer( $item->unit_id );
			}
		);
	}

	public function duplicate( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$copy = QuizActions::duplicate( self::int( $request, 'unit' ), self::actor() );
				$unit = QuizActions::quiz( $copy );
				$list = ( new QuizList() )->only( array( $copy ) );
				$list->load();
				return new \WP_REST_Response(
					array(
						'unit'  => $copy,
						'post'  => (int) $unit->home_post_id,
						'title' => QuizActions::title( $copy ),
						'edit'  => (string) get_edit_post_link( (int) $unit->home_post_id, 'raw' ),
						'rows'  => TreeTable::rows_json( $list->tree_rows(), QuizzesPage::columns() ),
					),
					201
				);
			}
		);
	}

	public function bulk( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$action = self::str( $request, 'action' );
				$units  = array_map( 'intval', (array) $request->get_param( 'units' ) );
				$dry    = (bool) $request->get_param( 'dry_run' );
				$out    = QuizActions::bulk( $action, $units, self::int( $request, 'course' ), $dry, self::actor() );
				if ( ! $dry && in_array( $action, array( 'add', 'remove' ), true ) ) {
					$out['quizzes'] = array();
					foreach ( array_slice( array_values( array_unique( array_filter( $units ) ) ), 0, QuizActions::BULK_MAX ) as $unit ) {
						try {
							QuizActions::quiz( $unit );
						} catch ( DomainError $e ) {
							continue;
						}
						$out['quizzes'][] = self::chips_answer( $unit );
					}
				}
				return $out;
			}
		);
	}
}
