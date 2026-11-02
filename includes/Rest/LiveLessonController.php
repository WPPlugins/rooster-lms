<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Live\Lesson\AttendanceRules;
use RoosterLMS\Live\Lesson\Editions;
use RoosterLMS\Live\Lesson\FrontRoutes;
use RoosterLMS\Live\Lesson\LessonState;
use RoosterLMS\Live\Lesson\LessonView;
use RoosterLMS\Live\Lesson\Links;
use RoosterLMS\Live\Lesson\NextLesson;
use RoosterLMS\Live\Lesson\ProtectedFiles;
use RoosterLMS\Live\Lesson\QrCode;
use RoosterLMS\Live\Lesson\RangeStreamer;
use RoosterLMS\Live\Lesson\Roster;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\RecordingKind;
use RoosterLMS\Live\RecordingStore;
use RoosterLMS\Live\Session;
use RoosterLMS\Materials\Material;
use RoosterLMS\Materials\MaterialRelease;

defined( 'ABSPATH' ) || exit;

class LiveLessonController extends Controller {

	public function register_routes(): void {
		$id   = Args::id( __( 'Occurrence ID.', 'rooster-lms' ) );
		$unit = Args::id( __( 'Lesson unit ID.', 'rooster-lms' ) );
		$lang = Args::lang();
		foreach ( self::ROUTES as $path => $endpoints ) {
			$list = array();
			foreach ( $endpoints as $method => $spec ) {
				$args = array( 'lang' => $lang );
				foreach ( $spec[1] as $name => $arg ) {
					$args[ $name ] = match ( $arg ) {
						'id' => $id,
						'unit' => $unit,
						'material' => Args::id( __( 'Material ID.', 'rooster-lms' ) ),
						'course' => Args::id( __( 'Course ID.', 'rooster-lms' ) ),
						default => Args::schema( $arg ),
					};
				}
				$list[] = array(
					'methods'             => $method,
					'callback'            => array( $this, $spec[0] ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => $args,
				);
			}
			$this->route( $path, $list );
		}
	}

	public const ROUTES = array(
		'/lessons/(?P<unit>\d+)/materials'                => array(
			'GET'  => array( 'materials', array( 'unit' => 'unit' ) ),
			'POST' => array(
				'add_material',
				array(
					'unit'    => 'unit',
					'url'     => array(
						'type'      => 'string',
						'maxLength' => 2000,
						'default'   => '',
					),
					'title'   => array(
						'type'      => 'string',
						'maxLength' => 190,
						'default'   => '',
					),
					'release' => array(
						'type'    => 'string',
						'enum'    => array( '', 'before', 'during', 'after' ),
						'default' => '',
					),
				),
			),
		),
		'/lessons/(?P<unit>\d+)/materials/(?P<id>\d+)'    => array(
			'DELETE' => array(
				'remove_material',
				array(
					'unit' => 'unit',
					'id'   => 'material',
				),
			),
		),
		'/materials/(?P<id>\d+)/file'                     => array(
			'GET' => array( 'material_file', array( 'id' => 'material' ) ),
		),
		'/lessons/(?P<unit>\d+)/next'                     => array(
			'POST' => array(
				'next_lesson',
				array(
					'unit'           => 'unit',
					'starts_local'   => array(
						'type'      => 'string',
						'maxLength' => 19,
						'default'   => '',
					),
					'title'          => array(
						'type'      => 'string',
						'maxLength' => 190,
						'default'   => '',
					),
					'copy_materials' => array(
						'type'    => 'boolean',
						'default' => true,
					),
				),
			),
		),
		'/live/occurrences/(?P<id>\d+)/phase'             => array(
			'POST' => array(
				'phase',
				array(
					'id'     => 'id',
					'action' => array(
						'type'     => 'string',
						'enum'     => array( 'start', 'end' ),
						'required' => true,
					),
				),
			),
		),
		'/live/occurrences/(?P<id>\d+)/recording'         => array(
			'POST'   => array(
				'attach',
				array(
					'id'        => 'id',
					'url'       => array(
						'type'      => 'string',
						'maxLength' => 2000,
						'default'   => '',
					),
					'unit_id'   => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
					'upload_id' => array(
						'type'    => 'string',
						'pattern' => '^([0-9a-f]{16,64})?$',
						'default' => '',
					),
					'chunk'     => array(
						'type'    => 'integer',
						'minimum' => 0,
						'maximum' => 100000,
						'default' => 0,
					),
					'chunks'    => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100000,
						'default' => 1,
					),
					'name'      => array(
						'type'      => 'string',
						'maxLength' => 190,
						'default'   => '',
					),
				),
			),
			'DELETE' => array( 'detach', array( 'id' => 'id' ) ),
		),
		'/live/occurrences/(?P<id>\d+)/recording/file'    => array(
			'GET' => array( 'recording_file', array( 'id' => 'id' ) ),
		),
		'/live/occurrences/(?P<id>\d+)/state'             => array(
			'GET' => array(
				'state',
				array(
					'id' => 'id',
					't'  => array(
						'type'      => 'string',
						'maxLength' => 120,
						'default'   => '',
					),
				),
			),
		),
		'/live/occurrences/(?P<id>\d+)/roster'            => array(
			'GET' => array(
				'roster',
				array(
					'id'     => 'id',
					'format' => array(
						'type'    => 'string',
						'enum'    => array( 'json', 'csv' ),
						'default' => 'json',
					),
				),
			),
		),
		'/live/occurrences/(?P<id>\d+)/attendance'        => array(
			'POST' => array(
				'mark',
				array(
					'id'    => 'id',
					'marks' => array(
						'type'                 => 'object',
						'required'             => true,
						'additionalProperties' => array(
							'type' => 'string',
							'enum' => array( '', 'present', 'late', 'absent', 'excused' ),
						),
					),
				),
			),
		),
		'/live/occurrences/(?P<id>\d+)/checkin-code'      => array(
			'GET' => array( 'checkin_code', array( 'id' => 'id' ) ),
		),
		'/live/checkin/(?P<token>\d{1,20}\.[0-9a-f]{32})' => array(
			'POST' => array(
				'checkin',
				array(
					'token' => array(
						'type'     => 'string',
						'pattern'  => '^\d{1,20}\.[0-9a-f]{32}$',
						'required' => true,
					),
				),
			),
		),
		'/courses/(?P<id>\d+)/editions'                   => array(
			'POST' => array(
				'edition',
				array(
					'id'         => 'course',
					'title'      => array(
						'type'      => 'string',
						'maxLength' => 190,
						'default'   => '',
					),
					'shift_days' => array(
						'type'    => 'integer',
						'minimum' => 0,
						'maximum' => 3650,
						'default' => 0,
					),
				),
			),
		),
		'/courses/(?P<id>\d+)/live-attendance'            => array(
			'GET'  => array( 'rule', array( 'id' => 'course' ) ),
			'POST' => array(
				'set_rule',
				array(
					'id'       => 'course',
					'required' => array(
						'type'     => 'boolean',
						'required' => true,
					),
				),
			),
		),
	);

	public function materials( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ) {
				$unit    = self::int( $request, 'unit' );
				$user    = self::user();
				$service = Services::materials();
				$manage  = $service->can_manage( $unit, $user );
				if ( ! $manage && ! Services::gate()->can_open_unit( $user, $unit )->allowed ) {
					return Errors::not_found();
				}
				$list   = $service->for_viewer( $unit, $user );
				$titles = $service->titles( $list, $lang );
				return self::no_store(
					array(
						'unit'      => $unit,
						'manage'    => $manage,
						'materials' => array_map( fn( Material $m ): array => $this->material( $m, $titles[ $m->id ] ?? $m->title ), $list ),
					)
				);
			}
		);
	}

	public function add_material( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ) {
				unset( $lang );
				$unit = self::int( $request, 'unit' );
				$user = self::user();
				if ( ! Services::materials()->can_manage( $unit, $user ) ) {
					return Services::gate()->can_open_unit( $user, $unit )->allowed ? Errors::forbidden() : Errors::not_found();
				}
				$release = MaterialRelease::from_slug( self::str( $request, 'release' ) ) ?? self::default_release( $unit );
				$title   = self::str( $request, 'title' );
				$files   = $request->get_file_params();
				if ( is_array( $files ) && isset( $files['file'] ) ) {
					$file = self::upload( $request, 'file', wp_max_upload_size(), self::extensions() );
					if ( $file instanceof \WP_Error ) {
						return $file;
					}
					$attachment = ProtectedFiles::store_material( $file['path'], $file['name'], $user );
					$material   = Services::materials()->add( $unit, $attachment, '', $title, $release, Actor::admin( $user ) );
				} else {
					$material = Services::materials()->add( $unit, 0, self::str( $request, 'url' ), $title, $release, Actor::admin( $user ) );
				}
				return self::no_store( $this->material( $material, $material->title, true ), 201 );
			}
		);
	}

	public function remove_material( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function () use ( $request ) {
				$material = Services::materials()->get( self::int( $request, 'id' ) );
				$user     = self::user();
				if ( null === $material || self::int( $request, 'unit' ) !== $material->unit_id || ! Services::materials()->can_view( $material->id, $user ) ) {
					return Errors::not_found();
				}
				Services::materials()->remove( $material->id, Actor::admin( $user ) );
				return self::no_store( array( 'removed' => true ) );
			}
		);
	}

	public function material_file( \WP_REST_Request $request ) {
		$id = self::int( $request, 'id' );
		$a  = FrontRoutes::resolve_material( $id, self::user(), wp_create_nonce( Links::NONCE_MATERIAL . $id ) );
		return $this->stream( $a, $request );
	}

	public function next_lesson( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function () use ( $request ) {
				$unit = self::int( $request, 'unit' );
				if ( array() === Services::live_session_repo()->for_unit( $unit ) ) {
					return Errors::not_found();
				}
				$made = NextLesson::add( $unit, self::str( $request, 'starts_local' ), (bool) $request->get_param( 'copy_materials' ), Actor::admin( self::user() ), self::str( $request, 'title' ) );
				return self::no_store(
					array(
						'session_id' => $made['session']->id,
						'unit_id'    => $made['unit_id'],
						'url'        => $made['url'],
					),
					201
				);
			}
		);
	}

	public function phase( \WP_REST_Request $request ) {
		return $this->trainer(
			$request,
			static function ( Occurrence $o ) use ( $request ) {
				$phases = Services::live_phases();
				$actor  = Actor::admin( self::user() );
				$after  = 'start' === self::str( $request, 'action' ) ? $phases->start( $o->id, $actor ) : $phases->end( $o->id, $actor );
				$s      = Services::live_session_repo()->get( $after->session_id );
				return self::no_store(
					array(
						'occurrence' => $after->id,
						'phase'      => null === $s ? $after->phase->slug() : $phases->phase( $after, $s )->slug(),
					)
				);
			}
		);
	}

	public function attach( \WP_REST_Request $request ) {
		return $this->trainer(
			$request,
			static function ( Occurrence $o ) use ( $request ) {
				$actor = Actor::admin( self::user() );
				$old   = $o->recording_file;
				$files = $request->get_file_params();
				if ( is_array( $files ) && isset( $files['file'] ) ) {
					$file = self::upload( $request, 'file', max( 1, wp_max_upload_size() ), array_keys( RecordingStore::TYPES ) );
					if ( $file instanceof \WP_Error ) {
						return $file;
					}
					$name     = '' !== self::str( $request, 'name' ) ? self::str( $request, 'name' ) : $file['name'];
					$chunks   = max( 1, self::int( $request, 'chunks' ) );
					$relative = ProtectedFiles::append_chunk( $o->id, self::user(), '' !== self::str( $request, 'upload_id' ) ? self::str( $request, 'upload_id' ) : md5( $file['path'] . microtime() ), self::int( $request, 'chunk' ), $chunks, $name, $file['path'] );
					if ( '' === $relative ) {
						return self::no_store(
							array(
								'received' => self::int( $request, 'chunk' ) + 1,
								'chunks'   => $chunks,
							),
							202
						);
					}
					try {
						$after = Services::live_phases()->attach_recording( $o->id, RecordingKind::FILE, $relative, $actor );
					} catch ( DomainError $e ) {
						ProtectedFiles::delete_recording( $relative );
						throw $e;
					}
				} elseif ( self::int( $request, 'unit_id' ) > 0 ) {
					$after = Services::live_phases()->attach_recording( $o->id, RecordingKind::UNIT, self::int( $request, 'unit_id' ), $actor );
				} elseif ( '' !== self::str( $request, 'url' ) ) {
					$after = Services::live_phases()->attach_recording( $o->id, RecordingKind::LINK, self::str( $request, 'url' ), $actor );
				} else {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'recording' ) );
				}
				if ( '' !== $old && $old !== $after->recording_file ) {
					ProtectedFiles::delete_recording( $old );
				}
				return self::no_store(
					array(
						'occurrence' => $after->id,
						'phase'      => $after->phase->slug(),
						'kind'       => $after->recording_kind->slug(),
					),
					201
				);
			}
		);
	}

	public function detach( \WP_REST_Request $request ) {
		return $this->trainer(
			$request,
			static function ( Occurrence $o ) {
				$after = Services::live_phases()->detach_recording( $o->id, Actor::admin( self::user() ) );
				if ( '' !== $o->recording_file ) {
					ProtectedFiles::delete_recording( $o->recording_file );
				}
				return self::no_store(
					array(
						'occurrence' => $after->id,
						'phase'      => $after->phase->slug(),
					)
				);
			}
		);
	}

	public function recording_file( \WP_REST_Request $request ) {
		$id = self::int( $request, 'id' );
		$a  = FrontRoutes::resolve_recording( $id, self::user(), wp_create_nonce( Links::NONCE_RECORDING . $id ) );
		return $this->stream( $a, $request );
	}

	public function state( \WP_REST_Request $request ) {
		$state = LessonState::for_viewer( self::int( $request, 'id' ), self::user(), self::str( $request, 't' ), self::lang( $request ) );
		return null === $state ? Errors::not_found() : self::no_store( $state );
	}

	public function roster( \WP_REST_Request $request ) {
		$roster = Roster::for_viewer( self::int( $request, 'id' ), self::user() );
		if ( null === $roster ) {
			return Errors::not_found();
		}
		if ( 'csv' === self::str( $request, 'format' ) ) {
			$text = Roster::csv( $roster );
			$name = 'attendance-' . $roster['occurrence']->id . '.csv';
			return $this->deliver(
				static function ( $out ) use ( $text, $name ): void {
					if ( null === $out ) {
						header( 'Content-Type: text/csv; charset=utf-8' );
						header( 'Content-Disposition: attachment; filename="' . $name . '"' );
						header( 'Cache-Control: no-store, private, max-age=0' );
						header( 'X-Content-Type-Options: nosniff' );
					}
					\RoosterLMS\Core\Output::body( $text, $out );
				}
			);
		}
		$all  = 'all' === $roster['scope'];
		$rows = array();
		foreach ( $roster['rows'] as $row ) {
			$rows[] = array(
				'user_id'   => $row['user_id'],
				'name'      => $row['name'],
				'email'     => $all ? $row['email'] : '',
				'status'    => null === $row['status'] ? '' : $row['status']->slug(),
				'method'    => null === $row['method'] ? '' : $row['method']->slug(),
				'marked_at' => $row['marked_at'],
			);
		}
		return self::no_store(
			array(
				'occurrence' => $roster['occurrence']->id,
				'scope'      => $roster['scope'],
				'rows'       => $rows,
			)
		);
	}

	public function mark( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function () use ( $request ) {
				$id = self::int( $request, 'id' );
				if ( null === Roster::for_viewer( $id, self::user() ) ) {
					return Errors::not_found();
				}
				$marks = array();
				foreach ( (array) $request->get_param( 'marks' ) as $user_id => $slug ) {
					$marks[ (int) $user_id ] = is_scalar( $slug ) ? (string) $slug : '';
				}
				return self::no_store( array( 'changed' => Roster::save( $id, $marks, self::user() ) ) );
			}
		);
	}

	public function checkin_code( \WP_REST_Request $request ) {
		return $this->trainer(
			$request,
			static function ( Occurrence $o, Session $s ) {
				$url = Links::checkin( $s, Services::attendance()->checkin_token( $o->id ) );
				return self::no_store(
					array(
						'url' => $url,
						'svg' => QrCode::svg( $url, __( 'Check-in code', 'rooster-lms' ) ),
					)
				);
			}
		);
	}

	public function checkin( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$status = Services::attendance()->checkin( self::str( $request, 'token' ), self::user() );
				return self::no_store( array( 'status' => $status->slug() ) );
			}
		);
	}

	public function edition( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$course = self::int( $request, 'id' );
				if ( null === Services::course_repo()->get( $course ) ) {
					return Errors::not_found();
				}
				return self::no_store( Editions::next( $course, self::str( $request, 'title' ), self::int( $request, 'shift_days' ), Actor::admin( self::user() ) ), 201 );
			}
		);
	}

	public function rule( \WP_REST_Request $request ) {
		$course = self::int( $request, 'id' );
		if ( null === Services::course_repo()->get( $course ) || ! Services::live_visibility()->can_edit_course( $course, self::user() ) ) {
			return Errors::not_found();
		}
		return self::no_store( array( 'required' => AttendanceRules::required( $course ) ) );
	}

	public function set_rule( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$course = self::int( $request, 'id' );
				if ( null === Services::course_repo()->get( $course ) ) {
					return Errors::not_found();
				}
				$required = (bool) $request->get_param( 'required' );
				AttendanceRules::set_course( $course, $required, Actor::admin( self::user() ) );
				return self::no_store( array( 'required' => $required ) );
			}
		);
	}

	private function trainer( \WP_REST_Request $request, callable $callback ) {
		return $this->run(
			$request,
			static function () use ( $request, $callback ) {
				$o    = Services::live_session_repo()->occurrence( self::int( $request, 'id' ) );
				$s    = null === $o ? null : Services::live_session_repo()->get( $o->session_id );
				$user = self::user();
				if ( null === $o || null === $s ) {
					return Errors::not_found();
				}
				if ( ! Services::live_visibility()->can_edit( $s, $user ) ) {
					return Services::live_visibility()->can_see( $s, $user ) ? Errors::forbidden() : Errors::not_found();
				}
				return $callback( $o, $s );
			}
		);
	}

	private function material( Material $m, string $title, bool $manager = true ): array {
		return array(
			'id'      => $m->id,
			'title'   => $title,
			'file'    => $m->is_file(),
			'url'     => Links::material( $m ),
			'release' => $manager ? $m->release->slug() : '',
			'label'   => LessonView::release_label( $m->release ),
		);
	}

	private function stream( array $a, \WP_REST_Request $request ) {
		if ( 200 !== $a['status'] || '' === $a['file'] ) {
			if ( '' !== $a['redirect'] && $a['external'] ) {
				return self::no_store( array( 'url' => $a['redirect'] ) );
			}
			return Errors::not_found();
		}
		$plan = RangeStreamer::plan( (int) filesize( $a['file'] ), (string) $request->get_header( 'range' ), $a['mime'], $a['name'], $a['inline'] );
		$file = $a['file'];
		return $this->deliver(
			static function ( $out ) use ( $file, $plan ): void {
				if ( null === $out ) {
					RangeStreamer::send( $file, $plan );
					return;
				}
				RangeStreamer::copy_file( $file, $out, $plan );
			}
		);
	}

	private static function default_release( int $unit ): MaterialRelease {
		return match ( Services::live_phases()->unit_phase( $unit ) ) {
			\RoosterLMS\Live\Phase::SCHEDULED => MaterialRelease::BEFORE,
			\RoosterLMS\Live\Phase::LIVE => MaterialRelease::DURING,
			default => MaterialRelease::AFTER,
		};
	}

	private static function extensions(): array {
		$out = array();
		foreach ( array_keys( get_allowed_mime_types() ) as $pattern ) {
			foreach ( explode( '|', (string) $pattern ) as $ext ) {
				$out[] = strtolower( $ext );
			}
		}
		return array_values( array_unique( $out ) );
	}
}
