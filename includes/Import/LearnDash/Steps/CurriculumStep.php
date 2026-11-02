<?php

namespace RoosterLMS\Import\LearnDash\Steps;

use RoosterLMS\Content\CurriculumLayout;
use RoosterLMS\Content\ItemState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnDash\LdSite;
use RoosterLMS\Import\LearnDash\LdStep;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\Group;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\MasterStudy\Steps\LessonsStep as MsLessons;

defined( 'ABSPATH' ) || exit;

final class CurriculumStep extends LdStep {

	public function key(): string {
		return 'curriculum';
	}

	protected function source_type(): string {
		return 'curr';
	}

	protected function object_type(): ImportObject {
		return ImportObject::COURSE;
	}

	private function step_groups( ImportContext $c ): array {
		$out = array();
		foreach ( $this->site( $c )->lesson_groups( $c->options ) as $group ) {
			foreach ( $group->ids() as $id ) {
				$out[ $id ] = array( $group, PostTypes::LESSON );
			}
		}
		foreach ( $this->site( $c )->quiz_groups( $c->options ) as $group ) {
			foreach ( $group->ids() as $id ) {
				$out[ $id ] = array( $group, PostTypes::QUIZ );
			}
		}
		return $out;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$site   = $this->site( $c );
		$steps  = $this->step_groups( $c );
		$layout = (string) $this->option( $c, 'topics_layout' );
		$out    = array();
		foreach ( $site->course_groups( $c->options ) as $course ) {
			if ( $course->home <= self::after_id( $after ) ) {
				continue;
			}
			$tree         = $site->tree( $course->home );
			$homes        = array();
			$missing      = array();
			$translations = array();
			foreach ( LdSite::tree_posts( $tree ) as $post ) {
				if ( isset( $steps[ $post ] ) ) {
					$homes[ $post ] = array( $steps[ $post ][0]->home, $steps[ $post ][1], $steps[ $post ][0]->members );
				} else {
					$missing[] = $post;
				}
			}
			$headings = LdSite::headings( $course->home );
			foreach ( $course->members as $lang => $member ) {
				if ( $member !== $course->home ) {
					$translations[ $lang ] = LdSite::headings( $member );
				}
			}
			$out[ $course->home ] = array(
				'tree'         => $tree,
				'homes'        => $homes,
				'missing'      => $missing,
				'headings'     => $headings,
				'translations' => $translations,
				'layout'       => $layout,
				'titles'       => self::titles( $tree ),
			);
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	private static function titles( array $tree ): array {
		$ids = array_map( static fn( array $l ): int => (int) $l['id'], $tree['lessons'] );
		$out = array();
		foreach ( LdSite::posts( $ids ) as $id => $row ) {
			$out[ $id ] = (string) $row['title'];
		}
		return $out;
	}

	public static function plan( array $data ): array {
		$tree       = $data['tree'];
		$headings   = 'sections' === $data['layout'] ? array() : (array) $data['headings'];
		$has_topics = array() !== array_filter( $tree['lessons'], static fn( array $l ): bool => array() !== $l['topics'] );
		$per_lesson = 'sections' === $data['layout'] || ( 'auto' === $data['layout'] && array() === $headings && $has_topics );
		$plan       = array(
			array(
				'title'  => null,
				'titles' => array(),
				'posts'  => array(),
			),
		);
		$open       = static function ( int $index ) use ( &$plan, $headings, $data ): void {
			foreach ( $headings[ $index ] ?? array() as $n => $title ) {
				$titles = array();
				foreach ( (array) $data['translations'] as $lang => $other ) {
					$t = $other[ $index ][ $n ] ?? '';
					if ( '' !== $t ) {
						$titles[ $lang ] = $t;
					}
				}
				$plan[] = array(
					'title'  => $title,
					'titles' => $titles,
					'posts'  => array(),
				);
			}
		};
		foreach ( $tree['lessons'] as $index => $lesson ) {
			if ( $per_lesson ) {
				$plan[] = array(
					'title'  => (string) ( $data['titles'][ $lesson['id'] ] ?? '' ),
					'titles' => array(),
					'posts'  => array(),
				);
			} else {
				$open( $index );
			}
			$at                     = count( $plan ) - 1;
			$plan[ $at ]['posts'][] = $lesson['id'];
			foreach ( $lesson['topics'] as $topic ) {
				$plan[ $at ]['posts'][] = $topic['id'];
				foreach ( $topic['quizzes'] as $quiz ) {
					$plan[ $at ]['posts'][] = $quiz;
				}
			}
			foreach ( $lesson['quizzes'] as $quiz ) {
				$plan[ $at ]['posts'][] = $quiz;
			}
		}
		if ( ! $per_lesson ) {
			foreach ( array_keys( $headings ) as $index ) {
				if ( $index >= count( $tree['lessons'] ) ) {
					$open( (int) $index );
				}
			}
		}
		if ( array() !== $tree['quizzes'] ) {
			if ( $per_lesson ) {
				$plan[] = array(
					'title'  => _x( 'Final', 'section title of imported course-level quizzes', 'rooster-lms' ),
					'titles' => array(),
					'posts'  => $tree['quizzes'],
				);
			} else {
				$at                   = count( $plan ) - 1;
				$plan[ $at ]['posts'] = array_merge( $plan[ $at ]['posts'], $tree['quizzes'] );
			}
		}
		return $plan;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$course_entry = self::entry( $c, 'course', $key );
		$course       = null === $course_entry ? null : Services::course_repo()->get( $course_entry->object_id );
		if ( null === $course ) {
			$this->finding( $c, 'course_not_imported', ImportObject::POST, (int) $key );
			return null;
		}
		foreach ( (array) $data['missing'] as $post ) {
			$this->finding( $c, 'step_missing', ImportObject::POST, (int) $post, array( 'course' => $course->id ) );
		}
		$units = array();
		foreach ( (array) $data['homes'] as $post => $home ) {
			$units[ (int) $post ] = $this->unit( $c, (int) $home[0], (string) $home[1], (array) $home[2] );
		}
		$plan     = self::plan( $data );
		$sections = array();
		$items    = array();
		foreach ( $plan as $n => $section ) {
			$section_id = null;
			if ( null !== $section['title'] ) {
				$section_id = $this->section( $c, $course->id, $key . ':' . $n, '' !== $section['title'] ? $section['title'] : (string) $n, $section['titles'] );
				$sections[] = $section_id;
			}
			$ids = array();
			foreach ( $section['posts'] as $post ) {
				if ( isset( $units[ $post ] ) && $units[ $post ] > 0 && ! in_array( $units[ $post ], $ids, true ) ) {
					$ids[] = $units[ $post ];
				}
			}
			$placed = array() === $ids ? array() : Services::curriculum()->add_units( $course->id, $ids, $section_id, $c->actor );
			foreach ( $ids as $unit ) {
				if ( isset( $placed[ $unit ] ) && ! array_key_exists( $placed[ $unit ], $items ) ) {
					$items[ $placed[ $unit ] ] = $section_id;
				}
			}
		}
		$this->layout( $c, $course->id, $key, $sections, $items );
		return new LmsWrite( ImportObject::COURSE, $course->id );
	}

	private function unit( ImportContext $c, int $home, string $type, array $members ): int {
		$entry = self::entry( $c, 'unit', (string) $home );
		if ( null !== $entry && array() !== Services::unit_repo()->get_many( array( $entry->object_id ) ) ) {
			return $entry->object_id;
		}
		$this->adopt_posts( $c, array_values( $members ), $type );
		$unit = Services::courses()->register_group( ObjectType::UNIT, $members, $home, $c->actor );
		Services::unit_repo()->forget( array( $unit ), array_values( $members ) );
		self::put( $c, 'unit', (string) $home, ImportObject::UNIT, $unit );
		return $unit;
	}

	private function section( ImportContext $c, int $course, string $key, string $title, array $titles ): int {
		$entry = self::entry( $c, 'sec', $key );
		$id    = null !== $entry && null !== Db::value( 'SELECT id FROM %i WHERE id = %d AND course_id = %d', Db::table( 'sections' ), $entry->object_id, $course ) ? $entry->object_id : 0;
		if ( 0 === $id ) {
			$id = Services::curriculum()->add_section( $course, $title, $c->actor )->id;
			self::put( $c, 'sec', $key, ImportObject::SECTION, $id );
		} else {
			Services::curriculum()->rename_section( $id, $title, $c->actor );
		}
		foreach ( $titles as $lang => $text ) {
			Services::strings()->set( TextObject::SECTION, $id, 'title', (string) $lang, (string) $text, $c->actor );
		}
		return $id;
	}

	private function layout( ImportContext $c, int $course, string $key, array $sections, array $items ): void {
		global $wpdb;
		$units = array_map( 'intval', Db::col( 'SELECT object_id FROM %i WHERE source_lms = %s AND source_type = %s AND object_type = %d', Db::table( 'import_map' ), LdSite::SOURCE, 'unit', ImportObject::UNIT->value ) );
		$ours  = array_flip( $units );
		foreach ( Db::rows( 'SELECT id, unit_id FROM %i WHERE course_id = %d AND state = %d', Db::table( 'items' ), $course, ItemState::ACTIVE->value ) as $row ) {
			if ( ! array_key_exists( (int) $row['id'], $items ) && isset( $ours[ (int) $row['unit_id'] ] ) ) {
				Services::curriculum()->remove_item( (int) $row['id'], $c->actor );
			}
		}
		foreach ( Db::rows( 'SELECT source_key, object_id FROM %i WHERE source_lms = %s AND source_type = %s AND source_key LIKE %s', Db::table( 'import_map' ), LdSite::SOURCE, 'sec', $wpdb->esc_like( $key . ':' ) . '%' ) as $row ) {
			if ( ! in_array( (int) $row['object_id'], $sections, true ) && null !== Db::value( 'SELECT id FROM %i WHERE id = %d AND course_id = %d', Db::table( 'sections' ), (int) $row['object_id'], $course ) ) {
				Services::curriculum()->remove_section( (int) $row['object_id'], $c->actor );
			}
		}
		$all_sections = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE course_id = %d ORDER BY position, id', Db::table( 'sections' ), $course ) );
		$order        = array_merge( $sections, array_values( array_diff( $all_sections, $sections ) ) );
		$rows         = Db::rows( 'SELECT id, section_id FROM %i WHERE course_id = %d AND state = %d ORDER BY position, id', Db::table( 'items' ), $course, ItemState::ACTIVE->value );
		$by           = array();
		foreach ( $items as $item => $section ) {
			$by[ null === $section ? 0 : $section ][] = $item;
		}
		foreach ( $rows as $row ) {
			if ( ! array_key_exists( (int) $row['id'], $items ) ) {
				$by[ null === $row['section_id'] ? 0 : (int) $row['section_id'] ][] = (int) $row['id'];
			}
		}
		$list = array();
		foreach ( array_merge( array( 0 ), $order ) as $sid ) {
			foreach ( $by[ $sid ] ?? array() as $item ) {
				$list[] = array(
					'item_id'    => $item,
					'section_id' => 0 === $sid ? null : $sid,
				);
			}
		}
		try {
			Services::curriculum()->apply_layout( $course, new CurriculumLayout( $order, $list ), $c->actor );
		} catch ( DomainError $e ) {
			$this->finding( $c, 'layout_failed', ImportObject::COURSE, $course, array( 'code' => $e->error->value ) );
		}
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		return null !== Services::course_repo()->get( $entry->object_id );
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		if ( $c->dry_run ) {
			return null;
		}
		$orphans = 0;
		$seen    = array();
		foreach ( $this->step_groups( $c ) as $pair ) {
			[ $group, $type ] = $pair;
			if ( isset( $seen[ $group->home ] ) ) {
				continue;
			}
			$seen[ $group->home ] = true;
			if ( null !== self::entry( $c, 'unit', (string) $group->home ) ) {
				continue;
			}
			if ( ! self::in_time( $deadline ) ) {
				$this->totals( $c, array( 'orphan_steps' => $orphans ) );
				return array( 'more' => 1 );
			}
			Transaction::run( fn(): int => $this->unit( $c, $group->home, $type, $group->members ) );
			++$orphans;
		}
		if ( $orphans > 0 ) {
			$this->totals( $c, array( 'orphan_steps' => $orphans ) );
			$this->finding( $c, 'steps_in_no_course', ImportObject::UNIT, 0, array( 'count' => $orphans ) );
		}
		unset( $cursor );
		return null;
	}

	protected function undo_phases( ImportContext $c ): array {
		return array(
			fn( array $cur, float $deadline ): ?array => $this->walk(
				$c,
				ImportObject::SECTION,
				'sec',
				$cur,
				$deadline,
				static function ( array $entries ): array {
					global $wpdb;
					$ids = RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
					Services::strings()->delete_objects( TextObject::SECTION, $ids );
					Db::query( SqlPart::of( 'UPDATE %i SET section_id = NULL WHERE 1 = 1', Db::table( 'items' ) )->add( SqlPart::and_in( 'section_id', $ids ) ) );
					Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'sections' ) )->add( SqlPart::and_in( 'id', $ids ) ) );
					Services::curriculum_repo()->forget();
					return $ids;
				}
			),
			fn( array $cur, float $deadline ): ?array => $this->walk(
				$c,
				ImportObject::UNIT,
				'unit',
				$cur,
				$deadline,
				static function ( array $entries ): array {
					global $wpdb;
					$ids = RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
					Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'unit_materials' ) )->add( SqlPart::and_in( 'unit_id', $ids ) ) );
					MsLessons::delete_units( $ids );
					return $ids;
				},
				100
			),
			$this->restore_phase( $c, array( PostTypes::LESSON, PostTypes::QUIZ ) ),
			fn( array $cur, float $deadline ): ?array => $this->walk( $c, ImportObject::COURSE, 'curr', $cur, $deadline, static fn( array $entries ): array => array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) ),
		);
	}
}
