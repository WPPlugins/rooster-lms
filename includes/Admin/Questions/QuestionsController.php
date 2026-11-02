<?php

namespace RoosterLMS\Admin\Questions;

use RoosterLMS\Admin\Quizzes\QuizzesPage;
use RoosterLMS\Assessment\QuestionType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\CourseBuilder\Rev;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\Rest\Args;
use RoosterLMS\Rest\Controller;
use RoosterLMS\UI\TreeTable;

defined( 'ABSPATH' ) || exit;

final class QuestionsController extends Controller {

	protected const ADMIN_MARKUP = true;

	public const UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

	public const ROUTES = array(
		'/quizzes/(?P<unit>\d+)/questions'       => array( 'GET', 'POST' ),
		'/quizzes/(?P<unit>\d+)/questions/order' => array( 'PATCH' ),
		'/quizzes/(?P<unit>\d+)/questions/bulk'  => array( 'POST' ),
		'/quizzes/(?P<unit>\d+)/questions/(?P<id>' . self::UUID . ')' => array( 'PATCH', 'DELETE' ),
		'/quizzes/(?P<unit>\d+)/questions/(?P<id>' . self::UUID . ')/duplicate' => array( 'POST' ),
		'/quizzes/(?P<unit>\d+)/questions/(?P<id>' . self::UUID . ')/copy' => array( 'POST' ),
		'/quizzes/(?P<unit>\d+)/questions/(?P<id>' . self::UUID . ')/release' => array( 'POST' ),
		'/quizzes/rows/(?P<row>g\d+)'            => array( 'GET' ),
		'/quizzes/rows'                          => array( 'GET' ),
		'/quizzes/(?P<unit>\d+)/preview'         => array( 'GET', 'POST' ),
	);

	public const BULK_OPS = array( 'category', 'points', 'difficulty', 'skill', 'delete', 'copy' );

	public const BULK_MAX = 200;

	protected function route( string $path, array $endpoints ): void {
		parent::route( $path, Args::strict( $path, $endpoints ) );
	}

	public function register_routes(): void {
		$unit  = Args::id( __( 'Quiz unit ID.', 'rooster-lms' ) );
		$id    = Args::schema(
			array(
				'description' => __( 'Question UUID.', 'rooster-lms' ),
				'type'        => 'string',
				'pattern'     => '^' . self::UUID . '$',
				'required'    => true,
			)
		);
		$uuid  = static fn( string $description ): array => Args::schema(
			array(
				'description' => $description,
				'type'        => 'string',
				'pattern'     => '^(' . self::UUID . ')?$',
				'default'     => '',
			)
		);
		$rev   = Args::schema(
			array(
				'description' => __( 'The rev of the question as the editor last saw it (a stale one answers 409).', 'rooster-lms' ),
				'type'        => 'string',
				'pattern'     => '^([0-9a-f]{16,64})?$',
				'default'     => '',
			)
		);
		$perm  = array( $this, 'can_author' );
		$types = array_map( static fn( QuestionType $t ): string => $t->slug(), QuestionType::cases() );
		$this->route(
			'/quizzes/(?P<unit>\d+)/questions',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => $perm,
					'args'                => array( 'unit' => $unit ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'add' ),
					'permission_callback' => $perm,
					'args'                => array(
						'unit'     => $unit,
						'type'     => Args::schema(
							array(
								'description' => __( 'Question type.', 'rooster-lms' ),
								'type'        => 'string',
								'enum'        => $types,
								'default'     => 'single',
							)
						),
						'category' => Args::integer( __( 'Question category (0 = none).', 'rooster-lms' ), 0, null, 0 ),
						'after'    => $uuid( __( 'Insert after this question.', 'rooster-lms' ) ),
						'position' => Args::integer( __( 'Insert at this 1-based position (the Undo of a delete).', 'rooster-lms' ), 0, 10000, 0 ),
						'attrs'    => Args::schema(
							array(
								'description' => __( 'The whole question (an Undo of a delete, a paste).', 'rooster-lms' ),
								'type'        => array( 'object', 'null' ),
								'default'     => null,
							)
						),
						'list'     => Args::schema(
							array(
								'description' => __( 'The list asking: "quizzes" adds the Quizzes list\'s row of the question and the quiz\'s counts.', 'rooster-lms' ),
								'type'        => 'string',
								'enum'        => array( '', 'quizzes' ),
								'default'     => '',
							)
						),
					),
				),
			)
		);
		$this->route(
			'/quizzes/(?P<unit>\d+)/questions/order',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'order' ),
					'permission_callback' => $perm,
					'args'                => array(
						'unit'     => $unit,
						'uuid'     => Args::schema(
							array(
								'description' => __( 'The question moved.', 'rooster-lms' ),
								'type'        => 'string',
								'pattern'     => '^' . self::UUID . '$',
								'required'    => true,
							)
						),
						'after'    => $uuid( __( 'The question before its new place.', 'rooster-lms' ) ),
						'before'   => $uuid( __( 'The question after its new place.', 'rooster-lms' ) ),
						'category' => Args::schema(
							array(
								'description' => __( 'Its category after the move (0 = none; absent = unchanged).', 'rooster-lms' ),
								'type'        => array( 'integer', 'null' ),
								'minimum'     => 0,
								'default'     => null,
							)
						),
					),
				),
			)
		);
		$this->route(
			'/quizzes/(?P<unit>\d+)/questions/bulk',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'bulk' ),
					'permission_callback' => $perm,
					'args'                => array(
						'unit'       => $unit,
						'op'         => Args::schema(
							array(
								'description' => __( 'What to do: category, points, difficulty, skill, delete or copy.', 'rooster-lms' ),
								'type'        => 'string',
								'enum'        => self::BULK_OPS,
								'required'    => true,
							)
						),
						'uuids'      => Args::schema(
							array(
								'description' => __( 'The questions.', 'rooster-lms' ),
								'type'        => 'array',
								'items'       => array(
									'type'    => 'string',
									'pattern' => '^' . self::UUID . '$',
								),
								'minItems'    => 1,
								'maxItems'    => self::BULK_MAX,
								'required'    => true,
							)
						),
						'category'   => Args::integer( __( 'The category to set (0 = none).', 'rooster-lms' ), 0, null, 0 ),
						'points'     => Args::schema(
							array(
								'description' => __( 'The points to set.', 'rooster-lms' ),
								'type'        => 'number',
								'minimum'     => 0,
								'maximum'     => 100,
								'default'     => 1,
							)
						),
						'to'         => Args::integer( __( 'The quiz to copy to.', 'rooster-lms' ), 0, null, 0 ),
						'move'       => Args::boolean( __( 'Remove the questions here after copying them.', 'rooster-lms' ), false ),
						'difficulty' => Args::integer( __( 'The difficulty to set, 1 to 5 (0 = not set).', 'rooster-lms' ), 0, 5, 0 ),
						'skill'      => Args::integer( __( 'The skill to set (0 = the skill of each question\'s category).', 'rooster-lms' ), 0, null, 0 ),
					),
				),
			)
		);
		$this->route(
			'/quizzes/(?P<unit>\d+)/questions/(?P<id>' . self::UUID . ')',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'patch' ),
					'permission_callback' => $perm,
					'args'                => array(
						'unit'      => $unit,
						'id'        => $id,
						'rev'       => $rev,
						'new_epoch' => Args::boolean( __( 'This change alters what the question asks: save a new version and start its calibration again.', 'rooster-lms' ), false ),
					) + self::field_args( $types ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete' ),
					'permission_callback' => $perm,
					'args'                => array(
						'unit' => $unit,
						'id'   => $id,
						'rev'  => $rev,
					),
				),
			)
		);
		$this->route(
			'/quizzes/(?P<unit>\d+)/questions/(?P<id>' . self::UUID . ')/duplicate',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'duplicate' ),
					'permission_callback' => $perm,
					'args'                => array(
						'unit' => $unit,
						'id'   => $id,
					),
				),
			)
		);
		$this->route(
			'/quizzes/(?P<unit>\d+)/questions/(?P<id>' . self::UUID . ')/copy',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'copy' ),
					'permission_callback' => $perm,
					'args'                => array(
						'unit'   => $unit,
						'id'     => $id,
						'to'     => Args::id( __( 'The quiz to copy to.', 'rooster-lms' ) ),
						'move'   => Args::boolean( __( 'Remove the question here after copying it.', 'rooster-lms' ), false ),
						'after'  => $uuid( __( 'A question of the destination to put it after.', 'rooster-lms' ) ),
						'before' => $uuid( __( 'A question of the destination to put it before.', 'rooster-lms' ) ),
					),
				),
			)
		);
		$this->route(
			'/quizzes/rows/(?P<row>g\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_rows' ),
					'permission_callback' => $perm,
					'args'                => array(
						'row' => Args::schema(
							array(
								'description' => __( 'The "Questions" row of a quiz in the Quizzes list (g<unit>).', 'rooster-lms' ),
								'type'        => 'string',
								'pattern'     => '^g\\d+$',
								'required'    => true,
							)
						),
					),
				),
			)
		);
		$this->register_rows_many();
		$this->register_preview( $unit );
		$this->route(
			'/quizzes/(?P<unit>\d+)/questions/(?P<id>' . self::UUID . ')/release',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'release' ),
					'permission_callback' => $perm,
					'args'                => array(
						'unit' => $unit,
						'id'   => $id,
					),
				),
			)
		);
	}

	public function release( \WP_REST_Request $request ) {
		return $this->with_store(
			$request,
			static function ( QuestionStore $store ) use ( $request ): \WP_REST_Response {
				$uuid  = strtolower( self::str( $request, 'id' ) );
				$attrs = $store->get( $uuid );
				$row   = QuestionRows::mirrored( $store->unit->id )[ $uuid ] ?? null;
				$done  = null === $row ? 0 : \RoosterLMS\Assessment\Quarantine::release( array( (int) $row['id'] ), self::actor() );
				return self::no_store(
					self::written( $store, $attrs ) + array(
						'released' => $done > 0,
						'message'  => $done > 0 ? __( 'Question released: learners are asked it again.', 'rooster-lms' ) : __( 'This question is not suspended.', 'rooster-lms' ),
					)
				);
			}
		);
	}

	private function register_preview( array $unit ): void {
		$question = Args::schema(
			array(
				'description' => __( 'Question UUID.', 'rooster-lms' ),
				'type'        => 'string',
				'pattern'     => '^' . self::UUID . '$',
				'required'    => true,
			)
		);
		$version  = Args::integer( __( 'A version ID of the question (0 = the current one).', 'rooster-lms' ), 0, null, 0 );
		$this->route(
			'/quizzes/(?P<unit>\d+)/preview',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'preview' ),
					'permission_callback' => array( $this, 'can_author' ),
					'args'                => array(
						'unit'     => $unit,
						'question' => $question,
						'version'  => $version,
						'lang'     => Args::schema(
							array(
								'description' => __( 'A language of the quiz\'s translations (\'\' = the default one).', 'rooster-lms' ),
								'type'        => 'string',
								'pattern'     => '^([a-zA-Z]{2,3}([_-][a-zA-Z0-9]{2,8})*)?$',
								'default'     => '',
							)
						),
						'shuffle'  => Args::schema(
							array(
								'description' => __( 'Shuffle the options: "" as the quiz says, "1" yes, "0" no.', 'rooster-lms' ),
								'type'        => 'string',
								'enum'        => array( '', '0', '1' ),
								'default'     => '',
							)
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'preview_check' ),
					'permission_callback' => array( $this, 'can_author' ),
					'args'                => array(
						'unit'     => $unit,
						'question' => $question,
						'version'  => $version,
						'response' => Args::schema(
							array(
								'description' => __( 'The answer, as a learner\'s: {o}, {o: []}, {g}, {t}, {m} or {r}.', 'rooster-lms' ),
								'type'        => 'object',
								'default'     => array(),
							)
						),
					),
				),
			)
		);
	}

	public function preview( \WP_REST_Request $request ) {
		return $this->with_store(
			$request,
			static fn( QuestionStore $store ): \WP_REST_Response => self::no_store( QuestionPreview::render( $store, self::str( $request, 'question' ), self::int( $request, 'version' ), self::str( $request, 'lang' ), self::str( $request, 'shuffle' ) ) )
		);
	}

	public function preview_check( \WP_REST_Request $request ) {
		$response = $request->get_param( 'response' );
		return $this->with_store(
			$request,
			static fn( QuestionStore $store ): \WP_REST_Response => self::no_store( QuestionPreview::check( $store, self::str( $request, 'question' ), self::int( $request, 'version' ), is_array( $response ) ? $response : array() ) )
		);
	}

	private function register_rows_many(): void {
		$this->route(
			'/quizzes/rows',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_rows_many' ),
					'permission_callback' => array( $this, 'can_author' ),
					'args'                => array(
						'rows' => Args::schema(
							array(
								'description' => __( 'The "Questions" rows of quizzes in the Quizzes list (g<unit>), comma separated, at most 25.', 'rooster-lms' ),
								'type'        => 'string',
								'pattern'     => '^g\\d{1,19}(,g\\d{1,19}){0,24}$',
								'required'    => true,
							)
						),
					),
				),
			)
		);
	}

	private static function field_args( array $types ): array {
		$any    = static fn( string $description, array $type ): array => Args::schema(
			array(
				'description' => $description,
				'type'        => $type,
				'default'     => null,
			)
		);
		$string = static fn( string $description ): array => $any( $description, array( 'string', 'null' ) );
		$list   = static fn( string $description ): array => $any( $description, array( 'array', 'null' ) );
		return array(
			'qtype'        => Args::schema(
				array(
					'description' => __( 'Question type.', 'rooster-lms' ),
					'type'        => array( 'string', 'null' ),
					'enum'        => array_merge( $types, array( null ) ),
					'default'     => null,
				)
			),
			'points'       => $any( __( 'Points (0–100).', 'rooster-lms' ), array( 'number', 'null' ) ),
			'text'         => $string( __( 'Question text (inline markup).', 'rooster-lms' ) ),
			'explanation'  => $string( __( 'Explanation shown with the correct answers.', 'rooster-lms' ) ),
			'hint'         => $string( __( 'Hint shown on request.', 'rooster-lms' ) ),
			'lowLabel'     => $string( __( 'Label of the lowest point (rating).', 'rooster-lms' ) ),
			'highLabel'    => $string( __( 'Label of the highest point (rating).', 'rooster-lms' ) ),
			'options'      => $list( __( 'Options [{uuid, label, correct, image}].', 'rooster-lms' ) ),
			'pairs'        => $list( __( 'Pairs [{uuid, label, matchUuid, matchLabel, image, matchImage}].', 'rooster-lms' ) ),
			'gaps'         => $list( __( 'Gaps [{uuid, answers, number}].', 'rooster-lms' ) ),
			'answers'      => $list( __( 'Accepted answers (short answer).', 'rooster-lms' ) ),
			'number'       => $any( __( 'Numeric answer {value, tolerance}.', 'rooster-lms' ), array( 'object', 'null' ) ),
			'fold'         => $any( __( 'Typed-answer matching {accents, homoglyphs}.', 'rooster-lms' ), array( 'object', 'null' ) ),
			'scale'        => $any( __( 'Rating scale {min, max}.', 'rooster-lms' ), array( 'object', 'null' ) ),
			'partial'      => $any( __( 'Partly right answers (null = the type\'s default).', 'rooster-lms' ), array( 'boolean', 'null' ) ),
			'revision'     => $any( __( 'Forced version counter.', 'rooster-lms' ), array( 'integer', 'null' ) ),
			'timeLimit'    => $any( __( 'Seconds to answer (null = the quiz\'s default).', 'rooster-lms' ), array( 'integer', 'null' ) ),
			'required'     => $any( __( 'Learners must answer it.', 'rooster-lms' ), array( 'boolean', 'null' ) ),
			'self'         => $any( __( 'A self-assessment rating.', 'rooster-lms' ), array( 'boolean', 'null' ) ),
			'image'        => $any( __( 'Attachment shown with the question (0 = none).', 'rooster-lms' ), array( 'integer', 'null' ) ),
			'category'     => $any( __( 'Question category (0 = none).', 'rooster-lms' ), array( 'integer', 'null' ) ),
			'gapSelect'    => $any( __( 'Fill the gaps: each gap a drop-down list of the words of the question (default true).', 'rooster-lms' ), array( 'boolean', 'null' ) ),
			'gapExtra'     => $list( __( 'Fill the gaps: extra words (wrong choices) of the drop-down lists.', 'rooster-lms' ) ),
			'interactive'  => Args::schema(
				array(
					'description' => __( 'Interactive rendering: on, off, or empty for the quiz\'s setting.', 'rooster-lms' ),
					'type'        => array( 'string', 'null' ),
					'enum'        => array( '', 'on', 'off', null ),
					'default'     => null,
				)
			),
			'media'        => $any( __( 'Attachment of a sound or video played with the question (0 = none).', 'rooster-lms' ), array( 'integer', 'null' ) ),
			'unitLabel'    => $string( __( 'Unit shown after a numeric answer.', 'rooster-lms' ) ),
			'slider'       => $any( __( 'Slider of a numeric answer {min, max, step} (null = none).', 'rooster-lms' ), array( 'object', 'null' ) ),
			'nps'          => $any( __( 'A recommend score (NPS): the rating runs from 0 to 10.', 'rooster-lms' ), array( 'boolean', 'null' ) ),
			'many'         => $any( __( 'Sort into groups: several items may share a group.', 'rooster-lms' ), array( 'boolean', 'null' ) ),
			'zones'        => $list( __( 'Areas on the image [{uuid, label, shape, coords, correct, matchUuid, matchLabel}].', 'rooster-lms' ) ),
			'passage'      => $string( __( 'Mark the words: the text, its right words between asterisks.', 'rooster-lms' ) ),
			'difficulty'   => $any( __( 'Difficulty from 1 (very easy) to 5 (very hard); 0 = not set.', 'rooster-lms' ), array( 'integer', 'null' ) ),
			'skill'        => $any( __( 'The question\'s own skill (0 = the skill of its category).', 'rooster-lms' ), array( 'integer', 'null' ) ),
			'expectedTime' => $any( __( 'Seconds a learner is expected to need (null = derived from the type and the text).', 'rooster-lms' ), array( 'integer', 'null' ) ),
			'family'       => $string( __( 'A variant of: the UUID of the family\'s first question in this quiz (\'\' = none).', 'rooster-lms' ) ),
			'extra'        => $any( __( 'The values of the extra metadata fields, by key.', 'rooster-lms' ), array( 'object', 'null' ) ),
		);
	}

	public function can_author( \WP_REST_Request $request ) {
		unset( $request );
		$type = get_post_type_object( PostTypes::QUIZ );
		return $this->can( null !== $type ? (string) $type->cap->edit_posts : QuizzesPage::CAP );
	}

	private static function actor(): Actor {
		return Actor::admin( self::user() );
	}

	private function with_store( \WP_REST_Request $request, callable $fn ) {
		return $this->run(
			$request,
			function () use ( $request, $fn ) {
				$store = QuestionStore::open( self::int( $request, 'unit' ), self::actor() );
				try {
					return $fn( $store );
				} catch ( StaleQuestion $e ) {
					$written = self::written( $store, $e->attrs );
					return Rev::stale(
						QuestionStore::rev( $e->attrs ),
						array(
							'question' => $written['question'],
							'rows'     => $written['rows'],
						)
					);
				}
			}
		);
	}

	public function index( \WP_REST_Request $request ) {
		return $this->with_store(
			$request,
			static function ( QuestionStore $store ): \WP_REST_Response {
				return self::no_store( self::index_payload( $store, false ) );
			}
		);
	}

	public static function parts( QuestionStore $store ): array {
		return array(
			'questions'  => $store->questions(),
			'mirrored'   => QuestionRows::mirrored( $store->unit->id ),
			'drawers'    => QuestionRows::drawers( $store ),
			'categories' => Services::question_categories()->all( true ),
			'skills'     => QuestionRows::skills(),
		);
	}

	public static function index_payload( QuestionStore $store, bool $with_targets = true, ?array $parts = null ): array {
		$parts      = $parts ?? self::parts( $store );
		$questions  = $parts['questions'];
		$mirrored   = $parts['mirrored'];
		$drawers    = $parts['drawers'];
		$categories = $parts['categories'];
		$list       = array();
		$position   = 0;
		foreach ( $questions as $attrs ) {
			++$position;
			$list[] = QuestionRows::payload( $attrs, $position, $mirrored, $drawers );
		}
		$draws = QuestionRows::draws( $store );
		$out   = array(
			'quiz'       => self::quiz_payload( $store, count( $questions ), $drawers ),
			'categories' => array_values(
				array_map(
					static fn( array $c ): array => array(
						'id'       => (int) $c['id'],
						'name'     => (string) $c['name'],
						'archived' => 3 === (int) $c['state'],
					),
					$categories
				)
			),
			'questions'  => $list,
			'order'      => array_keys( $questions ),
			'draws'      => $draws,
			'rows'       => TreeTable::rows_json( QuestionRows::rows( $store, $questions, $categories, $mirrored, $drawers ), QuestionRows::columns( $store->is_bank() ) ),
			'skills'     => array_values( $parts['skills'] ?? QuestionRows::skills() ),
			'fields'     => QuestionMetadata::fields(),
		);
		if ( $with_targets ) {
			$out['targets'] = QuestionRows::targets( $store->unit->id );
		}
		return $out;
	}

	public static function quiz_payload( QuestionStore $store, int $count, array $drawers ): array {
		$mode  = \RoosterLMS\Assessment\QuizMode::tryFrom( $store->unit->quiz_mode ) ?? \RoosterLMS\Assessment\QuizMode::GRADED;
		$users = array();
		foreach ( $drawers as $list ) {
			foreach ( $list as $quiz ) {
				$users[ $quiz['unit'] ] = true;
			}
		}
		$translations = array();
		foreach ( \RoosterLMS\I18n\Providers::current()->post_translations( $store->post_id ) as $code => $post_id ) {
			if ( (int) $post_id !== $store->post_id && (int) $post_id > 0 ) {
				$translations[] = array(
					'lang' => (string) $code,
					'name' => \RoosterLMS\I18n\Names::native_name( (string) $code ),
					'edit' => current_user_can( 'edit_post', (int) $post_id ) ? (string) get_edit_post_link( (int) $post_id, 'raw' ) : '',
					'post' => (int) $post_id,
				);
			}
		}
		return array(
			'unit'         => $store->unit->id,
			'post'         => $store->post_id,
			'title'        => html_entity_decode( (string) get_the_title( $store->post_id ), ENT_QUOTES, 'UTF-8' ),
			'mode'         => $mode->slug(),
			'mode_label'   => $mode->label(),
			'bank'         => $store->is_bank(),
			'survey'       => $store->is_survey(),
			'delivery'     => QuestionRows::delivery( $store ),
			'questions'    => $count,
			'drawers'      => count( $users ),
			'edit'         => (string) get_edit_post_link( $store->post_id, 'raw' ),
			'translations' => $translations,
			'rev'          => Rev::of( $store->order() ),
		);
	}

	private static function payload( QuestionStore $store, array $attrs ): array {
		$order    = $store->order();
		$position = array_search( $attrs['uuid'], $order, true );
		$mirrored = QuestionRows::mirrored( $store->unit->id );
		$drawers  = QuestionRows::drawers( $store );
		return QuestionRows::payload( $attrs, false === $position ? 0 : (int) $position + 1, $mirrored, $drawers );
	}

	private static function written( QuestionStore $store, array $attrs ): array {
		$order    = $store->order();
		$position = array_search( $attrs['uuid'], $order, true );
		$position = false === $position ? 0 : (int) $position + 1;
		$mirrored = QuestionRows::mirrored( $store->unit->id );
		$drawers  = QuestionRows::drawers( $store );
		return array(
			'question' => QuestionRows::payload( $attrs, $position, $mirrored, $drawers ),
			'rows'     => TreeTable::rows_json( array( QuestionRows::question_row( $store, $attrs, $position, $mirrored, $drawers ) ), QuestionRows::columns( $store->is_bank() ) ),
			'order'    => $order,
			'rev'      => Rev::of( $order ),
		);
	}

	public function add( \WP_REST_Request $request ) {
		return $this->with_store(
			$request,
			static function ( QuestionStore $store ) use ( $request ): \WP_REST_Response {
				$given = $request->get_param( 'attrs' );
				if ( is_array( $given ) && array() !== $given ) {
					if ( ! isset( $given['qtype'] ) ) {
						$given['qtype'] = self::str( $request, 'type' );
					}
					$attrs = QuestionStore::with_uuids( $given );
				} else {
					$attrs = QuestionStore::defaults( self::str( $request, 'type' ) );
					$cat   = self::int( $request, 'category' );
					if ( $cat > 0 ) {
						if ( ! isset( Services::question_categories()->all( true )[ $cat ] ) ) {
							DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'category' ) );
						}
						$attrs['category'] = $cat;
					}
				}
				if ( 'h5p' === (string) ( $attrs['qtype'] ?? '' ) && (int) ( $attrs['h5pContent'] ?? 0 ) <= 0 ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'content' ) );
				}
				$stored = $store->add( $attrs, self::str( $request, 'after' ), self::int( $request, 'position' ), self::actor() );
				$out    = self::written( $store, $stored );
				if ( 'quizzes' === self::str( $request, 'list' ) ) {
					$row             = QuestionRows::list_row( $store, (string) $stored['uuid'], $stored, Services::question_categories()->all( true ) );
					$out['list_row'] = TreeTable::rows_json( array( $row ), QuizzesPage::columns() )[0];
					$out['counts']   = self::counts( array( $store->unit->id ) );
				}
				return self::no_store( $out, 201 );
			}
		);
	}

	public function patch( \WP_REST_Request $request ) {
		return $this->with_store(
			$request,
			static function ( QuestionStore $store ) use ( $request ): \WP_REST_Response {
				$fields = array();
				foreach ( QuestionStore::FIELDS as $field ) {
					if ( $request->has_param( $field ) ) {
						$fields[ $field ] = $request->get_param( $field );
					}
				}
				$new_epoch = (bool) $request->get_param( 'new_epoch' );
				if ( array() === $fields && ! $new_epoch ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'field' ) );
				}
				$uuid  = strtolower( self::str( $request, 'id' ) );
				$attrs = $store->patch( $uuid, $fields, self::str( $request, 'rev' ), self::actor(), $new_epoch );
				$out   = self::written( $store, $attrs );
				$more  = self::cascaded( $store, $uuid );
				if ( array() !== $more ) {
					$out['questions'] = $more['questions'];
					$out['rows']      = array_merge( $out['rows'], $more['rows'] );
				}
				return self::no_store( $out );
			}
		);
	}

	private static function cascaded( QuestionStore $store, string $uuid ): array {
		$others = array_values( array_diff( $store->cascaded(), array( $uuid ) ) );
		if ( array() === $others ) {
			return array();
		}
		$all      = $store->questions();
		$order    = array_keys( $all );
		$mirrored = QuestionRows::mirrored( $store->unit->id );
		$drawers  = QuestionRows::drawers( $store );
		$list     = array();
		$rows     = array();
		foreach ( $others as $other ) {
			if ( isset( $all[ $other ] ) ) {
				$position = (int) array_search( $other, $order, true ) + 1;
				$list[]   = QuestionRows::payload( $all[ $other ], $position, $mirrored, $drawers );
				$rows[]   = QuestionRows::question_row( $store, $all[ $other ], $position, $mirrored, $drawers );
			}
		}
		return array(
			'questions' => $list,
			'rows'      => TreeTable::rows_json( $rows, QuestionRows::columns( $store->is_bank() ) ),
		);
	}

	public function delete( \WP_REST_Request $request ) {
		return $this->with_store(
			$request,
			static function ( QuestionStore $store ) use ( $request ): \WP_REST_Response {
				$gone  = $store->remove( strtolower( self::str( $request, 'id' ) ), self::str( $request, 'rev' ), self::actor() );
				$order = $store->order();
				return self::no_store(
					array(
						'question' => QuestionStore::normalise( $gone['attrs'] ),
						'position' => $gone['position'],
						'order'    => $order,
						'rev'      => Rev::of( $order ),
						'message'  => __( 'Question deleted.', 'rooster-lms' ),
					)
				);
			}
		);
	}

	public function order( \WP_REST_Request $request ) {
		return $this->with_store(
			$request,
			static function ( QuestionStore $store ) use ( $request ): \WP_REST_Response {
				$category = $request->get_param( 'category' );
				$attrs    = $store->move(
					strtolower( self::str( $request, 'uuid' ) ),
					strtolower( self::str( $request, 'after' ) ),
					strtolower( self::str( $request, 'before' ) ),
					null === $category ? null : (int) $category,
					self::actor()
				);
				return self::no_store( self::written( $store, $attrs ) );
			}
		);
	}

	public function duplicate( \WP_REST_Request $request ) {
		return $this->with_store(
			$request,
			static function ( QuestionStore $store ) use ( $request ): \WP_REST_Response {
				$copy = $store->duplicate( strtolower( self::str( $request, 'id' ) ), self::actor() );
				return self::no_store( self::written( $store, $copy ) + array( 'message' => __( 'Question duplicated.', 'rooster-lms' ) ), 201 );
			}
		);
	}

	public function copy( \WP_REST_Request $request ) {
		return $this->with_store(
			$request,
			static function ( QuestionStore $store ) use ( $request ): \WP_REST_Response {
				$move   = (bool) $request->get_param( 'move' );
				$result = $store->copy_to( strtolower( self::str( $request, 'id' ) ), self::int( $request, 'to' ), $move, self::actor(), strtolower( self::str( $request, 'after' ) ), strtolower( self::str( $request, 'before' ) ) );
				$to     = $result['to'];
				$order  = $store->order();
				$title  = html_entity_decode( (string) get_the_title( $to->post_id ), ENT_QUOTES, 'UTF-8' );
				return self::no_store(
					array(
						'question' => self::payload( $to, $result['question'] ),
						'to'       => array(
							'unit'  => $to->unit->id,
							'title' => $title,
							'url'   => QuestionRows::url( $to->unit->id ),
						),
						'moved'    => $move,
						'order'    => $order,
						'to_order' => $to->order(),
						'counts'   => self::counts( array( $store->unit->id, $to->unit->id ) ),
						'rev'      => Rev::of( $order ),
						'message'  => $move
							/* translators: %s: quiz title. */
							? sprintf( __( 'Moved to “%s”.', 'rooster-lms' ), $title )
							/* translators: %s: quiz title. */
							: sprintf( __( 'Copied to “%s”.', 'rooster-lms' ), $title ),
					),
					201
				);
			}
		);
	}

	public function list_rows( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$store = QuestionStore::open( (int) substr( self::str( $request, 'row' ), 1 ), self::actor() );
				return self::no_store( array( 'rows' => TreeTable::rows_json( QuestionRows::list_rows( $store ), QuizzesPage::columns() ) ) );
			}
		);
	}

	public function list_rows_many( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$rows   = array();
				$loaded = array();
				foreach ( array_slice( array_unique( explode( ',', self::str( $request, 'rows' ) ) ), 0, 25 ) as $row ) {
					try {
						$store = QuestionStore::open( (int) substr( $row, 1 ), self::actor() );
					} catch ( DomainError $e ) {
						continue;
					}
					foreach ( QuestionRows::list_rows( $store ) as $question ) {
						$question['parent'] = $row;
						$rows[]             = $question;
					}
					$loaded[] = $row;
				}
				return self::no_store(
					array(
						'rows'   => TreeTable::rows_json( $rows, QuizzesPage::columns() ),
						'loaded' => $loaded,
					)
				);
			}
		);
	}

	private static function counts( array $units ): array {
		$counts = QuestionRows::type_counts( $units );
		$out    = array();
		foreach ( array_values( array_unique( $units ) ) as $unit ) {
			$cells = QuestionRows::count_cells( $counts[ $unit ] ?? null );
			$out[] = array(
				'unit'      => (int) $unit,
				'questions' => (int) ( $counts[ $unit ]['total'] ?? 0 ),
				'types'     => wp_kses( $cells['types']['html'], \RoosterLMS\UI\Kses::admin() ),
				'points'    => $cells['points']['text'],
			);
		}
		return $out;
	}

	public function bulk( \WP_REST_Request $request ) {
		return $this->with_store(
			$request,
			static function ( QuestionStore $store ) use ( $request ): \WP_REST_Response {
				$op    = self::str( $request, 'op' );
				$uuids = array_values( array_unique( array_map( 'strtolower', array_filter( self::values( $request, 'uuids' ), 'is_string' ) ) ) );
				$all   = $store->questions();
				$known = array_values( array_filter( $uuids, static fn( string $u ): bool => isset( $all[ $u ] ) ) );
				$actor = self::actor();
				$extra = array();
				switch ( $op ) {
					case 'category':
						$cat = self::int( $request, 'category' );
						if ( $cat > 0 && ! isset( Services::question_categories()->all( true )[ $cat ] ) ) {
							DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'category' ) );
						}
						$store->patch_many( array_fill_keys( $known, array( 'category' => $cat ) ), $actor );
						break;
					case 'points':
						$points = $request->get_param( 'points' );
						$store->patch_many( array_fill_keys( $known, array( 'points' => is_numeric( $points ) ? (float) $points : 1.0 ) ), $actor );
						break;
					case 'difficulty':
						$store->patch_many( array_fill_keys( $known, array( 'difficulty' => self::int( $request, 'difficulty' ) ) ), $actor );
						break;
					case 'skill':
						$skill = self::int( $request, 'skill' );
						if ( $skill > 0 && ! isset( QuestionRows::skills( array( $skill ) )[ $skill ] ) ) {
							DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'skill' ) );
						}
						$store->patch_many( array_fill_keys( $known, array( 'skill' => $skill ) ), $actor );
						break;
					case 'delete':
						$extra['deleted'] = $store->remove_many( $known, $actor );
						break;
					default:
						$to = self::int( $request, 'to' );
						if ( $to <= 0 ) {
							DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'to' ) );
						}
						$result          = $store->copy_many( $known, $to, (bool) $request->get_param( 'move' ), $actor );
						$extra['to']     = array(
							'unit'  => $result['to']->unit->id,
							'title' => html_entity_decode( (string) get_the_title( $result['to']->post_id ), ENT_QUOTES, 'UTF-8' ),
							'url'   => QuestionRows::url( $result['to']->unit->id ),
						);
						$extra['copies'] = array_values( array_map( static fn( array $a ): string => (string) $a['uuid'], $result['copies'] ) );
				}
				$order    = $store->order();
				$after    = $store->questions();
				$mirrored = QuestionRows::mirrored( $store->unit->id );
				$drawers  = QuestionRows::drawers( $store );
				$rows     = array();
				$list     = array();
				foreach ( array_values( array_unique( array_merge( $known, $store->cascaded() ) ) ) as $uuid ) {
					if ( isset( $after[ $uuid ] ) ) {
						$position = (int) array_search( $uuid, $order, true ) + 1;
						$rows[]   = QuestionRows::question_row( $store, $after[ $uuid ], $position, $mirrored, $drawers );
						$list[]   = QuestionRows::payload( $after[ $uuid ], $position, $mirrored, $drawers );
					}
				}
				$count = count( $known );
				return self::no_store(
					$extra + array(
						'done'      => $known,
						'failed'    => array_values( array_diff( $uuids, $known ) ),
						'order'     => $order,
						'rev'       => Rev::of( $order ),
						'rows'      => TreeTable::rows_json( $rows, QuestionRows::columns( $store->is_bank() ) ),
						'questions' => $list,
						/* translators: %s: number of questions. */
						'message'   => sprintf( _n( '%s question changed.', '%s questions changed.', $count, 'rooster-lms' ), Format::number( $count ) ),
					)
				);
			}
		);
	}
}
