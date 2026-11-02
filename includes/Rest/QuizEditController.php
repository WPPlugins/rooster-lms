<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Assessment\QuizVersions;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;

defined( 'ABSPATH' ) || exit;

final class QuizEditController extends Controller {

	public function register_routes(): void {
		$this->route(
			'/quiz-posts/(?P<post>\d+)/impact',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'impact' ),
					'permission_callback' => array( $this, 'can_edit_post' ),
					'args'                => array(
						'post'    => Args::id( __( 'Quiz post ID.', 'rooster-lms' ) ),
						'content' => Args::post_content(),
						'lang'    => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/quiz-posts/(?P<post>\d+)/questions',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'questions' ),
					'permission_callback' => array( $this, 'can_edit_post' ),
					'args'                => array(
						'post' => Args::id( __( 'Quiz post ID.', 'rooster-lms' ) ),
						'lang' => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/questions/(?P<id>\d+)/versions',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'versions' ),
					'permission_callback' => array( $this, 'can_edit_question' ),
					'args'                => array(
						'id'   => Args::id( __( 'Question ID.', 'rooster-lms' ) ),
						'lang' => Args::lang(),
					),
				),
			)
		);
	}

	public function can_edit_post( \WP_REST_Request $request ) {
		$user = self::user();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		$post_id = self::int( $request, 'post' );
		if ( PostTypes::QUIZ !== get_post_type( $post_id ) ) {
			return Errors::not_found();
		}
		return Users::can( $user, 'edit_post', $post_id ) ? true : Errors::forbidden();
	}

	public function can_edit_question( \WP_REST_Request $request ) {
		$user = self::user();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		$post_id = self::question_post( self::int( $request, 'id' ) );
		if ( $post_id <= 0 ) {
			return Errors::not_found();
		}
		return Users::can( $user, 'edit_post', $post_id ) ? true : Errors::forbidden();
	}

	public function impact( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$content = $request->get_param( 'content' );
				return self::no_store( Services::quiz_impact()->analyse( self::int( $request, 'post' ), is_string( $content ) ? $content : '', self::org_actor() ) );
			}
		);
	}

	public function questions( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$post_id = self::int( $request, 'post' );
				$unit_id = Services::unit_repo()->id_for_post( $post_id );
				$unit    = $unit_id > 0 ? ( Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null ) : null;
				if ( null === $unit ) {
					return self::no_store(
						array(
							'unit_id'        => 0,
							'home_post_id'   => 0,
							'is_home'        => false,
							'mode'           => 'graded',
							'questions'      => array(),
							'pending'        => null,
							'reevaluate_url' => '',
						)
					);
				}
				return self::no_store(
					array(
						'unit_id'        => $unit_id,
						'home_post_id'   => (int) $unit->home_post_id,
						'is_home'        => (int) $unit->home_post_id === $post_id,
						'mode'           => Services::quizzes()->settings( $unit_id )->mode->slug(),
						'questions'      => Services::quiz_versions()->questions( $unit_id ),
						'pending'        => Services::reevaluations()->pending( $unit_id ),
						'reevaluate_url' => QuizVersions::reevaluate_url( $unit_id ),
					)
				);
			}
		);
	}

	public function versions( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response|\WP_Error {
				$out = Services::quiz_versions()->versions( self::int( $request, 'id' ) );
				return null === $out ? Errors::not_found() : self::no_store( $out );
			}
		);
	}

	private static function question_post( int $question_id ): int {
		if ( $question_id <= 0 ) {
			return 0;
		}
		$post = Db::value( 'SELECT u.home_post_id FROM %i q JOIN %i u ON u.id = q.unit_id WHERE q.id = %d', Db::table( 'questions' ), Db::table( 'units' ), $question_id );
		return null === $post ? 0 : (int) $post;
	}
}
