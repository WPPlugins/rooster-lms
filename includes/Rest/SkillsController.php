<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Skills\FromCategories;
use RoosterLMS\Skills\Skill;
use RoosterLMS\Skills\SkillCsv;
use RoosterLMS\Skills\SkillService;

defined( 'ABSPATH' ) || exit;

final class SkillsController extends Controller {

	public const CAP = SkillService::CAP;

	public const READ_CAP = QuestionBanksController::CAP;

	public const MAX_BYTES = 2097152;

	protected function route( string $path, array $endpoints ): void {
		parent::route( $path, Args::strict( $path, $endpoints ) );
	}

	private static function fields( bool $create ): array {
		$label = static fn( string $description ): array => Args::schema(
			array(
				'description' => $description,
				'type'        => 'string',
				'maxLength'   => SkillService::LABEL_MAX,
			)
		);
		return array(
			'name'             => Args::name( $create ),
			'slug'             => Args::schema(
				array(
					'description' => __( 'Slug; empty to derive it from the name (it then follows the name).', 'rooster-lms' ),
					'type'        => 'string',
					'maxLength'   => 190,
				)
			),
			'code'             => $label( __( 'Curriculum code.', 'rooster-lms' ) ),
			'framework'        => $label( __( 'Framework label.', 'rooster-lms' ) ),
			'level_label'      => $label( __( 'Level label.', 'rooster-lms' ) ),
			'default_time_sec' => Args::schema(
				array(
					'description' => __( 'Base time of its questions in seconds (null = by question type).', 'rooster-lms' ),
					'type'        => array( 'integer', 'null' ),
					'minimum'     => 1,
					'maximum'     => SkillService::TIME_MAX,
				)
			),
			'mastery_theta'    => Args::schema(
				array(
					'description' => __( 'Mastery line in logits (null = the default).', 'rooster-lms' ),
					'type'        => array( 'number', 'null' ),
					'minimum'     => -SkillService::THETA_MAX,
					'maximum'     => SkillService::THETA_MAX,
				)
			),
		);
	}

	public function register_routes(): void {
		$this->route(
			'/skills',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_skills' ),
					'permission_callback' => array( $this, 'can_read' ),
					'args'                => array(
						'state'  => Args::choice( array( 'all', 'active' ), 'all', __( 'Every skill, or the active ones.', 'rooster-lms' ) ),
						'counts' => Args::boolean( __( 'Include the questions each skill is in force for.', 'rooster-lms' ), false ),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => self::fields( true ) + array(
						'parent_id' => Args::optional_id( __( 'Parent skill (0 = a root).', 'rooster-lms' ) ),
					),
				),
			)
		);
		$this->route(
			'/skills/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array( 'id' => Args::id( __( 'Skill ID.', 'rooster-lms' ) ) ) + self::fields( false ) + array(
						'archived' => Args::schema(
							array(
								'description' => __( 'Archived (true) or active (false).', 'rooster-lms' ),
								'type'        => 'boolean',
							)
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array( 'id' => Args::id( __( 'Skill ID.', 'rooster-lms' ) ) ),
				),
			)
		);
		$this->route(
			'/skills/(?P<id>\d+)/move',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'move' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'id'        => Args::id( __( 'Skill ID.', 'rooster-lms' ) ),
						'parent_id' => Args::integer( __( 'New parent (0 = a root).', 'rooster-lms' ), 0, null, null ),
						'position'  => Args::integer( __( '1-based position among the new siblings (0 = last).', 'rooster-lms' ), 0, null, 0 ),
					),
				),
			)
		);
		$this->route(
			'/skills/(?P<id>\d+)/prerequisites',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'prerequisites' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'id'         => Args::id( __( 'Skill ID.', 'rooster-lms' ) ),
						'prereq_ids' => Args::id_set( __( 'The skills to master first.', 'rooster-lms' ), SkillService::PREREQS_MAX, true ),
					),
				),
			)
		);
		$this->route(
			'/skills/export',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'export' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);
		$this->route(
			'/skills/import',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'import' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);
		$this->route(
			'/skills/categories',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'categories' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);
		$this->route(
			'/skills/categories/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'category_skill' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'id'       => Args::id( __( 'Question category ID.', 'rooster-lms' ) ),
						'skill_id' => Args::integer( __( 'The default skill of its questions (0 = none).', 'rooster-lms' ), 0, null, null ),
					),
				),
			)
		);
		$this->route(
			'/skills/from-categories',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'from_categories' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);
		$this->route(
			'/skills/from-categories/undo',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'undo_from_categories' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'pairs' => Args::schema(
							array(
								'description' => __( 'The pairs "Create skills from my question categories" made.', 'rooster-lms' ),
								'type'        => 'array',
								'required'    => true,
								'maxItems'    => FromCategories::UNDO_MAX,
								'items'       => array(
									'type'       => 'object',
									'properties' => array(
										'category_id' => array(
											'type'    => 'integer',
											'minimum' => 1,
										),
										'skill_id'    => array(
											'type'    => 'integer',
											'minimum' => 1,
										),
									),
								),
							)
						),
					),
				),
			)
		);
	}

	public function can_manage( \WP_REST_Request $request ) {
		unset( $request );
		return $this->can( self::CAP );
	}

	public function can_read( \WP_REST_Request $request ) {
		unset( $request );
		if ( get_current_user_id() <= 0 ) {
			return Errors::not_logged_in();
		}
		return current_user_can( self::CAP ) || current_user_can( self::READ_CAP ) ? true : Errors::forbidden(); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster capabilities (Core\Capabilities::SITE, the quiz type's primitive).
	}

	public function list_skills( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): array {
				return array( 'items' => self::items( 'active' === self::str( $request, 'state' ), (bool) $request->get_param( 'counts' ), $lang ) );
			}
		);
	}

	public function create( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$skill = Services::skills()->create( self::patch( $request ) + array( 'parent_id' => self::int( $request, 'parent_id' ) ), self::actor() );
				return new \WP_REST_Response( self::shape( $skill, $lang ), 201 );
			}
		);
	}

	public function update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): array {
				$patch = self::patch( $request );
				if ( $request->has_param( 'archived' ) && null !== $request->get_param( 'archived' ) ) {
					$patch['archived'] = (bool) $request->get_param( 'archived' );
				}
				return self::shape( Services::skills()->update( self::int( $request, 'id' ), $patch, self::actor() ), $lang );
			}
		);
	}

	public function delete( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$id = self::int( $request, 'id' );
				Services::skills()->delete( $id, self::actor() );
				return array(
					'outcome' => 'deleted',
					'id'      => $id,
				);
			}
		);
	}

	public function move( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static fn( string $lang ): array => self::shape( Services::skills()->move( self::int( $request, 'id' ), self::int( $request, 'parent_id' ), self::int( $request, 'position' ), self::actor() ), $lang )
		);
	}

	public function prerequisites( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static fn(): array => array( 'prereq_ids' => Services::skills()->set_prereqs( self::int( $request, 'id' ), array_map( 'intval', (array) $request->get_param( 'prereq_ids' ) ), self::actor() ) )
		);
	}

	public function export( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static fn(): array => array(
				'filename' => SkillCsv::filename(),
				'csv'      => ( new SkillCsv() )->to_string(),
			)
		);
	}

	public function import( \WP_REST_Request $request ) {
		$file = self::upload( $request, 'file', self::MAX_BYTES, array( 'csv', 'txt' ) );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		return $this->run(
			$request,
			static fn(): array => ( new SkillCsv() )->import( $file['path'], self::actor() )
		);
	}

	public function categories( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static fn(): array => array( 'items' => self::category_rows() )
		);
	}

	public function category_skill( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$skill    = self::int( $request, 'skill_id' );
				$category = Services::question_categories()->set_skill( self::int( $request, 'id' ), $skill > 0 ? $skill : null, self::actor() );
				return array(
					'id'       => (int) $category['id'],
					'name'     => (string) $category['name'],
					'skill_id' => (int) ( $category['skill_id'] ?? 0 ),
				);
			}
		);
	}

	public function from_categories( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static fn(): array => ( new FromCategories() )->create( self::actor() )
		);
	}

	public function undo_from_categories( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static fn(): array => ( new FromCategories() )->undo( array_values( (array) $request->get_param( 'pairs' ) ), self::actor() )
		);
	}

	public static function items( bool $active, bool $counts, string $lang ): array {
		$repo    = Services::skill_repo();
		$all     = $repo->all();
		$names   = $repo->names( array_keys( $all ), $lang );
		$prereqs = $repo->prereqs();
		$used    = $counts ? $repo->question_counts() : array();
		$path    = array();
		$out     = array();
		foreach ( $repo->tree() as $entry ) {
			$skill                   = $entry['skill'];
			$path[ $entry['depth'] ] = $names[ $skill->id ] ?? $skill->name;
			if ( $active && ! $skill->is_active() ) {
				continue;
			}
			$item = $skill->to_array( $names[ $skill->id ] ?? '' ) + array(
				'depth'      => $entry['depth'],
				'path'       => implode( ' › ', array_slice( $path, 0, $entry['depth'] + 1 ) ),
				'prereq_ids' => $prereqs[ $skill->id ] ?? array(),
			);
			if ( $counts ) {
				$item['questions'] = $used[ $skill->id ] ?? 0;
			}
			$out[] = $item;
		}
		return $out;
	}

	public static function category_rows(): array {
		$counts = array();
		foreach ( \RoosterLMS\Data\Db::rows( 'SELECT category_id, COUNT(*) AS n FROM %i WHERE category_id IS NOT NULL AND state IN (1, 4) GROUP BY category_id', \RoosterLMS\Data\Db::table( 'questions' ) ) as $row ) {
			$counts[ (int) $row['category_id'] ] = (int) $row['n'];
		}
		$out = array();
		foreach ( Services::question_categories()->all() as $category ) {
			$out[] = array(
				'id'        => (int) $category['id'],
				'name'      => (string) $category['name'],
				'skill_id'  => (int) ( $category['skill_id'] ?? 0 ),
				'questions' => $counts[ (int) $category['id'] ] ?? 0,
			);
		}
		return $out;
	}

	private static function patch( \WP_REST_Request $request ): array {
		$out = array();
		foreach ( array( 'name', 'slug', 'code', 'framework', 'level_label', 'default_time_sec', 'mastery_theta' ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$out[ $key ] = $request->get_param( $key );
			}
		}
		return $out;
	}

	private static function shape( Skill $skill, string $lang ): array {
		$repo = Services::skill_repo();
		return $skill->to_array( $repo->names( array( $skill->id ), $lang )[ $skill->id ] ?? '' ) + array(
			'path'       => $repo->path_label( $skill->id, $lang ),
			'prereq_ids' => $repo->prereqs()[ $skill->id ] ?? array(),
		);
	}

	private static function actor(): Actor {
		return Actor::admin( self::user() );
	}
}
