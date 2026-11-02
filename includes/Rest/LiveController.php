<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Certificates\CertificateRule;
use RoosterLMS\Core\Clock;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Live\Ics;
use RoosterLMS\Live\IcsRoute;
use RoosterLMS\Live\JoinRoute;
use RoosterLMS\Live\LiveSettings;
use RoosterLMS\Live\Presenter;
use RoosterLMS\Live\ProviderKey;
use RoosterLMS\Live\Session;
use RoosterLMS\Live\SessionRepository;
use RoosterLMS\Live\SessionService;
use RoosterLMS\Live\SessionState;
use RoosterLMS\Live\Visibility;

defined( 'ABSPATH' ) || exit;

class LiveController extends Controller {

	private const FIELDS = array( 'title', 'titles', 'placement', 'course_id', 'unit_id', 'section_id', 'provider', 'timezone', 'starts_local', 'duration_min', 'rrule', 'join_before_min', 'password', 'org_ids', 'provider_input', 'state', 'certificate_tpl', 'certificate_rule', 'certificate_min_pct' );

	public function register_routes(): void {
		$id = Args::id( __( 'Live session ID.', 'rooster-lms' ) );
		$this->route(
			'/live/sessions',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'editor' ),
					'args'                => array(
						'view'     => Args::choice( SessionRepository::VIEWS, 'upcoming', __( 'Which sessions: upcoming, running, past or unscheduled.', 'rooster-lms' ) ),
						'provider' => Args::choice( array_merge( array( '' ), array_map( static fn( ProviderKey $k ): string => $k->slug(), ProviderKey::cases() ) ), '', __( 'Only this provider.', 'rooster-lms' ) ),
						'course'   => Args::optional_id( __( 'Only the sessions of this course.', 'rooster-lms' ) ),
						'org'      => Args::optional_id( __( 'Only the sessions limited to this organisation.', 'rooster-lms' ) ),
						'search'   => Args::search(),
						'page'     => Args::page(),
						'per_page' => Args::per_page( 20 ),
						'lang'     => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'editor' ),
					'args'                => self::field_args( true ),
				),
			)
		);
		$this->route(
			'/live/sessions/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'id'   => $id,
						'lang' => Args::lang(),
					),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array( 'id' => $id ) + self::field_args( false ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'trash' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'id'   => $id,
						'lang' => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/live/sessions/(?P<id>\d+)/cancel',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'cancel' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'id'   => $id,
						'lang' => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/live/sessions/(?P<id>\d+)/occurrences/(?P<occurrence>\d+)/cancel',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'cancel_occurrence' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'id'         => $id,
						'occurrence' => Args::id( __( 'Occurrence ID (one date of the series).', 'rooster-lms' ) ),
						'lang'       => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/live/sessions/(?P<id>\d+)/ics',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'ics' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'id'         => $id,
						'occurrence' => Args::optional_id( __( 'One occurrence (0 = every occurrence ahead).', 'rooster-lms' ) ),
						'lang'       => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/live/upcoming',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'upcoming' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'limit'  => Args::integer( __( 'Most entries.', 'rooster-lms' ), 1, 50, 5 ),
						'course' => Args::optional_id( __( 'Only the sessions of this course.', 'rooster-lms' ) ),
						'org'    => Args::optional_id( __( 'Only the sessions this organisation\'s members may join.', 'rooster-lms' ) ),
						'lang'   => Args::lang(),
					),
				),
			)
		);
	}

	private static function field_args( bool $create ): array {
		$args = array(
			'title'           => array(
				'description' => __( 'Title in the request language.', 'rooster-lms' ),
				'type'        => 'string',
				'maxLength'   => SessionService::TITLE_MAX,
			),
			'titles'          => array(
				'description'          => __( 'Titles by language code.', 'rooster-lms' ),
				'type'                 => 'object',
				'additionalProperties' => array(
					'type'      => 'string',
					'maxLength' => SessionService::TITLE_MAX,
				),
			),
			'placement'       => array(
				'description' => __( 'standalone, lesson (a lesson of its own) or activity (of a lesson).', 'rooster-lms' ),
				'type'        => 'string',
				'enum'        => array( 'standalone', 'lesson', 'activity' ),
			),
			'course_id'       => array(
				'description' => __( 'Course (lesson placement; optional for an activity).', 'rooster-lms' ),
				'type'        => 'integer',
				'minimum'     => 0,
			),
			'unit_id'         => array(
				'description' => __( 'The lesson\'s unit (activity placement).', 'rooster-lms' ),
				'type'        => 'integer',
				'minimum'     => 0,
			),
			'section_id'      => array(
				'description' => __( 'Section of a new live lesson (0 = none).', 'rooster-lms' ),
				'type'        => 'integer',
				'minimum'     => 0,
			),
			'provider'        => array(
				'description' => __( 'Provider: link, zoom or eroom.', 'rooster-lms' ),
				'type'        => 'string',
				'enum'        => array_map( static fn( ProviderKey $k ): string => $k->slug(), ProviderKey::cases() ),
			),
			'timezone'        => array(
				'description' => __( 'IANA time zone of the session, e.g. Europe/Athens (empty = the default zone).', 'rooster-lms' ),
				'type'        => 'string',
				'maxLength'   => 64,
			),
			'starts_local'    => array(
				'description' => __( 'Start in the session\'s zone, YYYY-MM-DD HH:MM (empty = unscheduled).', 'rooster-lms' ),
				'type'        => 'string',
				'maxLength'   => 19,
			),
			'duration_min'    => array(
				'description' => __( 'Duration in minutes.', 'rooster-lms' ),
				'type'        => 'integer',
				'minimum'     => 1,
				'maximum'     => SessionService::DURATION_MAX,
			),
			'rrule'           => array(
				'description' => __( 'Recurrence rule (RFC 5545 subset; empty = one-off).', 'rooster-lms' ),
				'type'        => 'string',
				'maxLength'   => 255,
			),
			'join_before_min' => array(
				'description' => __( 'Minutes the join window opens before each start.', 'rooster-lms' ),
				'type'        => 'integer',
				'minimum'     => 0,
				'maximum'     => 1440,
			),
			'password'        => array(
				'description' => __( 'Meeting passcode.', 'rooster-lms' ),
				'type'        => 'string',
				'maxLength'   => SessionService::PASSWORD_MAX,
			),
			'org_ids'         => array(
				'description' => __( 'Organisations the session is limited to (empty = none).', 'rooster-lms' ),
				'type'        => 'array',
				'items'       => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'maxItems'    => SessionService::ORGS_MAX,
				'uniqueItems' => true,
			),
			'provider_input'  => array(
				'description' => __( 'The provider\'s own fields (Link: join_url, host_url).', 'rooster-lms' ),
				'type'        => 'object',
			),
			'state'           => array(
				'description' => __( 'active: reactivates a cancelled session (changes only).', 'rooster-lms' ),
				'type'        => 'string',
				'enum'        => array( 'active' ),
			),
			'certificate_tpl' => array(
				'description' => __( 'Certificate of attendance: empty = none, 0 = the built-in template, else an attendance template post ID.', 'rooster-lms' ),
				'type'        => 'string',
				'maxLength'   => 20,
			),
			'certificate_rule' => array(
				'description' => __( 'What earns the certificate: each_date (one per date attended) or series (at least certificate_min_pct % of the dates).', 'rooster-lms' ),
				'type'        => 'string',
				'enum'        => array_map( static fn( CertificateRule $r ): string => $r->slug(), CertificateRule::cases() ),
			),
			'certificate_min_pct' => array(
				'description' => __( 'The series rule: the share of the dates a learner must attend (1..100).', 'rooster-lms' ),
				'type'        => 'integer',
				'minimum'     => 1,
				'maximum'     => 100,
			),
		);
		if ( $create ) {
			$defaults = array(
				'title'           => '',
				'titles'          => array(),
				'placement'       => 'standalone',
				'course_id'       => 0,
				'unit_id'         => 0,
				'section_id'      => 0,
				'provider'        => ProviderKey::LINK->slug(),
				'timezone'        => '',
				'starts_local'    => '',
				'duration_min'    => SessionService::DURATION_DEFAULT,
				'rrule'           => '',
				'join_before_min' => LiveSettings::join_before(),
				'password'        => '',
				'org_ids'         => array(),
				'provider_input'  => array(),
				'state'           => 'active',
				'certificate_tpl' => '',
				'certificate_rule' => CertificateRule::EACH_DATE->slug(),
				'certificate_min_pct' => 100,
			);
			foreach ( $defaults as $name => $value ) {
				$args[ $name ]['default'] = $value;
			}
		}
		$out = array();
		foreach ( $args as $name => $arg ) {
			$out[ $name ] = Args::schema( $arg );
		}
		$out['provider_input']['sanitize_callback'] = array( self::class, 'sanitize_object' );
		$out['lang']                                = Args::lang();
		return $out;
	}

	public static function sanitize_object( $value ): array {
		return self::clean_object( is_array( $value ) ? $value : array(), 4 );
	}

	private static function clean_object( array $value, int $depth ): array {
		$out  = array();
		$list = array_is_list( $value );
		foreach ( $value as $key => $item ) {
			$key = $list ? $key : sanitize_key( (string) $key );
			if ( '' === $key ) {
				continue;
			}
			if ( is_scalar( $item ) || null === $item ) {
				$out[ $key ] = is_string( $item ) ? trim( $item ) : $item;
			} elseif ( is_array( $item ) && $depth > 1 ) {
				$out[ $key ] = self::clean_object( $item, $depth - 1 );
			}
		}
		return $out;
	}

	public function editor( \WP_REST_Request $request ) {
		unset( $request );
		if ( self::user() <= 0 ) {
			return Errors::not_logged_in();
		}
		return current_user_can( Visibility::SCREEN_CAP ) || current_user_can( Visibility::STANDALONE_CAP ) ? true : Errors::forbidden(); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- the course post type's primitive (Core\Capabilities::POST_CAPABILITY_TYPES) and a Rooster site capability.
	}

	public function index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ) {
				$now      = self::now();
				$per_page = max( 1, self::int( $request, 'per_page' ) );
				$page     = max( 1, self::int( $request, 'page' ) );
				$view     = self::str( $request, 'view' );
				$result   = Services::live_session_repo()->list_for_admin(
					self::user(),
					array(
						'view'     => $view,
						'provider' => self::str( $request, 'provider' ),
						'course'   => self::int( $request, 'course' ),
						'org'      => self::int( $request, 'org' ),
						'search'   => self::str( $request, 'search' ),
					),
					$now,
					$per_page,
					( $page - 1 ) * $per_page
				);
				$items    = $this->items( $result['rows'], $lang, $now, 'past' === $view );
				$response = self::paged( array( 'items' => $items ), $result['total'], $per_page );
				$response->header( 'Cache-Control', 'no-store, private, max-age=0' );
				return $response;
			}
		);
	}

	public function create( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ) {
				$session = Services::live_sessions()->create( self::input( $request ), self::actor() );
				return self::no_store( $this->one( $session, $lang ), 201 );
			}
		);
	}

	public function show( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ) {
				$session = $this->visible( self::int( $request, 'id' ) );
				return null === $session ? Errors::not_found() : self::no_store( $this->one( $session, $lang ) );
			}
		);
	}

	public function update( \WP_REST_Request $request ) {
		return $this->write(
			$request,
			function ( Session $s, string $lang ) use ( $request ) {
				return self::no_store( $this->one( Services::live_sessions()->update( $s->id, self::input( $request ), self::actor() ), $lang ) );
			}
		);
	}

	public function trash( \WP_REST_Request $request ) {
		return $this->write(
			$request,
			static function ( Session $s ) {
				Services::live_sessions()->trash( $s->id, self::actor() );
				return self::no_store(
					array(
						'id'    => $s->id,
						'state' => SessionState::TRASHED->slug(),
					)
				);
			}
		);
	}

	public function cancel( \WP_REST_Request $request ) {
		return $this->write(
			$request,
			function ( Session $s, string $lang ) {
				return self::no_store( $this->one( Services::live_sessions()->cancel( $s->id, self::actor() ), $lang ) );
			}
		);
	}

	public function cancel_occurrence( \WP_REST_Request $request ) {
		return $this->write(
			$request,
			function ( Session $s, string $lang ) use ( $request ) {
				$occurrence = Services::live_session_repo()->occurrence( self::int( $request, 'occurrence' ) );
				if ( null === $occurrence || $occurrence->session_id !== $s->id ) {
					return Errors::not_found();
				}
				Services::live_sessions()->cancel_occurrence( $occurrence->id, self::actor() );
				return self::no_store( $this->one( Services::live_session_repo()->get( $s->id ) ?? $s, $lang ) );
			}
		);
	}

	public function ics( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ) {
				$session = $this->visible( self::int( $request, 'id' ) );
				if ( null === $session ) {
					return Errors::not_found();
				}
				$text = IcsRoute::calendar( $session, self::int( $request, 'occurrence' ), $lang );
				if ( null === $text ) {
					return Errors::not_found();
				}
				$name = Ics::filename( $session );
				return $this->deliver(
					static function ( $out ) use ( $text, $name ): void {
						if ( null === $out ) {
							header( 'Content-Type: text/calendar; charset=utf-8' );
							header( 'Content-Disposition: attachment; filename="' . $name . '"' );
							header( 'Cache-Control: no-store, private, max-age=0' );
							header( 'X-Content-Type-Options: nosniff' );
						}
						\RoosterLMS\Core\Output::body( $text, $out );
					}
				);
			}
		);
	}

	public function upcoming( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$now     = self::now();
				$user    = self::user();
				$repo    = Services::live_session_repo();
				$entries = $repo->upcoming_for_user( $user, max( 1, self::int( $request, 'limit' ) ), $now, self::int( $request, 'course' ), self::int( $request, 'org' ) );
				$titles  = $repo->titles( array_map( static fn( $u ) => $u->session, $entries ), $lang );
				JoinRoute::prime_context( array_map( static fn( $u ) => $u->session, $entries ) );
				$items = array();
				foreach ( $entries as $u ) {
					$item                  = Presenter::session( $u->session, $titles[ $u->session->id ] ?? '', $u->occurrence, $now, false, true );
					$item['occurrence']    = $item['next'];
					$item['links']['join'] = JoinRoute::url( $u->session, $u->occurrence->id );
					$item['links']['ics']  = Presenter::ics_url( $u->session, $u->occurrence->id );
					unset( $item['next'] );
					$items[] = $item;
				}
				return self::no_store(
					array(
						'items' => $items,
						'now'   => $now->getTimestamp() * 1000,
					)
				);
			}
		);
	}

	private function write( \WP_REST_Request $request, callable $callback ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request, $callback ) {
				$session = $this->visible( self::int( $request, 'id' ) );
				if ( null === $session ) {
					return Errors::not_found();
				}
				if ( ! Services::live_visibility()->can_edit( $session, self::user() ) ) {
					return Errors::forbidden();
				}
				return $callback( $session, $lang );
			}
		);
	}

	private function visible( int $id ): ?Session {
		$session = Services::live_session_repo()->get( $id );
		if ( null === $session || SessionState::TRASHED === $session->state ) {
			return null;
		}
		return Services::live_visibility()->can_see( $session, self::user() ) ? $session : null;
	}

	private function one( Session $s, string $lang ): array {
		return $this->items( array( $s ), $lang, self::now(), false )[0];
	}

	private function items( array $sessions, string $lang, \DateTimeImmutable $now, bool $past ): array {
		if ( array() === $sessions ) {
			return array();
		}
		$repo       = Services::live_session_repo();
		$ids        = array_map( static fn( Session $s ): int => $s->id, $sessions );
		$titles     = $repo->titles( $sessions, $lang );
		$next       = $past ? $repo->last_occurrences( $ids, $now ) : $repo->next_occurrences( $ids, $now );
		$orgs       = $repo->org_ids_many( $ids );
		$visibility = Services::live_visibility();
		JoinRoute::prime_context( $sessions );
		$user = self::user();
		$out  = array();
		foreach ( $sessions as $s ) {
			$editor = $visibility->can_edit( $s, $user );
			$out[]  = Presenter::session( $s, $titles[ $s->id ] ?? '', $next[ $s->id ] ?? null, $now, $editor, $editor || $visibility->can_join( $s, $user ), $orgs[ $s->id ] ?? array() );
		}
		return $out;
	}

	private static function input( \WP_REST_Request $request ): array {
		$out = array();
		foreach ( self::FIELDS as $field ) {
			if ( $request->has_param( $field ) ) {
				$out[ $field ] = $request->get_param( $field );
			}
		}
		if ( isset( $out['title'] ) && '' === $out['title'] && ! empty( $out['titles'] ) ) {
			unset( $out['title'] );
		}
		return $out;
	}

	private static function actor(): Actor {
		return Actor::admin( self::user() );
	}

	private static function now(): \DateTimeImmutable {
		return new \DateTimeImmutable( '@' . Clock::timestamp() );
	}
}
