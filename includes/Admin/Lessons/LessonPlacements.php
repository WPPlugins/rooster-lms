<?php

namespace RoosterLMS\Admin\Lessons;

use RoosterLMS\Content\CurriculumLayout;
use RoosterLMS\Content\Item;
use RoosterLMS\Content\ItemState;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\Unit;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class LessonPlacements {

	public const LAST = -1;

	public static function lesson( int $unit_id, Actor $actor ): Unit {
		$unit = Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null;
		if ( null === $unit || UnitType::QUIZ === $unit->type || (int) $unit->home_post_id <= 0 ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		Authorize::edit_post( $actor, (int) $unit->home_post_id );
		return $unit;
	}

	public static function placement( int $unit_id, int $item_id ): Item {
		Services::curriculum_repo()->forget();
		$item = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		if ( null === $item || $item->unit_id !== $unit_id || ItemState::ACTIVE !== $item->state ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $item;
	}

	public static function course( int $course_id, Actor $actor ): void {
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course || ObjectState::TRASHED === $course->state ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		Authorize::edit_post( $actor, (int) $course->home_post_id );
	}

	public function add( int $unit_id, int $course_id, int $section, Actor $actor ): array {
		self::lesson( $unit_id, $actor );
		self::course( $course_id, $actor );
		$before = self::active_item( $unit_id, $course_id );
		$map    = Services::curriculum()->add_units( $course_id, array( $unit_id ), self::section_of( $course_id, $section ), $actor );
		return array(
			'item'  => (int) ( $map[ $unit_id ] ?? 0 ),
			'added' => 0 === $before,
		);
	}

	public function remove( int $unit_id, int $item_id, bool $confirmed, Actor $actor ): array {
		self::lesson( $unit_id, $actor );
		$item = self::placement( $unit_id, $item_id );
		self::course( $item->course_id, $actor );
		self::require_confirmation( $item->id, $confirmed );
		$where = array(
			'course'   => $item->course_id,
			'section'  => (int) $item->section_id,
			'position' => self::index_in_section( $item ),
		);
		Services::curriculum()->remove_item( $item->id, $actor );
		return $where;
	}

	public function move( int $unit_id, int $item_id, int $course_id, bool $confirmed, Actor $actor ): array {
		self::lesson( $unit_id, $actor );
		$item = self::placement( $unit_id, $item_id );
		if ( $item->course_id === $course_id ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'same_course' ) );
		}
		self::course( $item->course_id, $actor );
		self::course( $course_id, $actor );
		self::require_confirmation( $item->id, $confirmed );
		$from   = array(
			'course'   => $item->course_id,
			'section'  => (int) $item->section_id,
			'position' => self::index_in_section( $item ),
		);
		$before = self::active_item( $unit_id, $course_id );
		$added  = (int) Transaction::run(
			static function () use ( $unit_id, $course_id, $item, $actor ): int {
				$curriculum = Services::curriculum();
				$map        = $curriculum->add_units( $course_id, array( $unit_id ), self::section_of( $course_id, self::LAST ), $actor );
				$curriculum->remove_item( $item->id, $actor );
				return (int) ( $map[ $unit_id ] ?? 0 );
			}
		);
		return array(
			'item'  => $added,
			'added' => 0 === $before,
			'from'  => $from,
		);
	}

	public function restore( int $unit_id, int $course_id, int $section, int $position, Actor $actor ): array {
		self::lesson( $unit_id, $actor );
		self::course( $course_id, $actor );
		$before = self::active_item( $unit_id, $course_id );
		return Transaction::run(
			static function () use ( $unit_id, $course_id, $section, $position, $actor, $before ): array {
				$curriculum = Services::curriculum();
				$sections   = Services::curriculum_repo()->sections_of_courses( array( $course_id ) )[ $course_id ] ?? array();
				$known      = array_map( static fn( $s ): int => (int) $s->id, $sections );
				$target     = $section > 0 && in_array( $section, $known, true ) ? $section : ( $section > 0 ? self::LAST : 0 );
				$map        = $curriculum->add_units( $course_id, array( $unit_id ), self::section_of( $course_id, $target ), $actor );
				$item_id    = (int) ( $map[ $unit_id ] ?? 0 );
				if ( $item_id > 0 && $position > 0 && 0 === $before ) {
					self::place_at( $course_id, $item_id, $position, $actor );
				}
				return array(
					'item'  => $item_id,
					'added' => 0 === $before,
				);
			}
		);
	}

	public static function impact( int $item_id ): array {
		$row      = Db::row(

				'SELECT i.course_id, i.is_required, COUNT(DISTINCT ip.user_id) AS learners, COUNT(DISTINCT CASE WHEN ip.status = %d THEN ip.user_id END) AS completed
				FROM %i i LEFT JOIN %i ip ON ip.item_id = i.id WHERE i.id = %d GROUP BY i.id',
				ProgressStatus::COMPLETED->value,
				Db::table( 'items' ),
				Db::table( 'item_progress' ),
				$item_id

		);
		$learners = null === $row ? 0 : (int) $row['learners'];
		$done     = null === $row ? 0 : (int) $row['completed'];
		$course   = null === $row ? 0 : (int) Db::value( 'SELECT COUNT(DISTINCT user_id) FROM %i WHERE course_id = %d', Db::table( 'progress' ), (int) $row['course_id'] );
		return array(
			'learners'        => $learners,
			'completed'       => $done,
			'in_progress'     => max( 0, $learners - $done ),
			'required'        => null !== $row && 1 === (int) $row['is_required'],
			'course_learners' => $course,
		);
	}

	private static function require_confirmation( int $item_id, bool $confirmed ): void {
		if ( $confirmed ) {
			return;
		}
		$impact = self::impact( $item_id );
		if ( $impact['learners'] > 0 ) {
			DomainError::raise(
				ErrorCode::NEEDS_CONFIRMATION,
				array(
					'reason'    => 'progress',
					'learners'  => $impact['learners'],
					'completed' => $impact['completed'],
				)
			);
		}
	}

	private static function active_item( int $unit_id, int $course_id ): int {
		return (int) Db::value( 'SELECT id FROM %i WHERE course_id = %d AND unit_id = %d AND state = %d', Db::table( 'items' ), $course_id, $unit_id, ItemState::ACTIVE->value );
	}

	private static function section_of( int $course_id, int $section ): ?int {
		if ( self::LAST === $section ) {
			$sections = Services::curriculum_repo()->sections_of_courses( array( $course_id ) )[ $course_id ] ?? array();
			return array() === $sections ? null : (int) end( $sections )->id;
		}
		return $section > 0 ? $section : null;
	}

	private static function index_in_section( Item $item ): int {
		$before = null === $item->section_id
			? (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE course_id = %d AND section_id IS NULL AND state = %d AND (position < %d OR (position = %d AND id < %d))', Db::table( 'items' ), $item->course_id, ItemState::ACTIVE->value, $item->position, $item->position, $item->id )
			: (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE course_id = %d AND section_id = %d AND state = %d AND (position < %d OR (position = %d AND id < %d))', Db::table( 'items' ), $item->course_id, $item->section_id, ItemState::ACTIVE->value, $item->position, $item->position, $item->id );
		return $before + 1;
	}

	private static function place_at( int $course_id, int $item_id, int $position, Actor $actor ): void {
		$repo = Services::curriculum_repo();
		$repo->forget();
		$placements = $repo->placements_of_course( $course_id );
		$sections   = array_map( static fn( $s ): int => (int) $s->id, $repo->sections_of_courses( array( $course_id ) )[ $course_id ] ?? array() );
		$moved      = null;
		$groups     = array();
		foreach ( $placements as $p ) {
			if ( $p->item->id === $item_id ) {
				$moved = $p->item;
				continue;
			}
			$groups[ (int) $p->item->section_id ][] = $p->item->id;
		}
		if ( null === $moved ) {
			return;
		}
		$key   = (int) $moved->section_id;
		$list  = $groups[ $key ] ?? array();
		$index = min( max( 0, $position - 1 ), count( $list ) );
		array_splice( $list, $index, 0, array( $item_id ) );
		$groups[ $key ] = $list;
		$items          = array();
		foreach ( array_merge( array( 0 ), $sections ) as $section ) {
			foreach ( $groups[ $section ] ?? array() as $id ) {
				$items[] = array(
					'item_id'    => $id,
					'section_id' => 0 === $section ? null : $section,
				);
			}
		}
		Services::curriculum()->apply_layout( $course_id, new CurriculumLayout( $sections, $items ), $actor );
	}
}
