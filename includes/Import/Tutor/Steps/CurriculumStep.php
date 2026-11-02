<?php

namespace RoosterLMS\Import\Tutor\Steps;

use RoosterLMS\Content\CurriculumLayout;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\MasterStudy\Steps\LessonsStep as MasterStudyLessons;
use RoosterLMS\Import\Tutor\Reader;
use RoosterLMS\Import\Tutor\Schema;

defined( 'ABSPATH' ) || exit;

final class CurriculumStep extends TutorStep {

	public function key(): string {
		return 'curriculum';
	}

	protected function source_type(): string {
		return 'unit';
	}

	protected function object_type(): ImportObject {
		return ImportObject::UNIT;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$out = array();
		foreach ( Reader::unit_groups( $c->options ) as $home => $row ) {
			if ( $home > self::after_id( $after ) ) {
				$out[ $home ] = array(
					'members' => $row['group']->members,
					'kind'    => $row['kind'],
				);
			}
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$members = (array) $data['members'];
		$quiz    = 'quiz' === $data['kind'];
		$this->adopt_posts( $c, array_values( $members ), $quiz ? PostTypes::QUIZ : PostTypes::LESSON );
		$unit = null !== $entry && array() !== Services::unit_repo()->get_many( array( $entry->object_id ) )
			? $entry->object_id
			: Services::courses()->register_group( ObjectType::UNIT, $members, (int) $key, $c->actor );
		Services::unit_repo()->forget( array( $unit ), array_values( $members ) );
		if ( 'assignment' === $data['kind'] ) {
			Services::courses()->set_unit_type( $unit, UnitType::ASSIGNMENT, $c->actor );
		}
		return new LmsWrite( ImportObject::UNIT, $unit );
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		return array() !== Services::unit_repo()->get_many( array( $entry->object_id ) );
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		if ( $c->dry_run ) {
			return null;
		}
		$after = (int) ( $cursor['after'] ?? 0 );
		$items = Reader::item_posts( $c->options );
		$sum   = array();
		foreach ( Reader::course_groups( $c->options ) as $group ) {
			if ( $group->home <= $after ) {
				continue;
			}
			$course = (int) ( Reader::ledger( 'course', array( (string) $group->home ) )[ (string) $group->home ] ?? 0 );
			if ( $course > 0 && null !== Services::course_repo()->get( $course ) ) {
				foreach ( $this->place( $c, $course, Reader::curriculum( $group, $c->options, $items ), $items ) as $k => $n ) {
					$sum[ $k ] = ( $sum[ $k ] ?? 0 ) + $n;
				}
			}
			$after = $group->home;
			if ( ! self::in_time( $deadline ) ) {
				$this->totals( $c, $sum );
				return array( 'after' => $after );
			}
		}
		$this->totals( $c, $sum );
		return null;
	}

	private function place( ImportContext $c, int $course, array $sections, array $items ): array {
		$posts = array();
		foreach ( $sections as $section ) {
			$posts = array_merge( $posts, $section['items'] );
		}
		$units   = Reader::objects( ObjectType::UNIT, $posts );
		$sum     = array();
		$order   = array();
		$layout  = array();
		$keys    = array_map( static fn( array $s ): string => 0 === $s['topic'] ? 'live:' . $course : (string) $s['topic'], $sections );
		$entries = Reader::ledger( 'section', $keys );
		$live    = array();
		foreach ( $sections as $index => $section ) {
			$key   = $keys[ $index ];
			$title = '' !== $section['title'] ? $section['title'] : ( 0 === $section['topic'] ? __( 'Live sessions', 'rooster-lms' ) : (string) ( $index + 1 ) );
			$sid   = (int) ( $entries[ $key ] ?? 0 );
			if ( $sid > 0 && ! self::section_exists( $sid, $course ) ) {
				$sid = 0;
			}
			if ( 0 === $sid ) {
				$sid             = Services::curriculum()->add_section( $course, mb_substr( $title, 0, 255 ), $c->actor )->id;
				$sum['sections'] = ( $sum['sections'] ?? 0 ) + 1;
			} else {
				Services::curriculum()->rename_section( $sid, mb_substr( $title, 0, 255 ), $c->actor );
			}
			$this->put( $c, 'section', $key, ImportObject::SECTION, $sid, self::checksum( array( $section['title'], $section['titles'] ) ) );
			foreach ( (array) $section['titles'] as $lang => $text ) {
				Services::strings()->set( TextObject::SECTION, $sid, 'title', (string) $lang, mb_substr( (string) $text, 0, 255 ), $c->actor );
			}
			$order[] = $sid;
			$list    = array();
			foreach ( $section['items'] as $post ) {
				if ( isset( $units[ $post ] ) ) {
					$list[] = $units[ $post ];
					if ( 0 === $section['topic'] || in_array( $items[ $post ]['type'] ?? '', array( Schema::ZOOM, Schema::MEET ), true ) ) {
						$live[ $units[ $post ] ] = true;
					}
				} else {
					$this->finding( $c, 'item_not_imported', ImportObject::POST, (int) $post, array( 'course' => $course ) );
				}
			}
			$list = array_values( array_unique( $list ) );
			if ( array() === $list ) {
				continue;
			}
			try {
				$placed = Services::curriculum()->add_units( $course, $list, $sid, $c->actor );
			} catch ( DomainError $e ) {
				$this->finding( $c, 'placement_failed', ImportObject::SECTION, $sid, array( 'code' => $e->error->value ) );
				continue;
			}
			foreach ( $list as $unit ) {
				if ( isset( $placed[ $unit ] ) ) {
					$layout[] = array(
						'item_id'    => (int) $placed[ $unit ],
						'section_id' => $sid,
					);
				}
			}
			$sum['placed'] = ( $sum['placed'] ?? 0 ) + count( $placed );
		}
		$placements = array() === $live ? array() : Reader::items( array( $course ) );
		foreach ( array_keys( $live ) as $unit ) {
			$item = (int) ( $placements[ $course . ':' . $unit ] ?? 0 );
			if ( $item > 0 ) {
				Services::curriculum()->set_item_flags( $item, false, null, $c->actor );
			}
		}
		$this->layout( $c, $course, $order, $layout );
		return $sum;
	}

	private function layout( ImportContext $c, int $course, array $order, array $items ): void {
		$sections = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE course_id = %d ORDER BY position, id', Db::table( 'sections' ), $course ) );
		$all      = Db::rows( 'SELECT id, section_id FROM %i WHERE course_id = %d AND state = 1 ORDER BY position, id', Db::table( 'items' ), $course );
		$want_s   = array_values( array_unique( array_merge( array_values( array_intersect( $order, $sections ) ), $sections ) ) );
		$seen     = array();
		$by       = array();
		foreach ( $items as $row ) {
			$seen[ $row['item_id'] ]          = true;
			$by[ (int) $row['section_id'] ][] = $row;
		}
		foreach ( $all as $row ) {
			if ( ! isset( $seen[ (int) $row['id'] ] ) ) {
				$sid          = null === $row['section_id'] ? 0 : (int) $row['section_id'];
				$by[ $sid ][] = array(
					'item_id'    => (int) $row['id'],
					'section_id' => 0 === $sid ? null : $sid,
				);
			}
		}
		$want_i = $by[0] ?? array();
		foreach ( $want_s as $sid ) {
			$want_i = array_merge( $want_i, $by[ $sid ] ?? array() );
		}
		try {
			Services::curriculum()->apply_layout( $course, new CurriculumLayout( $want_s, $want_i ), $c->actor );
		} catch ( DomainError $e ) {
			$this->finding( $c, 'layout_failed', ImportObject::COURSE, $course, array( 'code' => $e->error->value ) );
		}
	}

	private static function section_exists( int $section, int $course ): bool {
		return null !== Db::value( 'SELECT id FROM %i WHERE id = %d AND course_id = %d', Db::table( 'sections' ), $section, $course );
	}

	protected function undo_plan(): array {
		return array(
			array(
				'section',
				static function ( ImportContext $c, array $entries ): void {
					unset( $c );
					$ids = self::object_ids( $entries );
					Services::strings()->delete_objects( TextObject::SECTION, $ids );
					self::delete_ids( 'sections', $ids );
					Services::curriculum_repo()->forget();
				},
			),
			array(
				'unit',
				static function ( ImportContext $c, array $entries ): void {
					unset( $c );
					MasterStudyLessons::delete_units( self::object_ids( $entries ) );
				},
			),
			$this->restore_phase( PostTypes::LESSON ),
			$this->restore_phase( PostTypes::QUIZ ),
		);
	}
}
