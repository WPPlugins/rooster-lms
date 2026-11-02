<?php

namespace RoosterLMS\Content;

use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class CurriculumService {

	public function add_section( int $course_id, string $title, Actor $actor ): Section {
		$this->authorize( $course_id, $actor );
		$title   = self::title( $title );
		$section = Transaction::run(
			function () use ( $course_id, $title, $actor ): Section {
			$this->lock_course( $course_id );
				$max = (int) Db::value( 'SELECT COALESCE(MAX(position), 0) FROM %i WHERE course_id = %d FOR UPDATE', Db::table( 'sections' ), $course_id );
				Db::query( 'INSERT INTO %i (course_id, position, title) VALUES (%d, %d, %s)', Db::table( 'sections' ), $course_id, $max + 1, $title );
				$section = new Section( Db::insert_id(), $course_id, $max + 1, $title );
				$this->changed( $course_id, $actor, false );
				return $section;
			}
		);
		Services::strings()->register( \RoosterLMS\I18n\TextObject::SECTION, $section->id, $title );
		return $section;
	}

	public function rename_section( int $section_id, string $title, Actor $actor ): void {
		$course_id = $this->section_course( $section_id );
		$this->authorize( $course_id, $actor );
		$title    = self::title( $title );
		$previous = '';
		Transaction::run(
			function () use ( $course_id, $section_id, $title, $actor, &$previous ): void {
			$this->lock_course( $course_id );
				$row = Db::row( 'SELECT title FROM %i WHERE id = %d AND course_id = %d FOR UPDATE', Db::table( 'sections' ), $section_id, $course_id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$previous = (string) $row['title'];
				if ( (string) $row['title'] === $title ) {
					return;
				}
				Db::query( 'UPDATE %i SET title = %s WHERE id = %d', Db::table( 'sections' ), $title, $section_id );
				$this->changed( $course_id, $actor, false );
			}
		);
		Services::strings()->register( \RoosterLMS\I18n\TextObject::SECTION, $section_id, $title, '', $previous );
	}

	public function remove_section( int $section_id, Actor $actor ): void {
		$course_id = $this->section_course( $section_id );
		$this->authorize( $course_id, $actor );
		Transaction::run(
			function () use ( $course_id, $section_id, $actor ): void {
			$this->lock_course( $course_id );
				$sections = Db::col( 'SELECT id FROM %i WHERE course_id = %d ORDER BY position, id FOR UPDATE', Db::table( 'sections' ), $course_id );
				if ( ! in_array( (string) $section_id, $sections, true ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$max   = (int) Db::value( 'SELECT COALESCE(MAX(position), 0) FROM %i WHERE course_id = %d AND section_id IS NULL FOR UPDATE', Db::table( 'items' ), $course_id );
				$moved = Db::col( 'SELECT id FROM %i WHERE course_id = %d AND section_id = %d ORDER BY position, id FOR UPDATE', Db::table( 'items' ), $course_id, $section_id );
				foreach ( $moved as $item_id ) {
					++$max;
					Db::query( 'UPDATE %i SET section_id = NULL, position = %d WHERE id = %d', Db::table( 'items' ), $max, (int) $item_id );
				}
				Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( 'sections' ), $section_id );
				Services::strings()->delete_objects( \RoosterLMS\I18n\TextObject::SECTION, array( $section_id ) );
				$position = 0;
				foreach ( $sections as $id ) {
					if ( (int) $id === $section_id ) {
						continue;
					}
					++$position;
					Db::query( 'UPDATE %i SET position = %d WHERE id = %d AND position <> %d', Db::table( 'sections' ), $position, (int) $id, $position );
				}
				$this->changed( $course_id, $actor, false );
			}
		);
	}

	public function add_units( int $course_id, array $unit_ids, ?int $section_id, Actor $actor ): array {
		$this->authorize( $course_id, $actor );
		$unit_ids = CourseRepository::ids( $unit_ids );
		if ( array() === $unit_ids ) {
			return array();
		}
		$units = Services::unit_repo()->get_many( $unit_ids );
		foreach ( $unit_ids as $unit_id ) {
			if ( ! isset( $units[ $unit_id ] ) ) {
				DomainError::raise( ErrorCode::NOT_FOUND, array( 'unit_id' => $unit_id ) );
			}
			Authorize::edit_post( $actor, (int) $units[ $unit_id ]->home_post_id );
		}
		return Transaction::run(
			function () use ( $course_id, $unit_ids, $section_id, $actor ): array {
			$this->lock_course( $course_id );
				if ( null !== $section_id && null === Db::row( 'SELECT id FROM %i WHERE id = %d AND course_id = %d FOR UPDATE', Db::table( 'sections' ), $section_id, $course_id ) ) {
					DomainError::raise( ErrorCode::INVALID );
				}
				$existing = array();
				$rows     = Db::rows(

						'SELECT id, unit_id, state, is_required FROM %i WHERE course_id = %d AND unit_id IN (' . implode( ',', array_fill( 0, count( $unit_ids ), '%d' ) ) . ') ORDER BY id FOR UPDATE',
						array_merge( array( Db::table( 'items' ), $course_id ), $unit_ids )

				);
				foreach ( $rows as $row ) {
					$existing[ (int) $row['unit_id'] ] = $row;
				}
				$max    = null === $section_id
					? (int) Db::value( 'SELECT COALESCE(MAX(position), 0) FROM %i WHERE course_id = %d AND section_id IS NULL FOR UPDATE', Db::table( 'items' ), $course_id )
					: (int) Db::value( 'SELECT COALESCE(MAX(position), 0) FROM %i WHERE course_id = %d AND section_id = %d FOR UPDATE', Db::table( 'items' ), $course_id, $section_id );
				$states = array();
				foreach ( Db::rows( 'SELECT id, state, unit_type, quiz_mode FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $unit_ids ), '%d' ) ) . ') LOCK IN SHARE MODE', array_merge( array( Db::table( 'units' ) ), $unit_ids ) ) as $row ) {
					if ( UnitType::QUIZ->value === (int) $row['unit_type'] && QuizMode::BANK->value === (int) $row['quiz_mode'] ) {
						DomainError::raise(
							ErrorCode::INVALID,
							array(
								'reason'  => 'bank',
								'unit_id' => (int) $row['id'],
							)
						);
					}
					$states[ (int) $row['id'] ] = (int) $row['state'];
				}
				$out           = array();
				$changed       = false;
				$required_more = false;
				foreach ( $unit_ids as $unit_id ) {
					$row = $existing[ $unit_id ] ?? null;
					if ( null !== $row && ItemState::ACTIVE->value === (int) $row['state'] ) {
						$out[ $unit_id ] = (int) $row['id'];
						continue;
					}
					++$max;
					if ( null !== $row ) {
						if ( null === $section_id ) {
							Db::query( 'UPDATE %i SET state = %d, section_id = NULL, position = %d WHERE id = %d', Db::table( 'items' ), ItemState::ACTIVE->value, $max, (int) $row['id'] );
						} else {
							Db::query( 'UPDATE %i SET state = %d, section_id = %d, position = %d WHERE id = %d', Db::table( 'items' ), ItemState::ACTIVE->value, $section_id, $max, (int) $row['id'] );
						}
						$out[ $unit_id ] = (int) $row['id'];
						$required        = 1 === (int) $row['is_required'];
					} else {
						if ( null === $section_id ) {
							Db::query( 'INSERT INTO %i (course_id, section_id, unit_id, position, is_required, is_preview, state) VALUES (%d, NULL, %d, %d, 1, 0, %d)', Db::table( 'items' ), $course_id, $unit_id, $max, ItemState::ACTIVE->value );
						} else {
							Db::query( 'INSERT INTO %i (course_id, section_id, unit_id, position, is_required, is_preview, state) VALUES (%d, %d, %d, %d, 1, 0, %d)', Db::table( 'items' ), $course_id, $section_id, $unit_id, $max, ItemState::ACTIVE->value );
						}
						$out[ $unit_id ] = Db::insert_id();
						$required        = true;
					}
					$changed = true;
					if ( $required && ObjectState::ACTIVE->value === ( $states[ $unit_id ] ?? 0 ) ) {
						$required_more = true;
					}
				}
				if ( $changed ) {
					$this->changed( $course_id, $actor, $required_more );
				}
				return $out;
			}
		);
	}

	public function remove_item( int $item_id, Actor $actor ): bool {
		$item = $this->item( $item_id );
		$this->authorize( $item->course_id, $actor );
		return Transaction::run(
			function () use ( $item, $actor ): bool {
			$this->lock_course( $item->course_id );
				$row = Db::row( 'SELECT state, is_required FROM %i WHERE id = %d FOR UPDATE', Db::table( 'items' ), $item->id );
				if ( null === $row || ItemState::REMOVED->value === (int) $row['state'] ) {
					return false;
				}
				Db::query( 'UPDATE %i SET state = %d WHERE id = %d', Db::table( 'items' ), ItemState::REMOVED->value, $item->id );
				$this->changed( $item->course_id, $actor, 1 === (int) $row['is_required'] && $this->unit_active( $item->unit_id ) );
				return true;
			}
		);
	}

	public function set_item_flags( int $item_id, ?bool $required, ?bool $preview, Actor $actor ): bool {
		$item = $this->item( $item_id );
		$this->authorize( $item->course_id, $actor );
		return Transaction::run(
			function () use ( $item, $required, $preview, $actor ): bool {
			$this->lock_course( $item->course_id );
				$row = Db::row( 'SELECT state, is_required, is_preview FROM %i WHERE id = %d FOR UPDATE', Db::table( 'items' ), $item->id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$new_required = null === $required ? (int) $row['is_required'] : ( $required ? 1 : 0 );
				$new_preview  = null === $preview ? (int) $row['is_preview'] : ( $preview ? 1 : 0 );
				if ( $new_required === (int) $row['is_required'] && $new_preview === (int) $row['is_preview'] ) {
					return false;
				}
				Db::query( 'UPDATE %i SET is_required = %d, is_preview = %d WHERE id = %d', Db::table( 'items' ), $new_required, $new_preview, $item->id );
				$set_changed = $new_required !== (int) $row['is_required'] && ItemState::ACTIVE->value === (int) $row['state'] && $this->unit_active( $item->unit_id );
				$this->changed( $item->course_id, $actor, $set_changed );
				return true;
			}
		);
	}

	public function set_item_rules( int $item_id, ItemRules $r, Actor $actor ): bool {
		$item = $this->item( $item_id );
		$this->authorize( $item->course_id, $actor );
		$days = null;
		$at   = null;
		if ( UnlockRule::DAYS_AFTER_ENROLMENT === $r->unlock ) {
			if ( null === $r->days || $r->days < 0 || $r->days > 65535 ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'unlock_days' ) );
			}
			$days = $r->days;
		}
		if ( UnlockRule::ON_DATE === $r->unlock ) {
			if ( null === $r->at || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $r->at ) || false === strtotime( $r->at . ' UTC' ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'unlock_at' ) );
			}
			$at = $r->at;
		}
		$clean = new ItemRules( $r->unlock, $days, $at, $r->quiz_completion );
		return (bool) Transaction::run(
			function () use ( $item, $clean, $actor ): bool {
			$this->lock_course( $item->course_id );
				$row = Db::row( 'SELECT unlock_rule, unlock_days, unlock_at, quiz_completion FROM %i WHERE id = %d FOR UPDATE', Db::table( 'items' ), $item->id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$old = ItemRules::from_row( $row );
				if ( $old->equals( $clean ) ) {
					return false;
				}
				$sql  = 'UPDATE %i SET unlock_rule = %d, quiz_completion = %d'
					. ( null === $clean->days ? ', unlock_days = NULL' : ', unlock_days = %d' )
					. ( null === $clean->at ? ', unlock_at = NULL' : ', unlock_at = %s' )
					. ' WHERE id = %d';
				$args = array( Db::table( 'items' ), $clean->unlock->value, $clean->quiz_completion->value );
				if ( null !== $clean->days ) {
					$args[] = $clean->days;
				}
				if ( null !== $clean->at ) {
					$args[] = $clean->at;
				}
				$args[] = $item->id;
				Db::query( $sql, $args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the query is built above from constant SQL and placeholders only; every value is a replacement.
				( new EventWriter() )->record( new Event( Verb::ITEM_RULES_CHANGED, $actor, 0, $item->course_id, $item->id ) );
				if ( $old->quiz_completion !== $clean->quiz_completion ) {
					Services::progress()->schedule_recompute( $item->course_id );
				}
				Services::curriculum_repo()->forget();
				Services::gate()->forget();
				return true;
			}
		);
	}

	public function apply_layout( int $course_id, CurriculumLayout $layout, Actor $actor ): void {
		$this->authorize( $course_id, $actor );
		Transaction::run(
			function () use ( $course_id, $layout, $actor ): void {
			$this->lock_course( $course_id );
				$sections = array();
				foreach ( Db::rows( 'SELECT id, position FROM %i WHERE course_id = %d FOR UPDATE', Db::table( 'sections' ), $course_id ) as $row ) {
					$sections[ (int) $row['id'] ] = (int) $row['position'];
				}
				$items = array();
				foreach ( Db::rows( 'SELECT id, section_id, position FROM %i WHERE course_id = %d AND state = %d FOR UPDATE', Db::table( 'items' ), $course_id, ItemState::ACTIVE->value ) as $row ) {
					$items[ (int) $row['id'] ] = array( null === $row['section_id'] ? null : (int) $row['section_id'], (int) $row['position'] );
				}
				$want_sections = array_map( 'intval', $layout->sections );
				if ( count( $want_sections ) !== count( array_unique( $want_sections ) ) || self::sorted( $want_sections ) !== self::sorted( array_keys( $sections ) ) ) {
					DomainError::raise( ErrorCode::INVALID );
				}
				$want_items = array();
				foreach ( $layout->items as $entry ) {
					$id      = (int) ( $entry['item_id'] ?? 0 );
					$section = isset( $entry['section_id'] ) && null !== $entry['section_id'] ? (int) $entry['section_id'] : null;
					if ( isset( $want_items[ $id ] ) || ! isset( $items[ $id ] ) || ( null !== $section && ! isset( $sections[ $section ] ) ) ) {
						DomainError::raise( ErrorCode::INVALID );
					}
					$want_items[ $id ] = $section;
				}
				if ( count( $want_items ) !== count( $items ) ) {
					DomainError::raise( ErrorCode::INVALID );
				}
				$changed = false;
				foreach ( $want_sections as $i => $id ) {
					if ( $sections[ $id ] !== $i + 1 ) {
						Db::query( 'UPDATE %i SET position = %d WHERE id = %d', Db::table( 'sections' ), $i + 1, $id );
						$changed = true;
					}
				}
				$counters = array();
				foreach ( $want_items as $id => $section ) {
					$key              = null === $section ? 0 : $section;
					$counters[ $key ] = ( $counters[ $key ] ?? 0 ) + 1;
					if ( $items[ $id ][0] !== $section || $items[ $id ][1] !== $counters[ $key ] ) {
						if ( null === $section ) {
							Db::query( 'UPDATE %i SET section_id = NULL, position = %d WHERE id = %d', Db::table( 'items' ), $counters[ $key ], $id );
						} else {
							Db::query( 'UPDATE %i SET section_id = %d, position = %d WHERE id = %d', Db::table( 'items' ), $section, $counters[ $key ], $id );
						}
						$changed = true;
					}
				}
				if ( $changed ) {
					$this->changed( $course_id, $actor, false );
				}
			}
		);
	}

	public function rev_for_update( int $course_id, Actor $actor ): string {
		$this->authorize( $course_id, $actor );
		$this->lock_course( $course_id );
		return Services::curriculum_repo()->rev( $course_id );
	}

	private function changed( int $course_id, Actor $actor, bool $set_changed ): void {
		( new EventWriter() )->record( new Event( Verb::CURRICULUM_CHANGED, $actor, 0, $course_id ) );
		if ( $set_changed ) {
			Services::progress()->schedule_recompute( $course_id );
		}
		Services::curriculum_repo()->forget();
		Services::gate()->forget();
		Services::visibility()->bump();
	}

	private function authorize( int $course_id, Actor $actor ): void {
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		Authorize::edit_post( $actor, $course->home_post_id );
	}

	private function lock_course( int $course_id ): void {
		if ( null === Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'courses' ), $course_id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
	}

	private function section_course( int $section_id ): int {
		$course = Db::value( 'SELECT course_id FROM %i WHERE id = %d', Db::table( 'sections' ), $section_id );
		if ( null === $course ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return (int) $course;
	}

	private function item( int $item_id ): Item {
		$item = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		if ( null === $item ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $item;
	}

	private function unit_active( int $unit_id ): bool {
		return ObjectState::ACTIVE->value === (int) Db::value( 'SELECT state FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'units' ), $unit_id );
	}

	private static function title( string $title ): string {
		return mb_substr( sanitize_text_field( $title ), 0, 255 );
	}

	private static function sorted( array $ids ): array {
		$ids = array_map( 'intval', $ids );
		sort( $ids );
		return $ids;
	}
}
