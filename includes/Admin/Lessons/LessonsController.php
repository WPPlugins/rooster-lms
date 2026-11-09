<?php

namespace RoosterLMS\Admin\Lessons;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Names;
use RoosterLMS\Rest\Args;
use RoosterLMS\Rest\Controller;
use RoosterLMS\Rest\Errors;
use RoosterLMS\UI\TreeTable;

defined( 'ABSPATH' ) || exit;

final class LessonsController extends Controller {

	protected const ADMIN_MARKUP = true;

	public const ROUTES = array(
		'/lessons/(?P<unit>\d+)/parts'                         => array( 'GET' ),
		'/lessons/parts'                                       => array( 'GET' ),
		'/lessons/(?P<unit>\d+)/placements'                    => array( 'POST' ),
		'/lessons/(?P<unit>\d+)/placements/(?P<item>\d+)/impact' => array( 'GET' ),
		'/lessons/(?P<unit>\d+)/placements/(?P<item>\d+)'      => array( 'DELETE' ),
		'/lessons/(?P<unit>\d+)/placements/(?P<item>\d+)/move' => array( 'POST' ),
		'/lessons/(?P<unit>\d+)/duplicate'                     => array( 'POST' ),
		'/lessons/bulk'                                        => array( 'POST' ),
		'/lessons/courses'                                     => array( 'GET' ),
	);

	public const PARTS_ROW = '[kc]\d{1,19}-l\d{1,19}-parts';

	public const BULK_OPS = array( 'add', 'remove', 'publish', 'draft', 'trash', 'restore', 'archive', 'unarchive' );

	public const BULK_MAX = 200;

	protected function route( string $path, array $endpoints ): void {
		parent::route( $path, Args::strict( $path, $endpoints ) );
	}

	public function register_routes(): void {
		$unit      = Args::id( __( 'Lesson unit ID.', 'rooster-lms' ) );
		$item      = Args::id( __( 'Curriculum item ID (the placement).', 'rooster-lms' ) );
		$course    = Args::id( __( 'Canonical course ID.', 'rooster-lms' ) );
		$confirmed = Args::schema(
			array(
				'description' => __( 'The user confirmed the learners and progress the change touches.', 'rooster-lms' ),
				'type'        => 'boolean',
				'default'     => false,
			)
		);
		$perm      = array( $this, 'can_list' );
		$this->route(
			'/lessons/(?P<unit>\d+)/parts',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'parts' ),
					'permission_callback' => $perm,
					'args'                => array( 'unit' => $unit ),
				),
			)
		);
		$this->route(
			'/lessons/(?P<unit>\d+)/placements',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'add' ),
					'permission_callback' => $perm,
					'args'                => array(
						'unit'     => $unit,
						'course'   => $course,
						'section'  => Args::schema(
							array(
								'description' => __( 'Section: -1 the course\'s last section, 0 no section, or a section of the course.', 'rooster-lms' ),
								'type'        => 'integer',
								'minimum'     => -1,
								'default'     => -1,
							)
						),
						'position' => Args::schema(
							array(
								'description' => __( 'Undo of a remove: the 1-based position in the section to put the lesson back at (0 = the end).', 'rooster-lms' ),
								'type'        => 'integer',
								'minimum'     => 0,
								'maximum'     => 65535,
								'default'     => 0,
							)
						),
					),
				),
			)
		);
		$this->route(
			'/lessons/(?P<unit>\d+)/placements/(?P<item>\d+)/impact',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'impact' ),
					'permission_callback' => $perm,
					'args'                => array(
						'unit'   => $unit,
						'item'   => $item,
						'course' => Args::schema(
							array(
								'description' => __( 'The destination of a move (0 = a remove).', 'rooster-lms' ),
								'type'        => 'integer',
								'minimum'     => 0,
								'default'     => 0,
							)
						),
					),
				),
			)
		);
		$this->route(
			'/lessons/(?P<unit>\d+)/placements/(?P<item>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'remove' ),
					'permission_callback' => $perm,
					'args'                => array(
						'unit'      => $unit,
						'item'      => $item,
						'confirmed' => $confirmed,
					),
				),
			)
		);
		$this->route(
			'/lessons/(?P<unit>\d+)/placements/(?P<item>\d+)/move',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'move' ),
					'permission_callback' => $perm,
					'args'                => array(
						'unit'      => $unit,
						'item'      => $item,
						'course'    => $course,
						'confirmed' => $confirmed,
					),
				),
			)
		);
		$this->route(
			'/lessons/(?P<unit>\d+)/duplicate',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'duplicate' ),
					'permission_callback' => $perm,
					'args'                => array( 'unit' => $unit ),
				),
			)
		);
		$this->route(
			'/lessons/bulk',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'bulk' ),
					'permission_callback' => $perm,
					'args'                => array(
						'op'        => Args::schema(
							array(
								'description' => __( 'What to do: add, remove, publish, draft, trash or restore.', 'rooster-lms' ),
								'type'        => 'string',
								'enum'        => self::BULK_OPS,
								'required'    => true,
							)
						),
						'units'     => Args::schema(
							array(
								'description' => __( 'Lesson unit IDs.', 'rooster-lms' ),
								'type'        => 'array',
								'items'       => array(
									'type'    => 'integer',
									'minimum' => 1,
								),
								'minItems'    => 1,
								'maxItems'    => self::BULK_MAX,
								'required'    => true,
							)
						),
						'course'    => Args::schema(
							array(
								'description' => __( 'The course of add and remove.', 'rooster-lms' ),
								'type'        => 'integer',
								'minimum'     => 0,
								'default'     => 0,
							)
						),
						'confirmed' => $confirmed,
						'preview'   => Args::schema(
							array(
								'description' => __( 'Only count what a remove would touch.', 'rooster-lms' ),
								'type'        => 'boolean',
								'default'     => false,
							)
						),
					),
				),
			)
		);
		$this->route(
			'/lessons/parts',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'parts_many' ),
					'permission_callback' => $perm,
					'args'                => array(
						'rows' => Args::schema(
							array(
								'description' => __( 'Components rows of lessons (k{category}-l{unit}-parts or c{category}-l{unit}-parts), comma separated, at most 25.', 'rooster-lms' ),
								'type'        => 'string',
								'pattern'     => '^' . self::PARTS_ROW . '(,' . self::PARTS_ROW . '){0,24}$',
								'required'    => true,
							)
						),
					),
				),
			)
		);
		$this->route(
			'/lessons/courses',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'courses' ),
					'permission_callback' => $perm,
					'args'                => array(
						'search' => Args::schema(
							array(
								'description' => __( 'Text in the course title.', 'rooster-lms' ),
								'type'        => 'string',
								'maxLength'   => 100,
								'default'     => '',
							)
						),
					),
				),
			)
		);
	}

	public function can_list( \WP_REST_Request $request ) {
		unset( $request );
		return $this->can( LessonsPage::CAP );
	}

	private static function actor(): Actor {
		return Actor::admin( self::user() );
	}

	public function parts( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function () use ( $request ) {
				$unit_id = self::int( $request, 'unit' );
				$unit    = Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null;
				if ( null === $unit || null === $unit->home_post_id || ! current_user_can( 'read_post', (int) $unit->home_post_id ) || ! ( new LessonsQuery() )->shows_lesson( (int) $unit->home_post_id ) ) {
					return Errors::not_found();
				}
				$editable = current_user_can( 'edit_post', (int) $unit->home_post_id );
				return self::no_store( array( 'rows' => TreeTable::rows_json( LessonRows::parts( $unit_id, $editable ), LessonsPage::columns() ) ) );
			}
		);
	}

	public function parts_many( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function () use ( $request ) {
				$asked = array();
				foreach ( array_slice( array_unique( explode( ',', self::str( $request, 'rows' ) ) ), 0, 25 ) as $row ) {
					if ( 1 === preg_match( '/^' . self::PARTS_ROW . '$/', $row ) && 1 === preg_match( '/-l(\d+)-parts$/', $row, $m ) ) {
						$asked[ (int) $m[1] ][] = $row;
					}
				}
				$units  = array() !== $asked ? Services::unit_repo()->get_many( array_keys( $asked ) ) : array();
				$query  = new LessonsQuery();
				$rows   = array();
				$loaded = array();
				foreach ( $asked as $unit_id => $parents ) {
					$unit = $units[ $unit_id ] ?? null;
					if ( null === $unit || null === $unit->home_post_id || ! current_user_can( 'read_post', (int) $unit->home_post_id ) || ! $query->shows_lesson( (int) $unit->home_post_id ) ) {
						continue;
					}
					$parts = LessonRows::parts( $unit_id, current_user_can( 'edit_post', (int) $unit->home_post_id ) );
					foreach ( $parents as $parent ) {
						foreach ( $parts as $part ) {
							$rows[] = array_merge(
								$part,
								array(
									'id'     => $parent . '-' . $part['id'],
									'parent' => $parent,
								)
							);
						}
						$loaded[] = $parent;
					}
				}
				return self::no_store(
					array(
						'rows'   => TreeTable::rows_json( $rows, LessonsPage::columns() ),
						'loaded' => $loaded,
					)
				);
			}
		);
	}

	public function add( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ) {
				$unit     = self::int( $request, 'unit' );
				$course   = self::int( $request, 'course' );
				$position = self::int( $request, 'position' );
				$section  = $request->has_param( 'section' ) && null !== $request->get_param( 'section' ) ? self::int( $request, 'section' ) : LessonPlacements::LAST;
				$service  = new LessonPlacements();
				$result   = $position > 0
					? $service->restore( $unit, $course, max( 0, $section ), $position, self::actor() )
					: $service->add( $unit, $course, $section, self::actor() );
				$lesson   = self::lesson_payload( $unit, $lang );
				$title    = self::course_title( $lesson, $course );
				return self::no_store(
					$lesson + array(
						'item'    => $result['item'],
						'added'   => $result['added'],
						'message' => $result['added']
							/* translators: 1: lesson title, 2: course title. */
							? sprintf( __( 'Added “%1$s” to “%2$s”.', 'rooster-lms' ), $lesson['title'], $title )
							/* translators: 1: lesson title, 2: course title. */
							: sprintf( __( '“%1$s” is already in “%2$s”.', 'rooster-lms' ), $lesson['title'], $title ),
					),
					$result['added'] ? 201 : 200
				);
			}
		);
	}

	public function impact( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ) {
				$unit_id = self::int( $request, 'unit' );
				LessonPlacements::lesson( $unit_id, self::actor() );
				$item = LessonPlacements::placement( $unit_id, self::int( $request, 'item' ) );
				LessonPlacements::course( $item->course_id, self::actor() );
				$impact = LessonPlacements::impact( $item->id );
				$lesson = self::lesson_payload( $unit_id, $lang );
				$from   = self::course_title( $lesson, $item->course_id );
				$to     = self::int( $request, 'course' );
				$dest   = $to > 0 && self::may_edit_course( $to ) ? self::title_of_course( $to, $lang ) : '';
				return self::no_store( $impact + array( 'message' => self::impact_text( $impact, $lesson['title'], $from, $dest ) ) );
			}
		);
	}

	public function remove( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ) {
				$unit   = self::int( $request, 'unit' );
				$before = self::lesson_payload( $unit, $lang );
				$from   = ( new LessonPlacements() )->remove( $unit, self::int( $request, 'item' ), (bool) $request->get_param( 'confirmed' ), self::actor() );
				$lesson = self::lesson_payload( $unit, $lang );
				return self::no_store(
					$lesson + array(
						'from'    => $from,
						/* translators: 1: lesson title, 2: course title. */
						'message' => sprintf( __( 'Removed “%1$s” from “%2$s”. Its learners keep their progress.', 'rooster-lms' ), $lesson['title'], self::course_title( $before, $from['course'] ) ),
					)
				);
			}
		);
	}

	public function move( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ) {
				$unit   = self::int( $request, 'unit' );
				$course = self::int( $request, 'course' );
				$before = self::lesson_payload( $unit, $lang );
				$result = ( new LessonPlacements() )->move( $unit, self::int( $request, 'item' ), $course, (bool) $request->get_param( 'confirmed' ), self::actor() );
				$lesson = self::lesson_payload( $unit, $lang );
				return self::no_store(
					$lesson + array(
						'item'    => $result['item'],
						'added'   => $result['added'],
						'from'    => $result['from'],
						/* translators: 1: lesson title, 2: the course it left, 3: the course it went to. */
						'message' => sprintf( __( 'Moved “%1$s” from “%2$s” to “%3$s”.', 'rooster-lms' ), $lesson['title'], self::course_title( $before, $result['from']['course'] ), self::course_title( $lesson, $course ) ),
					)
				);
			}
		);
	}

	public function duplicate( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ) {
				$copy    = ( new LessonDuplicator() )->duplicate( self::int( $request, 'unit' ), self::actor() );
				$message = sprintf(
					/* translators: %s: title of the copy. */
					__( 'Created the draft “%s”. It is in no course yet.', 'rooster-lms' ),
					$copy['title']
				);
				if ( $copy['skipped'] > 0 ) {
					$skipped  = (int) $copy['skipped'];
					$message .= ' ' . sprintf(
						/* translators: %s: number of files. */
						_n( '%s file was left out: you may not use it.', '%s files were left out: you may not use them.', $skipped, 'rooster-lms' ),
						Format::number( $skipped )
					);
				}
				$lesson = self::lesson_payload( $copy['unit'], $lang );
				$rows   = TreeTable::rows_json( LessonRows::lesson_rows( '{parent}', self::new_lesson( $copy['unit'], $lang ), array() ), LessonsPage::columns() );
				return self::no_store(
					$copy + array(
						'editor'  => LessonRows::editor_url( $copy['unit'] ),
						'edit'    => (string) get_edit_post_link( $copy['post'], 'raw' ),
						'message' => $message,
						'lesson'  => $lesson,
						'rows'    => $rows,
					),
					201
				);
			}
		);
	}

	public function bulk( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ) {
				$op        = self::str( $request, 'op' );
				$units     = array_values( array_unique( array_filter( array_map( 'intval', self::values( $request, 'units' ) ) ) ) );
				$course    = self::int( $request, 'course' );
				$confirmed = (bool) $request->get_param( 'confirmed' );
				if ( in_array( $op, array( 'add', 'remove' ), true ) && $course <= 0 ) {
					return Errors::domain( new DomainError( ErrorCode::INVALID, array( 'reason' => 'course' ) ) );
				}
				if ( 'remove' === $op && (bool) $request->get_param( 'preview' ) ) {
					return self::no_store( self::remove_preview( $units, $course, $lang ) );
				}
				$service = new LessonPlacements();
				$actor   = self::actor();
				$done    = array();
				$failed  = array();
				$undo    = array();
				foreach ( $units as $unit ) {
					try {
						switch ( $op ) {
							case 'add':
								$result = $service->add( $unit, $course, LessonPlacements::LAST, $actor );
								if ( $result['added'] ) {
									$undo[] = $unit;
								}
								break;
							case 'remove':
								$item = self::item_in( $unit, $course );
								if ( 0 === $item ) {
									continue 2;
								}
								$undo[] = array( 'unit' => $unit ) + $service->remove( $unit, $item, $confirmed, $actor );
								break;
							case 'publish':
							case 'draft':
								LessonPlacements::lesson( $unit, $actor );
								LessonStatus::set( $unit, $op );
								break;
							case 'trash':
								LessonStatus::trash( $unit );
								$undo[] = $unit;
								break;
							case 'archive':
							case 'unarchive':
								if ( ! LessonStatus::archive( $unit, 'archive' === $op ) ) {
									continue 2;
								}
								$undo[] = $unit;
								break;
							default:
								LessonStatus::restore( $unit );
						}
						$done[] = $unit;
					} catch ( DomainError $e ) {
						$failed[] = array(
							'unit'    => $unit,
							'code'    => $e->error->value,
							'message' => Errors::domain( $e )->get_error_message(),
						);
					}
				}
				Services::reset();
				$count   = count( $done );
				$message = match ( $op ) {
					/* translators: %s: number of lessons. */
					'archive' => sprintf( _n( '%s lesson archived: it has left its courses and no longer counts towards them. Learners keep their records of it.', '%s lessons archived: they have left their courses and no longer count towards them. Learners keep their records of them.', $count, 'rooster-lms' ), Format::number( $count ) ),
					/* translators: %s: number of lessons. */
					'unarchive' => sprintf( _n( '%s lesson unarchived: it is back in its courses and counts again.', '%s lessons unarchived: they are back in their courses and count again.', $count, 'rooster-lms' ), Format::number( $count ) ),
					/* translators: %s: number of lessons. */
					default => sprintf( _n( '%s lesson changed.', '%s lessons changed.', $count, 'rooster-lms' ), Format::number( $count ) ),
				};
				if ( array() !== $failed ) {
					$refused  = count( $failed );
					$message .= ' ' . sprintf(
						/* translators: %s: number of lessons. */
						_n( '%s lesson was not changed: you may not change it, or it needs a confirmation.', '%s lessons were not changed: you may not change them, or they need a confirmation.', $refused, 'rooster-lms' ),
						Format::number( $refused )
					);
				}
				$lessons = array();
				foreach ( $done as $unit ) {
					if ( in_array( $op, array( 'add', 'remove' ), true ) ) {
						$lessons[ $unit ] = self::lesson_payload( $unit, $lang );
					}
				}
				return self::no_store(
					array(
						'done'    => $done,
						'failed'  => $failed,
						'undo'    => $undo,
						'lessons' => (object) $lessons,
						'message' => $message,
					)
				);
			}
		);
	}

	public function courses( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ) {
				$courses = ( new LessonsQuery() )->courses( '' !== Names::display_language() ? Names::display_language() : $lang, trim( self::str( $request, 'search' ) ), 50 );
				foreach ( $courses as $i => $c ) {
					$courses[ $i ]['url'] = LessonRows::course_open_url( $c['id'], $c['home'], $c['editable'] );
				}
				return self::no_store( array( 'courses' => $courses ) );
			}
		);
	}

	private static function remove_preview( array $units, int $course, string $lang ): array {
		$placed   = 0;
		$learners = 0;
		$done     = 0;
		$title    = self::title_of_course( $course, $lang );
		foreach ( ( new LessonsQuery() )->placements( $units, $lang ) as $list ) {
			foreach ( $list as $p ) {
				if ( (int) $p['course'] === $course ) {
					++$placed;
					$learners += (int) $p['learners'];
					$done     += (int) $p['completed'];
				}
			}
		}
		$message = sprintf(
			/* translators: 1: number of lessons, 2: course title. */
			_n( '%1$s of the selected lessons is in “%2$s”.', '%1$s of the selected lessons are in “%2$s”.', $placed, 'rooster-lms' ),
			Format::number( $placed ),
			$title
		);
		if ( $learners > 0 ) {
			$message .= ' ' . sprintf(
				/* translators: 1: number of learners, 2: number of learners who completed. */
				_n( 'In total %1$s learner has progress in them (%2$s completed).', 'In total %1$s learners have progress in them (%2$s completed).', $learners, 'rooster-lms' ),
				Format::number( $learners ),
				Format::number( $done )
			) . ' ' . __( 'Removing keeps their progress: adding the lessons back to the course restores it.', 'rooster-lms' );
		}
		return array(
			'placed'    => $placed,
			'learners'  => $learners,
			'completed' => $done,
			'message'   => $message,
		);
	}

	private static function item_in( int $unit, int $course ): int {
		foreach ( Services::curriculum_repo()->placements_of_unit( $unit ) as $row ) {
			if ( $row['item']->course_id === $course ) {
				return $row['item']->id;
			}
		}
		return 0;
	}

	public static function impact_text( array $impact, string $lesson, string $from, string $to ): string {
		$learners = (int) $impact['learners'];
		$parts    = array();
		if ( $learners > 0 ) {
			$parts[] = sprintf(
				/* translators: 1: number of learners, 2: lesson title, 3: course title, 4: number who completed it, 5: number still working on it. */
				_n( '%1$s learner has progress in “%2$s” in “%3$s”: %4$s completed it, %5$s still working on it.', '%1$s learners have progress in “%2$s” in “%3$s”: %4$s completed it, %5$s still working on it.', $learners, 'rooster-lms' ),
				Format::number( $learners ),
				$lesson,
				$from,
				Format::number( (int) $impact['completed'] ),
				Format::number( (int) $impact['in_progress'] )
			);
			$parts[] = __( 'Their progress is kept: adding the lesson back to the course restores it.', 'rooster-lms' );
		} else {
			/* translators: 1: lesson title, 2: course title. */
			$parts[] = sprintf( __( 'No learner has progress in “%1$s” in “%2$s” yet.', 'rooster-lms' ), $lesson, $from );
		}
		$course = (int) $impact['course_learners'];
		if ( $impact['required'] && $course > 0 ) {
			$parts[] = sprintf(
				/* translators: %s: number of learners of the course. */
				_n( 'The course’s progress is recalculated for its %s learner.', 'The course’s progress is recalculated for its %s learners.', $course, 'rooster-lms' ),
				Format::number( $course )
			);
		}
		if ( '' !== $to ) {
			/* translators: %s: the destination course's title. */
			$parts[] = sprintf( __( 'In “%s” the lesson is added at the end of the last section.', 'rooster-lms' ), $to );
		}
		return implode( ' ', $parts );
	}

	public static function lesson_payload( int $unit_id, string $lang ): array {
		$unit = Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null;
		if ( null === $unit || null === $unit->home_post_id ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$shown = Names::display_language();
		$lang  = '' !== $shown ? $shown : $lang;
		$query = new LessonsQuery();
		$list  = $query->placements( array( $unit_id ), $lang )[ $unit_id ] ?? array();
		$homes = array( (int) $unit->home_post_id );
		foreach ( $list as $p ) {
			$homes[] = (int) $p['course_home'];
		}
		_prime_post_caches( array_values( array_unique( $homes ) ), false, false );
		$title    = (string) ( Services::posts()->titles( \RoosterLMS\Content\ObjectType::UNIT, array( $unit_id ), $lang )[ $unit_id ]['title'] ?? get_post_field( 'post_title', (int) $unit->home_post_id, 'raw' ) );
		$editable = current_user_can( 'edit_post', (int) $unit->home_post_id );
		$learners = 0;
		$done     = 0;
		$rows     = array();
		$courses  = array();
		foreach ( $list as $p ) {
			$learners += (int) $p['learners'];
			$done     += (int) $p['completed'];
			$rows[]    = LessonRows::placement_row( '{parent}', $p, $editable );
			$courses[] = array(
				'item'   => (int) $p['item'],
				'course' => (int) $p['course'],
				'title'  => (string) $p['course_title'],
			);
		}
		return array(
			'unit'       => $unit_id,
			'title'      => $title,
			'chips'      => wp_kses( LessonRows::chips_html( $unit_id, $title, $list, $editable ), \RoosterLMS\UI\Kses::admin() ),
			'learners'   => LessonRows::learners_html( $learners, $done ),
			'placements' => TreeTable::rows_json( $rows, LessonsPage::columns() ),
			'courses'    => $courses,
		);
	}

	private static function new_lesson( int $unit_id, string $lang ): array {
		$unit  = Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ];
		$home  = (int) $unit->home_post_id;
		$posts = array();
		foreach ( \RoosterLMS\I18n\Providers::current()->post_translations( $home ) as $code => $post_id ) {
			$posts[ \RoosterLMS\I18n\Language::normalize( (string) $code ) ] = array(
				'id'     => (int) $post_id,
				'title'  => (string) get_post_field( 'post_title', (int) $post_id, 'raw' ),
				'status' => (string) get_post_status( (int) $post_id ),
			);
		}
		$shown = $posts[ \RoosterLMS\I18n\Language::normalize( $lang ) ] ?? null;
		return array(
			'id'     => $unit_id,
			'type'   => LessonsQuery::type_slug( $unit->type->value, ( $unit->lesson_kind ?? \RoosterLMS\Content\LessonKind::TEXT )->value ),
			'unit'   => $unit->type->value,
			'home'   => $home,
			'state'  => $unit->state->value,
			'title'  => null !== $shown ? $shown['title'] : (string) get_post_field( 'post_title', $home, 'raw' ),
			'status' => (string) get_post_status( $home ),
			'author' => (int) get_post_field( 'post_author', $home, 'raw' ),
			'cats'   => array(),
			'posts'  => $posts,
			'post'   => null !== $shown ? $shown['id'] : $home,
		);
	}

	private static function course_title( array $lesson, int $course_id ): string {
		foreach ( $lesson['courses'] as $c ) {
			if ( (int) $c['course'] === $course_id ) {
				return (string) $c['title'];
			}
		}
		return self::title_of_course( $course_id, '' );
	}

	private static function may_edit_course( int $course_id ): bool {
		$course = Services::course_repo()->get( $course_id );
		return null !== $course && \RoosterLMS\Content\ObjectState::TRASHED !== $course->state && current_user_can( 'edit_post', (int) $course->home_post_id );
	}

	private static function title_of_course( int $course_id, string $lang ): string {
		$lang  = '' !== $lang ? $lang : Names::display_language();
		$entry = Services::posts()->titles( \RoosterLMS\Content\ObjectType::COURSE, array( $course_id ), $lang )[ $course_id ] ?? null;
		return null === $entry ? '' : (string) $entry['title'];
	}
}
