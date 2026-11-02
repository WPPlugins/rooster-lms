<?php

namespace RoosterLMS\Import\LearnPress\Steps;

use RoosterLMS\Content\PostTypes;
use RoosterLMS\CourseInfo\ComingSoonFlag;
use RoosterLMS\CourseInfo\CourseDetails;
use RoosterLMS\CourseInfo\CoursePointKind;
use RoosterLMS\CourseInfo\CourseTextKind;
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
use RoosterLMS\Import\LearnPress\Reader;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\TimeRules;

defined( 'ABSPATH' ) || exit;

final class CourseContentStep extends LpStep {

	private const POINTS = array(
		'_lp_key_features'     => CoursePointKind::LEARN,
		'_lp_requirements'     => CoursePointKind::REQUIREMENT,
		'_lp_target_audiences' => CoursePointKind::AUDIENCE,
	);

	public function key(): string {
		return 'course_content';
	}

	protected function source_type(): string {
		return 'course_info';
	}

	protected function object_type(): ImportObject {
		return ImportObject::COURSE_TEXT;
	}

	public static function list_items( $value ): array {
		if ( is_string( $value ) ) {
			$json  = json_decode( $value, true );
			$value = is_array( $json ) ? $json : preg_split( '/\r\n|\n|\r|<br\s*\/?>/i', $value );
		}
		$out = array();
		foreach ( is_array( $value ) ? $value : array() as $item ) {
			if ( is_array( $item ) ) {
				$item = $item['title'] ?? ( $item['text'] ?? ( $item['value'] ?? ( array_values( $item )[0] ?? '' ) ) );
			}
			$out[] = html_entity_decode( wp_strip_all_tags( RawReader::str( $item ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		return CourseDetails::clean_points( $out );
	}

	public static function faqs( $value ): array {
		$out = array();
		foreach ( is_array( $value ) ? $value : array() as $pair ) {
			if ( ! is_array( $pair ) ) {
				continue;
			}
			$values   = array_values( $pair );
			$question = FaqService::clean_question( RawReader::str( $pair['question'] ?? ( $pair['title'] ?? ( $values[0] ?? '' ) ) ) );
			$answer   = FaqService::clean_answer( (string) ( is_scalar( $pair['answer'] ?? ( $pair['content'] ?? ( $values[1] ?? '' ) ) ) ? ( $pair['answer'] ?? ( $pair['content'] ?? ( $values[1] ?? '' ) ) ) : '' ) );
			if ( '' !== $question ) {
				$out[] = array(
					'question' => $question,
					'answer'   => $answer,
				);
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
		$meta  = Reader::meta( $ids, Reader::COURSE_META );
		$posts = Reader::posts( array_keys( $page ) );
		$out   = array();
		foreach ( $page as $home => $group ) {
			$points = array();
			$faqs   = array();
			foreach ( $group->members as $lang => $id ) {
				foreach ( self::POINTS as $key => $kind ) {
					$list = self::list_items( $meta[ $id ][ $key ] ?? array() );
					if ( array() !== $list ) {
						$points[ $kind->value ][ (string) $lang ] = $list;
					}
				}
				$list = self::faqs( $meta[ $id ]['_lp_faqs'] ?? array() );
				if ( array() !== $list ) {
					$faqs[ (string) $lang ] = $list;
				}
			}
			$m            = $meta[ $home ] ?? array();
			$out[ $home ] = array(
				'home_lang' => $group->home_lang(),
				'title'     => (string) ( $posts[ $home ]['title'] ?? '' ),
				'points'    => $points,
				'faqs'      => $faqs,
				'soon'      => Reader::yes( $m['_lp_coming_soon'] ?? '' ) ? array(
					'end'       => RawReader::str( $m['_lp_coming_soon_end_time'] ?? '' ),
					'message'   => (string) ( is_scalar( $m['_lp_coming_soon_msg'] ?? '' ) ? $m['_lp_coming_soon_msg'] ?? '' : '' ),
					'countdown' => Reader::yes( $m['_lp_coming_soon_countdown'] ?? '' ),
					'details'   => Reader::yes( $m['_lp_coming_soon_details'] ?? '' ),
					'price'     => Reader::yes( $m['_lp_coming_soon_show_price'] ?? '' ),
				) : null,
			);
		}
		return $out;
	}

	public static function launch( string $value ): ?string {
		if ( '' === $value ) {
			return null;
		}
		if ( ctype_digit( $value ) ) {
			$n = (int) $value;
			return TimeRules::from_unix( $n > 100000000000 ? intdiv( $n, 1000 ) : $n );
		}
		return TimeRules::from_local( str_replace( '/', '-', $value ) );
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$course_entry = $this->entry( $c, 'course', $key );
		$course       = null === $course_entry ? null : Services::course_repo()->get( $course_entry->object_id );
		if ( null === $course ) {
			$this->finding( $c, 'course_not_imported', ImportObject::POST, (int) $key );
			return null;
		}
		$id      = $course->id;
		$home    = (string) $data['home_lang'];
		$strings = Services::strings();
		$details = Services::course_details();
		foreach ( self::POINTS as $kind ) {
			$all   = (array) ( $data['points'][ $kind->value ] ?? array() );
			$list  = array_values( (array) ( $all[ $home ] ?? ( array() === $all ? array() : reset( $all ) ) ) );
			$ids   = $details->write_points( $id, $kind, $list );
			foreach ( $ids as $i => $point ) {
				$strings->register( TextObject::COURSE_POINT, $point, $list[ $i ], 'text' );
			}
			foreach ( $all as $lang => $other ) {
				if ( (string) $lang === $home ) {
					continue;
				}
				if ( count( (array) $other ) !== count( $ids ) ) {
					$this->finding(
						$c,
						'points_count_differs',
						ImportObject::COURSE,
						$id,
						array(
							'lang' => (string) $lang,
							'kind' => $kind->value,
						)
					);
					continue;
				}
				foreach ( array_values( (array) $other ) as $i => $text ) {
					$strings->import_translation( TextObject::COURSE_POINT, $ids[ $i ], $list[ $i ], (string) $lang, (string) $text, true, 'text' );
				}
			}
		}
		$this->faq_group( $c, (string) $key, $id, $data );
		$prev = null === $entry ? array(
			'flags'  => $course->coming_soon_flags,
			'launch' => $course->available_from,
		) : $entry->prev;
		$soon = is_array( $data['soon'] ) ? $data['soon'] : null;
		if ( null !== $soon ) {
			$launch = self::launch( (string) $soon['end'] );
			if ( null !== $launch && $launch <= gmdate( 'Y-m-d H:i:s' ) ) {
				$this->totals( $c, array( 'coming_soon_over' => 1 ) );
				$soon = null;
			} else {
				$flags = ComingSoonFlag::ON->value | ( $soon['details'] ? ComingSoonFlag::SHOW_DETAILS->value : 0 ) | ( $soon['countdown'] && null !== $launch ? ComingSoonFlag::COUNTDOWN->value : 0 ) | ( $soon['price'] ? ComingSoonFlag::SHOW_PRICE->value : 0 );
				if ( null === $launch ) {
					Db::query( 'UPDATE %i SET coming_soon_flags = %d WHERE id = %d', Db::table( 'courses' ), $flags, $id );
					$this->finding( $c, 'coming_soon_no_date', ImportObject::COURSE, $id );
				} else {
					Db::query( 'UPDATE %i SET coming_soon_flags = %d, available_from = %s WHERE id = %d', Db::table( 'courses' ), $flags, $launch, $id );
				}
				$message = trim( wp_kses_post( (string) $soon['message'] ) );
				$details->write_text( $id, CourseTextKind::COMING_SOON, $message );
				if ( '' !== $message ) {
					$strings->register( TextObject::COURSE, $id, $message, CourseTextKind::COMING_SOON->field() );
				}
			}
		}
		Services::course_repo()->forget( array( $id ) );
		Services::gate()->forget();
		return new LmsWrite( ImportObject::COURSE_TEXT, $id, LedgerMode::COPIED, $prev );
	}

	private function faq_group( ImportContext $c, string $home, int $course, array $data ): void {
		$lists = (array) $data['faqs'];
		$lang  = (string) $data['home_lang'];
		$list  = array_values( (array) ( $lists[ $lang ] ?? ( array() === $lists ? array() : reset( $lists ) ) ) );
		$key   = 'course:' . $home;
		$entry = $this->entry( $c, 'faq_group', $key );
		$faqs  = Services::faqs();
		$faqs->forget();
		$group = null === $entry ? null : $faqs->group( $entry->object_id );
		if ( array() === $list ) {
			return;
		}
		$name     = '' !== trim( (string) $data['title'] ) ? mb_substr( trim( wp_strip_all_tags( (string) $data['title'] ) ), 0, 190 ) : $home;
		$group_id = null === $group ? $faqs->insert_group( $name, 0 ) : $group->id;
		Services::strings()->register( TextObject::FAQ_GROUP, $group_id, $name, 'name' );
		$keys    = array();
		$entries = $c->ledger->get_many( 'faq', array_map( static fn( int $i ): string => $key . ':' . $i, range( 0, count( $list ) + 49 ) ) );
		$gone    = array();
		foreach ( $entries as $item_key => $faq_entry ) {
			if ( (int) substr( (string) $item_key, strrpos( (string) $item_key, ':' ) + 1 ) >= count( $list ) ) {
				$gone[] = $faq_entry->object_id;
				$c->ledger->forget_key( $faq_entry->run_id, 'faq', (string) $item_key );
			}
		}
		if ( array() !== $gone ) {
			FaqService::delete_rows( $gone );
		}
		foreach ( $list as $i => $item ) {
			$item_key = $key . ':' . $i;
			$existing = isset( $entries[ $item_key ] ) ? $faqs->get( $entries[ $item_key ]->object_id ) : null;
			if ( null === $existing ) {
				$id = $faqs->insert( $item['question'], $item['answer'], $group_id, Faq::PUBLISHED, 0 );
			} else {
				$id = $existing->id;
				Db::query( 'UPDATE %i SET question = %s, answer = %s, group_id = %d, position = %d, updated_at = %s WHERE id = %d', Db::table( 'faqs' ), $item['question'], $item['answer'], $group_id, $i + 1, Transaction::now(), $id );
			}
			Services::strings()->register( TextObject::FAQ, $id, $item['question'], 'question' );
			Services::strings()->register( TextObject::FAQ, $id, $item['answer'], 'answer' );
			$this->put( $c, 'faq', $item_key, ImportObject::FAQ, $id, self::checksum( $item ) );
			$keys[ $i ] = $id;
		}
		foreach ( $lists as $other_lang => $other ) {
			if ( (string) $other_lang === $lang ) {
				continue;
			}
			if ( count( (array) $other ) !== count( $list ) ) {
				$this->finding( $c, 'faq_count_differs', ImportObject::COURSE, $course, array( 'lang' => (string) $other_lang ) );
				continue;
			}
			foreach ( array_values( (array) $other ) as $i => $faq ) {
				Services::strings()->import_translation( TextObject::FAQ, $keys[ $i ], $list[ $i ]['question'], (string) $other_lang, $faq['question'], true, 'question' );
				if ( '' !== $list[ $i ]['answer'] ) {
					Services::strings()->import_translation( TextObject::FAQ, $keys[ $i ], $list[ $i ]['answer'], (string) $other_lang, $faq['answer'], true, 'answer' );
				}
			}
		}
		Services::faq_links()->append( FaqTarget::COURSE, $course, FaqLinks::KIND_GROUP, $group_id );
		$this->put( $c, 'faq_group', $key, ImportObject::FAQ_GROUP, $group_id, self::checksum( $list ) );
		$faqs->forget();
		Services::faq_links()->forget();
	}

	protected function undo_plan(): array {
		return array(
			array(
				'faq',
				ImportObject::FAQ,
				static function ( ImportContext $c, array $entries ): array {
					$ids = array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries );
					FaqService::delete_rows( $ids );
					return $ids;
				},
			),
			array(
				'faq_group',
				ImportObject::FAQ_GROUP,
				static function ( ImportContext $c, array $entries ): array {
					global $wpdb;
					$ids = RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
					if ( array() === $ids ) {
						return array();
					}
					Db::query( SqlPart::of( 'DELETE FROM %i WHERE kind = %d', Db::table( 'faq_links' ), FaqLinks::KIND_GROUP )->add( SqlPart::and_in( 'ref_id', $ids ) ) );
					Db::query( SqlPart::of( 'UPDATE %i SET group_id = 0 WHERE 1 = 1', Db::table( 'faqs' ) )->add( SqlPart::and_in( 'group_id', $ids ) ) );
					Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'faq_groups' ) )->add( SqlPart::and_in( 'id', $ids ) ) );
					Services::strings()->delete_objects( TextObject::FAQ_GROUP, $ids );
					Services::faqs()->forget();
					Services::faq_links()->forget();
					return $ids;
				},
			),
			array(
				'course_info',
				ImportObject::COURSE_TEXT,
				static function ( ImportContext $c, array $entries ): array {
					global $wpdb;
					$done = array();
					foreach ( $entries as $entry ) {
						$id     = $entry->object_id;
						$points = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE course_id = %d AND kind IN (%d, %d, %d)', Db::table( 'course_points' ), $id, CoursePointKind::LEARN->value, CoursePointKind::REQUIREMENT->value, CoursePointKind::AUDIENCE->value ) );
						if ( array() !== $points ) {
							Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'course_points' ) )->add( SqlPart::and_in( 'id', $points ) ) );
							Services::strings()->delete_objects( TextObject::COURSE_POINT, $points );
						}
						Services::course_details()->write_text( $id, CourseTextKind::COMING_SOON, '' );
						Services::strings()->unregister_fields( TextObject::COURSE, $id, array( CourseTextKind::COMING_SOON->field() ) );
						$prev   = is_array( $entry->prev ) ? $entry->prev : array();
						$launch = isset( $prev['launch'] ) && '' !== (string) $prev['launch'] ? (string) $prev['launch'] : null;
						if ( null === $launch ) {
							Db::query( 'UPDATE %i SET coming_soon_flags = %d, available_from = NULL WHERE id = %d', Db::table( 'courses' ), (int) ( $prev['flags'] ?? 0 ), $id );
						} else {
							Db::query( 'UPDATE %i SET coming_soon_flags = %d, available_from = %s WHERE id = %d', Db::table( 'courses' ), (int) ( $prev['flags'] ?? 0 ), $launch, $id );
						}
						Services::course_repo()->forget( array( $id ) );
						$done[] = $id;
					}
					Services::course_details()->forget();
					return $done;
				},
			),
		);
	}
}
