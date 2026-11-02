<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class QuestionBanksController extends Controller {

	public const CAP = 'edit_rooster_quizzes';

	protected function route( string $path, array $endpoints ): void {
		parent::route( $path, Args::strict( $path, $endpoints ) );
	}

	public function register_routes(): void {
		$this->route(
			'/question-categories',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'categories' ),
					'permission_callback' => array( $this, 'can_author' ),
					'args'                => array(
						'archived' => Args::boolean( __( 'Include archived categories.', 'rooster-lms' ), false ),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_category' ),
					'permission_callback' => array( $this, 'can_author' ),
					'args'                => array(
						'name' => Args::name( true ),
						'slug' => Args::slug(),
					),
				),
			)
		);
		$this->route(
			'/question-categories/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update_category' ),
					'permission_callback' => array( $this, 'can_author' ),
					'args'                => array(
						'id'       => Args::id( __( 'Question category ID.', 'rooster-lms' ) ),
						'name'     => Args::name( false ),
						'archived' => array(
							'description' => __( 'Archived (true) or active (false).', 'rooster-lms' ),
							'type'        => 'boolean',
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_category' ),
					'permission_callback' => array( $this, 'can_author' ),
					'args'                => array(
						'id' => Args::id( __( 'Question category ID.', 'rooster-lms' ) ),
					),
				),
			)
		);
		$this->route(
			'/question-banks',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'banks' ),
					'permission_callback' => array( $this, 'can_author' ),
				),
			)
		);
		$this->route(
			'/question-banks/(?P<unit>\d+)/depth',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'depth' ),
					'permission_callback' => array( $this, 'can_author' ),
					'args'                => array(
						'unit' => Args::id( __( 'Bank or quiz unit ID.', 'rooster-lms' ) ),
					),
				),
			)
		);
		$this->route(
			'/quizzes/(?P<unit>\d+)/draws',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'draws' ),
					'permission_callback' => array( $this, 'can_author' ),
					'args'                => array(
						'unit' => Args::id( __( 'Quiz unit ID.', 'rooster-lms' ) ),
					),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'set_draws' ),
					'permission_callback' => array( $this, 'can_author' ),
					'args'                => array(
						'unit'  => Args::id( __( 'Quiz unit ID.', 'rooster-lms' ) ),
						'draws' => array(
							'description' => __( 'The draws in order: {bank_unit_id, category_id (0 = any), count, difficulty_min and difficulty_max (1-5, 0 = open), skill_id (0 = any), kind (0 random, drawn at start; 1 chosen as the learner answers, count = the most questions)}.', 'rooster-lms' ),
							'type'        => 'array',
							'required'    => true,
							'maxItems'    => \RoosterLMS\Assessment\Banks::MAX_DRAWS,
							'items'       => array(
								'type'       => 'object',
								'properties' => array(
									'bank_unit_id'   => array(
										'type'    => 'integer',
										'minimum' => 1,
									),
									'category_id'    => array(
										'type'    => 'integer',
										'minimum' => 0,
									),
									'count'          => array(
										'type'    => 'integer',
										'minimum' => 1,
										'maximum' => \RoosterLMS\Assessment\Banks::MAX_COUNT,
									),
									'difficulty_min' => array(
										'type'    => 'integer',
										'minimum' => 0,
										'maximum' => \RoosterLMS\Assessment\Banks::DIFFICULTY_MAX,
									),
									'difficulty_max' => array(
										'type'    => 'integer',
										'minimum' => 0,
										'maximum' => \RoosterLMS\Assessment\Banks::DIFFICULTY_MAX,
									),
									'skill_id'       => array(
										'type'    => 'integer',
										'minimum' => 0,
									),
									'kind'           => array(
										'type'    => 'integer',
										'minimum' => 0,
										'maximum' => \RoosterLMS\Assessment\Banks::KIND_ADAPTIVE,
									),
								),
							),
						),
					),
				),
			)
		);
	}

	public function can_author( \WP_REST_Request $request ) {
		unset( $request );
		return $this->can( self::CAP );
	}

	public function categories( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static fn(): array => array( 'items' => array_map( array( self::class, 'category' ), array_values( Services::question_categories()->all( (bool) $request->get_param( 'archived' ) ) ) ) )
		);
	}

	public function create_category( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static fn(): \WP_REST_Response => new \WP_REST_Response( self::category( Services::question_categories()->create( self::str( $request, 'name' ), self::actor(), self::str( $request, 'slug' ) ) ), 201 )
		);
	}

	public function update_category( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$id       = self::int( $request, 'id' );
				$category = Services::question_categories()->get( $id );
				if ( null === $category ) {
					\RoosterLMS\Domain\DomainError::raise( \RoosterLMS\Domain\ErrorCode::NOT_FOUND );
				}
				if ( $request->has_param( 'name' ) ) {
					$category = Services::question_categories()->rename( $id, self::str( $request, 'name' ), self::actor() );
				}
				if ( $request->has_param( 'archived' ) ) {
					$category = Services::question_categories()->archive( $id, (bool) $request->get_param( 'archived' ), self::actor() );
				}
				return self::category( $category );
			}
		);
	}

	public function delete_category( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$id = self::int( $request, 'id' );
				Services::question_categories()->delete( $id, self::actor() );
				return array(
					'outcome' => 'deleted',
					'id'      => $id,
				);
			}
		);
	}

	public function banks( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function (): array {
				$out = array();
				foreach ( Services::banks()->banks( get_current_user_id() ) as $bank ) {
					$categories = array();
					foreach ( $bank['categories'] as $id => $n ) {
						$categories[] = array(
							'category_id' => (int) $id,
							'questions'   => (int) $n,
						);
					}
					$bank['categories'] = $categories;
					$out[]              = $bank;
				}
				return array( 'items' => $out );
			}
		);
	}

	public function draws( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$unit = self::int( $request, 'unit' );
				$quiz = Services::unit_repo()->get_many( array( $unit ) )[ $unit ] ?? null;
				if ( null === $quiz ) {
					\RoosterLMS\Domain\DomainError::raise( \RoosterLMS\Domain\ErrorCode::NOT_FOUND );
				}
				\RoosterLMS\Domain\Authorize::edit_post( self::actor(), (int) $quiz->home_post_id );
				return array( 'items' => Services::banks()->draws( $unit ) );
			}
		);
	}

	public function depth( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): array {
				$unit = self::int( $request, 'unit' );
				$quiz = Services::unit_repo()->get_many( array( $unit ) )[ $unit ] ?? null;
				if ( null === $quiz || \RoosterLMS\Content\UnitType::QUIZ !== $quiz->type ) {
					\RoosterLMS\Domain\DomainError::raise( \RoosterLMS\Domain\ErrorCode::NOT_FOUND );
				}
				\RoosterLMS\Domain\Authorize::edit_post( self::actor(), (int) $quiz->home_post_id );
				return Services::banks()->depth( $unit, $lang );
			}
		);
	}

	public function set_draws( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static fn(): array => array( 'items' => Services::banks()->set_draws( self::int( $request, 'unit' ), (array) $request->get_param( 'draws' ), self::actor() ) )
		);
	}

	private static function category( array $c ): array {
		return array(
			'id'       => (int) $c['id'],
			'slug'     => (string) $c['slug'],
			'name'     => (string) $c['name'],
			'archived' => 3 === (int) $c['state'],
		);
	}

	private static function actor(): Actor {
		return Actor::admin( self::user() );
	}
}
