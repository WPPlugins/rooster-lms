<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Content\ItemRules;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\UnlockRule;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\Adopter;
use RoosterLMS\Import\MasterStudy\GreekEntities;
use RoosterLMS\Import\MasterStudy\Group;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\MasterStudy\Site;
use RoosterLMS\Import\StepCount;

defined( 'ABSPATH' ) || exit;

final class LessonsStep extends BaseStep {

	public function key(): string {
		return 'lessons';
	}

	public function count( ImportContext $c ): StepCount {
		$groups  = $this->site->lessons();
		$entries = $this->entries( 'lesson_group', array_map( static fn( Group $g ): string => (string) $g->home, $groups ) );
		$out     = array(
			'create'           => 0,
			'unchanged'        => 0,
			'posts'            => 0,
			'sections'         => 0,
			'empty_sections'   => 0,
			'quiz_sections'    => 0,
			'items'            => 0,
			'quiz_materials'   => 0,
			'legacy_curricula' => 0,
		);
		foreach ( $groups as $group ) {
			$out['posts'] += count( $group->members );
			++$out[ isset( $entries[ (string) $group->home ] ) ? 'unchanged' : 'create' ];
		}
		foreach ( $this->site->courses() as $course ) {
			$plan = $this->curriculum( $course );
			if ( $plan['legacy'] ) {
				++$out['legacy_curricula'];
			}
			foreach ( $plan['sections'] as $section ) {
				if ( array() === $section['lessons'] ) {
					++$out[ $section['others'] > 0 ? 'quiz_sections' : 'empty_sections' ];
					continue;
				}
				++$out['sections'];
				$out['items'] += count( $section['lessons'] );
			}
			$out['quiz_materials'] += $plan['quizzes'];
		}
		return new StepCount( count( $groups ), $out );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		$page = Site::page( $this->site->lessons(), $after, min( $limit, 50 ) );
		if ( array() === $page ) {
			return null;
		}
		$sum  = array();
		$last = null;
		foreach ( $page as $group ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$key   = (string) $group->home;
			$entry = $this->entry( 'lesson_group', $key );
			if ( null !== $entry && array() !== Services::unit_repo()->get_many( array( $entry->object_id ) ) && self::checksum( $group->members ) === $entry->checksum ) {
				$sum['unchanged'] = ( $sum['unchanged'] ?? 0 ) + 1;
				$last             = $group->home;
				continue;
			}
			Transaction::run(
				function () use ( $c, $group, $key ): void {
					$prev = Adopter::adopt_posts( $group->ids(), PostTypes::LESSON, array(), $this->site->has_icl() );
					foreach ( $prev as $post_id => $values ) {
						$c->ledger->put( 'post', (string) $post_id, ImportObject::POST, $post_id, self::checksum( $values ), LedgerMode::ADOPTED, $values, $c->run->id );
					}
					$unit_id = Services::courses()->register_group( ObjectType::UNIT, $group->members, $group->home, $c->actor );
					$c->ledger->put( 'lesson_group', $key, ImportObject::UNIT, $unit_id, self::checksum( $group->members ), LedgerMode::COPIED, null, $c->run->id );
				}
			);
			foreach ( $group->ids() as $post_id ) {
				clean_post_cache( $post_id );
			}
			Services::unit_repo()->forget( array(), $group->ids() );
			$key_out         = null === $entry ? 'created' : 'updated';
			$sum[ $key_out ] = ( $sum[ $key_out ] ?? 0 ) + 1;
			$last            = $group->home;
		}
		$this->totals( $c, $sum );
		return null === $last ? null : (string) $last;
	}

	private function curriculum( Group $course ): array {
		$out = array(
			'sections' => array(),
			'quizzes'  => 0,
			'legacy'   => false,
		);
		if ( $this->site->has( Schema::SECTIONS ) ) {
			$ids  = $course->ids();
			$rows = Db::rows( 'SELECT id, title, course_id FROM %i WHERE course_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY course_id, `order`, id', array_merge( array( Schema::table( Schema::SECTIONS ) ), $ids ) );
			$by   = array();
			foreach ( $rows as $row ) {
				$by[ (int) $row['course_id'] ][] = $row;
			}
			$source = isset( $by[ $course->home ] ) ? $course->home : (int) ( array_key_first( $by ) ?? 0 );
			if ( $source > 0 ) {
				$sections  = $by[ $source ];
				$materials = array();
				if ( $this->site->has( Schema::MATERIALS ) ) {
					$sids = array_map( static fn( array $s ): int => (int) $s['id'], $sections );
					foreach ( Db::rows( 'SELECT id, post_id, post_type, section_id FROM %i WHERE section_id IN (' . implode( ',', array_fill( 0, count( $sids ), '%d' ) ) . ') ORDER BY section_id, `order`, id', array_merge( array( Schema::table( Schema::MATERIALS ) ), $sids ) ) as $m ) {
						$materials[ (int) $m['section_id'] ][] = $m;
					}
				}
				foreach ( $sections as $index => $section ) {
					$lessons = array();
					$mids    = array();
					$others  = 0;
					foreach ( $materials[ (int) $section['id'] ] ?? array() as $m ) {
						if ( Schema::LESSON === (string) $m['post_type'] || PostTypes::LESSON === (string) $m['post_type'] ) {
							$lessons[] = (int) $m['post_id'];
							$mids[]    = (int) $m['id'];
							continue;
						}
						++$others;
						if ( Schema::QUIZ === (string) $m['post_type'] ) {
							++$out['quizzes'];
						}
					}
					$titles = array();
					foreach ( $course->members as $lang => $post_id ) {
						if ( $post_id !== $source && isset( $by[ $post_id ][ $index ] ) ) {
							$titles[ $lang ] = trim( GreekEntities::decode( (string) $by[ $post_id ][ $index ]['title'] ) );
						}
					}
					$out['sections'][] = array(
						'id'        => (int) $section['id'],
						'title'     => trim( GreekEntities::decode( (string) $section['title'] ) ),
						'lessons'   => $lessons,
						'materials' => $mids,
						'others'    => $others,
						'titles'    => array_filter( $titles ),
					);
				}
				return $out;
			}
		}
		$raw = Reader::str( Reader::post_meta( array( $course->home ), array( Schema::COURSE_CURRICULUM ) )[ $course->home ][ Schema::COURSE_CURRICULUM ] ?? '' );
		if ( '' === $raw ) {
			return $out;
		}
		$out['legacy'] = true;
		$current       = null;
		foreach ( explode( ',', $raw ) as $part ) {
			$part = trim( $part );
			if ( '' === $part ) {
				continue;
			}
			if ( ctype_digit( $part ) ) {
				if ( null === $current ) {
					$current = array(
						'id'        => 0,
						'title'     => '',
						'lessons'   => array(),
						'materials' => array(),
						'others'    => 0,
						'titles'    => array(),
					);
				}
				$current['lessons'][] = (int) $part;
				continue;
			}
			if ( null !== $current ) {
				$out['sections'][] = $current;
			}
			$current = array(
				'id'        => 0,
				'title'     => trim( GreekEntities::decode( $part ) ),
				'lessons'   => array(),
				'materials' => array(),
				'others'    => 0,
				'titles'    => array(),
			);
		}
		if ( null !== $current ) {
			$out['sections'][] = $current;
		}
		return $out;
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		if ( $c->dry_run ) {
			return null;
		}
		$after = (string) ( $cursor['after'] ?? '' );
		$page  = Site::page( $this->site->courses(), $after, 25 );
		if ( array() === $page ) {
			return null;
		}
		$drip = self::drip_settings();
		if ( '' === $after && $drip['locked'] ) {
			$this->finding( $c, 'drip_global_locked', ImportObject::SETTING, 0 );
		}
		$last = null;
		$sum  = array();
		foreach ( $page as $course ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			foreach ( $this->place( $c, $course ) as $counter => $n ) {
				$sum[ $counter ] = ( $sum[ $counter ] ?? 0 ) + $n;
			}
			$this->drip( $c, $course, $drip['lock_before_start'] );
			$last = $course->home;
		}
		$this->totals( $c, $sum );
		return null === $last ? null : array( 'after' => (string) $last );
	}

	private function place( ImportContext $c, Group $course ): array {
		$entry = $this->entry( 'course_group', (string) $course->home );
		if ( null === $entry || null === Services::course_repo()->get( $entry->object_id ) ) {
			return array();
		}
		$out          = array();
		$course_id    = $entry->object_id;
		$plan         = $this->curriculum( $course );
		$lesson_posts = array();
		foreach ( $plan['sections'] as $section ) {
			$lesson_posts = array_merge( $lesson_posts, $section['lessons'] );
		}
		$units = Site::objects_of( ObjectType::UNIT, $lesson_posts );
		foreach ( $plan['sections'] as $index => $section ) {
			$unit_ids = array();
			foreach ( $section['lessons'] as $post_id ) {
				if ( isset( $units[ $post_id ] ) ) {
					$unit_ids[] = $units[ $post_id ];
				} else {
					$this->finding( $c, 'lesson_not_imported', ImportObject::POST, $post_id, array( 'course' => $course_id ) );
				}
			}
			$unit_ids = array_values( array_unique( $unit_ids ) );
			if ( array() === $unit_ids && array() === $section['lessons'] && $section['others'] > 0 ) {
				$out['quiz_sections'] = ( $out['quiz_sections'] ?? 0 ) + 1;
				continue;
			}
			if ( array() === $unit_ids ) {
				$this->finding(
					$c,
					'empty_section',
					ImportObject::COURSE,
					$course_id,
					array(
						'section'   => $section['id'],
						'materials' => count( $section['lessons'] ) + $section['others'],
					)
				);
				$out['sections_empty'] = ( $out['sections_empty'] ?? 0 ) + 1;
				continue;
			}
			$out['sections_placed'] = ( $out['sections_placed'] ?? 0 ) + 1;

			$key     = $section['id'] > 0 ? (string) $section['id'] : $course->home . ':legacy:' . $index;
			$sum     = self::checksum( array( $section['title'], $section['titles'], $unit_ids ) );
			$s_entry = $this->entry( 'section', $key );
			if ( null !== $s_entry && $s_entry->checksum === $sum && self::section_exists( $s_entry->object_id, $course_id ) ) {
				continue;
			}
			$section_id = null !== $s_entry && self::section_exists( $s_entry->object_id, $course_id ) ? $s_entry->object_id : 0;
			if ( 0 === $section_id ) {
				$section_id = Services::curriculum()->add_section( $course_id, '' !== $section['title'] ? $section['title'] : (string) ( $index + 1 ), $c->actor )->id;
				$this->put( $c, 'section', $key, ImportObject::SECTION, $section_id, '' );
			} else {
				Services::curriculum()->rename_section( $section_id, '' !== $section['title'] ? $section['title'] : (string) ( $index + 1 ), $c->actor );
			}
			foreach ( $section['titles'] as $lang => $title ) {
				Services::strings()->set( TextObject::SECTION, $section_id, 'title', (string) $lang, (string) $title, $c->actor );
			}
			$items = Services::curriculum()->add_units( $course_id, $unit_ids, $section_id, $c->actor );
			foreach ( $section['materials'] as $position => $material_id ) {
				$post_id = $section['lessons'][ $position ] ?? 0;
				$item_id = $items[ $units[ $post_id ] ?? 0 ] ?? 0;
				if ( $item_id > 0 ) {
					$this->put( $c, 'material', (string) $material_id, ImportObject::ITEM, $item_id, self::checksum( array( $post_id, $section_id ) ) );
				}
			}
			$this->put( $c, 'section', $key, ImportObject::SECTION, $section_id, $sum );
		}
		return $out;
	}

	public static function drip_settings(): array {
		$drip = get_option( 'stm_lms_sequential_drip_content_settings', array() );
		$main = get_option( Schema::OPT_MS_SETTINGS, array() );
		$drip = is_array( $drip ) ? $drip : array();
		$main = is_array( $main ) ? $main : array();
		$out  = array();
		foreach ( array( 'locked', 'lock_before_start' ) as $key ) {
			$out[ $key ] = Reader::flag( array_key_exists( $key, $main ) ? $main[ $key ] : ( $drip[ $key ] ?? '' ) );
		}
		return $out;
	}

	public static function drip_rule( array $m ): ?array {
		$days = Reader::int( $m['lesson_lock_start_days'] ?? 0 );
		if ( Reader::flag( $m['lesson_lock_from_start'] ?? '' ) && $days > 0 ) {
			return array(
				'unlock' => UnlockRule::DAYS_AFTER_ENROLMENT,
				'days'   => min( 65535, $days ),
				'at'     => null,
			);
		}
		$date = Reader::int( $m['lesson_start_date'] ?? 0 );
		if ( $date <= 0 ) {
			return null;
		}
		$seconds = $date >= 100000000000 ? intdiv( $date, 1000 ) : $date;
		$time    = Reader::str( $m['lesson_start_time'] ?? '' );
		$hm      = preg_match( '/^(\d{1,2}):(\d{2})$/', $time, $t ) ? ( (int) $t[1] * 3600 + (int) $t[2] * 60 ) : 0;
		$utc     = (int) ( floor( $seconds / 86400 ) * 86400 ) - (int) round( (float) get_option( 'gmt_offset', 0 ) * 3600 ) + $hm;
		return array(
			'unlock' => UnlockRule::ON_DATE,
			'days'   => null,
			'at'     => gmdate( 'Y-m-d H:i:s', $utc ),
		);
	}

	private function drip( ImportContext $c, Group $course, bool $lock_before_start ): void {
		$entry = $this->entry( 'course_group', (string) $course->home );
		if ( null === $entry ) {
			return;
		}
		$course_id = $entry->object_id;
		$order     = array();
		foreach ( Services::curriculum_repo()->placements_of_course( $course_id ) as $p ) {
			$order[ $p->item->unit_id ] = array( $p->item->id, count( $order ) );
		}
		if ( array() === $order ) {
			return;
		}
		$deps = array();
		$raw  = Reader::str( Reader::post_meta( array( $course->home ), array( 'drip_content' ) )[ $course->home ]['drip_content'] ?? '' );
		$json = '' !== $raw ? json_decode( $raw, true ) : null;
		foreach ( is_array( $json ) ? $json : array() as $row ) {
			$parent = is_array( $row ) ? Reader::int( $row['parent']['id'] ?? 0 ) : 0;
			foreach ( is_array( $row['childs'] ?? null ) ? $row['childs'] : array() as $child ) {
				$child = is_array( $child ) ? Reader::int( $child['id'] ?? 0 ) : 0;
				if ( $parent > 0 && $child > 0 ) {
					$deps[ $child ] = $parent;
				}
			}
		}
		$homes = array();
		foreach ( Services::unit_repo()->get_many( array_keys( $order ) ) as $unit_id => $unit ) {
			if ( (int) $unit->home_post_id > 0 ) {
				$homes[ (int) $unit->home_post_id ] = $unit_id;
			}
		}
		$posts = array_unique( array_merge( array_keys( $homes ), array_keys( $deps ), array_values( $deps ) ) );
		$units = Site::objects_of( ObjectType::UNIT, $posts );
		$meta  = Reader::post_meta( array_keys( $homes ), array( 'lesson_lock_from_start', 'lesson_lock_start_days', 'lesson_start_date', 'lesson_start_time' ) );
		$rules = array();
		foreach ( $homes as $post_id => $unit_id ) {
			$rule = self::drip_rule( $meta[ $post_id ] ?? array() );
			if ( null === $rule ) {
				continue;
			}
			if ( ! $lock_before_start ) {
				$this->finding( $c, 'drip_dates_inactive', ImportObject::POST, $post_id );
				continue;
			}
			$rules[ $post_id ] = $rule;
		}
		foreach ( $deps as $child => $parent ) {
			$child_unit  = $units[ $child ] ?? 0;
			$parent_unit = $units[ $parent ] ?? 0;
			if ( ! isset( $order[ $child_unit ], $order[ $parent_unit ] ) ) {
				$this->finding( $c, 'drip_item_not_placed', ImportObject::COURSE, $course_id, array( 'post' => $child ) );
				continue;
			}
			if ( $order[ $parent_unit ][1] >= $order[ $child_unit ][1] ) {
				$this->finding( $c, 'drip_parent_after_child', ImportObject::COURSE, $course_id, array( 'post' => $child ) );
				continue;
			}
			if ( $order[ $parent_unit ][1] !== $order[ $child_unit ][1] - 1 ) {
				$this->finding( $c, 'drip_parent_not_previous', ImportObject::COURSE, $course_id, array( 'post' => $child ) );
			}
			if ( isset( $rules[ $child ] ) ) {
				$this->finding( $c, 'drip_rules_combined', ImportObject::COURSE, $course_id, array( 'post' => $child ) );
				continue;
			}
			$rules[ $child ] = array(
				'unlock' => UnlockRule::AFTER_PREVIOUS,
				'days'   => null,
				'at'     => null,
			);
		}
		foreach ( $rules as $post_id => $rule ) {
			$unit_id = $units[ $post_id ] ?? ( $homes[ $post_id ] ?? 0 );
			if ( ! isset( $order[ $unit_id ] ) ) {
				continue;
			}
			$item_id = $order[ $unit_id ][0];
			$item    = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
			if ( null === $item ) {
				continue;
			}
			$old = $item->rules;
			$new = new ItemRules( $rule['unlock'], $rule['days'], $rule['at'], $old->quiz_completion );
			if ( $old->equals( $new ) ) {
				continue;
			}
			$key = $course_id . ':' . $post_id;
			Transaction::run(
				static function () use ( $c, $item_id, $old, $new, $key ): void {
					Services::curriculum()->set_item_rules( $item_id, $new, $c->actor );
					$c->ledger->put(
						'drip',
						$key,
						ImportObject::ITEM_DRIP,
						$item_id,
						self::checksum( array( $new->unlock->value, $new->days, $new->at ) ),
						LedgerMode::ADOPTED,
						array(
							'unlock_rule' => $old->unlock->value,
							'unlock_days' => $old->days,
							'unlock_at'   => $old->at,
						),
						$c->run->id
					);
				}
			);
		}
	}

	private function put( ImportContext $c, string $type, string $key, ImportObject $kind, int $object_id, string $sum ): void {
		Transaction::run(
			static function () use ( $c, $type, $key, $kind, $object_id, $sum ): void {
				$c->ledger->put( $type, $key, $kind, $object_id, $sum, LedgerMode::COPIED, null, $c->run->id );
			}
		);
	}

	private static function section_exists( int $section_id, int $course_id ): bool {
		return null !== Db::value( 'SELECT id FROM %i WHERE id = %d AND course_id = %d', Db::table( 'sections' ), $section_id, $course_id );
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return self::phases(
			$cursor,
			array(
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::ITEM_DRIP,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						$done = array();
						foreach ( $entries as $entry ) {
							$p    = is_array( $entry->prev ) ? $entry->prev : array();
							$days = isset( $p['unlock_days'] ) ? (int) $p['unlock_days'] : null;
							$at   = isset( $p['unlock_at'] ) && '' !== (string) $p['unlock_at'] ? (string) $p['unlock_at'] : null;
							$sql  = 'UPDATE %i SET unlock_rule = %d, unlock_days = ' . ( null === $days ? 'NULL' : '%d' ) . ', unlock_at = ' . ( null === $at ? 'NULL' : '%s' ) . ' WHERE id = %d';
							$args = array_values( array_filter( array( Db::table( 'items' ), (int) ( $p['unlock_rule'] ?? 0 ), $days, $at, $entry->object_id ), static fn( $v ): bool => null !== $v ) );
							Db::query( $sql, $args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the query is built above from constant SQL and placeholders only; every value is a replacement.
							$done[] = $entry->object_id;
						}
						Services::curriculum_repo()->forget();
						return $done;
					},
					200
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::UNIT,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						$ids = array();
						foreach ( $entries as $entry ) {
							if ( 'lesson_group' === $entry->source_type ) {
								$ids[] = $entry->object_id;
							}
						}
						self::delete_units( $ids );
						return $ids;
					},
					50
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::SECTION,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						$ids = Reader::ids( array_map( static fn( $e ): int => $e->object_id, $entries ) );
						Services::strings()->delete_objects( TextObject::SECTION, $ids );
						Db::query( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'sections' ) ), $ids ) );
						return $ids;
					},
					200
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::ITEM,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						$ids = array();
						foreach ( $entries as $entry ) {
							if ( 'material' === $entry->source_type ) {
								$ids[] = $entry->object_id;
							}
						}
						return $ids;
					},
					500
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::POST,
					$cur,
					$deadline,
					static fn( array $entries ): array => CoursesStep::restore_posts( $entries, Schema::LESSON, PostTypes::LESSON, array() ),
					100
				),
			)
		);
	}

	public static function delete_units( array $unit_ids ): void {
		$unit_ids = Reader::ids( $unit_ids );
		if ( array() === $unit_ids ) {
			return;
		}
		Transaction::run(
			static function () use ( $unit_ids ): void {
			$items = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE unit_id IN (' . implode( ',', array_fill( 0, count( $unit_ids ), '%d' ) ) . ') ORDER BY id FOR UPDATE', array_merge( array( Db::table( 'items' ) ), $unit_ids ) ) );
				if ( array() !== $items ) {
					foreach ( array( 'item_progress', 'access_rules' ) as $table ) {
						Db::query( 'DELETE FROM %i WHERE item_id IN (' . implode( ',', array_fill( 0, count( $items ), '%d' ) ) . ')', array_merge( array( Db::table( $table ) ), $items ) );
					}
					Db::query( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $items ), '%d' ) ) . ')', array_merge( array( Db::table( 'items' ) ), $items ) );
				}
				Db::query( 'DELETE FROM %i WHERE object_type = %d AND object_id IN (' . implode( ',', array_fill( 0, count( $unit_ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'object_posts' ), ObjectType::UNIT->value ), $unit_ids ) );
				Db::query( 'DELETE FROM %i WHERE object_type = %d AND object_id IN (' . implode( ',', array_fill( 0, count( $unit_ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'category_objects' ), ObjectType::UNIT->value ), $unit_ids ) );
				Db::query( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $unit_ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'units' ) ), $unit_ids ) );
			}
		);
		Services::media()->purge_owners( \RoosterLMS\Media\MediaOwner::UNIT, $unit_ids );
		Services::unit_repo()->forget( $unit_ids );
		Services::curriculum_repo()->forget();
	}
}
