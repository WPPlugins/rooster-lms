<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Assessment\Reports\ReportReason;
use RoosterLMS\Assessment\Reports\ReportStatus;
use RoosterLMS\Assessment\Reports\ReviewExtras;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

class QuizReportsController extends Controller {

	public const ROUTES = array(
		'/attempts/(?P<id>\d+)/reports' => array( 'POST' ),
		'/quiz-reports/(?P<id>\d+)'     => array( 'PATCH' ),
	);

	public function register_routes(): void {
		$slugs = array_map( static fn( ReportReason $r ): string => $r->slug(), ReportReason::cases() );
		$this->route(
			'/attempts/(?P<id>\d+)/reports',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'own_attempt' ),
					'args'                => array(
						'id'       => Args::id( __( 'Attempt ID.', 'rooster-lms' ) ),
						'question' => Args::integer( __( 'Question ID (0 = the whole attempt).', 'rooster-lms' ), 0, null, 0 ),
						'reason'   => Args::schema(
							array(
								'description' => __( 'What is wrong.', 'rooster-lms' ),
								'type'        => 'string',
								'enum'        => $slugs,
								'required'    => true,
							)
						),
						'message'  => Args::schema(
							array(
								'description' => __( 'Optional message, at most 1,000 characters.', 'rooster-lms' ),
								'type'        => 'string',
								'maxLength'   => \RoosterLMS\Assessment\Reports\QuizReports::MESSAGE_MAX,
								'default'     => '',
							)
						),
						'lang'     => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/quiz-reports/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'report_viewer' ),
					'args'                => array(
						'id'     => Args::id( __( 'Problem report ID.', 'rooster-lms' ) ),
						'reply'  => Args::schema(
							array(
								'description' => __( 'Reply to the learner (empty = no reply).', 'rooster-lms' ),
								'type'        => 'string',
								'maxLength'   => \RoosterLMS\Assessment\Reports\QuizReports::REPLY_MAX,
								'default'     => '',
							)
						),
						'status' => Args::choice( array( '', 'open', 'closed' ), '', __( 'Close or reopen the report (empty = unchanged).', 'rooster-lms' ) ),
						'lang'   => Args::lang(),
					),
				),
			)
		);
	}

	public function own_attempt( \WP_REST_Request $request ) {
		$logged = $this->logged_in( $request );
		if ( true !== $logged ) {
			return $logged;
		}
		$attempt = Services::attempt_repo()->get( self::int( $request, 'id' ) );
		if ( null === $attempt ) {
			return Errors::not_found();
		}
		$user = self::user();
		return $user === $attempt->user_id ? true : Errors::forbidden();
	}

	public function report_viewer( \WP_REST_Request $request ) {
		$logged = $this->logged_in( $request );
		if ( true !== $logged ) {
			return $logged;
		}
		$row     = Services::quiz_reports()->get( self::int( $request, 'id' ) );
		$attempt = null === $row ? null : Services::attempt_repo()->get( (int) $row['attempt_id'] );
		if ( null === $attempt ) {
			return Errors::not_found();
		}
		return Services::quiz_reports()->can_view( self::user(), $attempt ) ? true : Errors::forbidden();
	}

	public function create( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$reason = ReportReason::from_slug( self::str( $request, 'reason' ) ) ?? ReportReason::OTHER;
				$raw    = $request->get_param( 'message' );
				try {
					$row = Services::quiz_reports()->create( self::user(), self::int( $request, 'id' ), self::int( $request, 'question' ), $reason, is_string( $raw ) ? $raw : '' );
				} catch ( DomainError $e ) {
					return self::refusal( $e );
				}
				return self::no_store( self::shape( $row ) + array( 'html' => ReviewExtras::status_html( $row ) ), 201 );
			}
		);
	}

	public function update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$id     = self::int( $request, 'id' );
				$actor  = Actor::admin( self::user() );
				$reply  = $request->get_param( 'reply' );
				$status = ReportStatus::from_slug( self::str( $request, 'status' ) );
				$row    = null;
				if ( is_string( $reply ) && '' !== trim( $reply ) ) {
					$row = Services::quiz_reports()->reply( $id, $reply, $actor );
				}
				if ( null !== $status ) {
					$row = Services::quiz_reports()->set_status( $id, $status, $actor );
				}
				if ( null === $row ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'nothing' ) );
				}
				return self::no_store( self::shape( $row ) );
			}
		);
	}

	private static function shape( array $row ): array {
		return array(
			'id'          => (int) $row['id'],
			'attempt_id'  => (int) $row['attempt_id'],
			'question_id' => (int) $row['question_id'],
			'reason'      => ( ReportReason::tryFrom( (int) $row['reason'] ) ?? ReportReason::OTHER )->slug(),
			'status'      => ( ReportStatus::tryFrom( (int) $row['status'] ) ?? ReportStatus::OPEN )->slug(),
			'replied'     => '' !== (string) ( $row['reply'] ?? '' ),
		);
	}

	private static function refusal( DomainError $e ): \WP_Error {
		$reason = (string) ( $e->data['reason'] ?? '' );
		if ( ErrorCode::DUPLICATE === $e->error ) {
			return new \WP_Error( ErrorCode::DUPLICATE->value, __( 'You have already reported this, and it is still open.', 'rooster-lms' ), array( 'status' => 409 ) );
		}
		if ( ErrorCode::INVALID === $e->error && 'rate_limit' === $reason ) {
			return new \WP_Error( 'rooster_lms_rate_limited', __( 'You have sent the most reports allowed in one day. Try again tomorrow.', 'rooster-lms' ), array( 'status' => 429 ) );
		}
		if ( ErrorCode::INVALID === $e->error && 'too_long' === $reason ) {
			return new \WP_Error( ErrorCode::INVALID->value, __( 'The message is too long.', 'rooster-lms' ), array( 'status' => 400 ) );
		}
		return Errors::domain( $e );
	}
}
