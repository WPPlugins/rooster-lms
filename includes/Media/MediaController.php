<?php

namespace RoosterLMS\Media;

use RoosterLMS\Content\LessonKind;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Rest\Args;
use RoosterLMS\Rest\Controller;
use RoosterLMS\Rest\Errors;

defined( 'ABSPATH' ) || exit;

final class MediaController extends Controller {

	public const ROUTES = array(
		'/lessons/(?P<unit>\\d+)/media'              => array( 'GET', 'PUT', 'DELETE' ),
		'/courses/(?P<id>\\d+)/intro-media'          => array( 'GET', 'PUT', 'DELETE' ),
		'/media/(?P<id>\\d+)/tracks'                 => array( 'GET', 'POST' ),
		'/media/(?P<id>\\d+)/tracks/(?P<track>\\d+)' => array( 'DELETE' ),
		'/items/(?P<item>\\d+)/media-progress'       => array( 'GET', 'POST' ),
		'/lessons/(?P<unit>\\d+)/details'            => array( 'PATCH' ),
		'/media/settings'                            => array( 'GET', 'PUT' ),
	);

	public function register_routes(): void {
		$unit   = Args::id( __( 'Lesson unit ID.', 'rooster-lms' ) );
		$course = Args::id( __( 'Canonical course ID.', 'rooster-lms' ) );
		$media  = Args::id( __( 'Media ID.', 'rooster-lms' ) );
		$item   = Args::id( __( 'Curriculum item ID.', 'rooster-lms' ) );
		$lang   = Args::lang();
		$input  = self::media_args();
		$this->route(
			'/lessons/(?P<unit>\d+)/media',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'lesson_media' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'unit' => $unit,
						'lang' => $lang,
					),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'set_lesson_media' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'unit' => $unit,
						'lang' => $lang,
					) + $input,
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'remove_lesson_media' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'unit' => $unit,
						'lang' => $lang,
					),
				),
			)
		);
		$this->route(
			'/courses/(?P<id>\d+)/intro-media',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'intro_media' ),
					'permission_callback' => array( $this, 'catalogue_reader' ),
					'args'                => array(
						'id'   => $course,
						'lang' => $lang,
					),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'set_intro_media' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'id'   => $course,
						'lang' => $lang,
					) + $input,
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'remove_intro_media' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'id'   => $course,
						'lang' => $lang,
					),
				),
			)
		);
		$this->route(
			'/media/(?P<id>\d+)/tracks',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'tracks' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'id'   => $media,
						'lang' => $lang,
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'add_track' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'id'            => $media,
						'lang'          => $lang,
						'attachment_id' => Args::id( __( 'WebVTT attachment ID.', 'rooster-lms' ) ),
						'track_lang'    => Args::schema(
							array(
								'description' => __( 'Language of the track (BCP 47).', 'rooster-lms' ),
								'type'        => 'string',
								'maxLength'   => 12,
								'default'     => '',
							)
						),
						'kind'          => Args::choice( TrackKind::slugs(), 'captions', __( 'Kind of track.', 'rooster-lms' ) ),
						'label'         => Args::schema(
							array(
								'description' => __( 'Label shown in the player.', 'rooster-lms' ),
								'type'        => 'string',
								'maxLength'   => 60,
								'default'     => '',
							)
						),
					),
				),
			)
		);
		$this->route(
			'/media/(?P<id>\d+)/tracks/(?P<track>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'remove_track' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'id'    => $media,
						'track' => Args::id( __( 'Track ID.', 'rooster-lms' ) ),
						'lang'  => $lang,
					),
				),
			)
		);
		$this->route(
			'/items/(?P<item>\d+)/media-progress',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'progress' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'item' => $item,
						'lang' => $lang,
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'heartbeat' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'item'         => $item,
						'lang'         => $lang,
						'played_sec'   => Args::integer( __( 'Seconds played since the last beat.', 'rooster-lms' ), 0, 86400, 0 ),
						'position_sec' => Args::integer( __( 'The player position (seconds).', 'rooster-lms' ), 0, DurationParser::MAX, 0 ),
						'page'         => Args::integer( __( 'PDF: the page shown now.', 'rooster-lms' ), 0, MediaProgressService::MAX_PAGES, 0 ),
						'viewed'       => Args::id_set( __( 'PDF: the pages shown since the last beat.', 'rooster-lms' ), MediaProgressService::MAX_BEAT_PAGES ),
					),
				),
			)
		);
		$this->route(
			'/lessons/(?P<unit>\d+)/details',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'details' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'unit'           => $unit,
						'lang'           => $lang,
						'lesson_kind'    => Args::schema(
							array(
								'description' => __( 'What the lesson shows: text, video, audio or pdf.', 'rooster-lms' ),
								'type'        => 'string',
								'enum'        => LessonKind::slugs(),
								'default'     => null,
							)
						),
						'duration'       => Args::schema(
							array(
								'description' => __( 'Duration as text ("1h 30min", "90 min", "1:30"); text that cannot be read is kept as the label.', 'rooster-lms' ),
								'type'        => 'string',
								'maxLength'   => 60,
								'default'     => null,
							)
						),
						'duration_sec'   => Args::schema(
							array(
								'description' => __( 'Duration in seconds (0 = none).', 'rooster-lms' ),
								'type'        => 'integer',
								'minimum'     => 0,
								'maximum'     => DurationParser::MAX,
								'default'     => null,
							)
						),
						'duration_label' => Args::schema(
							array(
								'description' => __( 'Duration label shown instead of a time.', 'rooster-lms' ),
								'type'        => 'string',
								'maxLength'   => 60,
								'default'     => null,
							)
						),
					),
				),
			)
		);
		$this->route(
			'/media/settings',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'settings' ),
					'permission_callback' => array( $this, 'can_manage_settings' ),
					'args'                => array( 'lang' => $lang ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'save_settings' ),
					'permission_callback' => array( $this, 'can_manage_settings' ),
					'args'                => array(
						'lang'         => $lang,
						'sources'      => Args::schema(
							array(
								'description' => __( 'Sources staff may choose.', 'rooster-lms' ),
								'type'        => 'array',
								'items'       => array(
									'type' => 'string',
									'enum' => MediaSource::slugs(),
								),
								'maxItems'    => 20,
								'default'     => null,
							)
						),
						'strict'       => Args::schema(
							array(
								'description' => __( 'Anti-skip: only the seconds played count.', 'rooster-lms' ),
								'type'        => 'boolean',
								'default'     => null,
							)
						),
						'block_manual' => Args::schema(
							array(
								'description' => __( 'Learners cannot mark a lesson complete before its media reaches the required percent.', 'rooster-lms' ),
								'type'        => 'boolean',
								'default'     => null,
							)
						),
					),
				),
			)
		);
	}

	public function can_manage_settings( \WP_REST_Request $request ) {
		unset( $request );
		return $this->can( 'rooster_lms_manage_settings' );
	}

	public function lesson_media( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function () use ( $request ) {
				$unit = self::int( $request, 'unit' );
				$user = self::user();
				$repo = Services::media_repo();
				if ( Services::media()->can_manage( MediaOwner::UNIT, $unit, $user ) ) {
					$media = $repo->for_owner( MediaOwner::UNIT, $unit, MediaRole::PRIMARY );
					return self::no_store( array( 'media' => null === $media ? null : $this->staff_shape( $media ) ) );
				}
				if ( ! Services::gate()->can_open_unit( $user, $unit )->allowed ) {
					return Errors::not_found();
				}
				$media = $repo->for_owner( MediaOwner::UNIT, $unit, MediaRole::PRIMARY );
				return self::no_store( array( 'media' => null === $media ? null : $this->player_shape( $media ) ) );
			}
		);
	}

	public function set_lesson_media( \WP_REST_Request $request ) {
		return $this->write( $request, MediaOwner::UNIT, self::int( $request, 'unit' ), MediaRole::PRIMARY, false );
	}

	public function remove_lesson_media( \WP_REST_Request $request ) {
		return $this->write( $request, MediaOwner::UNIT, self::int( $request, 'unit' ), MediaRole::PRIMARY, true );
	}

	public function intro_media( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function () use ( $request ) {
				$course = self::int( $request, 'id' );
				$user   = self::user();
				if ( Services::media()->can_manage( MediaOwner::COURSE, $course, $user ) ) {
					$media = Services::media_repo()->for_owner( MediaOwner::COURSE, $course, MediaRole::INTRO );
					return self::no_store( array( 'media' => null === $media ? null : $this->staff_shape( $media ) ) );
				}
				if ( null === Services::course_repo()->get( $course ) || ! Services::gate()->can_view_course( $user, $course )->allowed ) {
					return Errors::not_found();
				}
				$media = Services::media_repo()->for_owner( MediaOwner::COURSE, $course, MediaRole::INTRO );
				return array( 'media' => null === $media ? null : $this->player_shape( $media ) );
			}
		);
	}

	public function set_intro_media( \WP_REST_Request $request ) {
		return $this->write( $request, MediaOwner::COURSE, self::int( $request, 'id' ), MediaRole::INTRO, false );
	}

	public function remove_intro_media( \WP_REST_Request $request ) {
		return $this->write( $request, MediaOwner::COURSE, self::int( $request, 'id' ), MediaRole::INTRO, true );
	}

	public function tracks( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function () use ( $request ) {
				$media = $this->managed_media( self::int( $request, 'id' ) );
				if ( $media instanceof \WP_Error ) {
					return $media;
				}
				return self::no_store( array( 'tracks' => array_map( array( self::class, 'track_shape' ), Services::media_repo()->tracks( $media->id ) ) ) );
			}
		);
	}

	public function add_track( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function () use ( $request ) {
				$media = $this->managed_media( self::int( $request, 'id' ) );
				if ( $media instanceof \WP_Error ) {
					return $media;
				}
				$track = Services::media()->add_track( $media->id, self::int( $request, 'attachment_id' ), self::str( $request, 'track_lang' ), TrackKind::from_slug( self::str( $request, 'kind' ) ) ?? TrackKind::CAPTIONS, self::str( $request, 'label' ), Actor::admin( self::user() ) );
				return self::no_store( array( 'track' => self::track_shape( $track ) ), 201 );
			}
		);
	}

	public function remove_track( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function () use ( $request ) {
				$media = $this->managed_media( self::int( $request, 'id' ) );
				if ( $media instanceof \WP_Error ) {
					return $media;
				}
				$track = self::int( $request, 'track' );
				$found = false;
				foreach ( Services::media_repo()->tracks( $media->id ) as $t ) {
					$found = $found || $t->id === $track;
				}
				if ( ! $found ) {
					return Errors::not_found();
				}
				Services::media()->remove_track( $track, Actor::admin( self::user() ) );
				return self::no_store( array( 'removed' => true ) );
			}
		);
	}

	public function progress( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				try {
					return self::no_store( Services::media_progress()->get( self::user(), self::int( $request, 'item' ) ) );
				} catch ( DomainError $e ) {
					return ErrorCode::FORBIDDEN === $e->error ? Errors::not_found() : Errors::domain( $e );
				}
			}
		);
	}

	public function heartbeat( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				try {
					$beat = array();
					foreach ( array( 'played_sec', 'position_sec', 'page' ) as $key ) {
						$beat[ $key ] = self::int( $request, $key );
					}
					$beat['viewed'] = array_map( 'intval', (array) $request->get_param( 'viewed' ) );
					$out                  = Services::media_progress()->beat( self::user(), self::int( $request, 'item' ), $beat );
					$out['heartbeat_sec'] = MediaSettings::HEARTBEAT_SEC;
					return self::no_store( $out );
				} catch ( DomainError $e ) {
					return ErrorCode::FORBIDDEN === $e->error ? Errors::not_found() : Errors::domain( $e );
				}
			}
		);
	}

	public function details( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function () use ( $request ) {
				$unit  = self::int( $request, 'unit' );
				$error = $this->staff_gate( MediaOwner::UNIT, $unit );
				if ( null !== $error ) {
					return $error;
				}
				$fields = array();
				if ( null !== $request->get_param( 'lesson_kind' ) ) {
					$fields['kind'] = self::str( $request, 'lesson_kind' );
				}
				if ( null !== $request->get_param( 'duration' ) ) {
					$text = trim( self::str( $request, 'duration' ) );
					$sec  = '' === $text ? null : DurationParser::parse( $text );
					$fields['duration_sec']   = $sec;
					$fields['duration_label'] = null === $sec ? $text : '';
				}
				if ( null !== $request->get_param( 'duration_sec' ) ) {
					$fields['duration_sec'] = self::int( $request, 'duration_sec' );
				}
				if ( null !== $request->get_param( 'duration_label' ) ) {
					$fields['duration_label'] = self::str( $request, 'duration_label' );
				}
				$u = Services::media()->update_lesson( $unit, $fields, Actor::admin( self::user() ) );
				return self::no_store(
					array(
						'unit_id'        => $u->id,
						'lesson_kind'    => ( $u->lesson_kind ?? LessonKind::TEXT )->slug(),
						'duration_sec'   => $u->duration_sec,
						'duration_label' => $u->duration_label,
					)
				);
			}
		);
	}

	public function settings( \WP_REST_Request $request ) {
		return $this->run( $request, static fn() => self::no_store( MediaSettings::all() ) );
	}

	public function save_settings( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$values = array();
				foreach ( array( 'sources', 'strict', 'block_manual' ) as $key ) {
					if ( null !== $request->get_param( $key ) ) {
						$values[ $key ] = $request->get_param( $key );
					}
				}
				MediaSettings::update( $values );
				return self::no_store( MediaSettings::all() );
			}
		);
	}

	private function write( \WP_REST_Request $request, MediaOwner $owner, int $owner_id, MediaRole $role, bool $remove ) {
		return $this->run(
			$request,
			function () use ( $request, $owner, $owner_id, $role, $remove ) {
				$error = $this->staff_gate( $owner, $owner_id );
				if ( null !== $error ) {
					return $error;
				}
				$actor = Actor::admin( self::user() );
				if ( $remove ) {
					return self::no_store( array( 'removed' => Services::media()->remove( $owner, $owner_id, $role, $actor ) ) );
				}
				$input = array();
				foreach ( array_keys( self::media_args() ) as $key ) {
					if ( null !== $request->get_param( $key ) ) {
						$input[ $key ] = $request->get_param( $key );
					}
				}
				foreach ( array( 'attachment_id', 'poster_id', 'width', 'duration_sec', 'required_percent', 'flags' ) as $key ) {
					if ( isset( $input[ $key ] ) ) {
						$input[ $key ] = (int) $input[ $key ];
					}
				}
				return self::no_store( array( 'media' => $this->staff_shape( Services::media()->set( $owner, $owner_id, $role, $input, $actor ) ) ) );
			}
		);
	}

	private function staff_gate( MediaOwner $owner, int $owner_id ): ?\WP_Error {
		$user = self::user();
		if ( Services::media()->can_manage( $owner, $owner_id, $user ) ) {
			return null;
		}
		$post = Services::media()->owner_post( $owner, $owner_id );
		if ( $post <= 0 ) {
			return Errors::not_found();
		}
		$sees = MediaOwner::COURSE === $owner ? Services::gate()->can_view_course( $user, $owner_id )->allowed : ( MediaOwner::UNIT === $owner && Services::gate()->can_open_unit( $user, $owner_id )->allowed );
		return $sees ? Errors::forbidden() : Errors::not_found();
	}

	private function managed_media( int $media_id ) {
		$media = Services::media_repo()->get( $media_id );
		if ( null === $media ) {
			return Errors::not_found();
		}
		return $this->staff_gate( $media->owner_type, $media->owner_id ) ?? $media;
	}

	private function staff_shape( Media $media ): array {
		return array(
			'id'               => $media->id,
			'owner_type'       => $media->owner_type->slug(),
			'owner_id'         => $media->owner_id,
			'role'             => $media->role->slug(),
			'kind'             => $media->kind->slug(),
			'source'           => $media->source->slug(),
			'attachment_id'    => $media->attachment_id,
			'url'              => $media->url,
			'embed'            => $media->embed,
			'ref'              => $media->ref,
			'poster_id'        => $media->poster_id,
			'width'            => $media->width,
			'duration_sec'     => $media->duration_sec,
			'pages'            => $media->pages,
			'length_known'     => null !== Services::media_progress()->measure( $media ),
			'required_percent' => $media->required_percent,
			'flags'            => $media->flags,
			'usable'           => Services::media()->usable( $media ),
			'updated_at'       => $media->updated_at,
			'tracks'           => array_map( array( self::class, 'track_shape' ), Services::media_repo()->tracks( $media->id ) ),
		);
	}

	private function player_shape( Media $media ): array {
		$usable = Services::media()->usable( $media );
		$src    = '';
		if ( null !== $media->attachment_id ) {
			$src = (string) wp_get_attachment_url( $media->attachment_id );
		} elseif ( '' !== $media->url ) {
			$src = $media->url;
		}
		return array(
			'id'               => $media->id,
			'kind'             => $media->kind->slug(),
			'source'           => $media->source->slug(),
			'src'              => $src,
			'embed'            => MediaSource::EMBED === $media->source ? $media->embed : '',
			'ref'              => $usable && in_array( $media->source, array( MediaSource::PRESTO, MediaSource::VDOCIPHER ), true ) ? $media->ref : '',
			'poster'           => null === $media->poster_id ? '' : (string) wp_get_attachment_url( $media->poster_id ),
			'width'            => $media->width,
			'duration_sec'     => $media->duration_sec,
			'pages'            => $media->pages,
			'length_known'     => null !== Services::media_progress()->measure( $media ),
			'required_percent' => $media->required_percent,
			'download'         => 0 !== ( $media->flags & Media::FLAG_DOWNLOAD ),
			'autoplay_next'    => 0 !== ( $media->flags & Media::FLAG_AUTOPLAY_NEXT ),
			'usable'           => $usable,
			'tracks'           => array_map(
				static fn( MediaTrack $t ): array => array(
					'src'   => (string) wp_get_attachment_url( $t->attachment_id ),
					'lang'  => $t->lang,
					'kind'  => $t->kind->slug(),
					'label' => $t->label,
				),
				Services::media_repo()->tracks( $media->id )
			),
		);
	}

	public static function track_shape( MediaTrack $track ): array {
		return array(
			'id'            => $track->id,
			'attachment_id' => $track->attachment_id,
			'lang'          => $track->lang,
			'kind'          => $track->kind->slug(),
			'label'         => $track->label,
			'sort'          => $track->sort,
		);
	}

	private static function media_args(): array {
		$int = static fn( string $d, int $max ): array => Args::schema(
			array(
				'description' => $d,
				'type'        => 'integer',
				'minimum'     => 0,
				'maximum'     => $max,
				'default'     => null,
			)
		);
		return array(
			'kind'             => Args::schema(
				array(
					'description' => __( 'Kind: video, audio or pdf.', 'rooster-lms' ),
					'type'        => 'string',
					'enum'        => MediaKind::slugs(),
					'required'    => true,
				)
			),
			'source'           => Args::schema(
				array(
					'description' => __( 'Source: file, youtube, vimeo, external, embed, shortcode, presto or vdocipher.', 'rooster-lms' ),
					'type'        => 'string',
					'enum'        => MediaSource::slugs(),
					'required'    => true,
				)
			),
			'attachment_id'    => $int( __( 'Media-library attachment (source file).', 'rooster-lms' ), PHP_INT_MAX ),
			'url'              => Args::schema(
				array(
					'description' => __( 'URL (YouTube, Vimeo or an external file).', 'rooster-lms' ),
					'type'        => 'string',
					'maxLength'   => 2000,
					'default'     => null,
				)
			),
			'embed'            => array(
				'description'       => __( 'Embed HTML or the shortcode.', 'rooster-lms' ),
				'type'              => 'string',
				'maxLength'         => EmbedPolicy::MAX_EMBED,
				'default'           => null,
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => array( Args::class, 'raw_string' ),
			),
			'ref'              => Args::schema(
				array(
					'description' => __( 'Presto Player or VdoCipher ID.', 'rooster-lms' ),
					'type'        => 'string',
					'maxLength'   => 190,
					'default'     => null,
				)
			),
			'poster_id'        => $int( __( 'Poster image attachment.', 'rooster-lms' ), PHP_INT_MAX ),
			'width'            => $int( __( 'Player width (pixels).', 'rooster-lms' ), 4000 ),
			'duration_sec'     => $int( __( 'Length (seconds).', 'rooster-lms' ), DurationParser::MAX ),
			'required_percent' => $int( __( 'Percent to watch, listen to or read before the lesson completes (0 = none; PDF 100 = every page).', 'rooster-lms' ), 100 ),
			'flags'            => $int( __( 'Flags: 1 allow download, 2 play the next lesson at the end.', 'rooster-lms' ), 3 ),
		);
	}
}
