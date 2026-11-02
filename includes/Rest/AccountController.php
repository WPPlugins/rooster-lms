<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Account\Announcement;
use RoosterLMS\Account\AnnouncementRepository;
use RoosterLMS\Account\ProfileService;
use RoosterLMS\Admin\Home\Prefs;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\UI\PortalWidth;

defined( 'ABSPATH' ) || exit;

final class AccountController extends Controller {

	public function register_routes(): void {
		$text = static fn( string $description, int $max ): array => Args::schema(
			array(
				'description' => $description,
				'type'        => 'string',
				'maxLength'   => $max,
			)
		);
		$this->route(
			'/me/profile',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'profile' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array( 'lang' => Args::lang() ),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update_profile' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'first_name'       => $text( __( 'First name.', 'rooster-lms' ), 60 ),
						'last_name'        => $text( __( 'Last name.', 'rooster-lms' ), 60 ),
						'display_name'     => $text( __( 'Name shown to others (one of display_choices).', 'rooster-lms' ), 250 ),
						'email'            => $text( __( 'E-mail address.', 'rooster-lms' ), 254 ),
						'current_password' => array(
							'description'       => __( 'Current password (needed to change the e-mail address).', 'rooster-lms' ),
							'type'              => 'string',
							'sanitize_callback' => array( Args::class, 'raw_string' ),
						),
						'locale'           => $text( __( 'WordPress locale of the user\'s language (\'\' = the site default).', 'rooster-lms' ), 20 ),
						'lang'             => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/me/password',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'password' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'current' => self::secret( __( 'Current password.', 'rooster-lms' ) ),
						'new'     => self::secret( __( 'New password.', 'rooster-lms' ) ),
						'repeat'  => self::secret( __( 'New password again.', 'rooster-lms' ) ),
						'lang'    => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/me/sessions/others',
			array(
				array(
					'methods'             => array( \WP_REST_Server::CREATABLE, \WP_REST_Server::DELETABLE ),
					'callback'            => array( $this, 'sessions' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array( 'lang' => Args::lang() ),
				),
			)
		);
		$this->route(
			'/me/data-requests',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'data_request' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'type' => array_merge( Args::choice( array( 'export', 'erase' ), 'export', __( 'export: a copy of my data; erase: erase it.', 'rooster-lms' ) ), array( 'required' => true ) ),
						'lang' => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/me/layout',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'layout' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'portal_full' => Args::schema(
							array(
								'description' => __( 'The organisation portal takes the full width of the window.', 'rooster-lms' ),
								'type'        => 'boolean',
							)
						),
						'portal_pad'  => Args::schema(
							array(
								'description' => __( 'Its space on the left and on the right, in pixels.', 'rooster-lms' ),
								'type'        => 'integer',
								'minimum'     => 0,
								'maximum'     => PortalWidth::PAD_MAX,
							)
						),
						'lang'        => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/me/announcements',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'announcements' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array( 'lang' => Args::lang() ),
				),
			)
		);
	}

	private static function secret( string $description ): array {
		return array(
			'description'       => $description,
			'type'              => 'string',
			'required'          => true,
			'sanitize_callback' => array( Args::class, 'raw_string' ),
		);
	}

	private function account( \WP_REST_Request $request, callable $callback ) {
		return $this->run(
			$request,
			static function () use ( $callback ) {
				try {
					return self::no_store( (array) $callback() );
				} catch ( DomainError $e ) {
					$reason   = is_string( $e->data['reason'] ?? null ) ? (string) $e->data['reason'] : '';
					$messages = ProfileService::messages() + array( 'announcement_empty' => __( 'Write a title and a text.', 'rooster-lms' ) );
					if ( ErrorCode::INVALID === $e->error && isset( $messages[ $reason ] ) ) {
						return new \WP_Error(
							ErrorCode::INVALID->value,
							$messages[ $reason ],
							array(
								'status' => 'too_many' === $reason ? 429 : 400,
								'reason' => $reason,
							)
						);
					}
					throw $e;
				}
			}
		);
	}

	public function profile( \WP_REST_Request $request ) {
		return $this->account( $request, static fn(): array => ProfileService::profile( self::user() ) );
	}

	public function update_profile( \WP_REST_Request $request ) {
		$data = array();
		foreach ( array( 'first_name', 'last_name', 'display_name', 'email', 'current_password', 'locale' ) as $key ) {
			if ( null !== $request->get_param( $key ) ) {
				$data[ $key ] = self::str( $request, $key );
			}
		}
		return $this->account( $request, static fn(): array => ProfileService::update( self::user(), $data ) );
	}

	public function layout( \WP_REST_Request $request ) {
		$now   = PortalWidth::of( self::user() );
		$value = array(
			'full' => null === $request->get_param( 'portal_full' ) ? $now['full'] : (bool) $request->get_param( 'portal_full' ),
			'pad'  => null === $request->get_param( 'portal_pad' ) ? $now['pad'] : (int) $request->get_param( 'portal_pad' ),
		);
		return $this->account(
			$request,
			static function () use ( $value ): array {
				Prefs::set( self::user(), Prefs::PORTAL_WIDTH, $value );
				return $value + array( 'message' => __( 'Saved.', 'rooster-lms' ) );
			}
		);
	}

	public function password( \WP_REST_Request $request ) {
		return $this->account(
			$request,
			static function () use ( $request ): array {
				ProfileService::change_password( self::user(), self::str( $request, 'current' ), self::str( $request, 'new' ), self::str( $request, 'repeat' ) );
				return array(
					'changed' => true,
					'message' => __( 'Your password has been changed.', 'rooster-lms' ),
				);
			}
		);
	}

	public function sessions( \WP_REST_Request $request ) {
		return $this->account(
			$request,
			static fn(): array => array(
				'ended'   => ProfileService::end_other_sessions( self::user() ),
				'message' => __( 'You are logged out everywhere else.', 'rooster-lms' ),
			)
		);
	}

	public function data_request( \WP_REST_Request $request ) {
		return $this->account(
			$request,
			static fn(): array => array(
				'request_id' => ProfileService::data_request( self::user(), self::str( $request, 'type' ) ),
				'message'    => __( 'Check your e-mail to confirm the request.', 'rooster-lms' ),
			)
		);
	}

	public function announcements( \WP_REST_Request $request ) {
		return $this->account(
			$request,
			static fn(): array => array( 'items' => array_map( static fn( Announcement $a ): array => $a->to_array(), AnnouncementRepository::for_learner( self::user() ) ) )
		);
	}
}
