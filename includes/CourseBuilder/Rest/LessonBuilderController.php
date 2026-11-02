<?php

namespace RoosterLMS\CourseBuilder\Rest;

use RoosterLMS\CourseBuilder\Access;
use RoosterLMS\CourseBuilder\Boot;
use RoosterLMS\CourseBuilder\Lessons\UnitPane;
use RoosterLMS\CourseBuilder\Rev;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Rest\Args;
use RoosterLMS\Rest\Controller;
use RoosterLMS\Rest\Errors;

defined( 'ABSPATH' ) || exit;

final class LessonBuilderController extends Controller {

	public const ROUTES = array(
		'/units/(?P<id>\d+)/header'                       => array( 'PATCH' ),
		'/courses/(?P<id>\d+)/items/(?P<item>\d+)'        => array( 'PATCH' ),
		'/units/(?P<id>\d+)/quiz-settings'                => array( 'PUT' ),
		'/units/(?P<id>\d+)/files'                        => array( 'POST' ),
		'/units/(?P<id>\d+)/files/(?P<file>\d+)'          => array( 'PATCH', 'DELETE' ),
		'/units/(?P<id>\d+)/files:order'                  => array( 'PUT' ),
		'/courses/(?P<id>\d+)/picker'                     => array( 'GET' ),
		'/courses/(?P<id>\d+)/items/(?P<item>\d+)/impact' => array( 'GET' ),
	);

	protected function route( string $path, array $endpoints ): void {
		parent::route( $path, Args::strict( $path, $endpoints ) );
	}

	public function register_routes(): void {
		$unit   = Args::id( __( 'Unit ID.', 'rooster-lms' ) );
		$rev    = Args::schema(
			array(
				'description' => __( 'The revision the change is based on (hex; empty = none).', 'rooster-lms' ),
				'type'        => 'string',
				'pattern'     => '^([0-9a-f]{16,64})?$',
				'default'     => '',
			)
		);
		$text   = static fn( string $description, int $max ): array => Args::schema(
			array(
				'description' => $description,
				'type'        => 'string',
				'maxLength'   => $max,
				'default'     => null,
			)
		);
		$flag   = static fn( string $description ): array => Args::schema(
			array(
				'description' => $description,
				'type'        => 'boolean',
				'default'     => null,
			)
		);
		$int    = static fn( string $description, int $min, int $max ): array => Args::schema(
			array(
				'description' => $description,
				'type'        => 'integer',
				'minimum'     => $min,
				'maximum'     => $max,
				'default'     => null,
			)
		);
		$choice = static fn( string $description, array $values ): array => Args::schema(
			array(
				'description' => $description,
				'type'        => 'string',
				'enum'        => $values,
				'default'     => null,
			)
		);
		$this->route(
			'/units/(?P<id>\d+)/header',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'header' ),
					'permission_callback' => array( $this, 'can_edit_unit' ),
					'args'                => array(
						'id'      => $unit,
						'title'   => $text( __( 'Title (in the language viewed).', 'rooster-lms' ), 200 ),
						'excerpt' => $text( __( 'Short description (in the language viewed): HTML with paragraphs, bold, italics, links and lists.', 'rooster-lms' ), \RoosterLMS\CourseBuilder\Lessons\UnitPane::EXCERPT_MAX ),
						'status'  => $choice( __( 'Status of the post: draft, pending or publish (without the right to publish: pending).', 'rooster-lms' ), array( 'draft', 'pending', 'publish' ) ),
						'rev'     => $rev,
					),
				),
			)
		);
		$this->route(
			'/courses/(?P<id>\d+)/items/(?P<item>\d+)/impact',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'impact' ),
					'permission_callback' => array( $this, 'can_build' ),
					'args'                => array(
						'id'     => Args::id( __( 'Course ID.', 'rooster-lms' ) ),
						'item'   => Args::id( __( 'Curriculum item ID.', 'rooster-lms' ) ),
						'change' => Args::schema(
							array(
								'description' => __( 'The change asked about: remove (the placement) or optional (no longer required).', 'rooster-lms' ),
								'type'        => 'string',
								'enum'        => array( 'remove', 'optional' ),
								'default'     => 'remove',
							)
						),
					),
				),
			)
		);
		$this->route(
			'/courses/(?P<id>\d+)/items/(?P<item>\d+)',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'item' ),
					'permission_callback' => array( $this, 'can_build' ),
					'args'                => array(
						'id'       => Args::id( __( 'Course ID.', 'rooster-lms' ) ),
						'item'     => Args::id( __( 'Curriculum item ID.', 'rooster-lms' ) ),
						'required' => $flag( __( 'Counts for the course\'s completion.', 'rooster-lms' ) ),
						'preview'  => $flag( __( 'Open to visitors as a free preview.', 'rooster-lms' ) ),
						'unlock'   => $choice( __( 'When it opens: none, after_previous, days (after enrolment) or date.', 'rooster-lms' ), array( 'none', 'after_previous', 'days', 'date' ) ),
						'days'     => $int( __( 'Days after enrolment (unlock days).', 'rooster-lms' ), 0, 65535 ),
						'at'       => Args::schema(
							array(
								'description' => __( 'Opening time in UTC, Y-m-d H:i:s (unlock date).', 'rooster-lms' ),
								'type'        => 'string',
								'pattern'     => '^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})?$',
								'default'     => null,
							)
						),
						'rev'      => $rev,
					),
				),
			)
		);
		$this->route(
			'/units/(?P<id>\d+)/quiz-settings',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'quiz' ),
					'permission_callback' => array( $this, 'can_edit_unit' ),
					'args'                => array(
						'id'                => $unit,
						'mode'              => $choice( __( 'Graded, practice or survey.', 'rooster-lms' ), array( 'graded', 'practice', 'survey' ) ),
						'pass_percent'      => $int( __( 'Pass mark in percent (-1 = any submitted attempt passes).', 'rooster-lms' ), -1, 100 ),
						'max_attempts'      => $int( __( 'Attempts (0 = unlimited).', 'rooster-lms' ), 0, 65535 ),
						'time_limit_sec'    => $int( __( 'Time limit in seconds (0 = none).', 'rooster-lms' ), 0, 86400 ),
						'shuffle_questions' => $flag( __( 'Questions in a new order for each attempt.', 'rooster-lms' ) ),
						'shuffle_options'   => $flag( __( 'Options in a new order for each attempt.', 'rooster-lms' ) ),
						'review'            => $choice( __( 'What learners see after an attempt.', 'rooster-lms' ), array( 'score', 'answers', 'full_after_pass', 'full' ) ),
						'retake_after_pass' => $flag( __( 'A passed quiz may be taken again.', 'rooster-lms' ) ),
						'require_all'       => $flag( __( 'Every question must be answered before submitting.', 'rooster-lms' ) ),
						'rev'               => $rev,
					),
				),
			)
		);
		$file_args = array(
			'title'   => $text( __( 'Title (in the language viewed).', 'rooster-lms' ), 190 ),
			'release' => $choice( __( 'When learners see it (live lessons): before, during or after.', 'rooster-lms' ), array( 'before', 'during', 'after' ) ),
			'kind'    => $choice( __( 'The lesson\'s kind (the answer lists the release choice for live lessons).', 'rooster-lms' ), array( 'text', 'video', 'audio', 'pdf', 'stream', 'live', 'quiz', 'assignment', 'scorm', 'external' ) ),
			'rev'     => $rev,
		);
		$this->route(
			'/units/(?P<id>\d+)/files',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'add_file' ),
					'permission_callback' => array( $this, 'can_edit_unit' ),
					'args'                => array(
						'id'            => $unit,
						'attachment_id' => Args::optional_id( __( 'A media-library file (0 = a link).', 'rooster-lms' ) ),
						'url'           => $text( __( 'A link (http or https).', 'rooster-lms' ), 2000 ),
					) + $file_args,
				),
			)
		);
		$this->route(
			'/units/(?P<id>\d+)/files/(?P<file>\d+)',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update_file' ),
					'permission_callback' => array( $this, 'can_edit_unit' ),
					'args'                => array(
						'id'   => $unit,
						'file' => Args::id( __( 'File ID.', 'rooster-lms' ) ),
					) + $file_args,
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'remove_file' ),
					'permission_callback' => array( $this, 'can_edit_unit' ),
					'args'                => array(
						'id'   => $unit,
						'file' => Args::id( __( 'File ID.', 'rooster-lms' ) ),
						'kind' => $file_args['kind'],
						'rev'  => $rev,
					),
				),
			)
		);
		$this->route(
			'/units/(?P<id>\d+)/files:order',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'order_files' ),
					'permission_callback' => array( $this, 'can_edit_unit' ),
					'args'                => array(
						'id'   => $unit,
						'ids'  => Args::id_set( __( 'The files in their new order.', 'rooster-lms' ), 100, true ),
						'kind' => $file_args['kind'],
						'rev'  => $rev,
					),
				),
			)
		);
		$this->route(
			'/courses/(?P<id>\d+)/picker',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'picker' ),
					'permission_callback' => array( $this, 'can_build' ),
					'args'                => array( 'id' => Args::id( __( 'Course ID.', 'rooster-lms' ) ) ),
				),
			)
		);
	}

	public function picker( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static fn() => self::no_store( \RoosterLMS\CourseBuilder\Lessons\Kinds::picker( self::user(), true ) )
		);
	}

	public function can_build( \WP_REST_Request $request ) {
		return Access::rest( Access::check( self::int( $request, 'id' ), self::user() ) );
	}

	public function can_edit_unit( \WP_REST_Request $request ) {
		if ( self::user() <= 0 ) {
			return Errors::not_logged_in();
		}
		$unit = self::unit( $request );
		if ( null === $unit || (int) $unit->home_post_id <= 0 ) {
			return Errors::not_found();
		}
		return current_user_can( 'edit_post', $unit->home_post_id ) ? true : Errors::forbidden();
	}

	private static function unit( \WP_REST_Request $request ): ?\RoosterLMS\Content\Unit {
		$id = self::int( $request, 'id' );
		return Services::unit_repo()->get_many( array( $id ) )[ $id ] ?? null;
	}

	private static function viewed( \WP_REST_Request $request ): string {
		return Boot::language( self::str( $request, 'lang' ) );
	}

	private static function present( \WP_REST_Request $request, array $keys ): array {
		$out = array();
		foreach ( $keys as $key ) {
			if ( null !== $request->get_param( $key ) ) {
				$out[ $key ] = $request->get_param( $key );
			}
		}
		return $out;
	}

	private static function answer( array $value, ?array $stale, string $rev = 'rev' ) {
		if ( null !== $stale ) {
			return Rev::stale( (string) ( $stale[ $rev ] ?? '' ), $stale );
		}
		return self::no_store( $value );
	}

	public function header( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$stale = null;
				$value = UnitPane::write_header( self::unit( $request ), self::present( $request, array( 'title', 'excerpt', 'status' ) ), self::viewed( $request ), self::str( $request, 'rev' ), self::user(), $stale );
				return self::answer( $value, $stale );
			}
		);
	}

	public function impact( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static fn() => self::no_store( UnitPane::item_impact( self::int( $request, 'id' ), self::int( $request, 'item' ), self::str( $request, 'change' ) ) )
		);
	}

	public function item( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$stale = null;
				$value = UnitPane::write_item( self::int( $request, 'id' ), self::int( $request, 'item' ), self::present( $request, array( 'required', 'preview', 'unlock', 'days', 'at' ) ), self::str( $request, 'rev' ), Actor::admin( self::user() ), $stale );
				return self::answer( $value, $stale, 'flags_rev' );
			}
		);
	}

	public function quiz( \WP_REST_Request $request ) {
		$unit = self::unit( $request );
		if ( null === $unit || UnitType::QUIZ !== $unit->type ) {
			return Errors::not_found();
		}
		return $this->run(
			$request,
			static function () use ( $request, $unit ) {
				$stale = null;
				$value = UnitPane::write_quiz( $unit->id, self::present( $request, array( 'mode', 'pass_percent', 'max_attempts', 'time_limit_sec', 'shuffle_questions', 'shuffle_options', 'review', 'retake_after_pass', 'require_all' ) ), self::str( $request, 'rev' ), Actor::admin( self::user() ), $stale );
				return self::answer( $value, $stale );
			}
		);
	}

	private function files( \WP_REST_Request $request, string $op, array $in ) {
		return $this->run(
			$request,
			static function () use ( $request, $op, $in ) {
				$stale = null;
				$value = UnitPane::write_files( self::int( $request, 'id' ), $op, $in + self::present( $request, array( 'kind' ) ), self::viewed( $request ), self::str( $request, 'rev' ), Actor::admin( self::user() ), $stale );
				if ( null === $stale && 'add' === $op ) {
					return self::no_store( $value, 201 );
				}
				return self::answer( $value, $stale );
			}
		);
	}

	public function add_file( \WP_REST_Request $request ) {
		return $this->files( $request, 'add', self::present( $request, array( 'attachment_id', 'url', 'title', 'release' ) ) );
	}

	public function update_file( \WP_REST_Request $request ) {
		return $this->files( $request, 'update', array( 'id' => self::int( $request, 'file' ) ) + self::present( $request, array( 'title', 'release' ) ) );
	}

	public function remove_file( \WP_REST_Request $request ) {
		return $this->files( $request, 'remove', array( 'id' => self::int( $request, 'file' ) ) );
	}

	public function order_files( \WP_REST_Request $request ) {
		return $this->files( $request, 'order', array( 'ids' => self::values( $request, 'ids' ) ) );
	}
}
