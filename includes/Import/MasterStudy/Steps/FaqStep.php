<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Content\ItemState;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\Faq\Faq;
use RoosterLMS\Faq\FaqLinks;
use RoosterLMS\Faq\FaqService;
use RoosterLMS\Faq\FaqTarget;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\GreekEntities;
use RoosterLMS\Import\MasterStudy\Group;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\StepCount;

defined( 'ABSPATH' ) || exit;

final class FaqStep extends BaseStep {

	private const ELEMENTOR_DATA = '_elementor_data';

	private const WIDGET = 'masterstudy_lms_faq';

	private const MAX_ITEMS = 200;

	public function key(): string {
		return 'faq';
	}

	public static function items( $raw ): array {
		$list = is_array( $raw ) ? $raw : json_decode( Reader::str( $raw ), true );
		if ( ! is_array( $list ) && is_string( $raw ) ) {
			$list = json_decode( wp_unslash( $raw ), true );
		}
		$out = array();
		foreach ( is_array( $list ) ? $list : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$question = FaqService::clean_question( GreekEntities::decode( html_entity_decode( (string) ( $row['question'] ?? '' ), ENT_QUOTES, 'UTF-8' ) ) );
			$answer   = FaqService::clean_answer( GreekEntities::decode( html_entity_decode( (string) ( $row['answer'] ?? '' ), ENT_QUOTES, 'UTF-8' ) ) );
			if ( '' !== $question ) {
				$out[] = array(
					'question' => $question,
					'answer'   => $answer,
				);
			}
		}
		return array_slice( $out, 0, self::MAX_ITEMS );
	}

	private function course_lists(): array {
		$groups = $this->site->courses();
		$ids    = array();
		foreach ( $groups as $group ) {
			$ids = array_merge( $ids, $group->ids() );
		}
		$meta  = Reader::post_meta( $ids, array( 'faq' ) );
		$posts = CoursesStep::post_rows( $ids );
		$out   = array();
		foreach ( $groups as $group ) {
			$lists = array();
			$names = array();
			foreach ( $group->members as $lang => $id ) {
				$items = self::items( $meta[ $id ]['faq'] ?? '' );
				if ( array() !== $items ) {
					$lists[ (string) $lang ] = $items;
				}
				$names[ (string) $lang ] = mb_substr( trim( GreekEntities::decode( (string) ( $posts[ $id ]['title'] ?? '' ) ) ), 0, 190 );
			}
			if ( array() !== $lists ) {
				$out[ $group->home ] = array(
					'lists'     => $lists,
					'home_lang' => (string) $group->home_lang(),
					'names'     => $names,
				);
			}
		}
		return $out;
	}

	public static function widgets(): array {
		global $wpdb;
		$rows = Db::rows( 'SELECT pm.post_id, pm.meta_value, p.post_title FROM %i pm JOIN %i p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND pm.meta_value LIKE %s AND p.post_status NOT IN (%s, %s) ORDER BY pm.post_id, pm.meta_id LIMIT 500', $wpdb->postmeta, $wpdb->posts, self::ELEMENTOR_DATA, '%' . $wpdb->esc_like( '"widgetType":"' . self::WIDGET . '"' ) . '%', 'auto-draft', 'trash' );
		$out  = array();
		foreach ( $rows as $row ) {
			$post = (int) $row['post_id'];
			$data = json_decode( (string) $row['meta_value'], true );
			if ( ! is_array( $data ) ) {
				continue;
			}
			$found = array();
			self::walk_elements( $data, $found );
			foreach ( $found as $element ) {
				$key = $post . ':' . $element['id'];
				if ( isset( $out[ $key ] ) ) {
					continue;
				}
				$title       = mb_substr( trim( GreekEntities::decode( sanitize_text_field( (string) ( $element['title'] ?? '' ) ) ) ), 0, 190 );
				$out[ $key ] = array(
					'post'  => $post,
					'title' => '' !== $title ? $title : mb_substr( trim( GreekEntities::decode( (string) $row['post_title'] ) ), 0, 190 ),
					'items' => self::items( $element['items'] ),
				);
			}
		}
		return $out;
	}

	private static function walk_elements( array $elements, array &$found ): void {
		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			if ( self::WIDGET === ( $element['widgetType'] ?? '' ) ) {
				$settings = is_array( $element['settings'] ?? null ) ? $element['settings'] : array();
				$found[]  = array(
					'id'    => sanitize_key( (string) ( $element['id'] ?? '' ) ),
					'title' => (string) ( $settings['title'] ?? '' ),
					'items' => is_array( $settings['faq_items'] ?? null ) ? $settings['faq_items'] : array(),
				);
			}
			if ( is_array( $element['elements'] ?? null ) ) {
				self::walk_elements( $element['elements'], $found );
			}
		}
	}

	public function count( ImportContext $c ): StepCount {
		$courses = $this->course_lists();
		$widgets = self::widgets();
		$out     = array(
			'course_groups' => count( $courses ),
			'widget_groups' => count( $widgets ),
			'faqs'          => 0,
			'trial_courses' => count( $this->trial_courses() ),
		);
		foreach ( $courses as $item ) {
			$out['faqs'] += count( $item['lists'][ $item['home_lang'] ] ?? reset( $item['lists'] ) );
		}
		foreach ( $widgets as $widget ) {
			$out['faqs'] += count( $widget['items'] );
		}
		return new StepCount( count( $courses ) + count( $widgets ), $out );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		unset( $after, $limit, $deadline );
		if ( $c->dry_run ) {
			return null;
		}
		$sum = array();
		foreach ( $this->course_lists() as $home => $item ) {
			$course = $this->entry( 'course_group', (string) $home );
			if ( null === $course || null === Services::course_repo()->get( $course->object_id ) ) {
				$sum['skipped'] = ( $sum['skipped'] ?? 0 ) + 1;
				continue;
			}
			$home_lang = $item['home_lang'];
			$list      = $item['lists'][ $home_lang ] ?? reset( $item['lists'] );
			$name      = '' !== ( $item['names'][ $home_lang ] ?? '' ) ? $item['names'][ $home_lang ] : (string) $home;
			$outcome   = $this->group( $c, 'course:' . $home, $name, $list );
			if ( 'skipped' !== $outcome ) {
				$group_id = (int) $this->entry( 'faq_group', 'course:' . $home )->object_id;
				Services::faq_links()->append( FaqTarget::COURSE, $course->object_id, FaqLinks::KIND_GROUP, $group_id );
				$this->course_translations( $c, (int) $home, $course->object_id, $group_id, $item, $name, $list );
			}
			$sum[ $outcome ] = ( $sum[ $outcome ] ?? 0 ) + 1;
		}
		foreach ( self::widgets() as $key => $widget ) {
			if ( array() === $widget['items'] ) {
				continue;
			}
			$outcome         = $this->group( $c, 'el:' . $key, '' !== $widget['title'] ? $widget['title'] : (string) $widget['post'], $widget['items'] );
			$sum[ $outcome ] = ( $sum[ $outcome ] ?? 0 ) + 1;
		}
		$this->totals( $c, $sum );
		Services::faqs()->forget();
		Services::faq_links()->forget();
		return null;
	}

	private function group( ImportContext $c, string $key, string $name, array $items ): string {
		$sum   = self::checksum( array( $name, $items ) );
		$entry = $this->entry( 'faq_group', $key );
		$faqs  = Services::faqs();
		$faqs->forget();
		$group = null === $entry ? null : $faqs->group( $entry->object_id );
		if ( null !== $entry && null !== $group && $entry->checksum === $sum ) {
			return 'unchanged';
		}
		if ( null === $group ) {
			$group_id = $faqs->insert_group( $name, 0 );
		} else {
			$group_id = $group->id;
			global $wpdb;
			Db::query( 'UPDATE %i SET name = %s, updated_at = %s WHERE id = %d', Db::table( 'faq_groups' ), $name, Transaction::now(), $group_id );
		}
		Services::strings()->register( TextObject::FAQ_GROUP, $group_id, $name, 'name' );
		$keys = array();
		$max  = count( $items ) + self::MAX_ITEMS;
		for ( $i = 0; $i < $max; $i++ ) {
			$keys[] = $key . ':' . $i;
		}
		$entries = $this->entries( 'faq', $keys );
		$gone    = array();
		foreach ( $entries as $item_key => $faq_entry ) {
			$index = (int) substr( $item_key, strrpos( $item_key, ':' ) + 1 );
			if ( $index >= count( $items ) ) {
				$gone[] = $faq_entry->object_id;
			}
		}
		if ( array() !== $gone ) {
			FaqService::delete_rows( $gone );
		}
		foreach ( $items as $i => $item ) {
			$item_key = $key . ':' . $i;
			$existing = isset( $entries[ $item_key ] ) ? $faqs->get( $entries[ $item_key ]->object_id ) : null;
			if ( null === $existing ) {
				$id = $faqs->insert( $item['question'], $item['answer'], $group_id, Faq::PUBLISHED, 0 );
			} else {
				$id = $existing->id;
				global $wpdb;
				Db::query( 'UPDATE %i SET question = %s, answer = %s, group_id = %d, position = %d, updated_at = %s WHERE id = %d', Db::table( 'faqs' ), $item['question'], $item['answer'], $group_id, $i + 1, Transaction::now(), $id );
			}
			Services::strings()->register( TextObject::FAQ, $id, $item['question'], 'question' );
			Services::strings()->register( TextObject::FAQ, $id, $item['answer'], 'answer' );
			$c->ledger->put( 'faq', $item_key, ImportObject::FAQ, $id, self::checksum( $item ), LedgerMode::COPIED, null, $c->run->id );
		}
		$c->ledger->put( 'faq_group', $key, ImportObject::FAQ_GROUP, $group_id, $sum, LedgerMode::COPIED, null, $c->run->id );
		$faqs->forget();
		return null === $entry ? 'created' : 'updated';
	}

	private function course_translations( ImportContext $c, int $home, int $course_id, int $group_id, array $item, string $name, array $list ): void {
		$strings = Services::strings();
		$entries = $this->entries( 'faq', array_map( static fn( int $i ): string => 'course:' . $home . ':' . $i, array_keys( $list ) ) );
		foreach ( (array) $item['names'] as $lang => $title ) {
			if ( (string) $lang !== $item['home_lang'] && '' !== (string) $lang && '' !== (string) $title ) {
				$strings->import_translation( TextObject::FAQ_GROUP, $group_id, $name, (string) $lang, (string) $title, true, 'name' );
			}
		}
		foreach ( (array) $item['lists'] as $lang => $other ) {
			if ( (string) $lang === $item['home_lang'] || '' === (string) $lang ) {
				continue;
			}
			if ( count( $other ) !== count( $list ) ) {
				$this->finding(
					$c,
					'faq_count_differs',
					ImportObject::COURSE,
					$course_id,
					array( 'lang' => (string) $lang )
				);
				continue;
			}
			foreach ( $other as $i => $faq ) {
				$entry = $entries[ 'course:' . $home . ':' . $i ] ?? null;
				if ( null === $entry ) {
					continue;
				}
				$strings->import_translation( TextObject::FAQ, $entry->object_id, $list[ $i ]['question'], (string) $lang, $faq['question'], true, 'question' );
				if ( '' !== $list[ $i ]['answer'] ) {
					$strings->import_translation( TextObject::FAQ, $entry->object_id, $list[ $i ]['answer'], (string) $lang, $faq['answer'], true, 'answer' );
				}
			}
		}
	}

	private function trial_courses(): array {
		$count = self::shareware_count();
		if ( $count <= 0 ) {
			return array();
		}
		$groups = $this->site->courses();
		$homes  = array_map( static fn( Group $g ): int => $g->home, $groups );
		$meta   = Reader::post_meta( $homes, array( 'shareware' ) );
		$out    = array();
		foreach ( $homes as $home ) {
			if ( Reader::flag( $meta[ $home ]['shareware'] ?? '' ) ) {
				$course = $this->entry( 'course_group', (string) $home );
				if ( null !== $course ) {
					$out[ $course->object_id ] = $count;
				}
			}
		}
		return $out;
	}

	public static function shareware_count(): int {
		$ms    = get_option( Schema::OPT_MS_SETTINGS, array() );
		$value = is_array( $ms ) ? ( $ms['shareware_count'] ?? '' ) : '';
		if ( '' === $value || null === $value ) {
			$share = get_option( 'stm_lms_shareware_settings', array() );
			$value = is_array( $share ) ? ( $share['shareware_count'] ?? '' ) : '';
		}
		return Reader::int( $value );
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		unset( $cursor, $deadline );
		if ( $c->dry_run ) {
			return null;
		}
		foreach ( $this->trial_courses() as $course_id => $count ) {
			$rows = Db::rows( 'SELECT i.id, i.is_preview FROM %i i LEFT JOIN %i s ON s.id = i.section_id WHERE i.course_id = %d AND i.state = %d ORDER BY COALESCE(s.position, 0), i.position, i.id LIMIT %d', Db::table( 'items' ), Db::table( 'sections' ), $course_id, ItemState::ACTIVE->value, $count );
			foreach ( $rows as $row ) {
				$item  = (int) $row['id'];
				$entry = $this->entry( 'trial_item', (string) $item );
				if ( 1 !== (int) $row['is_preview'] ) {
					Db::query( 'UPDATE %i SET is_preview = 1 WHERE id = %d', Db::table( 'items' ), $item );
				}
				$c->ledger->put( 'trial_item', (string) $item, ImportObject::TRIAL_ITEM, $item, '1', LedgerMode::ADOPTED, null === $entry ? array( 'is_preview' => (int) $row['is_preview'] ) : null, $c->run->id );
			}
		}
		Services::curriculum_repo()->forget();
		Services::gate()->forget();
		return null;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return self::phases(
			$cursor,
			array(
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::TRIAL_ITEM,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						foreach ( $entries as $entry ) {
							if ( is_array( $entry->prev ) ) {
								Db::query( 'UPDATE %i SET is_preview = %d WHERE id = %d', Db::table( 'items' ), (int) ( $entry->prev['is_preview'] ?? 0 ), $entry->object_id );
							}
						}
						Services::curriculum_repo()->forget();
						return array_map( static fn( $e ): int => $e->object_id, $entries );
					},
					200
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::FAQ,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						$ids = array_map( static fn( $e ): int => $e->object_id, $entries );
						FaqService::delete_rows( $ids );
						return $ids;
					},
					200
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::FAQ_GROUP,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						return (array) Transaction::run(
							static function () use ( $entries ): array {
								global $wpdb;
								$ids = array_map( static fn( $e ): int => $e->object_id, $entries );
								Db::query( SqlPart::of( 'DELETE FROM %i WHERE kind = %d', Db::table( 'faq_links' ), FaqLinks::KIND_GROUP )->add( SqlPart::and_in( 'ref_id', $ids ) ) );
								Db::query( SqlPart::of( 'UPDATE %i SET group_id = 0 WHERE 1 = 1', Db::table( 'faqs' ) )->add( SqlPart::and_in( 'group_id', $ids ) ) );
								Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'faq_groups' ) )->add( SqlPart::and_in( 'id', $ids ) ) );
								Services::strings()->delete_objects( TextObject::FAQ_GROUP, $ids );
								Services::faqs()->forget();
								Services::faq_links()->forget();
								return $ids;
							}
						);
					}
				),
			)
		);
	}
}
