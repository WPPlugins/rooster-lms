<?php

namespace RoosterLMS\CourseInfo\Rest;

use RoosterLMS\CourseInfo\CourseFile;
use RoosterLMS\CourseInfo\FileAccess;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Live\Lesson\RangeStreamer;
use RoosterLMS\Rest\Args;
use RoosterLMS\Rest\Controller;
use RoosterLMS\Rest\Errors;

defined( 'ABSPATH' ) || exit;

class CourseFilesController extends Controller {

	protected function route( string $path, array $endpoints ): void {
		parent::route( $path, Args::strict( $path, $endpoints ) );
	}

	public function register_routes(): void {
		$course = Args::id( __( 'Course ID.', 'rooster-lms' ) );
		$file   = Args::id( __( 'Course file ID.', 'rooster-lms' ) );
		$access = Args::schema(
			array(
				'description' => __( 'Who sees the file: enrolled learners or everyone on the course page.', 'rooster-lms' ),
				'type'        => 'string',
				'enum'        => array( 'enrolled', 'everyone' ),
			)
		);
		$title  = Args::schema(
			array(
				'description' => __( 'Title (empty = the attachment\'s).', 'rooster-lms' ),
				'type'        => 'string',
				'maxLength'   => 190,
			)
		);
		$this->route(
			'/courses/(?P<id>\d+)/files',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'catalogue_reader' ),
					'args'                => array(
						'id'   => $course,
						'lang' => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'id'            => $course,
						'attachment_id' => Args::optional_id( __( 'Media library attachment (0 for a link).', 'rooster-lms' ) ),
						'url'           => Args::schema(
							array(
								'description' => __( 'Link (http or https) when there is no attachment.', 'rooster-lms' ),
								'type'        => 'string',
								'maxLength'   => 2000,
								'default'     => '',
							)
						),
						'title'         => $title,
						'access'        => $access,
						'lang'          => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/courses/(?P<id>\d+)/files/order',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'order' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'id'   => $course,
						'ids'  => Args::ordered_ids( __( 'Files in the new order.', 'rooster-lms' ), 100 ),
						'lang' => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/courses/(?P<id>\d+)/files/(?P<file>\d+)',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'id'     => $course,
						'file'   => $file,
						'title'  => $title,
						'access' => $access,
						'lang'   => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'id'   => $course,
						'file' => $file,
						'lang' => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/course-files/(?P<file>\d+)/file',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'download' ),
					'permission_callback' => array( $this, 'catalogue_reader' ),
					'args'                => array(
						'file' => $file,
						'lang' => Args::lang(),
					),
				),
			)
		);
	}

	public function index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ) {
				$id      = self::int( $request, 'id' );
				$user    = self::user();
				$service = Services::course_files();
				$manage  = $service->can_manage( $id, $user );
				if ( null === Services::course_repo()->get( $id ) || ( ! $manage && ! Services::gate()->can_view_course( $user, $id )->allowed ) ) {
					return Errors::not_found();
				}
				$list   = $service->for_viewer( $id, $user );
				$titles = $service->titles( $list, $lang );
				return self::no_store(
					array(
						'course' => $id,
						'manage' => $manage,
						'files'  => array_map( fn( CourseFile $f ): array => $this->shape( $f, $titles[ $f->id ] ?? $f->title ), $list ),
					)
				);
			}
		);
	}

	public function create( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ) {
				$id   = self::int( $request, 'id' );
				$deny = self::deny_write( $id );
				if ( null !== $deny ) {
					return $deny;
				}
				$file = Services::course_files()->add(
					$id,
					self::int( $request, 'attachment_id' ),
					self::str( $request, 'url' ),
					self::str( $request, 'title' ),
					FileAccess::from_slug( self::str( $request, 'access' ) ) ?? FileAccess::ENROLLED,
					Actor::admin( self::user() ),
					$lang
				);
				return self::no_store( $this->shape( $file, $file->title ), 201 );
			}
		);
	}

	public function update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ) {
				$file = $this->file_of( $request );
				if ( $file instanceof \WP_Error ) {
					return $file;
				}
				$done   = Services::course_files()->update(
					$file->id,
					$request->has_param( 'title' ) ? self::str( $request, 'title' ) : null,
					$request->has_param( 'access' ) ? FileAccess::from_slug( self::str( $request, 'access' ) ) : null,
					Actor::admin( self::user() ),
					$lang
				);
				$titles = Services::course_files()->titles( array( $done ), $lang );
				return self::no_store( $this->shape( $done, $titles[ $done->id ] ?? $done->title ) );
			}
		);
	}

	public function delete( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function () use ( $request ) {
				$file = $this->file_of( $request );
				if ( $file instanceof \WP_Error ) {
					return $file;
				}
				Services::course_files()->remove( $file->id, Actor::admin( self::user() ) );
				return self::no_store( array( 'removed' => true ) );
			}
		);
	}

	public function order( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$id   = self::int( $request, 'id' );
				$deny = self::deny_write( $id );
				if ( null !== $deny ) {
					return $deny;
				}
				Services::course_files()->reorder( $id, array_map( 'intval', self::values( $request, 'ids' ) ), Actor::admin( self::user() ) );
				return self::no_store( array( 'ids' => array_map( static fn( CourseFile $f ): int => $f->id, Services::course_files()->for_course( $id ) ) ) );
			}
		);
	}

	public function download( \WP_REST_Request $request ) {
		$id      = self::int( $request, 'file' );
		$service = Services::course_files();
		$file    = $service->get( $id );
		if ( null === $file || ! $service->can_view( $id, self::user() ) ) {
			return Errors::not_found();
		}
		if ( ! $file->is_file() ) {
			$url = esc_url_raw( $file->url, array( 'http', 'https' ) );
			return '' === $url ? Errors::not_found() : self::no_store( array( 'url' => $url ) );
		}
		$path = (string) get_attached_file( $file->attachment_id );
		if ( '' === $path || ! is_file( $path ) ) {
			return Errors::not_found();
		}
		$type = wp_check_filetype( $path );
		$mime = '' !== (string) $type['type'] ? (string) $type['type'] : (string) get_post_mime_type( $file->attachment_id );
		$plan = RangeStreamer::plan( (int) filesize( $path ), (string) $request->get_header( 'range' ), '' !== $mime ? $mime : 'application/octet-stream', wp_basename( $path ), true );
		return $this->deliver(
			static function ( $out ) use ( $path, $plan ): void {
				if ( null === $out ) {
					RangeStreamer::send( $path, $plan );
					return;
				}
				RangeStreamer::copy_file( $path, $out, $plan );
			}
		);
	}

	private function file_of( \WP_REST_Request $request ) {
		$file = Services::course_files()->get( self::int( $request, 'file' ) );
		if ( null === $file || self::int( $request, 'id' ) !== $file->course_id ) {
			return Errors::not_found();
		}
		return self::deny_write( $file->course_id ) ?? $file;
	}

	private static function deny_write( int $course_id ): ?\WP_Error {
		$user = self::user();
		if ( null === Services::course_repo()->get( $course_id ) ) {
			return Errors::not_found();
		}
		if ( Services::course_files()->can_manage( $course_id, $user ) ) {
			return null;
		}
		return Services::gate()->can_view_course( $user, $course_id )->allowed ? Errors::forbidden() : Errors::not_found();
	}

	private function shape( CourseFile $f, string $title ): array {
		return array(
			'id'     => $f->id,
			'title'  => $title,
			'file'   => $f->is_file(),
			'url'    => $f->is_file() ? rest_url( self::NAMESPACE . '/course-files/' . $f->id . '/file' ) : $f->url,
			'access' => $f->access->slug(),
		);
	}
}
