<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Account\Announcement;
use RoosterLMS\Account\AnnouncementRepository;
use RoosterLMS\Account\AnnouncementService;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;

defined( 'ABSPATH' ) || exit;

final class AnnouncementsController extends Controller {

	public function register_routes(): void {
		$content = array(
			'title' => Args::schema(
				array(
					'description' => __( 'Title.', 'rooster-lms' ),
					'type'        => 'string',
					'maxLength'   => AnnouncementService::TITLE_MAX,
				)
			),
			'body'  => array(
				'description'       => __( 'Text (p, br, strong, em, a, ul, ol, li).', 'rooster-lms' ),
				'type'              => 'string',
				'maxLength'         => AnnouncementService::BODY_MAX,
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => array( Args::class, 'raw_string' ),
			),
		);
		$this->route(
			'/announcements',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'mine' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array( 'lang' => Args::lang() ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array_merge(
						$content,
						array(
							'audience' => Args::schema(
								array(
									'description' => __( 'course:{course ID} or org:{organisation ID}.', 'rooster-lms' ),
									'type'        => 'string',
									'pattern'     => '^(course|org):[0-9]{1,20}$',
								)
							),
							'scope'    => Args::choice( array( 'course', 'org' ), 'course', __( 'Audience: a course\'s or an organisation\'s learners.', 'rooster-lms' ) ),
							'scope_id' => Args::optional_id( __( 'The course or organisation.', 'rooster-lms' ) ),
							'course'   => Args::optional_id( __( 'Inside an organisation: only the learners of this catalogue course.', 'rooster-lms' ) ),
							'notify'   => Args::boolean( __( 'Also send it by e-mail (when the site allows it).', 'rooster-lms' ), false ),
							'lang'     => Args::lang(),
						)
					),
				),
			)
		);
		$this->route(
			'/announcements/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array_merge(
						$content,
						array(
							'id'   => Args::id( __( 'Announcement ID.', 'rooster-lms' ) ),
							'lang' => Args::lang(),
						)
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'withdraw' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'id'   => Args::id( __( 'Announcement ID.', 'rooster-lms' ) ),
						'lang' => Args::lang(),
					),
				),
			)
		);
	}

	private function write( \WP_REST_Request $request, callable $callback ) {
		return $this->run(
			$request,
			static function () use ( $callback ) {
				try {
					$a = $callback();
				} catch ( DomainError $e ) {
					if ( ErrorCode::INVALID === $e->error && 'announcement_empty' === ( $e->data['reason'] ?? '' ) ) {
						return new \WP_Error(
							ErrorCode::INVALID->value,
							__( 'Write a title and a text.', 'rooster-lms' ),
							array(
								'status' => 400,
								'reason' => 'announcement_empty',
							)
						);
					}
					throw $e;
				}
				return self::no_store(
					array(
						'announcement' => $a->to_array(),
						'message'      => Announcement::PUBLISHED === $a->status ? __( 'Published.', 'rooster-lms' ) : __( 'Withdrawn.', 'rooster-lms' ),
					)
				);
			}
		);
	}

	public function mine( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static fn(): \WP_REST_Response => self::no_store( array( 'items' => array_map( static fn( Announcement $a ): array => $a->to_array(), AnnouncementRepository::by_author( self::user() ) ) ) )
		);
	}

	public function create( \WP_REST_Request $request ) {
		$scope    = self::str( $request, 'scope' );
		$scope_id = self::int( $request, 'scope_id' );
		$audience = self::str( $request, 'audience' );
		if ( 1 === preg_match( '/^(course|org):(\d+)$/', $audience, $m ) ) {
			$scope    = $m[1];
			$scope_id = (int) $m[2];
		}
		$type = 'org' === $scope ? Announcement::SCOPE_ORG : Announcement::SCOPE_COURSE;
		return $this->write(
			$request,
			static fn(): Announcement => AnnouncementService::publish(
				self::user(),
				$type,
				$scope_id,
				self::int( $request, 'course' ),
				self::str( $request, 'title' ),
				self::str( $request, 'body' ),
				(bool) $request->get_param( 'notify' )
			)
		);
	}

	public function update( \WP_REST_Request $request ) {
		return $this->write( $request, static fn(): Announcement => AnnouncementService::update( self::user(), self::int( $request, 'id' ), self::str( $request, 'title' ), self::str( $request, 'body' ) ) );
	}

	public function withdraw( \WP_REST_Request $request ) {
		return $this->write( $request, static fn(): Announcement => AnnouncementService::withdraw( self::user(), self::int( $request, 'id' ) ) );
	}
}
