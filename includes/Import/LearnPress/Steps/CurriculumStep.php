<?php

namespace RoosterLMS\Import\LearnPress\Steps;

use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\CourseSettings;
use RoosterLMS\Content\CurriculumLayout;
use RoosterLMS\Content\ItemRules;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Content\UnlockRule;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Lock;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnPress\Maps;
use RoosterLMS\Import\LearnPress\Reader;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\Lms\Group;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\TimeRules;
use RoosterLMS\Import\MasterStudy\Steps\LessonsStep as MsLessons;
use RoosterLMS\Import\MasterStudy\Steps\QuizzesStep as MsQuizzes;

defined( 'ABSPATH' ) || exit;

final class CurriculumStep extends LpStep {

	public const ITEM_TYPES = array(
		Reader::LESSON     => PostTypes::LESSON,
		Reader::QUIZ       => PostTypes::QUIZ,
		Reader::ASSIGNMENT => PostTypes::LESSON,
	);

	public function key(): string {
		return 'curriculum';
	}

	protected function source_type(): string {
		return 'curriculum';
	}

	protected function object_type(): ImportObject {
		return ImportObject::COURSE;
	}

	public static function item_index( array $options ): array {
		$out = array();
		foreach ( self::ITEM_TYPES as $type => $ours ) {
			foreach ( Reader::groups( $type, $ours, $options ) as $group ) {
				foreach ( $group->members as $id ) {
					$out[ (int) $id ] = array( $group, $type );
				}
			}
		}
		return $out;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$page = self::page( Reader::groups( Reader::COURSE, PostTypes::COURSE, $this->opts( $c ) ), $after, $limit );
		$ids  = array();
		foreach ( $page as $group ) {
			$ids = array_merge( $ids, $group->ids() );
		}
		$sections = Reader::sections( $ids );
		$all      = array();
		foreach ( $sections as $list ) {
			foreach ( $list as $s ) {
				$all[] = $s['id'];
			}
		}
		$items = Reader::section_items( $all );
		$posts = array();
		foreach ( $items as $list ) {
			foreach ( $list as $item ) {
				$posts[] = $item['item'];
			}
		}
		$types  = Reader::original_types( $posts );
		$rows   = Reader::posts( $posts );
		$meta   = Reader::meta( array_keys( $page ), array( '_lp_content_drip_enable', '_lp_content_drip_drip_type', '_lp_drip_items' ) );
		$drips  = Reader::meta_prefixed( $posts, '_lp_item_drip_' );
		$out    = array();
		foreach ( $page as $home => $group ) {
			$source = isset( $sections[ $home ] ) ? $home : 0;
			foreach ( $group->members as $id ) {
				$source = 0 === $source && isset( $sections[ $id ] ) ? (int) $id : $source;
			}
			$list = array();
			foreach ( $sections[ $source ] ?? array() as $index => $section ) {
				$titles = array();
				foreach ( $group->members as $lang => $id ) {
					if ( (int) $id !== $source && isset( $sections[ $id ][ $index ] ) ) {
						$titles[ (string) $lang ] = trim( wp_strip_all_tags( $sections[ $id ][ $index ]['name'] ) );
					}
				}
				$entries = array();
				foreach ( $items[ $section['id'] ] ?? array() as $item ) {
					$entries[] = array(
						'post'   => $item['item'],
						'type'   => $types[ $item['item'] ] ?? '',
						'status' => $rows[ $item['item'] ]['status'] ?? '',
						'drip'   => $drips[ $item['item'] ] ?? array(),
					);
				}
				$list[] = array(
					'id'          => $section['id'],
					'title'       => trim( wp_strip_all_tags( $section['name'] ) ),
					'titles'      => array_filter( $titles ),
					'description' => '' !== trim( $section['description'] ),
					'items'       => $entries,
				);
			}
			$m            = $meta[ $home ] ?? array();
			$out[ $home ] = array(
				'members'  => $group->members,
				'sections' => $list,
				'drip'     => Reader::yes( $m['_lp_content_drip_enable'] ?? '' ) ? array(
					'type'  => strtolower( RawReader::str( $m['_lp_content_drip_drip_type'] ?? '' ) ),
					'items' => $m['_lp_drip_items'] ?? array(),
				) : null,
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		Lock::shared( CategoryTaxonomy::COURSE->lock_name() );
		$course_entry = $this->entry( $c, 'course', $key );
		$course       = null === $course_entry ? null : Services::course_repo()->get( $course_entry->object_id );
		if ( null === $course ) {
			$this->finding( $c, 'course_not_imported', ImportObject::POST, (int) $key );
			return null;
		}
		$index    = self::item_index( $this->opts( $c ) );
		$placed   = array();
		$sections = array();
		foreach ( (array) $data['sections'] as $i => $section ) {
			$units = array();
			foreach ( $section['items'] as $item ) {
				$unit = $this->unit( $c, (int) $item['post'], (string) $item['type'], $index, $course->id );
				if ( $unit > 0 && ! in_array( $unit, $units, true ) ) {
					$units[]                          = $unit;
					$placed[ (int) $item['post'] ] = $unit;
				}
			}
			if ( $section['description'] ) {
				$this->finding( $c, 'section_description', ImportObject::SECTION, (int) $section['id'] );
			}
			$sections[] = array( $this->section( $c, $course->id, $section, (int) $i ), $units );
		}
		$this->place( $c, $course->id, $sections );
		if ( is_array( $data['drip'] ) ) {
			$this->drip( $c, (int) $key, $course->id, $data, $placed );
		}
		Services::curriculum_repo()->forget();
		return new LmsWrite( ImportObject::COURSE, $course->id );
	}

	private function unit( ImportContext $c, int $post, string $type, array $index, int $course ): int {
		if ( ! isset( self::ITEM_TYPES[ $type ] ) ) {
			$this->finding(
				$c,
				'' === $type ? 'item_missing' : 'item_type_unsupported',
				ImportObject::POST,
				$post,
				array(
					'course' => $course,
					'type'   => sanitize_key( $type ),
				)
			);
			return 0;
		}
		$found = $index[ $post ] ?? null;
		if ( null === $found ) {
			$this->finding( $c, 'item_skipped_status', ImportObject::POST, $post, array( 'course' => $course ) );
			return 0;
		}
		$group = $found[0];
		$key   = (string) $group->home;
		$entry = $this->entry( $c, 'unit', $key );
		$sum   = self::checksum( array( $group->members, $type ) );
		if ( null !== $entry && $entry->checksum === $sum && array() !== Services::unit_repo()->get_many( array( $entry->object_id ) ) ) {
			return $entry->object_id;
		}
		$this->adopt_posts( $c, $group->ids(), self::ITEM_TYPES[ $type ] );
		$unit = Services::courses()->register_group( ObjectType::UNIT, $group->members, $group->home, $c->actor );
		if ( Reader::ASSIGNMENT === $type ) {
			Services::courses()->set_unit_type( $unit, UnitType::ASSIGNMENT, $c->actor );
		}
		foreach ( $group->ids() as $id ) {
			clean_post_cache( $id );
		}
		Services::unit_repo()->forget( array( $unit ), $group->ids() );
		$this->put( $c, 'unit', $key, ImportObject::UNIT, $unit, $sum );
		return $unit;
	}

	private function section( ImportContext $c, int $course, array $section, int $index ): int {
		$title = mb_substr( '' !== $section['title'] ? (string) $section['title'] : (string) ( $index + 1 ), 0, 255 );
		$key   = (string) $section['id'];
		$entry = $this->entry( $c, 'sec', $key );
		$id    = null !== $entry && null !== Db::value( 'SELECT id FROM %i WHERE id = %d AND course_id = %d', Db::table( 'sections' ), $entry->object_id, $course ) ? $entry->object_id : 0;
		if ( 0 === $id ) {
			$id = Services::curriculum()->add_section( $course, $title, $c->actor )->id;
		} else {
			Services::curriculum()->rename_section( $id, $title, $c->actor );
		}
		foreach ( (array) $section['titles'] as $lang => $text ) {
			if ( '' !== (string) $text ) {
				Services::strings()->set( TextObject::SECTION, $id, 'title', (string) $lang, mb_substr( (string) $text, 0, 255 ), $c->actor );
			}
		}
		$this->put( $c, 'sec', $key, ImportObject::SECTION, $id, self::checksum( array( $title, $section['titles'] ) ) );
		return $id;
	}

	private function place( ImportContext $c, int $course, array $sections ): void {
		$want = array();
		foreach ( $sections as list( $section, $units ) ) {
			$items = array() === $units ? array() : Services::curriculum()->add_units( $course, $units, $section, $c->actor );
			foreach ( $units as $unit ) {
				if ( isset( $items[ $unit ] ) ) {
					$want[ (int) $items[ $unit ] ] = $section;
				}
			}
		}
		$all_sections = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE course_id = %d ORDER BY position, id', Db::table( 'sections' ), $course ) );
		$mine         = array_map( static fn( array $s ): int => $s[0], $sections );
		$order        = array_merge( $mine, array_values( array_diff( $all_sections, $mine ) ) );
		$layout       = array();
		foreach ( $want as $item => $section ) {
			$layout[] = array(
				'item_id'    => $item,
				'section_id' => $section,
			);
		}
		foreach ( Db::rows( 'SELECT i.id, i.section_id FROM %i i LEFT JOIN %i s ON s.id = i.section_id WHERE i.course_id = %d AND i.state = 1 ORDER BY COALESCE(s.position, 0), i.position, i.id', Db::table( 'items' ), Db::table( 'sections' ), $course ) as $row ) {
			if ( ! isset( $want[ (int) $row['id'] ] ) ) {
				$layout[] = array(
					'item_id'    => (int) $row['id'],
					'section_id' => null === $row['section_id'] ? null : (int) $row['section_id'],
				);
			}
		}
		Services::curriculum()->apply_layout( $course, new CurriculumLayout( array_values( array_unique( $order ) ), $layout ), $c->actor );
	}

	private function drip( ImportContext $c, int $home, int $course, array $data, array $placed ): void {
		$type     = (string) $data['drip']['type'];
		$settings = array();
		foreach ( is_array( $data['drip']['items'] ) ? $data['drip']['items'] : array() as $k => $s ) {
			if ( is_array( $s ) ) {
				$settings[ RawReader::int( $s['item_id'] ?? ( $s['id'] ?? $k ) ) ] = $s;
			}
		}
		$order = array();
		foreach ( (array) $data['sections'] as $section ) {
			foreach ( $section['items'] as $item ) {
				$order[] = (int) $item['post'];
				if ( ! isset( $settings[ (int) $item['post'] ] ) && array() !== (array) $item['drip'] ) {
					$settings[ (int) $item['post'] ] = (array) $item['drip'];
				}
			}
		}
		$items = Maps::items( array( $course ) );
		if ( str_contains( $type, 'sequential' ) ) {
			$now = Services::course_repo()->get( $course );
			if ( null !== $now && ! $now->sequential ) {
				Services::courses()->update_settings( $course, new CourseSettings( $now->visibility, $now->enrol_policy, $now->completion_rule, $now->completion_percent, true ), $c->actor );
			}
			foreach ( $settings as $s ) {
				if ( self::minutes( $s ) > 0 ) {
					$this->finding( $c, 'drip_sequential_delay', ImportObject::COURSE, $course );
					break;
				}
			}
			return;
		}
		foreach ( $order as $position => $post ) {
			$s    = $settings[ $post ] ?? null;
			$unit = $placed[ $post ] ?? 0;
			$item = $items[ $course . ':' . $unit ] ?? 0;
			if ( null === $s || $item <= 0 ) {
				continue;
			}
			$rule = null;
			if ( str_contains( $type, 'prerequisite' ) ) {
				$before = Reader::id_list( $s['prerequisite'] ?? ( $s['prerequisites'] ?? array() ) );
				if ( array() === $before ) {
					continue;
				}
				if ( array( $order[ $position - 1 ] ?? 0 ) === $before ) {
					$rule = new ItemRules( UnlockRule::AFTER_PREVIOUS );
				} else {
					$this->finding( $c, 'drip_prerequisite_not_previous', ImportObject::ITEM, $item );
					continue;
				}
			} else {
				$kind    = strtolower( RawReader::str( $s['type'] ?? '' ) );
				$date    = $s['date'] ?? ( $s['specific_date'] ?? '' );
				$minutes = self::minutes( $s );
				$at      = is_numeric( $date ) ? TimeRules::from_unix( (int) $date > 100000000000 ? intdiv( (int) $date, 1000 ) : (int) $date ) : TimeRules::from_local( str_replace( '/', '-', RawReader::str( $date ) ) );
				if ( 'immediately' === $kind ) {
					continue;
				}
				if ( null !== $at && ( in_array( $kind, array( 'specific', 'specific_date', 'date' ), true ) || 0 === $minutes ) ) {
					$rule = new ItemRules( UnlockRule::ON_DATE, null, $at );
				} elseif ( $minutes > 0 ) {
					if ( 0 !== $minutes % 1440 ) {
						$this->finding( $c, 'drip_rounded_to_days', ImportObject::ITEM, $item );
					}
					$rule = new ItemRules( UnlockRule::DAYS_AFTER_ENROLMENT, min( 65535, max( 1, (int) ceil( $minutes / 1440 ) ) ) );
				} else {
					$this->finding( $c, 'drip_unreadable', ImportObject::ITEM, $item );
					continue;
				}
			}
			$row = Services::curriculum_repo()->items( array( $item ) )[ $item ] ?? null;
			if ( null === $row ) {
				continue;
			}
			$old  = $row->rules;
			$rule = new ItemRules( $rule->unlock, $rule->days, $rule->at, $old->quiz_completion );
			$key  = $home . ':' . $post;
			$prev = $this->entry( $c, 'drip', $key )?->prev ?? array(
				'unlock_rule' => $old->unlock->value,
				'unlock_days' => $old->days,
				'unlock_at'   => $old->at,
			);
			if ( ! $old->equals( $rule ) ) {
				Services::curriculum()->set_item_rules( $item, $rule, $c->actor );
			}
			$this->put( $c, 'drip', $key, ImportObject::ITEM_DRIP, $item, self::checksum( array( $rule->unlock->value, $rule->days, $rule->at ) ), LedgerMode::ADOPTED, $prev );
		}
	}

	public static function minutes( array $s ): int {
		$interval = $s['interval'] ?? ( $s['delay'] ?? null );
		$unit     = RawReader::str( $s['interval_unit'] ?? ( $s['interval_type'] ?? ( $s['unit'] ?? 'day' ) ) );
		$number   = 0.0;
		if ( is_array( $interval ) ) {
			$values = array_values( $interval );
			$number = (float) ( $values[0] ?? 0 );
			$unit   = is_string( $values[1] ?? null ) ? $values[1] : $unit;
		} elseif ( is_string( $interval ) && 1 === preg_match( '/^\s*(\d+(?:\.\d+)?)\s*([a-z]+)/i', $interval, $m ) ) {
			$number = (float) $m[1];
			$unit   = $m[2];
		} elseif ( is_numeric( $interval ) ) {
			$number = (float) $interval;
		}
		$factor = array(
			'minute' => 1,
			'hour'   => 60,
			'day'    => 1440,
			'week'   => 10080,
			'month'  => 43200,
		)[ rtrim( strtolower( $unit ), 's' ) ] ?? 1440;
		return $number > 0 ? (int) ceil( $number * $factor ) : 0;
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		return null !== Services::course_repo()->get( $entry->object_id );
	}

	protected function undo_plan(): array {
		return array(
			array(
				'drip',
				ImportObject::ITEM_DRIP,
				static function ( ImportContext $c, array $entries ): array {
					$done = array();
					foreach ( $entries as $entry ) {
						$p    = is_array( $entry->prev ) ? $entry->prev : array();
						$item = Services::curriculum_repo()->items( array( $entry->object_id ) )[ $entry->object_id ] ?? null;
						if ( null !== $item ) {
							$at = isset( $p['unlock_at'] ) && '' !== (string) $p['unlock_at'] ? (string) $p['unlock_at'] : null;
							Services::curriculum()->set_item_rules( $entry->object_id, new ItemRules( UnlockRule::tryFrom( (int) ( $p['unlock_rule'] ?? 0 ) ) ?? UnlockRule::NONE, isset( $p['unlock_days'] ) ? (int) $p['unlock_days'] : null, $at, $item->rules->quiz_completion ), $c->actor );
						}
						$done[] = $entry->object_id;
					}
					return $done;
				},
			),
			array(
				'sec',
				ImportObject::SECTION,
				static function ( ImportContext $c, array $entries ): array {
					global $wpdb;
					$ids = RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
					if ( array() === $ids ) {
						return array();
					}
					Services::strings()->delete_objects( TextObject::SECTION, $ids );
					Db::query( SqlPart::of( 'UPDATE %i SET section_id = NULL WHERE 1 = 1', Db::table( 'items' ) )->add( SqlPart::and_in( 'section_id', $ids ) ) );
					Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'sections' ) )->add( SqlPart::and_in( 'id', $ids ) ) );
					Services::curriculum_repo()->forget();
					return $ids;
				},
			),
			array(
				'unit',
				ImportObject::UNIT,
				function ( ImportContext $c, array $entries ): array {
					global $wpdb;
					$ids     = RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
					$posts   = array_map( static fn( LedgerEntry $e ): int => (int) $e->source_key, $entries );
					$quizzes = array();
					$others  = array();
					foreach ( Maps::posts_of( ObjectType::UNIT, $ids ) as $list ) {
						$posts = array_merge( $posts, $list );
					}
					if ( array() !== $ids ) {
						foreach ( Db::rows( SqlPart::of( 'SELECT id, unit_type FROM %i WHERE 1 = 1', Db::table( 'units' ) )->add( SqlPart::and_in( 'id', $ids ) ) ) as $row ) {
							if ( UnitType::QUIZ->value === (int) $row['unit_type'] ) {
								$quizzes[] = (int) $row['id'];
							} else {
								$others[] = (int) $row['id'];
							}
						}
					}
					MsQuizzes::delete_quizzes( $quizzes );
					MsLessons::delete_units( $others );
					$this->restore_posts( $c, $posts );
					Reader::forget();
					return $ids;
				},
			),
			array( 'curriculum', ImportObject::COURSE, static fn( ImportContext $c, array $entries ): array => array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) ),
		);
	}
}
