<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Assessment\Attempt;
use RoosterLMS\Assessment\AttemptService;
use RoosterLMS\Assessment\AttemptStart;
use RoosterLMS\Assessment\AttemptStatus;
use RoosterLMS\Assessment\Delivery;
use RoosterLMS\Assessment\Disclosure;
use RoosterLMS\Assessment\Practice;
use RoosterLMS\Assessment\QuestionStep;
use RoosterLMS\Assessment\QuizTry;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\AccessReason;
use RoosterLMS\Enrolment\StaffAccess;
use RoosterLMS\Events\FeedRate;

defined( 'ABSPATH' ) || exit;

final class AttemptsController extends Controller {

	public function register_routes(): void {
		$this->route(
			'/items/(?P<id>\d+)/attempts',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'start' ),
					'permission_callback' => array( $this, 'can_start' ),
					'args'                => array(
						'id'        => Args::id( __( 'Canonical curriculum item ID of the quiz placement.', 'rooster-lms' ) ),
						'device'    => Args::integer( __( 'Device class: 1 phone, 2 tablet, 3 desktop (0 = let the server decide from the request).', 'rooster-lms' ), 0, 3, 0 ),
						'tz_offset' => Args::schema(
							array(
								'description' => __( "The browser's timezone offset in minutes (Date.getTimezoneOffset()); kept within 14 hours.", 'rooster-lms' ),
								'type'        => 'integer',
								'default'     => 0,
							)
						),
						'lang'      => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/items/(?P<id>\d+)/try',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'try_quiz' ),
					'permission_callback' => array( $this, 'can_try' ),
					'args'                => array(
						'id'      => Args::id( __( 'Canonical curriculum item ID of the quiz placement.', 'rooster-lms' ) ),
						'answers' => Args::answers(),
						'lang'    => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/practice/check',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'practice' ),
					'permission_callback' => array( $this, 'can_practice' ),
					'args'                => array(
						'post'     => Args::id( __( 'The post whose content holds the question block.', 'rooster-lms' ) ),
						'question' => array(
							'description' => __( 'The question block\'s UUID.', 'rooster-lms' ),
							'type'        => 'string',
							'required'    => true,
							'maxLength'   => 64,
						),
						'answers'  => Args::answers(),
						'lang'     => Args::lang(),
						'try'      => array(
							'description' => __( 'Which try this check is (1 = the first), for a question block that gives tries.', 'rooster-lms' ),
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => 100,
							'default'     => 1,
						),
					),
				),
			)
		);
		$this->route(
			'/attempts/(?P<id>\d+)/submit',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'submit' ),
					'permission_callback' => array( $this, 'is_own_attempt' ),
					'args'                => array(
						'id'      => Args::id( __( 'Attempt ID.', 'rooster-lms' ) ),
						'token'   => Args::attempt_token(),
						'answers' => Args::answers(),
						'lang'    => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/attempts/(?P<id>\d+)/answers',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'answer' ),
					'permission_callback' => array( $this, 'is_own_attempt' ),
					'args'                => array(
						'id'         => Args::id( __( 'Attempt ID.', 'rooster-lms' ) ),
						'token'      => Args::attempt_token(),
						'question'   => Args::question_uuid(),
						'value'      => Args::response(),
						'measure'    => self::measure_arg(),
						'confidence' => Args::schema(
							array(
								'description' => __( 'How sure the learner is: 1 guessing, 2 think so, 3 sure (0 = not asked).', 'rooster-lms' ),
								'type'        => 'integer',
								'default'     => 0,
							)
						),
						'ext'        => Args::schema(
							array(
								'description' => __( 'Extension data an add-on\'s player script added (passed to the rooster_lms_answer_ext filter, never stored).', 'rooster-lms' ),
								'type'        => 'object',
								'default'     => array(),
							)
						),
						'lang'       => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/attempts/(?P<id>\d+)/position',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'position' ),
					'permission_callback' => array( $this, 'is_own_attempt' ),
					'args'                => array(
						'id'    => Args::id( __( 'Attempt ID.', 'rooster-lms' ) ),
						'token' => Args::attempt_token(),
						'seq'   => Args::optional_integer( __( 'Position to show (back navigation only); absent = resume.', 'rooster-lms' ), 1, 65535 ),
						'lang'  => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/attempts/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can_view' ),
					'args'                => array(
						'id'   => Args::id( __( 'Attempt ID.', 'rooster-lms' ) ),
						'lang' => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/me/attempts',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'mine' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'item'  => Args::id( __( 'Canonical curriculum item ID of the quiz placement.', 'rooster-lms' ) ),
						'cycle' => Args::integer( __( 'Enrolment cycle (0 = the current one).', 'rooster-lms' ), 0, null, 0 ),
						'lang'  => Args::lang(),
					),
				),
			)
		);
	}

	public function can_start( \WP_REST_Request $request ) {
		$user = self::user();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		$item_id  = self::int( $request, 'id' );
		$decision = Services::gate()->can_complete_item( $user, $item_id );
		if ( $decision->allowed || AccessReason::CONTENT_CONTROLLED === $decision->reason || \RoosterLMS\Enrolment\AccessGate::read_only_reason( $decision->reason ) ) {
			return true;
		}
		if ( AccessReason::NOT_ENROLLED === $decision->reason && StaffAccess::would_enrol( $user, $item_id ) ) {
			return true;
		}
		$item   = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		$viewer = null !== $item && Services::gate()->can_view_course( $user, $item->course_id )->allowed;
		return Errors::access( $decision, $viewer );
	}

	public function start( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$user = self::user();
				StaffAccess::ensure_for_item( $user, self::int( $request, 'id' ) );
				$device = AttemptService::device( self::int( $request, 'device' ), (string) $request->get_header( 'sec_ch_ua_mobile' ), (string) $request->get_header( 'user_agent' ) );
				$start  = Services::attempts()->start( $user, self::int( $request, 'id' ), $lang, Actor::learner( $user ), $device, self::int( $request, 'tz_offset' ) );
				$view   = $start->view->to_array();
				$data   = array(
					'attempt'       => Presenter::started_attempt( $start->attempt ),
					'resumed'       => $start->resumed,
					'unit_id'       => $view['unit_id'],
					'max_points'    => $view['max_points'],
					'questions'     => $view['questions'],
					'attempts_left' => Services::attempts()->attempts_left( $user, $start->attempt->item_id, $start->attempt->cycle ),
					'policy'        => self::policy_of( $start ),
				);
				if ( null !== $start->step ) {
					unset( $data['questions'] );
					$data['step'] = self::step( $start->step, $user, $lang );
				}
				return self::no_store( $data, $start->resumed ? 200 : 201 );
			}
		);
	}

	public function can_try( \WP_REST_Request $request ) {
		$item_id = self::int( $request, 'id' );
		$item    = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		if ( null === $item ) {
			return Errors::not_found();
		}
		return QuizTry::allowed( self::user(), $item ) ? true : Errors::forbidden();
	}

	public function try_quiz( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				if ( ! FeedRate::count( QuizTry::RATE_SUBJECT, QuizTry::rate_limit() ) ) {
					$response = new \WP_REST_Response(
						array(
							'code'    => 'rooster_lms_rate_limited',
							'message' => __( 'Too many requests. Try again later.', 'rooster-lms' ),
							'data'    => array( 'status' => 429 ),
						),
						429
					);
					$response->header( 'Retry-After', (string) FeedRate::WINDOW );
					$response->header( 'Cache-Control', 'no-store' );
					return $response;
				}
				$item_id = self::int( $request, 'id' );
				$item    = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ];
				$answers = $request->get_param( 'answers' );
				return self::no_store( QuizTry::check( $item, is_array( $answers ) ? $answers : array(), $lang ) );
			}
		);
	}

	public function can_practice( \WP_REST_Request $request ) {
		return null === Practice::in_post( self::int( $request, 'post' ), (string) $request->get_param( 'question' ) ) ? Errors::not_found() : true;
	}

	public function practice( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				if ( ! FeedRate::count( Practice::RATE_SUBJECT, Practice::rate_limit() ) ) {
					$response = new \WP_REST_Response(
						array(
							'code'    => 'rooster_lms_rate_limited',
							'message' => __( 'Too many requests. Try again later.', 'rooster-lms' ),
							'data'    => array( 'status' => 429 ),
						),
						429
					);
					$response->header( 'Retry-After', (string) FeedRate::WINDOW );
					$response->header( 'Cache-Control', 'no-store' );
					return $response;
				}
				$item = Practice::item( self::int( $request, 'post' ), (string) $request->get_param( 'question' ) );
				if ( null === $item ) {
					return Errors::not_found();
				}
				$question = $item['question'];
				$answers  = $request->get_param( 'answers' );
				$answers  = is_array( $answers ) ? $answers : array();
				if ( Practice::REVIEW !== Practice::presentation( $item['attrs'], $question ) ) {
					return self::no_store( Practice::check_tries( $question, $answers[ $question->uuid ] ?? array(), Practice::tries( $item['attrs'] ), max( 1, self::int( $request, 'try' ) ) ) );
				}
				return self::no_store( Practice::check( $question, $answers[ $question->uuid ] ?? array() ) );
			}
		);
	}

	public function answer( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$user    = self::user();
				$value   = $request->get_param( 'value' );
				$measure = $request->get_param( 'measure' );
				$ext     = $request->get_param( 'ext' );
				$step    = Services::sequential()->answer( self::int( $request, 'id' ), self::str( $request, 'token' ), self::str( $request, 'question' ), is_array( $value ) ? $value : array( 'value' => $value ), Actor::learner( $user ), is_array( $measure ) ? $measure : array(), self::int( $request, 'confidence' ), is_array( $ext ) ? $ext : array() );
				return self::no_store( self::step( $step, $user, $lang ) );
			}
		);
	}

	private static function measure_arg(): array {
		$ms = array( 'type' => array( 'number', 'null' ) );
		return Args::schema(
			array(
				'description' => __( 'What the player measured while the question was shown: hidden_ms, first_input_ms, last_change_ms (milliseconds), changes, help, blank.', 'rooster-lms' ),
				'type'        => 'object',
				'default'     => array(),
				'properties'  => array(
					'hidden_ms'      => $ms,
					'first_input_ms' => $ms,
					'last_change_ms' => $ms,
					'changes'        => array( 'type' => 'number' ),
					'help'           => array( 'type' => 'boolean' ),
					'blank'          => array( 'type' => 'boolean' ),
				),
			)
		);
	}

	public function position( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$user  = self::user();
				$actor = Actor::learner( $user );
				$seq   = $request->get_param( 'seq' );
				$step  = null === $seq
					? Services::sequential()->current( self::int( $request, 'id' ), self::str( $request, 'token' ), $actor )
					: Services::sequential()->move( self::int( $request, 'id' ), self::str( $request, 'token' ), (int) $seq, $actor );
				return self::no_store( self::step( $step, $user, $lang ) );
			}
		);
	}

	public function is_own_attempt( \WP_REST_Request $request ) {
		$user = self::user();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		$attempt = Services::attempt_repo()->get( self::int( $request, 'id' ) );
		return null !== $attempt && $attempt->user_id === $user ? true : Errors::not_found();
	}

	public function submit( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$user    = self::user();
				$answers = $request->get_param( 'answers' );
				$outcome = Services::attempts()->submit( self::int( $request, 'id' ), self::str( $request, 'token' ), is_array( $answers ) ? $answers : array(), Actor::learner( $user ) );
				if ( Services::learner_view()->hides( $outcome->attempt, $user ) ) {
					$data            = Presenter::outcome( $outcome, array(), '' );
					$data['attempt'] = Services::learner_view()->attempt( $outcome->attempt, Actor::learner( $user ) );
					$data['review']  = null;
					return self::no_store( $data );
				}
				list( $review, $html ) = self::review( $outcome->attempt, $user, $lang );
				return self::no_store( Presenter::outcome( $outcome, $review, $html ) );
			}
		);
	}

	public function can_view( \WP_REST_Request $request ) {
		$user = self::user();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		$attempt = Services::attempt_repo()->get( self::int( $request, 'id' ) );
		if ( null !== $attempt && ( $attempt->user_id === $user || Services::review()->is_grader( $attempt, $user ) ) ) {
			return true;
		}
		return Errors::not_found();
	}

	public function show( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response|\WP_Error {
				$attempt = Services::attempt_repo()->get( self::int( $request, 'id' ) );
				if ( null === $attempt ) {
					return Errors::not_found();
				}
				list( $review, $html ) = self::review( $attempt, self::user(), $lang );
				return self::no_store( array_merge( $review, array( 'html' => $html ) ) );
			}
		);
	}

	public function mine( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$user    = self::user();
				$item_id = self::int( $request, 'item' );
				$cycle   = self::int( $request, 'cycle' );
				$item    = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
				if ( null === $item ) {
					return self::no_store(
						array(
							'item_id'       => $item_id,
							'cycle'         => max( 1, $cycle ),
							'attempts'      => array(),
							'attempts_left' => 0,
						)
					);
				}
				if ( $cycle <= 0 ) {
					$enrolment = Services::enrolment_repo()->for_user( $user, array( $item->course_id ) )[ $item->course_id ] ?? null;
					$cycle     = null === $enrolment ? 1 : max( 1, $enrolment->cycle );
				}
				$attempts = Services::attempt_repo()->for_learner( $user, $item_id, $cycle );
				$view     = Services::learner_view();
				$actor    = Actor::learner( $user );
				return self::no_store(
					array(
						'item_id'       => $item_id,
						'cycle'         => $cycle,
						'attempts'      => array_map( static fn( Attempt $a ): array => $view->attempt( $a, $actor ), $attempts ),
						'attempts_left' => Services::attempts()->attempts_left( $user, $item_id, $cycle ),
					)
				);
			}
		);
	}

	public static function review( Attempt $attempt, int $viewer, string $lang ): array {
		return Services::learner_view()->review( $attempt, $viewer, $lang );
	}

	private static function step( QuestionStep $step, int $user, string $lang ): array {
		$data = $step->to_array();
		if ( $step->done ) {
			$attempt = $step->attempt;
			if ( Services::learner_view()->hides( $attempt, $user ) ) {
				$data['attempt'] = array_merge( $data['attempt'], Services::learner_view()->withheld_array( $attempt ) );
				$data['review']  = null;
			} elseif ( Disclosure::AFTER_WINDOW !== $attempt->disclosure && AttemptStatus::OPEN !== $attempt->status ) {
				list( $review, $html ) = self::review( $attempt, $user, $lang );
				$data['review']        = $review;
				$data['review_html']   = $html;
			}
		}
		return $data;
	}

	private static function policy_of( AttemptStart $start ): ?array {
		if ( null === $start->policy ) {
			return null;
		}
		$out    = $start->policy->to_learner_array();
		$limits = array();
		if ( Delivery::SEQUENTIAL === $start->attempt->delivery ) {
			foreach ( Services::attempt_repo()->answers( $start->attempt->id ) as $answer ) {
				$limits[] = (int) $answer['limit_ms'];
			}
		}
		$out['delivery']   = $start->attempt->delivery->slug();
		$out['disclosure'] = $start->attempt->disclosure->slug();
		$out['release_at'] = $start->attempt->release_at;
		$out['limits']     = array(
			'min'      => array() === $limits ? 0 : min( $limits ),
			'max'      => array() === $limits ? 0 : max( $limits ),
			'total_ms' => array_sum( $limits ),
		);
		return $out;
	}
}
