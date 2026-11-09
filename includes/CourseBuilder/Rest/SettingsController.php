<?php

namespace RoosterLMS\CourseBuilder\Rest;

defined( 'ABSPATH' ) || exit;

use RoosterLMS\Admin\Connections\CourseConnectionsBox;
use RoosterLMS\Admin\CourseLinksBox;
use RoosterLMS\Assessment\QuizCompletion;
use RoosterLMS\Content\CompletionRule;
use RoosterLMS\Content\Course;
use RoosterLMS\Content\CourseSettings;
use RoosterLMS\Content\CourseStaffService;
use RoosterLMS\Content\CourseVisibility;
use RoosterLMS\Content\Delivery;
use RoosterLMS\Content\EnrolPolicy;
use RoosterLMS\Content\ItemRules;
use RoosterLMS\Content\Prerequisite;
use RoosterLMS\Content\PrereqRule;
use RoosterLMS\Content\StaffRole;
use RoosterLMS\Content\Taxonomies;
use RoosterLMS\Content\UnlockRule;
use RoosterLMS\Core\InstructorCaps;
use RoosterLMS\CourseBuilder\Access;
use RoosterLMS\CourseBuilder\Boot;
use RoosterLMS\CourseBuilder\Rev;
use RoosterLMS\CourseBuilder\Settings\CourseModes;
use RoosterLMS\CourseBuilder\Settings\Revs;
use RoosterLMS\CourseBuilder\Settings\RevGuard;
use RoosterLMS\CourseBuilder\Settings\Sections;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Plans\PlanService;
use RoosterLMS\Rest\Args;
use RoosterLMS\Rest\Controller;
use RoosterLMS\Rest\Errors;

final class SettingsController extends Controller {

	public const ROUTES = array(
		'/courses/(?P<id>\d+)/builder/settings/(?P<section>[a-z][a-z0-9_-]{0,31})' => array( 'GET' ),
		'/courses/(?P<id>\d+)/builder/settings'                                     => array( 'PATCH' ),
		'/courses/(?P<id>\d+)/builder/prerequisites'                                => array( 'PUT' ),
		'/courses/(?P<id>\d+)/builder/staff'                                        => array( 'PUT' ),
		'/courses/(?P<id>\d+)/builder/links'                                        => array( 'PUT' ),
		'/courses/(?P<id>\d+)/builder/drip'                                         => array( 'PATCH' ),
		'/courses/(?P<id>\d+)/builder/plans'                                        => array( 'PUT' ),
		'/courses/(?P<id>\d+)/builder/post'                                         => array( 'PATCH' ),
	);

	protected function route( string $path, array $endpoints ): void {
		parent::route( $path, Args::strict( $path, $endpoints ) );
	}

	public function register_routes(): void {
		$course   = Args::id( __( 'Course ID.', 'rooster-lms' ) );
		$enum     = static fn( string $description, array $values ): array => Args::schema(
			array(
				'description' => $description,
				'type'        => 'string',
				'enum'        => $values,
				'default'     => null,
			)
		);
		$int      = static fn( string $description, int $min, int $max ): array => Args::schema(
			array(
				'description' => $description,
				'type'        => 'integer',
				'minimum'     => $min,
				'maximum'     => $max,
				'default'     => null,
			)
		);
		$bool     = static fn( string $description ): array => Args::schema(
			array(
				'description' => $description,
				'type'        => 'boolean',
				'default'     => null,
			)
		);
		$text     = static fn( string $description, int $max ): array => Args::schema(
			array(
				'description' => $description,
				'type'        => 'string',
				'maxLength'   => $max,
				'default'     => null,
			)
		);
		$slugs    = static fn( array $cases ): array => array_map( static fn( $c ): string => $c->slug(), $cases );
		$lower    = static fn( array $cases ): array => array_map( static fn( $c ): string => strtolower( $c->name ), $cases );
		$sections = Sections::KEYS;
		$this->route(
			'/courses/(?P<id>\d+)/builder/settings/(?P<section>[a-z][a-z0-9_-]{0,31})',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'section' ),
					'permission_callback' => array( $this, 'can_build' ),
					'args'                => array(
						'id'      => $course,
						'section' => Args::schema(
							array(
								'description' => __( 'Settings section (main, access, prerequisites, certificate, page, staff, links, live, exams, connections).', 'rooster-lms' ),
								'type'        => 'string',
								'enum'        => $sections,
								'required'    => true,
							)
						),
						'lang'    => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/courses/(?P<id>\d+)/builder/settings',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'settings' ),
					'permission_callback' => array( $this, 'can_build' ),
					'args'                => array(
						'id'                  => $course,
						'visibility'          => $enum( __( 'Who sees the course.', 'rooster-lms' ), $slugs( CourseVisibility::cases() ) ),
						'enrol_policy'        => $enum( __( 'How learners get it.', 'rooster-lms' ), $slugs( EnrolPolicy::cases() ) ),
						'completion_rule'     => $enum( __( 'When it counts as completed.', 'rooster-lms' ), $lower( CompletionRule::cases() ) ),
						'completion_percent'  => $int( __( 'Percentage of the percentage rule.', 'rooster-lms' ), 1, 100 ),
						'certificate_tpl_id'  => $int( __( 'Certificate template (-1 none, 0 built-in).', 'rooster-lms' ), -1, PHP_INT_MAX ),
						'delivery'            => $enum( __( 'How it is taught.', 'rooster-lms' ), $slugs( Delivery::cases() ) ),
						'venue_id'            => $int( __( 'Venue (0 = none).', 'rooster-lms' ), 0, PHP_INT_MAX ),
						'capacity'            => $int( __( 'Places (0 = no limit).', 'rooster-lms' ), 0, 1000000 ),
						'attendance_required' => $bool( __( 'Attendance completes a live lesson.', 'rooster-lms' ) ),
						'qa_mode'             => $int( __( 'Q&A mode (0 = the site default).', 'rooster-lms' ), 0, CourseModes::QA_MAX ),
						'reviews_mode'        => $int( __( 'Reviews mode (0 = the site default).', 'rooster-lms' ), 0, CourseModes::REVIEWS_MAX ),
						'qa_private'          => $int( __( 'Private questions: 0 the site default, 1 off, 2 on.', 'rooster-lms' ), 0, CourseModes::PRIVATE_MAX ),
						'meeting_links'       => $int( __( 'Meeting links in the text of the course: 0 the site default, 1 shown, 2 hidden once its live sessions have ended, 3 hidden.', 'rooster-lms' ), 0, \RoosterLMS\Live\MeetingLinks::MAX ),
						'certificate_points'  => $int( __( 'Points for the course certificate (-1 = the site’s points rule).', 'rooster-lms' ), -1, \RoosterLMS\Points\PointsService::MAX_POINTS ),
						'attendance_points'   => $int( __( 'Points for each certificate of attendance (-1 = the site’s points rule).', 'rooster-lms' ), -1, \RoosterLMS\Points\PointsService::MAX_POINTS ),
						'rev'                 => RevGuard::rev_arg(),
						'lang'                => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/courses/(?P<id>\d+)/builder/prerequisites',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'prerequisites' ),
					'permission_callback' => array( $this, 'can_build' ),
					'args'                => array(
						'id'    => $course,
						'items' => Args::schema(
							array(
								'description' => __( 'The prerequisites: {course_id, rule (completed or percent), min}.', 'rooster-lms' ),
								'type'        => 'array',
								'maxItems'    => 50,
								'items'       => array(
									'type'       => 'object',
									'properties' => array(
										'course_id' => array(
											'type'    => 'integer',
											'minimum' => 1,
										),
										'rule'      => array(
											'type' => 'string',
											'enum' => array( 'completed', 'percent' ),
										),
										'min'       => array(
											'type'    => 'integer',
											'minimum' => 1,
											'maximum' => 100,
										),
									),
									'required'   => array( 'course_id' ),
								),
								'required'    => true,
							)
						),
						'rev'   => RevGuard::rev_arg(),
						'lang'  => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/courses/(?P<id>\d+)/builder/staff',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'staff' ),
					'permission_callback' => array( $this, 'can_manage_staff' ),
					'args'                => array(
						'id'    => $course,
						'staff' => Args::schema(
							array(
								'description' => __( 'The staff in order: {user_id, role (instructor, assistant, grader)}.', 'rooster-lms' ),
								'type'        => 'array',
								'maxItems'    => CourseStaffService::MAX_STAFF,
								'items'       => array(
									'type'       => 'object',
									'properties' => array(
										'user_id' => array(
											'type'    => 'integer',
											'minimum' => 1,
										),
										'role'    => array(
											'type' => 'string',
											'enum' => $slugs( StaffRole::assignable() ),
										),
									),
									'required'   => array( 'user_id', 'role' ),
								),
								'required'    => true,
							)
						),
						'rev'   => RevGuard::rev_arg(),
						'lang'  => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/courses/(?P<id>\d+)/builder/links',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'links' ),
					'permission_callback' => array( $this, 'can_build' ),
					'args'                => array(
						'id'         => $course,
						'edition_of' => Args::optional_id( __( 'The earlier edition (0 = none).', 'rooster-lms' ) ),
						'continues'  => Args::optional_id( __( 'The next course (0 = none).', 'rooster-lms' ) ),
						'related'    => Args::id_set( __( 'Related courses.', 'rooster-lms' ), 100 ),
						'rev'        => RevGuard::rev_arg(),
						'lang'       => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/courses/(?P<id>\d+)/builder/drip',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'drip' ),
					'permission_callback' => array( $this, 'can_build' ),
					'args'                => array(
						'id'              => $course,
						'sequential'      => $bool( __( 'Each item opens when the one before it is completed.', 'rooster-lms' ) ),
						'item'            => Args::optional_id( __( 'Curriculum item whose rule changes (0 = none).', 'rooster-lms' ) ),
						'unlock'          => $enum( __( 'When the item opens.', 'rooster-lms' ), $lower( UnlockRule::cases() ) ),
						'days'            => $int( __( 'Days after enrolment.', 'rooster-lms' ), 0, 3650 ),
						'at'              => $text( __( 'Opening date (UTC Y-m-d H:i:s).', 'rooster-lms' ), 40 ),
						'quiz_completion' => $enum( __( 'What completes a quiz.', 'rooster-lms' ), $lower( QuizCompletion::cases() ) ),
						'required'        => $bool( __( 'Required for completion.', 'rooster-lms' ) ),
						'preview'         => $bool( __( 'Free preview.', 'rooster-lms' ) ),
						'rev'             => RevGuard::rev_arg(),
						'lang'            => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/courses/(?P<id>\d+)/builder/plans',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'plans' ),
					'permission_callback' => array( $this, 'can_manage_plans' ),
					'args'                => array(
						'id'     => $course,
						'remove' => Args::id_set( __( 'Individual plans the course leaves.', 'rooster-lms' ), 100 ),
						'add'    => Args::optional_id( __( 'Individual plan the course joins (0 = none).', 'rooster-lms' ) ),
						'rev'    => RevGuard::rev_arg(),
						'lang'   => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/courses/(?P<id>\d+)/builder/post',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'post' ),
					'permission_callback' => array( $this, 'can_build' ),
					'args'                => array(
						'id'         => $course,
						'title'      => $text( __( 'Title (in the language shown).', 'rooster-lms' ), 200 ),
						'slug'       => $text( __( 'Slug (in the language shown).', 'rooster-lms' ), 200 ),
						'excerpt'    => $text( __( 'Excerpt (in the language shown).', 'rooster-lms' ), 2000 ),
						'image_id'   => $int( __( 'Featured image attachment (0 = none).', 'rooster-lms' ), 0, PHP_INT_MAX ),
						'categories' => Args::schema(
							array(
								'description' => __( 'Course category term IDs (the main post).', 'rooster-lms' ),
								'type'        => array( 'array', 'null' ),
								'maxItems'    => 100,
								'items'       => array(
									'type'    => 'integer',
									'minimum' => 1,
								),
								'default'     => null,
							)
						),
						'rev'        => RevGuard::rev_arg(),
						'lang'       => Args::lang(),
					),
				),
			)
		);
	}

	public function can_build( \WP_REST_Request $request ) {
		return Access::rest( Access::check( self::int( $request, 'id' ), self::user() ) );
	}

	public function can_manage_staff( \WP_REST_Request $request ) {
		$build = $this->can_build( $request );
		return true !== $build ? $build : $this->can( InstructorCaps::MANAGE_STAFF, self::int( $request, 'id' ) );
	}

	public function can_manage_plans( \WP_REST_Request $request ) {
		$build = $this->can_build( $request );
		return true !== $build ? $build : $this->can( PlanService::CAP );
	}

	private static function course_of( \WP_REST_Request $request ): Course {
		$course = Services::course_repo()->get( self::int( $request, 'id' ) );
		if ( null === $course ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $course;
	}

	private static function stale( \WP_REST_Request $request, array $values, array $groups ): ?\WP_Error {
		$rev = (string) $request->get_param( 'rev' );
		if ( '' === $rev || array() === $groups ) {
			return null;
		}
		$current = Revs::combined( Revs::of( $values ), $groups );
		return Rev::is_stale( $rev, $current ) ? Rev::stale( $current, Revs::pick( $values, $groups ) ) : null;
	}

	private static function sent( \WP_REST_Request $request, string $name ): bool {
		return $request->has_param( $name ) && null !== $request->get_param( $name );
	}

	public function section( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$course = self::course_of( $request );
				return self::no_store( Sections::read( $course, self::str( $request, 'section' ), Boot::language( $lang ), self::user() ) );
			}
		);
	}

	public function settings( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$course = self::course_of( $request );
				$groups = array();
				foreach ( Revs::SETTING_GROUPS as $param => $group ) {
					if ( self::sent( $request, $param ) ) {
						$groups[] = $group;
					}
				}
				$stale = self::stale( $request, Revs::setting_values( $course ), $groups );
				if ( null !== $stale ) {
					return $stale;
				}
				$actor = Actor::admin( self::user() );
				Transaction::run(
					static function () use ( $request, $course, $actor ): void {
						self::write_settings( $request, $course, $actor );
					}
				);
				Services::course_repo()->forget( array( $course->id ) );
				$now = self::course_of( $request );
				return self::no_store(
					array(
						'course' => Revs::setting_values( $now ),
						'revs'   => Revs::of( Revs::setting_values( $now ) ),
					)
				);
			}
		);
	}

	private static function write_settings( \WP_REST_Request $request, Course $course, Actor $actor ): void {
		$core = array( 'visibility', 'enrol_policy', 'completion_rule', 'completion_percent', 'certificate_tpl_id' );
		if ( array() !== array_filter( $core, static fn( string $p ): bool => self::sent( $request, $p ) ) ) {
			$visibility = self::sent( $request, 'visibility' ) ? CourseVisibility::from_slug( self::str( $request, 'visibility' ) ) : $course->visibility;
			$policy     = $course->enrol_policy;
			if ( self::sent( $request, 'enrol_policy' ) ) {
				$policy = EnrolPolicy::from_slug( self::str( $request, 'enrol_policy' ) );
				if ( null === $policy || ( ! in_array( $policy, array( EnrolPolicy::GRANTED, EnrolPolicy::OPEN, EnrolPolicy::APPROVAL ), true ) && $policy !== $course->enrol_policy ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'enrol_policy' ) );
				}
			}
			$rule = $course->completion_rule;
			if ( self::sent( $request, 'completion_rule' ) ) {
				$rule = null;
				foreach ( CompletionRule::cases() as $case ) {
					if ( strtolower( $case->name ) === self::str( $request, 'completion_rule' ) ) {
						$rule = $case;
					}
				}
			}
			if ( null === $visibility || null === $rule ) {
				DomainError::raise( ErrorCode::INVALID );
			}
			Services::courses()->update_settings(
				$course->id,
				new CourseSettings(
					$visibility,
					$policy,
					$rule,
					self::sent( $request, 'completion_percent' ) ? self::int( $request, 'completion_percent' ) : $course->completion_percent,
					null,
					self::sent( $request, 'certificate_tpl_id' ) ? (int) $request->get_param( 'certificate_tpl_id' ) : null
				),
				$actor
			);
		}
		if ( self::sent( $request, 'delivery' ) || self::sent( $request, 'venue_id' ) || self::sent( $request, 'capacity' ) ) {
			$delivery = self::sent( $request, 'delivery' ) ? Delivery::from_slug( self::str( $request, 'delivery' ) ) : $course->delivery;
			if ( null === $delivery ) {
				DomainError::raise( ErrorCode::INVALID );
			}
			Services::delivery()->set(
				$course->id,
				$delivery,
				self::sent( $request, 'venue_id' ) ? self::int( $request, 'venue_id' ) : $course->venue_id,
				self::sent( $request, 'capacity' ) ? self::int( $request, 'capacity' ) : $course->capacity,
				$actor
			);
		}
		if ( self::sent( $request, 'attendance_required' ) ) {
			$required = (bool) $request->get_param( 'attendance_required' );
			if ( $required !== $course->attendance_required ) {
				\RoosterLMS\Live\Lesson\AttendanceRules::set_course( $course->id, $required, $actor );
			}
		}
		if ( self::sent( $request, 'qa_mode' ) || self::sent( $request, 'reviews_mode' ) ) {
			CourseModes::set(
				$course->id,
				self::sent( $request, 'qa_mode' ) ? self::int( $request, 'qa_mode' ) : null,
				self::sent( $request, 'reviews_mode' ) ? self::int( $request, 'reviews_mode' ) : null,
				$actor
			);
		}
		if ( self::sent( $request, 'qa_private' ) ) {
			CourseModes::set_qa_private( $course->id, self::int( $request, 'qa_private' ), $actor );
		}
		if ( self::sent( $request, 'meeting_links' ) ) {
			CourseModes::set_meeting_links( $course->id, self::int( $request, 'meeting_links' ), $actor );
		}
		$points = array();
		foreach ( \RoosterLMS\Points\CoursePoints::COLUMNS as $event => $param ) {
			if ( self::sent( $request, $param ) ) {
				$value            = self::int( $request, $param );
				$points[ $event ] = $value < 0 ? null : $value;
			}
		}
		if ( array() !== $points ) {
			\RoosterLMS\Points\CoursePoints::set( $course->id, $points, $actor );
		}
	}

	public function prerequisites( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$course  = self::course_of( $request );
				$current = Services::prerequisite_repo()->for_courses( array( $course->id ) )[ $course->id ] ?? array();
				$stale   = self::stale( $request, array( 'prerequisites' => Sections::prereq_value( $current ) ), array( 'prerequisites' ) );
				if ( null !== $stale ) {
					return $stale;
				}
				$list = array();
				foreach ( (array) $request->get_param( 'items' ) as $row ) {
					$id = is_array( $row ) ? (int) ( $row['course_id'] ?? 0 ) : 0;
					if ( $id <= 0 || isset( $list[ $id ] ) ) {
						continue;
					}
					$rule        = 'percent' === ( $row['rule'] ?? '' ) ? PrereqRule::PERCENT : PrereqRule::COMPLETED;
					$min         = PrereqRule::PERCENT === $rule ? max( 1, min( 100, (int) ( $row['min'] ?? 100 ) ) ) : 100;
					$list[ $id ] = new Prerequisite( $course->id, $id, $rule, $min );
				}
				Services::prerequisites()->set( $course->id, array_values( $list ), Actor::admin( self::user() ) );
				Services::course_repo()->forget( array( $course->id ) );
				return self::no_store( Sections::read( self::course_of( $request ), 'prerequisites', Boot::language( $lang ), self::user() ) );
			}
		);
	}

	public function staff( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$course = self::course_of( $request );
				$stale  = self::stale( $request, array( 'staff' => Sections::staff_value( Services::course_staff()->for_course( $course->id ) ) ), array( 'staff' ) );
				if ( null !== $stale ) {
					return $stale;
				}
				$members = array();
				foreach ( (array) $request->get_param( 'staff' ) as $row ) {
					$role = is_array( $row ) ? StaffRole::from_slug( (string) ( $row['role'] ?? '' ) ) : null;
					$user = is_array( $row ) ? (int) ( $row['user_id'] ?? 0 ) : 0;
					if ( $user > 0 && null !== $role && in_array( $role, StaffRole::assignable(), true ) ) {
						$members[] = array( $user, $role );
					}
				}
				Services::course_staff()->replace( $course->id, $members, Actor::admin( self::user() ) );
				return self::no_store( Sections::read( $course, 'staff', Boot::language( $lang ), self::user() ) );
			}
		);
	}

	public function links( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$course = self::course_of( $request );
				$stale  = self::stale( $request, array( 'links' => Sections::links_value( $course ) ), array( 'links' ) );
				if ( null !== $stale ) {
					return $stale;
				}
				$refused = array();
				Transaction::run(
					static function () use ( $course, $request, &$refused ): void {
						$refused = CourseLinksBox::apply( $course->id, self::int( $request, 'edition_of' ), self::int( $request, 'continues' ), array_map( 'intval', self::values( $request, 'related' ) ), Actor::admin( self::user() ) );
					}
				);
				Services::course_repo()->forget( array( $course->id ) );
				return self::no_store( Sections::read( self::course_of( $request ), 'links', Boot::language( $lang ), self::user() ) + array( 'refused' => array_values( array_map( 'intval', $refused ) ) ) );
			}
		);
	}

	public function drip( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$course = self::course_of( $request );
				$actor  = Actor::admin( self::user() );
				if ( self::sent( $request, 'sequential' ) ) {
					$stale = self::stale( $request, array( 'sequential' => $course->sequential ), array( 'sequential' ) );
					if ( null !== $stale ) {
						return $stale;
					}
					Services::courses()->update_settings(
						$course->id,
						new CourseSettings( $course->visibility, $course->enrol_policy, $course->completion_rule, $course->completion_percent, (bool) $request->get_param( 'sequential' ), null ),
						$actor
					);
					Services::course_repo()->forget( array( $course->id ) );
					$now = self::course_of( $request );
					return self::no_store(
						array(
							'sequential' => $now->sequential,
							'revs'       => array( 'sequential' => Rev::of( $now->sequential ) ),
						)
					);
				}
				$id   = self::int( $request, 'item' );
				$item = $id > 0 ? ( Services::curriculum_repo()->items( array( $id ) )[ $id ] ?? null ) : null;
				if ( null === $item || $item->course_id !== $course->id ) {
					return Errors::not_found();
				}
				$group = 'item.' . $item->id;
				$stale = self::stale( $request, array( $group => Revs::item_value( $item->rules, $item->is_required, $item->is_preview ) ), array( $group ) );
				if ( null !== $stale ) {
					return $stale;
				}
				$rules = self::rules( $request, $item->rules );
				Transaction::run(
					static function () use ( $request, $item, $rules, $actor ): void {
						if ( ! $rules->equals( $item->rules ) ) {
							Services::curriculum()->set_item_rules( $item->id, $rules, $actor );
						}
						$required = self::sent( $request, 'required' ) ? (bool) $request->get_param( 'required' ) : null;
						$preview  = self::sent( $request, 'preview' ) ? (bool) $request->get_param( 'preview' ) : null;
						if ( ( null !== $required && $required !== $item->is_required ) || ( null !== $preview && $preview !== $item->is_preview ) ) {
							Services::curriculum()->set_item_flags( $item->id, $required ?? $item->is_required, $preview ?? $item->is_preview, $actor );
						}
					}
				);
				Services::curriculum_repo()->forget();
				$now = Services::curriculum_repo()->items( array( $item->id ) )[ $item->id ] ?? $item;
				return self::no_store(
					array(
						'item' => self::item_shape( $now ),
						'revs' => array( $group => Rev::of( Revs::item_value( $now->rules, $now->is_required, $now->is_preview ) ) ),
					)
				);
			}
		);
	}

	private static function rules( \WP_REST_Request $request, ItemRules $current ): ItemRules {
		$unlock = $current->unlock;
		if ( self::sent( $request, 'unlock' ) ) {
			foreach ( UnlockRule::cases() as $case ) {
				if ( strtolower( $case->name ) === self::str( $request, 'unlock' ) ) {
					$unlock = $case;
				}
			}
		}
		$completion = $current->quiz_completion;
		if ( self::sent( $request, 'quiz_completion' ) ) {
			$completion = 'attempt' === self::str( $request, 'quiz_completion' ) ? QuizCompletion::ATTEMPT : QuizCompletion::PASS;
		}
		$days = UnlockRule::DAYS_AFTER_ENROLMENT === $unlock ? ( self::sent( $request, 'days' ) ? self::int( $request, 'days' ) : ( $current->days ?? 1 ) ) : null;
		$at   = null;
		if ( UnlockRule::ON_DATE === $unlock ) {
			$at = self::sent( $request, 'at' ) ? \RoosterLMS\CourseInfo\CourseDetails::utc( self::str( $request, 'at' ) ) : $current->at;
		}
		return new ItemRules( $unlock, $days, $at, $completion );
	}

	public static function item_shape( \RoosterLMS\Content\Item $item ): array {
		return array(
			'id'              => $item->id,
			'unlock'          => strtolower( $item->rules->unlock->name ),
			'days'            => $item->rules->days,
			'at'              => $item->rules->at,
			'quiz_completion' => strtolower( $item->rules->quiz_completion->name ),
			'required'        => $item->is_required,
			'preview'         => $item->is_preview,
		);
	}

	public function plans( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$course = self::course_of( $request );
				$model  = new \RoosterLMS\Admin\Connections\CourseConnections( $course->id );
				$stale  = self::stale( $request, array( 'plans' => $model->plans( $lang )['direct'] ), array( 'plans' ) );
				if ( null !== $stale ) {
					return $stale;
				}
				CourseConnectionsBox::apply( $course->id, array_map( 'intval', self::values( $request, 'remove' ) ), self::int( $request, 'add' ), Actor::admin( self::user() ) );
				return self::no_store( Sections::read( $course, 'connections', Boot::language( $lang ), self::user() ) );
			}
		);
	}

	public function post( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$course = self::course_of( $request );
				$view   = Boot::language( $lang );
				$shown  = Sections::shown_post( $course, $view );
				$post   = get_post( $shown );
				if ( ! $post instanceof \WP_Post || ! current_user_can( 'edit_post', $shown ) ) {
					return Errors::forbidden();
				}
				$groups = array();
				foreach ( array(
					'title'      => 'title',
					'slug'       => 'slug',
					'excerpt'    => 'excerpt',
					'image_id'   => 'image',
					'categories' => 'categories',
				) as $param => $group ) {
					if ( self::sent( $request, $param ) ) {
						$groups[] = $group;
					}
				}
				$checked = in_array( 'title', $groups, true ) ? array( 'title' ) : $groups;
				$stale   = self::stale( $request, Sections::post_values( $post, Sections::category_ids( $course->home_post_id ) ), $checked );
				if ( null !== $stale ) {
					return $stale;
				}
				$update = array( 'ID' => $shown );
				if ( self::sent( $request, 'title' ) ) {
					$title = trim( sanitize_text_field( self::str( $request, 'title' ) ) );
					if ( '' === $title ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'title' ) );
					}
					$update['post_title'] = $title;
				}
				if ( self::sent( $request, 'slug' ) ) {
					$update['post_name'] = sanitize_title( self::str( $request, 'slug' ) );
				}
				if ( self::sent( $request, 'excerpt' ) ) {
					$update['post_excerpt'] = sanitize_textarea_field( self::str( $request, 'excerpt' ) );
				}
				if ( count( $update ) > 1 ) {
					$done = wp_update_post( wp_slash( $update ), true );
					if ( is_wp_error( $done ) ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'post' ) );
					}
				}
				if ( self::sent( $request, 'image_id' ) ) {
					$image = self::int( $request, 'image_id' );
					if ( 0 === $image ) {
						delete_post_thumbnail( $shown );
					} elseif ( wp_attachment_is_image( $image ) && current_user_can( 'read_post', $image ) ) {
						set_post_thumbnail( $shown, $image );
					} else {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'image' ) );
					}
				}
				if ( self::sent( $request, 'categories' ) ) {
					$tax = get_taxonomy( Taxonomies::COURSE_CATEGORY );
					if ( false === $tax || ! current_user_can( (string) $tax->cap->assign_terms ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the taxonomy's own capability.
						return Errors::forbidden();
					}
					$ids = array();
					foreach ( self::values( $request, 'categories' ) as $id ) {
						$term = get_term( (int) $id, Taxonomies::COURSE_CATEGORY );
						if ( $term instanceof \WP_Term ) {
							$ids[] = (int) $term->term_id;
						}
					}
					$set = wp_set_object_terms( $course->home_post_id, $ids, Taxonomies::COURSE_CATEGORY, false );
					if ( is_wp_error( $set ) ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'categories' ) );
					}
				}
				clean_post_cache( $shown );
				Services::course_repo()->forget( array( $course->id ), array( $course->home_post_id ) );
				$now = self::course_of( $request );
				return self::no_store( Sections::read( $now, 'main', $view, self::user() ) + array( 'course' => Boot::header( $now, $view, self::user() ) ) );
			}
		);
	}
}
