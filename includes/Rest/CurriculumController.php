<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Content\CurriculumLayout;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\Placement;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\UnitType;
use RoosterLMS\CourseBuilder\Lessons\UnitFactory;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class CurriculumController extends Controller {

	public const STALE = 'rooster_lms_stale_curriculum';

	public const MAX = 1000;

	public const MAX_UNITS = 50;

	public function register_routes(): void {
		$id = Args::id( __( 'Canonical course ID.', 'rooster-lms' ) );
		$this->route(
			'/courses/(?P<id>\d+)/curriculum',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array(
						'id'        => $id,
						'lang'      => Args::lang(),
						'text_lang' => self::text_lang_arg(),
					),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array(
						'id'            => $id,
						'rev'           => Args::schema(
							array(
								'description' => __( 'The layout revision the change was made against (R65 GET).', 'rooster-lms' ),
								'type'        => 'string',
								'pattern'     => '^[0-9a-f]{40}$',
								'required'    => true,
							)
						),
						'sections'      => Args::schema(
							array(
								'description' => __( 'Every section, in order: existing ones by ID, new ones with id null; key: what items refer to.', 'rooster-lms' ),
								'type'        => 'array',
								'maxItems'    => self::MAX,
								'default'     => array(),
								'items'       => array(
									'type'                 => 'object',
									'properties'           => array(
										'id'    => array(
											'type'    => array( 'integer', 'null' ),
											'minimum' => 1,
										),
										'key'   => array(
											'type'      => 'string',
											'minLength' => 1,
											'maxLength' => 40,
											'pattern'   => '^[A-Za-z0-9_-]+$',
										),
										'title' => array(
											'type'      => 'string',
											'maxLength' => 255,
										),
									),
									'required'             => array( 'key', 'title' ),
									'additionalProperties' => false,
								),
							)
						),
						'items'         => Args::schema(
							array(
								'description' => __( 'Every active item that stays: its section key (empty = no section) and position.', 'rooster-lms' ),
								'type'        => 'array',
								'maxItems'    => self::MAX,
								'default'     => array(),
								'items'       => array(
									'type'                 => 'object',
									'properties'           => array(
										'id'          => array(
											'type'    => 'integer',
											'minimum' => 1,
										),
										'section_key' => array(
											'type'      => 'string',
											'maxLength' => 40,
										),
										'position'    => array(
											'type'    => 'integer',
											'minimum' => 1,
										),
									),
									'required'             => array( 'id' ),
									'additionalProperties' => false,
								),
							)
						),
						'removed_items' => Args::schema(
							array(
								'description' => __( 'Items to remove from the course (progress is kept).', 'rooster-lms' ),
								'type'        => 'array',
								'maxItems'    => self::MAX,
								'default'     => array(),
								'items'       => array(
									'type'    => 'integer',
									'minimum' => 1,
								),
							)
						),
						'lang'          => Args::lang(),
						'text_lang'     => self::text_lang_arg(),
					),
				),
			)
		);
		$this->route(
			'/courses/(?P<id>\d+)/curriculum/units',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'add_units' ),
					'permission_callback' => array( $this, 'can_add' ),
					'args'                => array(
						'id'         => $id,
						'unit_ids'   => Args::schema(
							array(
								'description' => __( 'Units to place.', 'rooster-lms' ),
								'type'        => 'array',
								'maxItems'    => self::MAX_UNITS,
								'default'     => array(),
								'items'       => array(
									'type'    => 'integer',
									'minimum' => 1,
								),
							)
						),
						'post_ids'   => Args::schema(
							array(
								'description' => __( 'Lesson or quiz posts to place (their units are found or made).', 'rooster-lms' ),
								'type'        => 'array',
								'maxItems'    => self::MAX_UNITS,
								'default'     => array(),
								'items'       => array(
									'type'    => 'integer',
									'minimum' => 1,
								),
							)
						),
						'create'     => Args::schema(
							array(
								'description'          => __( 'A new draft lesson of a kind to create and place.', 'rooster-lms' ),
								'type'                 => array( 'object', 'null' ),
								'default'              => null,
								'properties'           => array(
									'kind'  => array(
										'type'    => 'string',
										'pattern' => '^[a-z][a-z0-9_-]{0,31}$',
									),
									'type'  => array(
										'type' => 'string',
										'enum' => array( 'lesson', 'quiz' ),
									),
									'title' => array(
										'type'      => 'string',
										'maxLength' => 255,
									),
								),
								'additionalProperties' => false,
							)
						),
						'section_id' => Args::optional_id( __( 'Section to place them in (0 = no section).', 'rooster-lms' ) ),
						'lang'       => Args::lang(),
					),
				),
			)
		);
	}

	public function can_edit( \WP_REST_Request $request ) {
		if ( self::user() <= 0 ) {
			return Errors::not_logged_in();
		}
		$course = Services::course_repo()->get( self::int( $request, 'id' ) );
		if ( null === $course || $course->home_post_id <= 0 ) {
			return current_user_can( 'edit_others_rooster_courses' ) ? Errors::not_found() : Errors::forbidden(); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- the course post type's primitive.
		}
		return current_user_can( 'edit_post', $course->home_post_id ) ? true : Errors::forbidden();
	}

	public function can_add( \WP_REST_Request $request ) {
		$ok = $this->can_edit( $request );
		if ( true !== $ok ) {
			return $ok;
		}
		$create = $request->get_param( 'create' );
		if ( is_array( $create ) && ! UnitFactory::can_create( self::create_kind( $create ), self::user() ) ) {
			return Errors::forbidden();
		}
		return true;
	}

	private static function create_kind( array $create ): string {
		$kind = is_string( $create['kind'] ?? null ) ? $create['kind'] : '';
		if ( '' !== $kind ) {
			return $kind;
		}
		return 'quiz' === ( $create['type'] ?? '' ) ? 'quiz' : 'text';
	}

	public function show( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				return self::no_store( self::shape( self::int( $request, 'id' ), self::str( $request, 'text_lang' ) ) );
			}
		);
	}

	public function update( \WP_REST_Request $request ) {
		$course_id = self::int( $request, 'id' );
		$rev       = self::str( $request, 'rev' );
		$sections  = self::values( $request, 'sections' );
		$items     = self::values( $request, 'items' );
		$removed   = array_values( array_unique( array_map( 'intval', self::values( $request, 'removed_items' ) ) ) );
		$text_lang = self::str( $request, 'text_lang' );
		$stale     = '';
		$response  = $this->run(
			$request,
			static function () use ( $course_id, $rev, $sections, $items, $removed, $text_lang, &$stale ) {
				$actor = Actor::admin( self::user() );
				Transaction::run(
					static function () use ( $course_id, $rev, $sections, $items, $removed, $text_lang, $actor, &$stale ): void {
						$curriculum = Services::curriculum();
						$current    = $curriculum->rev_for_update( $course_id, $actor );
						if ( ! hash_equals( $current, $rev ) ) {
							$stale = $current;
							return;
						}
						self::apply( $course_id, $sections, $items, $removed, $actor, $text_lang );
					}
				);
				if ( '' !== $stale ) {
					return null;
				}
				return self::no_store( self::shape( $course_id, $text_lang ) );
			}
		);
		if ( '' !== $stale ) {
			return new \WP_Error(
				self::STALE,
				__( 'The curriculum was changed elsewhere since you opened it. Reload it and make your change again.', 'rooster-lms' ),
				array(
					'status' => 409,
					'rev'    => $stale,
				)
			);
		}
		return $response;
	}

	private static function apply( int $course_id, array $sections, array $items, array $removed, Actor $actor, string $text_lang = '' ): void {
		$curriculum = Services::curriculum();
		$repo       = Services::curriculum_repo();
		$active     = array();
		foreach ( $repo->placements_of_course( $course_id ) as $placement ) {
			$active[ $placement->item->id ] = $placement;
		}
		$current = array();
		foreach ( $repo->sections_of_courses( array( $course_id ) )[ $course_id ] ?? array() as $section ) {
			$current[ $section->id ] = $section;
		}
		foreach ( $removed as $item_id ) {
			if ( ! isset( $active[ $item_id ] ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'removed_items' ) );
			}
			$curriculum->remove_item( $item_id, $actor );
		}
		$lang    = Strings::writes_stored( $text_lang ) ? '' : Strings::edit_language( $text_lang );
		$strings = Services::strings();
		$shown   = '' === $lang || array() === $current ? array() : $strings->translate_many( TextObject::SECTION, array_map( static fn( $s ): string => $s->title, $current ), $lang );
		$ids     = array();
		$kept    = array();
		foreach ( $sections as $section ) {
			$key   = is_array( $section ) ? (string) ( $section['key'] ?? '' ) : '';
			$title = is_array( $section ) ? trim( (string) ( $section['title'] ?? '' ) ) : '';
			$id    = is_array( $section ) && is_numeric( $section['id'] ?? null ) ? (int) $section['id'] : 0;
			if ( '' === $key || isset( $ids[ $key ] ) || ( $id > 0 && ( ! isset( $current[ $id ] ) || isset( $kept[ $id ] ) ) ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'sections' ) );
			}
			if ( $id > 0 ) {
				$kept[ $id ] = true;
				if ( '' !== $lang ) {
					$was = $shown[ $id ] ?? $current[ $id ]->title;
					if ( $was !== $title ) {
						$strings->save_translation( TextObject::SECTION, $id, $current[ $id ]->title, $lang, $title, $actor );
					}
				} elseif ( '' !== $title && $title !== $current[ $id ]->title ) {
					$curriculum->rename_section( $id, $title, $actor );
				}
				$ids[ $key ] = $id;
				continue;
			}
			$added       = $curriculum->add_section( $course_id, '' !== $title ? $title : __( 'New section', 'rooster-lms' ), $actor );
			$ids[ $key ] = $added->id;
			if ( '' !== $lang ) {
				$strings->created_in( TextObject::SECTION, $added->id, $added->title, $lang, $actor );
			}
		}
		foreach ( array_keys( $current ) as $id ) {
			if ( ! isset( $kept[ $id ] ) ) {
				$curriculum->remove_section( $id, $actor );
			}
		}
		$rank    = array_flip( array_values( $ids ) );
		$entries = array();
		foreach ( $items as $i => $item ) {
			$item_id = is_array( $item ) ? (int) ( $item['id'] ?? 0 ) : 0;
			$key     = is_array( $item ) ? (string) ( $item['section_key'] ?? '' ) : '';
			if ( '' !== $key && ! isset( $ids[ $key ] ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'items' ) );
			}
			$section   = '' === $key ? null : $ids[ $key ];
			$entries[] = array(
				'sort'       => array( null === $section ? -1 : $rank[ $section ], is_array( $item ) ? (int) ( $item['position'] ?? PHP_INT_MAX ) : PHP_INT_MAX, $i ),
				'item_id'    => $item_id,
				'section_id' => $section,
			);
		}
		usort( $entries, static fn( array $a, array $b ): int => $a['sort'] <=> $b['sort'] );
		$curriculum->apply_layout(
			$course_id,
			new CurriculumLayout(
				array_values( $ids ),
				array_map(
					static fn( array $e ): array => array(
						'item_id'    => $e['item_id'],
						'section_id' => $e['section_id'],
					),
					$entries
				)
			),
			$actor
		);
	}

	public function add_units( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$course_id = self::int( $request, 'id' );
				$section   = self::int( $request, 'section_id' );
				$actor     = Actor::admin( self::user() );
				$units     = array_map( 'intval', self::values( $request, 'unit_ids' ) );
				$created   = 0;
				foreach ( array_map( 'intval', self::values( $request, 'post_ids' ) ) as $post_id ) {
					if ( ! in_array( get_post_type( $post_id ), array( PostTypes::LESSON, PostTypes::QUIZ ), true ) || ! current_user_can( 'edit_post', $post_id ) ) {
						DomainError::raise( ErrorCode::FORBIDDEN );
					}
					$units[] = Services::courses()->ensure_unit_for_post( $post_id );
				}
				$create = $request->get_param( 'create' );
				$placed = array();
				if ( is_array( $create ) ) {
					list( $unit, $item, $created ) = UnitFactory::create( $course_id, self::create_kind( $create ), (string) ( $create['title'] ?? '' ), $section, PHP_INT_MAX, '', $actor );
					$placed[ $unit ]               = $item;
				}
				$units = array_values( array_unique( array_filter( $units, static fn( int $u ): bool => $u > 0 ) ) );
				if ( array() === $units && array() === $placed ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'units' ) );
				}
				if ( array() !== $units ) {
					$placed += Services::curriculum()->add_units( $course_id, $units, $section > 0 ? $section : null, $actor );
				}
				$out   = self::shape( $course_id );
				$added = array();
				foreach ( $placed as $unit_id => $item_id ) {
					$added[] = array(
						'unit_id' => (int) $unit_id,
						'item_id' => (int) $item_id,
					);
				}
				$out['added'] = $added;
				if ( $created > 0 ) {
					$out['created'] = array(
						'post_id'  => $created,
						'edit_url' => (string) get_edit_post_link( $created, 'raw' ),
					);
				}
				return self::no_store( $out, 201 );
			}
		);
	}

	private static function text_lang_arg(): array {
		return array(
			'description'       => __( 'Language the section titles are shown and written in (BCP 47 code). Default: the site\'s default language (the stored titles).', 'rooster-lms' ),
			'type'              => 'string',
			'default'           => '',
			'maxLength'         => 35,
			'validate_callback' => array( Args::class, 'validate_lang' ),
			'sanitize_callback' => array( Args::class, 'sanitize_lang' ),
		);
	}

	public static function shape( int $course_id, string $text_lang = '' ): array {
		$repo       = Services::curriculum_repo();
		$sections   = $repo->sections_of_courses( array( $course_id ) )[ $course_id ] ?? array();
		$placements = $repo->placements_of_course( $course_id );
		$unit_ids   = array_map( static fn( Placement $p ): int => $p->item->unit_id, $placements );
		$units  = array() === $unit_ids ? array() : Services::unit_repo()->lesson_fields( $unit_ids );
		$titles = array() === $unit_ids ? array() : Services::posts()->titles( ObjectType::UNIT, $unit_ids, Switcher::current() );
		$posts  = array();
		foreach ( $placements as $p ) {
			$posts[] = (int) ( $titles[ $p->item->unit_id ]['post_id'] ?? 0 ) > 0 ? (int) $titles[ $p->item->unit_id ]['post_id'] : $p->unit_home_post_id;
		}
		$posts = array_values( array_filter( array_unique( $posts ) ) );
		if ( array() !== $posts ) {
			_prime_post_caches( $posts, false, false );
		}
		$shown = array();
		if ( ! Strings::writes_stored( $text_lang ) && array() !== $sections ) {
			$by_id = array();
			foreach ( $sections as $section ) {
				$by_id[ $section->id ] = $section->title;
			}
			$shown = Services::strings()->translate_many( TextObject::SECTION, $by_id, Strings::edit_language( $text_lang ) );
		}
		$out_sections = array();
		foreach ( $sections as $section ) {
			$out_sections[] = array(
				'id'       => $section->id,
				'title'    => $shown[ $section->id ] ?? $section->title,
				'position' => $section->position,
			);
		}
		$out_items = array();
		$rev_items = array();
		foreach ( $placements as $p ) {
			$item    = $p->item;
			$unit    = $units[ $item->unit_id ] ?? null;
			$post_id = (int) ( $titles[ $item->unit_id ]['post_id'] ?? 0 );
			$post_id = $post_id > 0 ? $post_id : $p->unit_home_post_id;
			$title   = trim( wp_strip_all_tags( (string) ( $titles[ $item->unit_id ]['title'] ?? '' ) ) );
			if ( '' === $title && $post_id > 0 ) {
				$title = trim( wp_strip_all_tags( get_the_title( $post_id ) ) );
			}
			$out_items[] = array(
				'id'             => $item->id,
				'unit_id'        => $item->unit_id,
				'post_id'        => $post_id,
				'type'           => null !== $unit && UnitType::QUIZ === $unit->type ? 'quiz' : 'lesson',
				'title'          => '' !== $title ? $title : __( '(no title)', 'rooster-lms' ),
				'section_id'     => $item->section_id,
				'position'       => $item->position,
				'required'       => $item->is_required,
				'preview'        => $item->is_preview,
				'lesson_kind'    => ( $unit?->lesson_kind ?? \RoosterLMS\Content\LessonKind::TEXT )->slug(),
				'duration_sec'   => $unit?->duration_sec,
				'duration_label' => (string) ( $unit?->duration_label ?? '' ),
				'published'      => ObjectState::ACTIVE === $p->unit_state,
				'edit_url'       => $post_id > 0 && current_user_can( 'edit_post', $post_id ) ? (string) get_edit_post_link( $post_id, 'raw' ) : '',
			);
			$rev_items[] = array( $item->id, (int) $item->section_id, $item->position );
		}
		return array(
			'rev'      => \RoosterLMS\Content\CurriculumRepository::rev_of( $sections, $rev_items ),
			'sections' => $out_sections,
			'items'    => $out_items,
		);
	}
}
